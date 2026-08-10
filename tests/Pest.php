<?php

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Liberu\Ecommerce\Payments\Actions\OpenPayment;
use Liberu\Ecommerce\Payments\Actions\RecordAuthorization;
use Liberu\Ecommerce\Payments\Api\Tests\MachineOnlyTestCase;
use Liberu\Ecommerce\Payments\Api\Tests\NoGroupsTestCase;
use Liberu\Ecommerce\Payments\Api\Tests\StaffOnlyTestCase;
use Liberu\Ecommerce\Payments\Api\Tests\TestCase;
use Liberu\Ecommerce\Payments\Api\Tests\TokenActor;
use Liberu\Ecommerce\Payments\Data\PaymentIntent;
use Liberu\Ecommerce\Payments\Models\Payment;
use Liberu\PackageTestbench\TestUser;
use Liberu\PackageTestbench\UsesTestUser;

uses(TestCase::class, UsesTestUser::class)->in(__DIR__.'/Feature');

/*
 * Their own directories rather than their own `uses()` lines: Pest binds one
 * test case per folder, and a file claiming a second one inside a folder that
 * already has one is a hard error.
 */
uses(StaffOnlyTestCase::class, UsesTestUser::class)->in(__DIR__.'/OptIn');

uses(NoGroupsTestCase::class, UsesTestUser::class)->in(__DIR__.'/None');

uses(MachineOnlyTestCase::class, UsesTestUser::class)->in(__DIR__.'/Closed');

/** The gateway every payment in this suite goes through. A string, and nothing more. */
const GATEWAY = 'ledger-of-record';

/** A name the deployment in {@see TestCase::verifiers()} wrote down. */
const VERIFIER = 'suite-webhook';

/** An order id nothing in this database has heard of, which is the point. */
const GHOST_ORDER = 9000100;

/** A checkout session and a tender, likewise owned by nothing installed here. */
const GHOST_SESSION = 9000200;

const GHOST_TENDER = 9000300;

/** What a returns module would call the decision a refund carries out. */
const GHOST_RETURN = '9000400';

/**
 * An actor working in a team.
 *
 * `current_team_id` is set in memory rather than migrated onto the users table:
 * the module's policy reads it as a property and nothing here persists the user
 * again, so a column would be a fixture pretending to be a schema.
 *
 * The default team is {@see TestCase::TEAM_ID}, which is nine million and
 * change rather than `1` so that it cannot collide with an id the user factory
 * handed out — a collision there makes a cross-tenant test pass for the wrong
 * reason.
 */
function actor(?int $teamId = TestCase::TEAM_ID): TestUser
{
    $user = TestUser::factory()->create();
    $user->current_team_id = $teamId;

    return $user;
}

/**
 * The same actor, holding a token that grants exactly these scopes.
 *
 * Created through {@see TestUser}'s factory and re-read as the subclass,
 * because the factory builds the model it is bound to and the two share a
 * table. What matters to the middleware is the `tokenCan()` answer, not the
 * class.
 *
 * @param  list<string>  $abilities
 */
function tokenActor(array $abilities, ?int $teamId = TestCase::TEAM_ID): TokenActor
{
    $token = TokenActor::query()->findOrFail(TestUser::factory()->create()->getKey());
    $token->current_team_id = $teamId;
    $token->abilities = $abilities;

    return $token;
}

/** A credential of the kind a shopper's session or first-party token carries. */
function shopperToken(): TokenActor
{
    return tokenActor(['payments:customer.read']);
}

/** The integration that talks to a provider and writes down what it said. */
function machineToken(): TokenActor
{
    return tokenActor(['payments:machine.write']);
}

/** The base path every group hangs off. */
function api(string $path = ''): string
{
    return '/api/v1'.$path;
}

/*
 * Fixtures are opened through the module's own action, never through this API.
 *
 * That is not a shortcut, it is the design being asserted: **a payment cannot
 * be opened over HTTP.** The module's policy answers false to `create`
 * permanently, and there is no route in any group that would mint one. A
 * payment arrives from a `Data\PaymentIntent` the host builds in-process,
 * before it has talked to anybody, so that a provider which answers slowly —
 * or not at all — still has a row for a callback to land on.
 */
function aPayment(
    int $amountMinor = 10_000,
    ?int $teamId = TestCase::TEAM_ID,
    ?int $customerId = null,
    ?int $orderId = GHOST_ORDER,
    string $currency = 'GBP',
): Payment {
    return (new OpenPayment())->handle(new PaymentIntent(
        gateway: GATEWAY,
        amountMinor: $amountMinor,
        currency: $currency,
        orderId: $orderId,
        checkoutSessionId: GHOST_SESSION,
        tenderId: GHOST_TENDER,
        teamId: $teamId,
        storeId: TestCase::STORE_ID,
        customerId: $customerId,
    ));
}

