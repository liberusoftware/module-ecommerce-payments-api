<?php

use Illuminate\Support\Facades\Route;
use Liberu\Ecommerce\Payments\Api\Http\Scopes;
use Liberu\Ecommerce\Payments\Api\Tests\HostResolves;
use Liberu\Ecommerce\Payments\Api\Tests\TestCase;

/*
 * **The most important file in this package.**
 *
 * The module behind it records movements of money. So the question that decides
 * whether a customer-reachable API over it is safe is not "is each endpoint
 * authorized" but *what can a shopper cause at all* — and the answer here is
 * nothing.
 *
 * Five things are refused, each by name and each with a test of its own, and
 * each is refused three times over: there is no route in the shopper's group
 * that could reach it, there is no `payments:customer.write` scope in the whole
 * package for a credential to be over-issued, and the module's own policy would
 * refuse the ability anyway. One test per refusal, so that adding an endpoint
 * later cannot quietly widen the answer.
 */

it('publishes two shopper operations and no others', function () {
    $customerRoutes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();

        if (str_contains($name, '.customer.')) {
            $customerRoutes[] = $name;
        }
    }

    sort($customerRoutes);

    expect($customerRoutes)->toBe([
        'payments.api.v1.customer.payments.index',
        'payments.api.v1.customer.payments.show',
    ]);
});

it('issues a shopper no write scope, because there is no route that would need one', function () {
    // Not "the write scope is narrow" — there is no such scope. A shopper
    // credential cannot be over-provisioned into a movement by any route in
    // this package, because none exists to be reached.
    expect(Scopes::ALL)->not->toContain('payments:customer.write');
});

it('lets a shopper read their own payment and nothing more', function () {
    $shopper = shopperToken();
    $payment = aCapturedPayment(customerId: HostResolves::CUSTOMER, captureMinor: 4_000);

    $body = readCustomer($payment->reference, $shopper)->assertOk()->json('data');

    expect(array_keys($body))->toBe([
        'reference', 'status', 'order_id', 'amount', 'captured', 'refunded', 'settled', 'instrument',
    ]);

    expect($body['status'])->toBe('captured')
        ->and($body['captured']['minor'])->toBe(4_000)
        ->and($body['captured']['decimal'])->toBe('40.00');
});

it('refuses a shopper the authorization record', function () {
    $payment = aPayment(customerId: HostResolves::CUSTOMER);

    authorizeOn($payment, as: shopperToken())->assertForbidden();

    expect(readStaff($payment->reference)['status'])->toBe('pending');
});

it('refuses a shopper the capture record', function () {
    $payment = anAuthorizedPayment(customerId: HostResolves::CUSTOMER);

    captureOn($payment, as: shopperToken())->assertForbidden();

    expect(readStaff($payment->reference)['settled']['minor'])->toBe(0);
});

it('refuses a shopper the void record', function () {
    $payment = anAuthorizedPayment(customerId: HostResolves::CUSTOMER);

    voidOn($payment, as: shopperToken())->assertForbidden();

    expect(readStaff($payment->reference)['status'])->toBe('authorized');
});

it('refuses a shopper the refund record, and refuses a machine token without the money scope too', function () {
    /*
     * The one that would cost real money, and it is refused twice over.
     *
     * Recording a refund is not merely outside the shopper's group — it is
     * behind a scope that neither the operator grant nor the machine grant
     * includes, so there is no credential a shopper could be over-issued that
     * reaches it by accident.
     */
    $payment = aCapturedPayment(customerId: HostResolves::CUSTOMER);

    refundOn($payment, ['amount_minor' => 1_000], shopperToken())->assertForbidden();

    refundOn($payment, ['amount_minor' => 1_000], machineToken())->assertForbidden();

    // And nothing was written by either attempt.
    expect(readStaff($payment->reference)['refunded']['minor'])->toBe(0);
});

it('refuses a shopper the failure record', function () {
    // A failure decides whether a payment is finished or merely unknown, and
    // one of those two answers stops a merchant retrying.
    $payment = aPayment(customerId: HostResolves::CUSTOMER);

    failOn($payment, as: shopperToken())->assertForbidden();

    expect(readStaff($payment->reference)['failure_kind'])->toBeNull();
});

it('publishes no way to open a payment, in any group', function () {
    /*
     * The module's policy answers false to `create` permanently: a payment is
     * opened from an intent the host builds in-process, before it has talked to
     * anybody. An endpoint over an ability nobody granted is an endpoint whose
     * authorization answer nobody chose — so there is not one.
     */
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with((string) $route->getName(), 'payments.api.')) {
            continue;
        }

        expect(in_array('POST', $route->methods(), true) && ! str_contains($route->uri(), '{reference}'))
            ->toBeFalse((string) $route->getName().' can be posted to without naming an existing payment');
    }

    test()->actingAs(actor())->postJson(api('/payments'), [])->assertMethodNotAllowed();
    test()->actingAs(actor())->postJson(api('/staff/payments'), [])->assertMethodNotAllowed();
});

