<?php

use Illuminate\Support\Facades\Route;
use Liberu\Ecommerce\Payments\Api\Http\Scopes;

/*
 * A token may only do what it was issued for.
 *
 * A narrowing, never a widening: the module's policy still runs and still
 * decides on every operation, and a token carrying every scope gets exactly the
 * access its owner has.
 */

it('issues a scope for every route it registers, and issues only scopes it publishes', function () {
    $seen = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();

        if (! str_starts_with($name, 'payments.api.')) {
            continue;
        }

        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }

            $scope = Scopes::forRoute($name, $method);

            expect($scope)->not->toBeNull($name.' has no scope')
                ->and($scope)->toBeIn(Scopes::ALL);

            $seen[] = $scope;
        }
    }

    // And nothing is published that nothing enforces: a scope with no route
    // behind it is a promise to a token issuer that nothing checks.
    sort($seen);
    $seen = array_values(array_unique($seen));
    $all = Scopes::ALL;
    sort($all);

    expect($seen)->toBe($all);
});

it('answers a route that is not this package\'s with no scope at all', function () {
    expect(Scopes::forRoute('somebody.else.route', 'GET'))->toBeNull()
        ->and(Scopes::forRoute('', 'POST'))->toBeNull();
});

it('reads the audience off the name and the tier off the method', function () {
    expect(Scopes::forRoute('payments.api.v1.customer.payments.show', 'GET'))->toBe('payments:customer.read')
        ->and(Scopes::forRoute('payments.api.v1.staff.payments.index', 'GET'))->toBe('payments:staff.read')
        ->and(Scopes::forRoute('payments.api.v1.staff.expiry.store', 'POST'))->toBe('payments:staff.write')
        ->and(Scopes::forRoute('payments.api.v1.machine.captures.store', 'POST'))->toBe('payments:machine.write')
        // The one that earns the file: sending money back is a fourth audience.
        ->and(Scopes::forRoute('payments.api.v1.refunds.store', 'POST'))->toBe('payments:refunds.write');
});

it('is unaffected by a host that renames the version segment', function () {
    // The version is configuration and a host may set it to anything, including
    // something with a dot in it. Matching on the audience segment rather than
    // on position is what keeps that from shifting the answer.
    expect(Scopes::forRoute('payments.api.2026.03.1.staff.payments.index', 'GET'))->toBe('payments:staff.read');
});

it('refuses a token that is missing the scope, and names the one it wanted', function () {
    $payment = anAuthorizedPayment();

    $response = captureOn($payment, [], tokenActor(['payments:staff.write']));

    $response->assertForbidden();

    expect((string) $response->json('message'))->toContain('payments:machine.write');
});

it('lets a token through when it carries the scope', function () {
    captureOn(anAuthorizedPayment(), [], machineToken())->assertCreated();
});

it('keeps recording money apart from recording that money arrived', function () {
    /*
     * The narrowing this package exists to demonstrate. An integration issued
     * the whole machine grant — record a hold, a capture, a void, a failure —
     * still cannot write down that money left.
     */
    $payment = aCapturedPayment();

    refundOn($payment, ['amount_minor' => 1_000], machineToken())->assertForbidden();

    refundOn($payment, ['amount_minor' => 1_000], tokenActor(['payments:refunds.write']))->assertCreated();

    // And the refund grant on its own reaches nothing else.
    captureOn(anAuthorizedPayment(), [], tokenActor(['payments:refunds.write']))->assertForbidden();
});

it('keeps the operator grant apart from recording anything at all', function () {
    $operator = tokenActor(['payments:staff.read', 'payments:staff.write']);

    captureOn(anAuthorizedPayment(), [], $operator)->assertForbidden();
    voidOn(anAuthorizedPayment(), [], $operator)->assertForbidden();
    failOn(aPayment(), [], $operator)->assertForbidden();

    // What it can do is the module's own clock.
    expireOn(aLapsedPayment(), $operator)->assertOk();
});

it('governs a session actor by the policy alone, because there is no token to narrow', function () {
    // A first-party caller with a session carries no scope list. That is not a
    // hole: the policy still answers, and the OpenAPI document says so.
    captureOn(anAuthorizedPayment(), [], actor())->assertCreated();
});
