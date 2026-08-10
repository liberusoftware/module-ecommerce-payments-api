<?php

namespace Liberu\Ecommerce\Payments\Api\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Liberu\Ecommerce\Payments\Api\Http\Resources\Wire;
use Liberu\Ecommerce\Payments\Api\Http\Shopper;
use Liberu\Ecommerce\Payments\Data\PaymentData;

/**
 * The shopper's surface: **two reads, and nothing a shopper can cause.**
 *
 * This is the module where a customer-reachable API is at its most dangerous,
 * because everything it records is an amount of money and a provider's handle
 * on a movement of it. So the answer here is not "each write is carefully
 * authorised" — it is that **there is no write**. Five things are refused, and
 * each is refused three times over: there is no route in this group that could
 * reach it, there is no `payments:customer.write` scope in the package for a
 * credential to be over-issued, and the module's own policy would refuse the
 * ability anyway.
 *
 * By name, and each with a test of its own:
 *
 * - **Authorising is refused.** A hold is a provider agreeing to keep somebody
 *   else's money aside. A shopper who could record one could tell a merchant
 *   that funds are held which are not.
 * - **Capturing is refused.** A capture is the statement that money moved. It
 *   is the single most consequential row in the module and the one an order is
 *   marked paid from.
 * - **Voiding is refused.** Releasing a hold is a merchant's decision about its
 *   own exposure, and it carries a provider reference because somebody actually
 *   did something.
 * - **Refunding is refused.** Sending money back is the one write in the whole
 *   package with its own token grant, which the operator grant does not include
 *   either.
 * - **Recording a failure is refused.** A failure decides whether a payment is
 *   finished or merely unknown, and one of those two answers stops a merchant
 *   retrying.
 *
 * **Nor can anything here open a payment.** There is no create route in any
 * group: the module's policy answers false to `create` permanently, because a
 * payment is opened from a `Data\PaymentIntent` the host builds in-process
 * before it talks to a provider.
 *
 * What a shopper does get is the two questions they are entitled to ask: what
 * has happened to the payments on my order, and what has happened to this one.
 * Whose payments those are is resolved by the host before the request arrives
 * and never taken from the caller. See {@see Shopper}.
 */
class CustomerController extends Controller
{
    /**
     * What a caller is told when the host has resolved nothing about them.
     *
     * Deliberately one message for both halves of the resolution. A caller
     * learns that this surface is not answering for them, and nothing about
     * which part of somebody's middleware is missing.
     */
    private const UNRESOLVED = 'This request has no shopper resolved against it.';

    /**
     * The payments on the order the host resolved, newest first.
     *
     * Two narrowings, both from values the caller cannot state: the order comes
     * from the host's middleware, and the shopper's own id is applied on top as
     * a **bound comparison**. The second is not redundant — an order id is the
     * kind of value a host resolves from a route it has already authorised, and
     * a payment against that order taken by somebody else, on a shared account
     * or after an ownership change, is still not this caller's to read.
     *
     * Several payments against one order is ordinary rather than exceptional: a
     * failed attempt and a successful retry are two rows, and so are a deposit
     * and a balance. That is why this is a listing and not a lookup.
     *
     * There is no page size and no filter here on purpose. The set is bounded
     * by one order, and a query parameter is a thing a client can get wrong.
     */
    public function index(Request $request): JsonResponse
    {
        $this->actor($request);

        $shopper = Shopper::forRequest($request);

        if (! $shopper->isKnown() || ! $shopper->hasOrder()) {
            abort(403, self::UNRESOLVED);
        }

        $payments = $this->payments
            ->forOrder((int) $shopper->orderId)
            // A bound value, never `where('customer_id', null)` — that compiles
            // to `is null` and would list exactly the payments belonging to
            // nobody, which is the set a caller with no resolution would get.
            ->where('customer_id', $shopper->customerId)
            // Eager loaded rather than left off: every sum in the projection is
            // computed over these rows, and a listing that ran four queries per
            // payment to find that out would be a listing nobody could page.
            ->with('movements')
            ->get();

        return $this->payload(
            $payments->map(fn ($payment): array => Wire::customerPayment(PaymentData::from($payment)))->all()
        );
    }

    /**
     * One of their own payments, by its reference.
     *
     * **Every way this can fail produces the same answer**, byte for byte: a
     * reference that names no payment, one that names another shopper's, one
     * that names another team's. The reference is minted from the CSPRNG and is
     * close enough to a credential to be treated as one, and a differing answer
     * would turn it into an oracle — walk the space, keep the hits.
     *
     * The ownership test is a bound comparison against a resolved value, so a
     * payment filed under nobody is nobody's to read. A guard written as an
     * equality between two nulls is how that leak gets shipped as a tautology.
     */
    public function show(Request $request, string $reference): JsonResponse
    {
        $this->actor($request);

        $shopper = Shopper::forRequest($request);

        if (! $shopper->isKnown()) {
            abort(403, self::UNRESOLVED);
        }

        $payment = $this->payments->byReference($reference);

        if ($payment === null || $payment->customer_id !== $shopper->customerId) {
            $this->miss();
        }

        return $this->payload(Wire::customerPayment(PaymentData::from($payment)));
    }
}