it('answers a miss, another shopper and another business identically', function () {
    $shopper = actor();
    $mine = aPayment(customerId: HostResolves::CUSTOMER);
    $theirs = aPayment(customerId: HostResolves::OTHER_CUSTOMER);
    $anotherTeam = aPayment(teamId: TestCase::OTHER_TEAM_ID, customerId: HostResolves::OTHER_CUSTOMER);

    $missing = readCustomer('PAY-000000000000000A', $shopper);
    $somebodyElses = readCustomer($theirs->reference, $shopper);
    $otherTenant = readCustomer($anotherTeam->reference, $shopper);

    $missing->assertNotFound();
    $somebodyElses->assertNotFound();
    $otherTenant->assertNotFound();

    // Byte for byte. A differing answer turns a guess into an oracle: walk the
    // reference space, keep the hits.
    expect($somebodyElses->getContent())->toBe($missing->getContent())
        ->and($otherTenant->getContent())->toBe($missing->getContent())
        ->and($somebodyElses->getStatusCode())->toBe($missing->getStatusCode());

    // And the one that is theirs still reads.
    readCustomer($mine->reference, $shopper)->assertOk();
});

it('lists the payments on the order the host resolved, and only the shopper\'s own', function () {
    $mine = aPayment(customerId: HostResolves::CUSTOMER);
    aPayment(customerId: HostResolves::OTHER_CUSTOMER);

    $body = listCustomer(shopperToken())->assertOk()->json('data');

    expect($body)->toHaveCount(1)
        ->and($body[0]['reference'])->toBe($mine->reference);
});

it('answers a deployment that resolves nothing with a refusal, never with everybody\'s payments', function () {
    /*
     * A guard that treats an absent value as "no filter" is a guard pointing
     * the wrong way, and on this module the rows it would hand back are
     * payments. So unresolved is refused, not unfiltered — including for a
     * payment that genuinely belongs to nobody, which a `where(column, null)`
     * would have matched exactly.
     */
    $orphan = aPayment(customerId: null);

    HostResolves::nothing();

    listCustomer()->assertForbidden();
    readCustomer($orphan->reference)->assertForbidden();
});

it('never publishes a provider reference, a verifier or a failure to a shopper', function () {
    $shopper = actor();
    $payment = anAuthorizedPayment(customerId: HostResolves::CUSTOMER);

    captureOn($payment, ['amount_minor' => 10_000, 'provider_reference' => 'ch-3PxQ2r'])->assertCreated();

    $body = readCustomer($payment->reference, $shopper)->assertOk()->json('data');
    $encoded = (string) json_encode($body);

    // The amount, yes — it is their money. The handle on the movement inside
    // somebody else's ledger, and the name of the check that admitted it, no.
    expect($body['settled']['minor'])->toBe(10_000)
        ->and($encoded)->not->toContain('ch-3PxQ2r')
        ->and($encoded)->not->toContain(VERIFIER)
        ->and($body)->not->toHaveKey('movements')
        ->and($body)->not->toHaveKey('gateway')
        ->and($body)->not->toHaveKey('team_id')
        ->and($body)->not->toHaveKey('customer_id');
});

it('tells a shopper nothing about which of the two failures it was', function () {
    /*
     * A decline and a gateway that did not answer are different facts to an
     * operator and the same apology to a shopper — and the second is the one
     * where money may already have moved. A self-service page that named which
     * it was would be telling somebody something the merchant has not finished
     * finding out.
     */
    $shopper = actor();
    $declined = aPayment(customerId: HostResolves::CUSTOMER);
    $silent = aPayment(customerId: HostResolves::CUSTOMER);

    failOn($declined, ['kind' => 'declined', 'code' => 'do-not-honour'])->assertOk();
    failOn($silent, ['kind' => 'unavailable', 'code' => 'gateway-timeout'])->assertOk();

    $first = (array) readCustomer($declined->reference, $shopper)->assertOk()->json('data');
    $second = (array) readCustomer($silent->reference, $shopper)->assertOk()->json('data');

    foreach ([$first, $second] as $body) {
        expect($body)->not->toHaveKey('failure_kind')
            ->and($body)->not->toHaveKey('failure_code');
    }

    // An operator gets both, because to an operator they are the difference
    // between opening a new payment and finding out what happened to this one.
    expect(readStaff($declined->reference)['failure_code'])->toBe('do-not-honour')
        ->and(readStaff($silent->reference)['failure_code'])->toBe('gateway-timeout');
});
