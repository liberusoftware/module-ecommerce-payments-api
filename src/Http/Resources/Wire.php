<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Payments\Api\Http\Resources;

use Liberu\Ecommerce\Payments\Data\Money;
use Liberu\Ecommerce\Payments\Data\MovementData;
use Liberu\Ecommerce\Payments\Data\PaymentData;

/**
 * The module's read models, as this transport publishes them.
 *
 * A thin layer that would be tempting to skip — the read models already
 * serialise themselves — and four differences make it worth its file.
 *
 * **Money is an object here.** The read models carry `*_minor` integers, which
 * is the right storage and the wrong wire format: a consumer handed `1999` has
 * to know the currency's exponent before it can render an amount, and the one
 * place that knowledge reliably goes missing is a client written by somebody
 * else. So every amount goes out as
 * `{"minor": 1999, "currency": "GBP", "exponent": 2, "decimal": "19.99"}`, with
 * `decimal` a **string** because a JSON number is a float in most parsers and
 * `19.99` does not exist as one. Five sums travel that way, and not one of them
 * is computed here — the module derives all five from the movement rows, and a
 * transport that subtracted refunds from captures itself would be a second
 * implementation of the arithmetic that a report would eventually be cut from.
 *
 * **No row id appears in either projection.** The module mints a `reference`
 * from the CSPRNG precisely so that nothing public has to carry an incrementing
 * id, and a projection that published one anyway would hand back the
 * enumeration the reference exists to avoid. A movement has no public handle at
 * all: it is identified by the provider's reference, which is the string a
 * settlement file is indexed by.
 *
 * **There are two projections, and the smaller one is the shopper's.** It is
 * not the operator's response with a field or two blanked; it is a different
 * set of fields built by a different method, so that adding something to the
 * operator's view cannot leak it to a shopper by default. What a shopper does
 * not get: the gateway, the tenant, the store, their own customer id echoed
 * back, the movements — every one of which carries a provider's reference and
 * the name of a check — and, deliberately, **anything at all about a failure**.
 *
 * That last one is a decision rather than an omission. "The card was declined"
 * and "the gateway did not answer" are different facts to an operator and the
 * same apology to a shopper, and the second of the two is the one where money
 * may already have moved. A self-service page that told a shopper which it was
 * would be telling them something the merchant has not finished finding out.
 *
 * **Nothing here carries a provider's free text.** `failure_message` is the
 * provider's own sentence and is absent from the module's read model on
 * purpose; nothing in this file goes looking for it. The failure *code* is a
 * slug and travels to operators only.
 */
final class Wire
{
    /**
     * The operator's and the machine's view: everything the module publishes.
     *
     * One projection for both audiences, because they are looking at the same
     * record for the same reason — an operator working a queue and an
     * integration confirming what it just recorded both need the references and
     * the verifiers. What separates them is what they may *cause*, and that is
     * the scope's job rather than the projection's.
     *
     * @return array<string, mixed>
     */
    public static function operatorPayment(PaymentData $payment): array
    {
        return [
            'reference' => $payment->reference,
            'status' => $payment->status->value,
            'gateway' => $payment->gateway,
            'order_id' => $payment->orderId,
            'checkout_session_id' => $payment->checkoutSessionId,
            'tender_id' => $payment->tenderId,
            'team_id' => $payment->teamId,
            'store_id' => $payment->storeId,
            'customer_id' => $payment->customerId,
            'amount' => self::money($payment->amount()),
            'authorized' => self::money(self::sum($payment, $payment->authorizedMinor)),
            'captured' => self::money(self::sum($payment, $payment->capturedMinor)),
            'refunded' => self::money(self::sum($payment, $payment->refundedMinor)),
            'settled' => self::money($payment->settled()),
            'capturable' => self::money(self::sum($payment, $payment->capturableMinor)),
            'authorization_expires_at' => $payment->authorizationExpiresAt?->format(DATE_ATOM),
            'failure_kind' => $payment->failureKind?->value,
            'failure_code' => $payment->failureCode,
            'instrument' => $payment->instrumentDisplay,
            'movements' => array_map(self::movement(...), $payment->movements),
        ];
    }

    /**
     * The shopper's view: their payment, told back to them.
     *
     * What it was for, where it got to, how much has actually moved, and which
     * of their saved tenders it went through — the display string the module
     * builds from a brand and four digits, which is the whole of what exists.
     *
     * The gateway is absent because it is the merchant's infrastructure and
     * nothing a shopper can act on; the movements are absent because every one
     * of them carries a provider's handle and the name of a check; and the
     * failure fields are absent for the reason in the class docblock.
     *
     * @return array<string, mixed>
     */
    public static function customerPayment(PaymentData $payment): array
    {
        return [
            'reference' => $payment->reference,
            'status' => $payment->status->value,
            'order_id' => $payment->orderId,
            'amount' => self::money($payment->amount()),
            'captured' => self::money(self::sum($payment, $payment->capturedMinor)),
            'refunded' => self::money(self::sum($payment, $payment->refundedMinor)),
            'settled' => self::money($payment->settled()),
            'instrument' => $payment->instrumentDisplay,
        ];
    }

    /**
     * One movement: **a kind, an amount, and the two names that make it
     * checkable later.**
     *
     * `reference` is the provider's own identifier and travels unparsed. It is
     * what a settlement file is indexed by and the only handle a support ticket
     * has, which is exactly why the module refuses to invent one.
     *
     * `verified_by` travels too, and it is the answer to the question an
     * incident asks about every capture: which door did this come through. The
     * column is `not null` in the module for that reason, and publishing it
     * here is what makes the answer reachable without a database console.
     *
     * `source` and `source_reference` are how a movement names the decision
     * that caused it — a return, a chargeback, a goodwill credit. Neither is
     * interpreted, here or in the module.
     *
     * @return array<string, mixed>
     */
    public static function movement(MovementData $movement): array
    {
        return [
            'kind' => $movement->kind->value,
            'amount' => self::money($movement->amount()),
            'reference' => $movement->reference,
            'verified_by' => $movement->verifiedBy,
            'source' => $movement->source,
            'source_reference' => $movement->sourceReference,
            'expires_at' => $movement->expiresAt?->format(DATE_ATOM),
            'occurred_at' => $movement->occurredAt?->format(DATE_ATOM),
            'actor_id' => $movement->actorId,
        ];
    }

    /** @return array{minor: int, currency: string, exponent: int, decimal: string} */
    public static function money(Money $money): array
    {
        return [
            'minor' => $money->minor,
            'currency' => $money->currency,
            'exponent' => $money->exponent,
            'decimal' => $money->decimal(),
        ];
    }

    /**
     * One of the module's sums, in the payment's own currency.
     *
     * The figure is always the module's; this only puts a currency and an
     * exponent around it. There is no arithmetic in this file and there is not
     * going to be.
     */
    private static function sum(PaymentData $payment, int $minor): Money
    {
        return new Money($minor, $payment->currency, $payment->currencyExponent);
    }
}
