<?php

use Liberu\Ecommerce\Payments\Actions\RecordAuthorization;
use Liberu\Ecommerce\Payments\Models\Payment;

/*
 * **The webhook decision, proved.**
 *
 * This package ships no ingress a provider can post to, and the reasoning is in
 * `docs/domain.md` §2. What it ships instead is the machine group — and the
 * whole of that group's safety rests on one property, which is the property
 * this directory exists to hold.
 *
 * The module requires every movement to name the check that admitted it, and
 * verifies nothing itself. This package will not let a caller invent that name:
 * `verified_by` is validated against `payments-api.verifiers`, which **ships
 * empty**. So the composition here — routes registered, credential good, scope
 * correct, payment real, amounts fine, and no verifier configured — records
 * nothing at all.
 *
 * That is the direction a mistake in a webhook path has to fail in. A default
 * that accepted any string would be a guard opening on a bad input, which is
 * the shape of every silent failure this fleet has paid for; the guard would
 * then be a docblock, and a docblock is a rule nobody can fail.
 */

it('records nothing at all when the deployment has written down no verifier', function () {
    $payment = anAuthorizedPaymentWithoutTheApi();

    captureOn($payment)->assertStatus(422)->assertJsonValidationErrors('verified_by');
    voidOn($payment)->assertStatus(422)->assertJsonValidationErrors('verified_by');
    refundOn($payment, ['amount_minor' => 100])->assertStatus(422)->assertJsonValidationErrors('verified_by');
    authorizeOn(aPayment())->assertStatus(422)->assertJsonValidationErrors('verified_by');

    expect(readStaff($payment->reference)['settled']['minor'])->toBe(0);
});

it('refuses a name the deployment did not write down, however plausible it looks', function () {
    // Not a format check. A verifier is a name somebody chose on purpose, and
    // one that merely parses is exactly the value an integration would invent.
    $payment = anAuthorizedPaymentWithoutTheApi();

    captureOn($payment, ['verified_by' => 'stripe-webhook-signature'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('verified_by');
});

it('still answers the reads, because refusing to record is not refusing to exist', function () {
    // A deployment that has not finished configuring can still see its queue.
    // The closed default closes the writes and nothing else.
    $payment = anAuthorizedPaymentWithoutTheApi();

    expect(readStaff($payment->reference)['status'])->toBe('authorized');
});

/**
 * A payment holding funds, reached without this package's own endpoints.
 *
 * The suite's usual helper records the authorization through the machine group,
 * which is exactly what this case forbids. Here the module's own action does
 * it — which is also the honest shape: a host with no verifier configured has
 * an adapter calling in-process, and that adapter names its own check.
 */
function anAuthorizedPaymentWithoutTheApi(): Payment
{
    $payment = aPayment();

    (new RecordAuthorization())->handle(
        payment: $payment,
        amountMinor: 10_000,
        reference: 'auth-in-process',
        verifiedBy: 'console',
        expiresAt: now()->addDays(7),
    );

    return $payment->refresh();
}
