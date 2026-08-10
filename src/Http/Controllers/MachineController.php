<?php

namespace Liberu\Ecommerce\Payments\Api\Http\Controllers;

use DateTimeInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Liberu\Ecommerce\Payments\Actions\RecordAuthorization;
use Liberu\Ecommerce\Payments\Actions\RecordCapture;
use Liberu\Ecommerce\Payments\Actions\RecordFailure;
use Liberu\Ecommerce\Payments\Actions\RecordRefund;
use Liberu\Ecommerce\Payments\Actions\RecordVoid;
use Liberu\Ecommerce\Payments\Api\Http\Resources\Wire;
use Liberu\Ecommerce\Payments\Data\PaymentData;
use Liberu\Ecommerce\Payments\Enums\FailureKind;
use Liberu\Ecommerce\Payments\Enums\PaymentStatus;
use Liberu\Ecommerce\Payments\Support\MinorUnits;

/**
 * Writing down what a provider said. **Record, not authorize; record, not
 * capture; record, not refund.**
 *
 * The verb is the design and it is inherited whole. The module makes no network
 * call, has no gateway interface, no SDK and no signature scheme, and treats a
 * gateway as a string it has no opinion about. Something outside this package
 * talks to a provider, gets an answer, and posts the answer here. Nothing on
 * any of these routes causes a payment to be taken.
 *
 * **Why this is a machine grant and not an operator one.** Every body here
 * carries two values that do not exist on a form: the provider's own reference
 * for the movement, and the name of the check that admitted the report. A
 * member of staff pressing "capture" causes their host to call a provider; it
 * is the thing that got the answer which records it, and giving that credential
 * its own scope means an operator token cannot mint evidence by hand.
 *
 * **`verified_by` is validated against a list the deployment wrote, and the
 * list ships empty.** The module refuses a movement that does not name the
 * check which admitted it, because it verifies nothing itself. This package
 * refuses to let a caller invent that name. A deployment that opts this group
 * in and configures no verifier therefore publishes routes that record nothing
 * at all — which is the direction a mistake in a webhook path has to fail in. A
 * default that accepted any string would be a guard that opens on a bad input.
 *
 * **There is no ingress here for a provider to post to.** See `docs/domain.md`
 * §2: a signed, provider-shaped body can only be understood by something that
 * knows the provider, and this package must not be that thing.
 *
 * **No field in any schema on this controller binds a card number**, and none
 * ever will. Tokenisation happens between a client and a provider; what reaches
 * a server is a token. A surface that accepted a PAN in order to refuse it
 * would already have logged it, put it in a request body and dragged the host
 * into PCI scope. `CardDataTest` asserts the absence rather than trusting this
 * paragraph.
 */
class MachineController extends Controller
{
    /**
     * A provider's own reference for a movement.
     *
     * Opaque, never parsed, and it is the string a settlement file is indexed
     * by. The pattern admits every reference shape the fleet's integrations
     * produce and admits **no whitespace**, which is what stops this field
     * becoming the free-text box the rest of the package refuses. A sentence
     * typed into a reference is a sentence in an accounting export.
     */
    private const PROVIDER_REFERENCE = ['required', 'string', 'max:191', 'regex:/^[A-Za-z0-9_.:\/-]+$/'];

    /**
     * The decision this movement carries out, when it is carrying one out.
     *
     * A short slug the host chooses — a return, a chargeback, a goodwill
     * credit — plus whatever that system calls the row. The module never
     * interprets either, and neither does this. Together they are how a refund
     * recorded here names the merchant's decision that was recorded elsewhere,
     * which is the direction the identifier points: the movement is the later
     * fact and can name the earlier one without anything being back-filled.
     */
    private const SOURCE = ['nullable', 'string', 'max:32', 'regex:/^[a-z0-9]+(?:[-_.][a-z0-9]+)*$/'];

    private const SOURCE_REFERENCE = ['nullable', 'string', 'max:191', 'regex:/^[A-Za-z0-9_.:\/-]+$/'];

