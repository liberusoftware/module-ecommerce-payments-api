<?php

use Illuminate\Support\Facades\Route;

/*
 * Installing an API package must not publish an API.
 *
 * The deployment decides which operations it is prepared to answer for, and a
 * package that starts writing rows into the table an accountant reconciles
 * against a bank because Composer ran has made that commitment on the
 * operator's behalf. So the shipped default is the one pinned here: enabled,
 * booted, and answering nothing.
 */

it('publishes no route until the host names a group', function () {
    expect(Route::has('payments.api.v1.customer.payments.show'))->toBeFalse()
        ->and(Route::has('payments.api.v1.staff.payments.index'))->toBeFalse()
        ->and(Route::has('payments.api.v1.machine.captures.store'))->toBeFalse()
        ->and(Route::has('payments.api.v1.refunds.store'))->toBeFalse();

    test()->actingAs(actor())->getJson(api('/staff/payments'))->assertNotFound();

    test()->actingAs(actor())->postJson(api('/machine/payments/PAY-000000000000000A/captures'), [])
        ->assertNotFound();
});

it('ships an empty verifier list, so nothing could be recorded even if a group were named', function () {
    // The other empty default, and the more important one. See the case in
    // `tests/Closed`, which opts the machine group in and still records
    // nothing.
    expect(config('payments-api.verifiers'))->toBe([]);
});
