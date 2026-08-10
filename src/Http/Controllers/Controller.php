<?php

namespace Liberu\Ecommerce\Payments\Api\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Gate;
use Liberu\Ecommerce\Payments\Api\Http\Resources\Wire;
use Liberu\Ecommerce\Payments\Exceptions\AuthorizationExpired;
use Liberu\Ecommerce\Payments\Exceptions\DuplicateProviderReference;
use Liberu\Ecommerce\Payments\Exceptions\IllegalPaymentTransition;
use Liberu\Ecommerce\Payments\Exceptions\InvalidMoney;
use Liberu\Ecommerce\Payments\Exceptions\MissingProviderReference;
use Liberu\Ecommerce\Payments\Exceptions\PaymentAmountExceeded;
use Liberu\Ecommerce\Payments\Exceptions\PaymentDeclined;
use Liberu\Ecommerce\Payments\Exceptions\PaymentGatewayUnavailable;
use Liberu\Ecommerce\Payments\Exceptions\RefundWithoutCapture;
use Liberu\Ecommerce\Payments\Exceptions\UnverifiedSource;
use Liberu\Ecommerce\Payments\Exceptions\VoidWindowClosed;
use Liberu\Ecommerce\Payments\Queries\PaymentQuery;

/**
 * The few things every endpoint in this package does the same way.
 *
 * Deliberately not a place for anything else. A base controller is where
 * business rules go to hide from the tests that should have found them, and
 * every rule here belongs to the module being presented — this one only knows
 * how to find the actor, shape a response, turn the module's refusals into
 * status codes, and answer a miss the same way every time.
 *
 * In particular it decides nothing about which status may follow which, nothing
 * about how much may be captured or sent back, and nothing about whether a
 * movement may be recorded. Those have exactly one implementation each, and
 * none of them is here.
 */
abstract class Controller extends BaseController
{
    /**
     * The one answer to every failed lookup, whatever failed about it.
     *
     * A payment's reference is the handle a shopper quotes and a support desk
     * takes, and it is close enough to a credential to be treated as one: it is
     * `PAY-` and sixteen hex characters out of the CSPRNG, it is never chosen
     * by a client, and a caller who guesses one must learn nothing from having
     * guessed.
     *
     * So a reference that names no payment, one that names somebody else's, and
     * one that names another team's all produce this — the same status and the
     * same bytes. A distinction here is an oracle: given a differing answer, an
     * attacker walks the reference space and keeps the hits. The limiter in
     * `payments-api.rate_limit` is the other half of that control, and the two
     * only work together.
     */
    protected const MISS = 'Not found.';

    public function __construct(protected readonly PaymentQuery $payments) {}

    /**
     * The refusals this transport publishes, as status codes.
     *
     * **Here rather than in middleware**, which is where this was first written
     * in the fleet and where it silently did nothing: `Illuminate\Routing\Pipeline`
     * catches a throwable from the route itself and renders it through the
     * application's exception handler *before* the surrounding middleware sees
     * it, so a middleware `try` around `$next($request)` never fires for
     * anything a controller throws. An uncaught `RuntimeException` is then a
     * 500 — an alert, a log line and a pager, for a request that was only
     * asking for something the rules do not allow.
     *
     * Here rather than in the host's exception handler because the mapping is
     * this transport's opinion and only this transport's: a queued expiry sweep
     * seeing a refused transition should fail the job, not answer 409. A
     * `renderable()` callback registered from a provider cannot tell the
     * difference.
     *
     * The module publishes **three pairs of opposite conditions**, and every
     * one of them survives this mapping as two different answers. Flattening
     * any pair would make a consumer rebuild the distinction from a message
     * string, which is the bug the pairs exist to prevent:
     *
     * | Refusal | Status | Why that one |
     * | --- | --- | --- |
     * | `PaymentDeclined` | **402** | A provider gave an answer and the answer was no. Permanent: retrying is wrong and the body says so. 402 rather than 409 because the state is not the problem — the money is. |
     * | `PaymentGatewayUnavailable` | **503** + `Retry-After` | A provider gave *no answer at all*, so **nothing is known** and the module has moved nothing. A 4xx would tell a client its request was wrong; it was not, and the same request later may well work. The header carries the module's own cool-off. |
     * | `DuplicateProviderReference` | **200** | The redelivered-callback case. See {@see self::alreadyRecorded()} — this is the one refusal answered as a success, on purpose. |
     * | `MissingProviderReference` | 422 | Its opposite. Nothing was sent, and a different body would be accepted. |
     * | `VoidWindowClosed` | 409 | Money moved; the caller wanted a refund. The state refuses it and no body fixes that. |
     * | `RefundWithoutCapture` | 409 | Money never moved; the caller wanted a void. The mirror of the row above. |
     * | `AuthorizationExpired` | 409 | The hold ran out. The clock refuses it, not the body. |
     * | `IllegalPaymentTransition` | 409 | A move the machine does not have, or a hold still running. |
     * | `PaymentAmountExceeded` | 422 | **Correctable**: ask for less and it works. The module refuses rather than clamps, so the caller gets to choose the smaller figure rather than have one chosen for it. |
     * | `InvalidMoney` | 422 | A currency the payment is not in, or an amount that is not one. |
     * | `UnverifiedSource` | 422 | A name that is not a verifier. Unreachable through these routes, which validate against the deployment's own list first — mapped so that it cannot become a 500 if it ever is. |
     *
     * Nothing here is a 500, and the OpenAPI document asserts that no operation
     * publishes one. Every refusal above is the module declining on purpose,
     * having written nothing.
     *
     * @param  string  $method
     * @param  array<string, mixed>  $parameters
     * @return mixed
     */
    public function callAction($method, $parameters)
    {
        try {
            return parent::callAction($method, $parameters);
        } catch (DuplicateProviderReference $e) {
            return $this->alreadyRecorded($parameters, $e);
        } catch (PaymentDeclined $e) {
            return $this->refusal($e->getMessage(), 402);
        } catch (PaymentGatewayUnavailable $e) {
            // The module's own cool-off, in seconds, so a client is told when
            // rather than merely told to wait.
            return $this->refusal($e->getMessage(), 503)
                ->header('Retry-After', (string) $e->retryAfterSeconds());
        } catch (VoidWindowClosed|RefundWithoutCapture|AuthorizationExpired|IllegalPaymentTransition $e) {
            return $this->refusal($e->getMessage(), 409);
        } catch (PaymentAmountExceeded|MissingProviderReference|InvalidMoney|UnverifiedSource $e) {
            return $this->refusal($e->getMessage(), 422);
        }
    }