    /**
     * Record that a provider is holding funds.
     *
     * **`expires_at` is required, and that is the whole reason `authorized` is
     * a state of its own.** A hold with no expiry is a capture wearing an
     * authorization's clothes, and the most useful thing a payments module
     * knows is which of today's holds will be worthless tomorrow morning. An
     * expiry already in the past is refused rather than stored, with a 409: a
     * hold that has expired was never a hold, and there is nothing in the body
     * to correct because the clock has already moved.
     */
    public function authorize(Request $request, string $reference, RecordAuthorization $action): JsonResponse
    {
        $actor = $this->actor($request);
        $payment = $this->find($reference);

        $this->mayAct($actor, $payment, 'authorize', $payment->status->canTransitionTo(PaymentStatus::Authorized));

        $input = $request->validate([
            ...$this->amountRules(),
            'provider_reference' => self::PROVIDER_REFERENCE,
            'verified_by' => $this->verifierRule(),
            'expires_at' => ['required', 'date'],
            'currency' => ['nullable', 'string', 'size:3'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $action->handle(
            payment: $payment,
            amountMinor: $this->amountMinor($input, $payment),
            reference: (string) $input['provider_reference'],
            verifiedBy: (string) $input['verified_by'],
            expiresAt: Carbon::parse((string) $input['expires_at'])->toImmutable(),
            currency: isset($input['currency']) ? (string) $input['currency'] : null,
            occurredAt: $this->moment($input, 'occurred_at'),
            actorId: $this->actorId($actor),
        );

        return $this->recorded($reference);
    }

    /**
     * Record that money moved.
     *
     * The confirmation a checkout cannot perform: a checkout module records a
     * tender at `pending` with a server-computed amount and says in its own
     * documentation that only the host's server-side confirmation can settle
     * it. This is that confirmation, reached without either module importing
     * the other, because what crosses is a tender id and a number.
     *
     * A **partial** capture is ordinary and leaves the payment `captured` with
     * the arithmetic in the movement rows; a second one against the same
     * payment does not re-stamp anything, because a self-transition is refused.
     * Over-capturing is a 422 rather than a clamp: the module will not take a
     * different amount from the one somebody asked for, and asking for less
     * works.
     *
     * The hold is checked against **the clock, not the status** — a payment can
     * be `authorized` and uncapturable because the hold ran out at four this
     * morning and no sweep has caught it.
     */
    public function capture(Request $request, string $reference, RecordCapture $action): JsonResponse
    {
        $actor = $this->actor($request);
        $payment = $this->find($reference);

        $this->mayAct($actor, $payment, 'capture', $this->capturable($payment));

        $input = $request->validate([
            ...$this->amountRules(),
            'provider_reference' => self::PROVIDER_REFERENCE,
            'verified_by' => $this->verifierRule(),
            'currency' => ['nullable', 'string', 'size:3'],
            'occurred_at' => ['nullable', 'date'],
            'source' => self::SOURCE,
            'source_reference' => self::SOURCE_REFERENCE,
        ]);

        $action->handle(
            payment: $payment,
            amountMinor: $this->amountMinor($input, $payment),
            reference: (string) $input['provider_reference'],
            verifiedBy: (string) $input['verified_by'],
            currency: isset($input['currency']) ? (string) $input['currency'] : null,
            occurredAt: $this->moment($input, 'occurred_at'),
            source: $input['source'] ?? null,
            sourceReference: $input['source_reference'] ?? null,
            actorId: $this->actorId($actor),
        );

        return $this->recorded($reference);
    }

    /**
     * Record that a hold was released. **A void is not a refund.**
     *
     * They are different facts with different windows. A void releases funds
     * nobody has spent: free, immediate, invisible on a shopper's statement. A
     * refund sends back money that has already left: a fee, several days, and
     * two lines on the statement. A surface that offered one button called
     * "cancel" for both would be lying about whichever one it did not mean, so
     * there are two routes, two grants and two refusals that each name the
     * other operation.
     *
     * **There is no amount**, because a void releases the whole hold, which is
     * what a void is. Reducing a hold is a void and then a fresh authorization:
     * two facts, two rows, and the second has its own expiry.
     */
    public function void(Request $request, string $reference, RecordVoid $action): JsonResponse
    {
        $actor = $this->actor($request);
        $payment = $this->find($reference);

        $this->mayAct(
            $actor,
            $payment,
            'void',
            $payment->capturedMinor() === 0 && $payment->status->canTransitionTo(PaymentStatus::Voided),
        );

        $input = $request->validate([
            'provider_reference' => self::PROVIDER_REFERENCE,
            'verified_by' => $this->verifierRule(),
            'occurred_at' => ['nullable', 'date'],
        ]);

        $action->handle(
            payment: $payment,
            reference: (string) $input['provider_reference'],
            verifiedBy: (string) $input['verified_by'],
            occurredAt: $this->moment($input, 'occurred_at'),
            actorId: $this->actorId($actor),
        );

        return $this->recorded($reference);
    }

    /**
     * Record that money went back. **The one operation with its own grant.**
     *
     * `payments:refunds.write` is not part of `payments:machine.write` and not
     * part of the operator grant either. Recording that money arrived and
     * recording that money left are different-sized mistakes, and a deployment
     * that wants one credential for both now has to say so rather than get it
     * by default. The route is named outside the `machine` segment precisely so
     * the name-derived scope rule keeps them apart.
     *
     * **Where this sits next to a returns module.** That module records a
     * refund as an amount and a reference and explicitly does not take the
     * money, because the money belongs to whoever owns the tender. This module
     * is that owner. Both must not be authoritative for the same refund, so
     * they are authoritative for different halves — the return holds the
     * merchant's decision, this holds the movement — and `source` plus
     * `source_reference` are how this row names that one. Neither string is
     * interpreted anywhere.
     *
     * Refunding a hold is the mistake the pair exists to prevent, and it is
     * refused by name with a 409 that says to use a void.
     */
    public function refund(Request $request, string $reference, RecordRefund $action): JsonResponse
    {
        $actor = $this->actor($request);
        $payment = $this->find($reference);

        $this->mayAct($actor, $payment, 'refund', $payment->refundableMinor() > 0);

        $input = $request->validate([
            ...$this->amountRules(),
            'provider_reference' => self::PROVIDER_REFERENCE,
            'verified_by' => $this->verifierRule(),
            'currency' => ['nullable', 'string', 'size:3'],
            'occurred_at' => ['nullable', 'date'],
            'source' => self::SOURCE,
            'source_reference' => self::SOURCE_REFERENCE,
        ]);

        $action->handle(
            payment: $payment,
            amountMinor: $this->amountMinor($input, $payment),
            reference: (string) $input['provider_reference'],
            verifiedBy: (string) $input['verified_by'],
            currency: isset($input['currency']) ? (string) $input['currency'] : null,
            occurredAt: $this->moment($input, 'occurred_at'),
            source: $input['source'] ?? null,
            sourceReference: $input['source_reference'] ?? null,
            actorId: $this->actorId($actor),
        );

        return $this->recorded($reference);
    }

    /**
     * Record that an attempt went wrong — **and which of the two opposite
     * ways.**
     *
     * This is where the failure pair earns its keep, and the difference is
     * behavioural rather than documentary:
     *
     * - **`declined`** — a provider gave an answer and the answer was no. The
     *   payment becomes `failed`, terminally. Every later attempt to advance it
     *   answers **402**.
     * - **`unavailable`** — a provider gave no answer at all: a timeout, a 502,
     *   a reset connection. **The payment does not move.** Nothing is known
     *   about that attempt and it may well have succeeded on the far side, so
     *   settling it here would abandon a payment the shopper has already been
     *   charged for. Every later attempt inside the cool-off answers **503**
     *   with `Retry-After`, and the payment is exactly where it was.
     *
     * `retry_after_seconds` sets that cool-off. Left out, the payment is
     * immediately retryable, which is the honest default for a module that
     * cannot see the gateway. Any successful movement clears it.
     *
     * **The provider's own sentence is not accepted here.** The module keeps a
     * `failure_message` column for a human with a database console, and this
     * surface will not fill it: it is third-party free text arriving over HTTP,
     * on the one module where a reference, a descriptor and a failure message
     * all come from a provider and all end up in a log. The `code` is a slug,
     * it is what travels onto events and into a group-by, and a code that will
     * not parse as one is refused rather than treated as absent.
     *
     * 200 rather than 201: nothing was created. A failure is a fact about an
     * attempt, not about money, and the module writes no movement row for it.
     */
    public function fail(Request $request, string $reference, RecordFailure $action): JsonResponse
    {
        $actor = $this->actor($request);
        $payment = $this->find($reference);

        $this->mayAct(
            $actor,
            $payment,
            'recordFailure',
            in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Authorized], true),
        );

        $input = $request->validate([
            'kind' => ['required', 'string', Rule::enum(FailureKind::class)],
            'code' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9][a-z0-9._-]*$/'],
            'retry_after_seconds' => ['nullable', 'integer', 'min:1', 'max:86400'],
        ]);

        $action->handle(
            payment: $payment,
            kind: FailureKind::from((string) $input['kind']),
            code: (string) $input['code'],
            retryAfterSeconds: isset($input['retry_after_seconds']) ? (int) $input['retry_after_seconds'] : null,
            actorId: $this->actorId($actor),
        );

        return $this->payload(Wire::operatorPayment(PaymentData::from($this->find($reference))));
    }