/** A payment with funds held, reached the way a host's adapter reaches it. */
function anAuthorizedPayment(int $amountMinor = 10_000, ?int $holdMinor = null, ?int $customerId = null): Payment
{
    $payment = aPayment($amountMinor, customerId: $customerId);

    (new RecordAuthorization())->handle(
        payment: $payment,
        amountMinor: $holdMinor ?? $amountMinor,
        reference: 'auth-'.bin2hex(random_bytes(4)),
        verifiedBy: VERIFIER,
        expiresAt: now()->addDays(7),
    );

    return $payment->refresh();
}

/**
 * A hold that ran out.
 *
 * Built through the factory rather than through `RecordAuthorization`, because
 * the action refuses an expiry already in the past — a hold that has expired
 * was never a hold — and the module compares the expiry against the wall clock
 * rather than against a travelled one.
 */
function aLapsedPayment(int $amountMinor = 10_000): Payment
{
    return Payment::factory()->ownedBy(TestCase::TEAM_ID)->lapsed()->create([
        'amount_minor' => $amountMinor,
        'currency' => 'GBP',
        'store_id' => TestCase::STORE_ID,
    ]);
}

/**
 * What a machine sends when it has talked to a provider.
 *
 * Two values that do not exist on a form: the provider's own reference for the
 * movement, and the name of the check that admitted the report.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function recordBody(array $overrides = []): array
{
    $body = array_replace([
        'amount_minor' => 10_000,
        'provider_reference' => 'ref-'.bin2hex(random_bytes(4)),
        'verified_by' => VERIFIER,
    ], $overrides);

    // An amount goes one way or the other and never both — the endpoint refuses
    // a body carrying two, and a helper that quietly sent one anyway would be
    // exercising something no client is allowed to send.
    if (isset($body['amount_decimal'])) {
        unset($body['amount_minor']);
    }

    return $body;
}

/** @param  array<string, mixed>  $body */
function machine(string $reference, string $resource, array $body, ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())
        ->postJson(api('/machine/payments/'.$reference.'/'.$resource), $body);
}

/** @param  array<string, mixed>  $body */
function authorizeOn(Payment $payment, array $body = [], ?TestUser $as = null): TestResponse
{
    return machine($payment->reference, 'authorizations', recordBody(array_replace([
        'expires_at' => now()->addDays(7)->toIso8601String(),
    ], $body)), $as);
}

/** @param  array<string, mixed>  $body */
function captureOn(Payment $payment, array $body = [], ?TestUser $as = null): TestResponse
{
    return machine($payment->reference, 'captures', recordBody($body), $as);
}

/** @param  array<string, mixed>  $body */
function voidOn(Payment $payment, array $body = [], ?TestUser $as = null): TestResponse
{
    return machine($payment->reference, 'voids', array_replace([
        'provider_reference' => 'void-'.bin2hex(random_bytes(4)),
        'verified_by' => VERIFIER,
    ], $body), $as);
}

/** @param  array<string, mixed>  $body */
function refundOn(Payment $payment, array $body = [], ?TestUser $as = null): TestResponse
{
    return machine($payment->reference, 'refunds', recordBody($body), $as);
}

/** @param  array<string, mixed>  $body */
function failOn(Payment $payment, array $body = [], ?TestUser $as = null): TestResponse
{
    return machine($payment->reference, 'failures', array_replace([
        'kind' => 'declined',
        'code' => 'card-declined',
    ], $body), $as);
}

function expireOn(Payment $payment, ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())
        ->postJson(api('/staff/payments/'.$payment->reference.'/expiry'));
}

function readStaffResponse(string $reference, ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())->getJson(api('/staff/payments/'.$reference));
}

/** @return array<string, mixed> */
function readStaff(string $reference, ?TestUser $as = null): array
{
    return (array) readStaffResponse($reference, $as)->assertOk()->json('data');
}

function readCustomer(string $reference, ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())->getJson(api('/payments/'.$reference));
}

function listCustomer(?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())->getJson(api('/payments'));
}

/**
 * Everything logged while a request runs.
 *
 * A long closure with a reference, not an arrow function: an arrow function
 * captures by value at the point it is defined, so `fn () => $records` hands
 * back the empty array it started with.
 *
 * Here rather than in a test file because two files need it, and a global
 * function defined in one test file is only available to another if the first
 * happened to load first.
 *
 * @return list<array<string, mixed>>
 */
function loggedDuring(callable $work): array
{
    $records = [];

    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records): void {
        $records[] = $event->context;
    });

    $work();

    return $records;
}

/**
 * A payment that has taken money, ready for whatever comes next.
 *
 * Reached only through legal moves, and through the API rather than through the
 * module: a capture recorded by a `POST` is a capture a client can actually
 * cause, and a fixture forced into a shape no request can produce would prove
 * nothing about the transport.
 */
function aCapturedPayment(int $amountMinor = 10_000, ?int $captureMinor = null, ?int $customerId = null): Payment
{
    $payment = anAuthorizedPayment($amountMinor, customerId: $customerId);

    captureOn($payment, ['amount_minor' => $captureMinor ?? $amountMinor])->assertCreated();

    return $payment->refresh();
}
