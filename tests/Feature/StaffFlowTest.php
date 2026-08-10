<?php

use Liberu\Ecommerce\Payments\Api\Tests\TestCase;

/*
 * The operator's surface: the queue, one payment, and the module's own clock.
 */

it('lists the payments still capable of moving money, in the actor\'s own team', function () {
    $mine = aPayment();
    $theirs = aPayment(teamId: TestCase::OTHER_TEAM_ID);

    $body = test()->actingAs(actor())->getJson(api('/staff/payments'))->assertOk()->json();

    $references = array_column($body['data'], 'reference');

    expect($references)->toContain($mine->reference)
        ->and($references)->not->toContain($theirs->reference);
});

it('refuses an actor in no team before any query runs', function () {
    // A payment belonging to nobody must never match an actor belonging to
    // nobody. The policy compares bound values rather than asking whether two
    // nulls are equal, and this is the endpoint where that would have listed
    // every orphan row in the table.
    aPayment(teamId: null);

    test()->actingAs(actor(null))->getJson(api('/staff/payments'))->assertForbidden();
});

it('takes the team from the actor and never from a parameter', function () {
    $theirs = aPayment(teamId: TestCase::OTHER_TEAM_ID);

    $body = test()->actingAs(actor())
        ->getJson(api('/staff/payments?store_id='.TestCase::STORE_ID))
        ->assertOk()
        ->json();

    expect(array_column($body['data'], 'reference'))->not->toContain($theirs->reference);
});

it('publishes the whole record to an operator, including who admitted each movement', function () {
    $payment = aCapturedPayment(10_000, 4_000);

    $body = readStaff($payment->reference);

    expect(array_keys($body))->toBe([
        'reference', 'status', 'gateway', 'order_id', 'checkout_session_id', 'tender_id',
        'team_id', 'store_id', 'customer_id', 'amount', 'authorized', 'captured', 'refunded',
        'settled', 'capturable', 'authorization_expires_at', 'failure_kind', 'failure_code',
        'instrument', 'movements',
    ]);

    expect(array_keys($body['movements'][0]))->toBe([
        'kind', 'amount', 'reference', 'verified_by', 'source', 'source_reference',
        'expires_at', 'occurred_at', 'actor_id',
    ]);

    // No row id anywhere. The reference is the public handle, and publishing an
    // incrementing id would hand back the enumeration it exists to avoid.
    expect($body)->not->toHaveKey('id')
        ->and($body['movements'][0])->not->toHaveKey('id');
});

it('answers a payment in another business exactly as one that does not exist', function () {
    $theirs = aPayment(teamId: TestCase::OTHER_TEAM_ID);

    $missing = readStaffResponse('PAY-000000000000000A');
    $crossTenant = readStaffResponse($theirs->reference);

    $missing->assertNotFound();
    $crossTenant->assertNotFound();

    expect($crossTenant->getContent())->toBe($missing->getContent());
});

it('marks a lapsed hold expired, and that is the only state change with no verifier on it', function () {
    $payment = aLapsedPayment();

    $body = expireOn($payment)->assertOk()->json('data');

    expect($body['status'])->toBe('expired')
        // Nothing was recorded as evidence, because nothing happened: the hold
        // simply stopped existing, and no provider reported anything.
        ->and($body['movements'])->toBe([]);
});

it('refuses an unauthenticated caller before it refuses anything else', function () {
    /*
     * Nothing is built first. `actingAs` persists for the rest of a Pest test,
     * so a fixture created before this assertion would make it an assertion
     * about an *authenticated* request.
     */
    test()->getJson(api('/staff/payments'))->assertUnauthorized();
    test()->getJson(api('/staff/payments/PAY-000000000000000A'))->assertUnauthorized();
    test()->postJson(api('/machine/payments/PAY-000000000000000A/captures'))->assertUnauthorized();
    test()->getJson(api('/payments'))->assertUnauthorized();
});

it('validates the page size against the ceiling the deployment set', function () {
    aPayment();

    test()->actingAs(actor())->getJson(api('/staff/payments?per_page=1000'))
        ->assertStatus(422)
        ->assertJsonValidationErrors('per_page');

    test()->actingAs(actor())->getJson(api('/staff/payments?per_page=1'))->assertOk();
});