    /**
     * An amount as minor units **or** as a decimal string, and one of the two.
     *
     * A caller holding `"19.99"` off an invoice should not have to multiply it,
     * because multiplying is where the money goes wrong: `19.99 * 100` cast to
     * an integer is `1998`, since `19.99` is not representable in binary
     * floating point and the cast truncates what is left. The conversion the
     * module publishes is string arithmetic — split on the point, pad the
     * fraction to the currency's exponent, concatenate — and it cannot lose a
     * penny because no float is ever constructed.
     *
     * `prohibits` rather than a precedence rule: a body carrying both is a
     * caller that has not decided which number it means, and picking one for it
     * is how the wrong amount gets taken.
     *
     * @return array<string, list<string>>
     */
    private function amountRules(): array
    {
        return [
            'amount_minor' => ['required_without:amount_decimal', 'prohibits:amount_decimal', 'integer', 'min:1'],
            'amount_decimal' => ['required_without:amount_minor', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
        ];
    }

    /**
     * The verifier rule: **a name from a list the deployment wrote.**
     *
     * `Rule::in` over `payments-api.verifiers`, which ships empty. An empty
     * list admits nothing, so a group opted in without a verifier configured
     * records nothing — the closed answer, and the one the whole webhook
     * decision rests on.
     *
     * @return list<mixed>
     */
    private function verifierRule(): array
    {
        /** @var array<int, mixed> $verifiers */
        $verifiers = (array) config('payments-api.verifiers', []);

        return ['required', 'string', Rule::in(array_values(array_filter($verifiers)))];
    }

    /**
     * The amount, in the payment's own currency exponent.
     *
     * @param  array<string, mixed>  $input
     */
    private function amountMinor(array $input, object $payment): int
    {
        return isset($input['amount_minor'])
            ? (int) $input['amount_minor']
            : MinorUnits::fromDecimalString((string) $input['amount_decimal'], (int) $payment->currency_exponent);
    }

    /**
     * A provider's timestamp for the movement, when it sent one.
     *
     * Null means now, which is the module's own default. A provider that
     * reports late — and they do — gets its own moment recorded, so a
     * settlement file cut by date reconciles against the day the money moved
     * rather than the day the callback arrived.
     *
     * The return type is the interface rather than a concrete clock, because the
     * value handed back is immutable and the mutable class does not accept it.
     *
     * @param  array<string, mixed>  $input
     */
    private function moment(array $input, string $key): ?DateTimeInterface
    {
        return isset($input[$key]) ? Carbon::parse((string) $input[$key])->toImmutable() : null;
    }

    /**
     * Whether the module would accept a capture at all.
     *
     * The clock rather than the status, and `captured` is included because a
     * second partial capture is ordinary. This mirrors the module's own guard
     * so that a payment the module would refuse gets the module's words and a
     * 409, rather than a 403 telling a client its credential is wrong when its
     * credential is fine.
     */
    private function capturable(object $payment): bool
    {
        if ($payment->status === PaymentStatus::Authorized && $payment->authorizationHasLapsed()) {
            return false;
        }

        return $payment->status === PaymentStatus::Captured
            ? $payment->capturableMinor() > 0
            : $payment->status->canTransitionTo(PaymentStatus::Captured);
    }

    /** The payment as it now stands, after a movement was written against it. */
    private function recorded(string $reference): JsonResponse
    {
        return $this->payload(Wire::operatorPayment(PaymentData::from($this->find($reference))), 201);
    }
}