    /**
     * The redelivered callback, answered **200**.
     *
     * The one refusal in the table that is not published as a failure, and the
     * reasoning is about what a provider does next rather than about what is
     * true. Providers redeliver callbacks, sometimes for days, and they stop
     * when they get a 2xx. Answering 409 to a duplicate means every already-
     * handled capture is retried until the provider gives up, and a queue of
     * pages for movements that were recorded correctly the first time.
     *
     * So a duplicate is a **handled** duplicate: the movement exists, it was
     * recorded with that exact provider reference, and nothing needed doing.
     * The module's unique index is what guarantees that — two concurrent
     * deliveries both pass the check before either inserts, and the loser
     * arrives here.
     *
     * The body is not a bare acknowledgement. `duplicate` is `true` so an
     * integration can tell a replay from a first delivery without parsing a
     * sentence, and `data` is the payment **as it now stands**, re-read after
     * the refusal, so a caller that lost a race sees the winner's work rather
     * than having to ask again. The actor has already passed the `view` check
     * on this payment before any write was attempted, so re-reading it here
     * discloses nothing new.
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function alreadyRecorded(array $parameters, DuplicateProviderReference $e): JsonResponse
    {
        $reference = $parameters['reference'] ?? null;
        $payment = is_string($reference) ? $this->payments->dataByReference($reference) : null;

        return response()->json([
            'data' => $payment === null ? null : Wire::operatorPayment($payment),
            'duplicate' => true,
            'message' => $e->getMessage(),
        ]);
    }

    /**
     * The authenticated actor, or 401.
     *
     * Enforced here rather than left to configured middleware, so a host that
     * publishes the config and empties `middleware` gets an unauthenticated 401
     * instead of an unauthenticated listing of every payment in the business —
     * or an unauthenticated write into the table an accountant reconciles
     * against a bank.
     */
    protected function actor(Request $request): Authenticatable
    {
        $actor = $request->user();

        if (! $actor instanceof Authenticatable) {
            abort(401, 'Unauthenticated.');
        }

        return $actor;
    }

    /**
     * Who to record against a movement.
     *
     * The module stores it as a plain nullable column with no foreign key, so a
     * non-integer identifier — a ULID, a UUID — is recorded as nothing rather
     * than cast into a number that names somebody else.
     */
    protected function actorId(Authenticatable $actor): ?int
    {
        $id = $actor->getAuthIdentifier();

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * The team the actor is working in, which is the tenant the module's policy
     * scopes to.
     *
     * Null when they are in none, and a payment belonging to nobody never
     * matches: the policy compares bound values rather than asking whether two
     * nulls are equal.
     */
    protected function teamOf(Authenticatable $actor): ?int
    {
        $team = $actor->getAttribute('current_team_id');

        return is_numeric($team) ? (int) $team : null;
    }

    /**
     * Authorization, asked so that a refusal from the module is answered by the
     * module.
     *
     * `view` is always asked first, and a failure there is a **miss** rather
     * than a 403: a payment another team owns answers exactly as one that does
     * not exist, because a reference is minted to be quoted and telling a
     * cross-tenant caller that one is real turns a shared support queue into an
     * enumeration surface.
     *
     * The specific ability is asked whenever its *domain* precondition holds,
     * which is the case where its answer can only be about the deployment. A
     * host that has narrowed one of the module's six abilities — authorize,
     * capture, void, refund, expire, recordFailure — to a second pair of eyes
     * keeps that narrowing, which is what they are separate for.
     *
     * When the precondition does not hold, the ability would be false for a
     * reason the module states far better a moment later: this hold does not
     * lapse until Thursday, this payment has captured nothing so there is
     * nothing to send back. Answering 403 there would tell a client its
     * credential is wrong when its credential is fine, and send it looking for
     * a bigger one.
     */
    protected function mayAct(Authenticatable $actor, object $payment, string $ability, bool $domainAllows): void
    {
        $this->mustSee($actor, $payment);

        if ($domainAllows) {
            Gate::forUser($actor)->authorize($ability, $payment);
        }
    }

    /** Seeing it at all. Not seeing it is indistinguishable from it not existing. */
    protected function mustSee(Authenticatable $actor, object $payment): void
    {
        if (! Gate::forUser($actor)->allows('view', $payment)) {
            $this->miss();
        }
    }

    /** One payment by its reference, or the one answer to every miss. */
    protected function find(string $reference): object
    {
        $payment = $this->payments->byReference($reference);

        if ($payment === null) {
            $this->miss();
        }

        return $payment;
    }

    /** @param  array<string, mixed>|list<mixed>  $data */
    protected function payload(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /** The module's own words, at the status this transport gives them. */
    protected function refusal(string $message, int $status): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }

    /** The single answer to every miss. See {@see self::MISS}. */
    protected function miss(): never
    {
        abort(404, self::MISS);
    }
}
