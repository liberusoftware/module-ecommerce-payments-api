<?php

use Illuminate\Support\Facades\Route;

/*
 * Installing this package must not publish an API, and enabling the module must
 * not publish all of it.
 *
 * The composition pinned here is a likely one and a safe one: a host whose
 * payments are opened and advanced by its own adapter — in-process calls, not
 * HTTP ones — wants staff to read the queue over the wire and wants nothing
 * able to record a movement over it. That is the difference between "the
 * machine route is denied" and "the machine route does not exist". A route that
 * is not registered has no policy to get wrong, no scope to mis-derive and no
 * controller to reach.
 */

it('registers only the groups the host opted in to', function () {
    expect(Route::has('payments.api.v1.staff.payments.index'))->toBeTrue()
        ->and(Route::has('payments.api.v1.staff.expiry.store'))->toBeTrue()
        ->and(Route::has('payments.api.v1.machine.captures.store'))->toBeFalse()
        ->and(Route::has('payments.api.v1.refunds.store'))->toBeFalse()
        ->and(Route::has('payments.api.v1.customer.payments.show'))->toBeFalse();
});

it('answers the group it was given', function () {
    aPayment();

    test()->actingAs(actor())->getJson(api('/staff/payments'))->assertOk();
});

it('does not answer a group it was not given', function () {
    // 404, not 403. There is no such route, so there is nothing to be denied
    // by — and nothing an authentication mistake could accidentally admit.
    $payment = aPayment();

    test()->actingAs(actor())
        ->postJson(api('/machine/payments/'.$payment->reference.'/captures'), recordBody())
        ->assertNotFound();

    test()->actingAs(actor())->getJson(api('/payments/'.$payment->reference))->assertNotFound();

    // And nothing moved.
    expect(readStaff($payment->reference)['settled']['minor'])->toBe(0);
});
