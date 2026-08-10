<?php

namespace Liberu\Ecommerce\Payments\Api\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Liberu\Ecommerce\Payments\Actions\ExpireAuthorization;
use Liberu\Ecommerce\Payments\Api\Http\Resources\Wire;
use Liberu\Ecommerce\Payments\Data\PaymentData;
use Liberu\Ecommerce\Payments\Enums\PaymentStatus;

/**
 * The operator's surface: **the queue, one payment, and the clock.**
 *
 * Two reads and exactly one write, and the write is the only state change in
 * the package that carries no provider reference and no verifier.
 *
 * **Why expiry is an operator's and not a machine's.** Every other movement
 * here is a report: a provider did something and somebody authenticated the
 * report of it. A lapsed authorization is not a report at all — nothing
 * happened, the hold simply stopped existing, and the module works that out
 * from its own clock. `Actions\ExpireAuthorization` takes no reference and no
 * verifier for exactly that reason, and it **refuses a hold that has not
 * actually run out**: marking a live authorization expired would record that a
 * provider released funds when nobody asked it to, and six weeks later the two
 * facts read identically to whoever is working out why a shopper's money was
 * held for a fortnight. An operator who wants a live hold released wants a
 * void, which is a different fact and lives in the other group.
 *
 * **There is no create route here, in any group.** A payment cannot be opened
 * over HTTP. The module's policy answers false to `create` permanently and a
 * payment is opened from a `Data\PaymentIntent` the host builds in-process, so
 * an endpoint for it would be an endpoint over an ability nobody granted. There
 * is no update route and no delete route either, and for a stronger reason:
 * `ecommerce_payments_movements` is the table an accountant reconciles against
 * a bank. An operator who needs a correction records another movement.
 *
 * **A payment another team owns answers exactly as one that does not exist.** A
 * reference is minted from the CSPRNG precisely so that it can be quoted, and
 * telling a cross-tenant operator that a reference is real turns a shared
 * support queue into an enumeration surface. A refusal of a *named ability* on
 * a payment the actor can see is still a 403, because that one is about the
 * credential and says nothing about the reference.
 */
class StaffController extends Controller
{
    /**
     * The policy's subject, as a string.
     *
     * An `-api` package may not reach into the presented package's storage
     * namespace — the boundary suite greps for it, and the reason is sound: a
     * transport coupled to somebody else's rows breaks when they rename a
     * column. `Gate::authorize` on an instance needs no class name at all; only
     * the class-level `viewAny` does, and this is the one place it appears.
     */
    private const PAYMENT = 'Liberu\Ecommerce\Payments\Models\Payment';

    /**
     * The payments still capable of moving money, in the actor's own team.
     *
     * The team is the actor's own and never a parameter. `store_id` narrows
     * within it and cannot widen past it, and an actor in no team is refused by
     * `viewAny` before any query runs — so no read ever falls back to "all
     * teams".
     *
     * This is the only listing published. The module's query object has several
     * others; `forOrder`, `forCheckoutSession`, `forTender`,
     * `authorizationsLapsingBefore` and `awaitingRetry` are scoped to neither a
     * team nor a store, because the sweeps and panels that use them already
     * know their tenant. Exposing one would mean adding the team filter here,
     * which would make this package a second place the tenancy rule is
     * written — and the first mistake in a second copy of a tenancy rule is a
     * cross-tenant listing.
     *
     * The queue an operator actually wants next is `awaitingRetry`: the
     * payments a gateway failed to answer about, each of which may have taken
     * money the merchant does not know about. It is a scheduled read rather
     * than a page, and `docs/runbook.md` carries it.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', self::PAYMENT);

        $input = $request->validate([
            'store_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:'.(int) config('payments-api.pagination.max_per_page', 100)],
        ]);

        $payments = $this->payments
            ->open($this->teamOf($actor), isset($input['store_id']) ? (int) $input['store_id'] : null)
            // Every sum in the projection is computed over these rows.
            ->with('movements')
            ->paginate((int) ($input['per_page'] ?? (int) config('payments-api.pagination.per_page', 25)));

        return response()->json(
            $payments->through(fn (object $payment): array => Wire::operatorPayment(PaymentData::from($payment)))->toArray()
        );
    }

    /** One payment, in whatever state, by its reference. */
    public function show(Request $request, string $reference): JsonResponse
    {
        $actor = $this->actor($request);
        $payment = $this->find($reference);

        $this->mustSee($actor, $payment);

        return $this->payload(Wire::operatorPayment(PaymentData::from($payment)));
    }

    /**
     * Mark a hold that has run out as expired.
     *
     * No body, because there is nothing to say: the module already knows when
     * the hold lapsed and refuses the call while the clock is still running.
     * Answering 200 rather than 201 for the same reason — nothing was created,
     * a fact was acknowledged.
     *
     * Nothing in this module runs on a timer. Which holds have lapsed is
     * `Queries\PaymentQuery::authorizationsLapsingBefore()`, read on the host's
     * schedule; this endpoint is how something that is not the host's scheduler
     * acts on the answer.
     */
    public function expire(Request $request, string $reference, ExpireAuthorization $action): JsonResponse
    {
        $actor = $this->actor($request);
        $payment = $this->find($reference);

        $this->mayAct(
            $actor,
            $payment,
            'expire',
            $payment->status === PaymentStatus::Authorized && $payment->authorizationHasLapsed(),
        );

        $action->handle($payment, $this->actorId($actor));

        return $this->payload(Wire::operatorPayment(PaymentData::from($this->find($reference))));
    }
}
