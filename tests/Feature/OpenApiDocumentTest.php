<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Liberu\Ecommerce\Payments\Api\Http\Scopes;
use Liberu\Ecommerce\Payments\Api\Tests\HostResolves;
use Liberu\Ecommerce\Payments\Enums\FailureKind;
use Liberu\Ecommerce\Payments\Enums\MovementKind;
use Liberu\Ecommerce\Payments\Enums\PaymentStatus;

/*
 * The document and the routes, held against each other.
 *
 * A hand-written specification with no test like this is a specification that
 * is wrong within a month — the drift is silent, and the first person to notice
 * is a consumer who wrote a client against it. So every registered route must
 * have an operation and every operation a route, in both directions; the scope
 * an operation advertises must be the one the middleware enforces; and the
 * closed sets and the transition table it publishes must be the ones the
 * enumerations enforce. A documented control that does not exist is worse than
 * an absent one.
 */

/** @return array<string, mixed> */
function document(): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2).'/resources/openapi/payments.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    return $decoded;
}

/**
 * Every registered operation, as `method /path`, mapped to its route name.
 *
 * The prefix is stripped because the document's paths are relative to the
 * `servers` entry, which is where the configurable prefix and version live.
 *
 * @return array<string, string>
 */
function registeredOperations(): array
{
    $prefix = config('payments-api.prefix').'/'.config('payments-api.version').'/';
    $operations = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();

        if (! str_starts_with($name, 'payments.api.')) {
            continue;
        }

        foreach ($route->methods() as $method) {
            // Laravel registers HEAD alongside every GET. The document
            // describes GET, and OpenAPI says HEAD follows it.
            if ($method === 'HEAD') {
                continue;
            }

            $operations[strtolower($method).' /'.Str::after($route->uri(), $prefix)] = $name;
        }
    }

    return $operations;
}

/**
 * An operation's documented statuses, as strings.
 *
 * Cast back deliberately: a JSON object keyed `"409"` decodes into a PHP array
 * keyed by the *integer* 409, and comparing those against the codes as written
 * would fail for reasons that have nothing to do with the document.
 *
 * @param  array<string, mixed>  $operation
 * @return list<string>
 */
function statusesOf(array $operation): array
{
    return array_map(strval(...), array_keys($operation['responses']));
}

it('describes every route it registers, and registers every route it describes', function () {
    $described = [];

    foreach (document()['paths'] as $path => $methods) {
        foreach (array_keys($methods) as $method) {
            $described[] = $method.' '.$path;
        }
    }

    $registered = array_keys(registeredOperations());

    sort($described);
    sort($registered);

    expect($described)->toBe($registered);
});

it('gives every operation a stable, unique identifier', function () {
    $ids = [];

    foreach (document()['paths'] as $methods) {
        foreach ($methods as $operation) {
            expect($operation['operationId'])->toBeString()->not->toBeEmpty();
            $ids[] = $operation['operationId'];
        }
    }

    expect($ids)->toHaveCount(count(array_unique($ids)));
});

it('carries deprecation metadata on every operation before anything is deprecated', function () {
    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            expect($operation['deprecated'])->toBeBool("{$method} {$path} declares no deprecated flag")
                ->and($operation['x-liberu-deprecation'])->toHaveKeys(['since', 'sunset', 'successor']);
        }
    }
});

it('advertises exactly the scope the middleware enforces', function () {
    $routes = registeredOperations();

    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $advertised = $operation['security'][0]['paymentsToken'];
            $enforced = Scopes::forRoute($routes[$method.' '.$path], $method);

            expect($advertised)->toBe([$enforced], "{$method} {$path} advertises a scope it does not enforce");
        }
    }
});

it('names only scopes the security scheme declares', function () {
    $declared = array_keys(document()['components']['securitySchemes']['paymentsToken']['flows']['clientCredentials']['scopes']);

    expect($declared)->toBe(Scopes::ALL);
});

it('tags every operation with the route group that has to be opted in for it to exist', function () {
    $routes = registeredOperations();

    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $group = $operation['x-liberu-route-group'];
            $name = $routes[$method.' '.$path];

            expect($group)->toBeIn(['customer', 'staff', 'machine']);

            // The shopper and operator groups carry the audience in the route
            // name; the machine group is everything else, including the one
            // route whose name deliberately sits outside its segment so that
            // sending money back is a grant of its own.
            $expected = match (true) {
                str_contains($name, '.customer.') => 'customer',
                str_contains($name, '.staff.') => 'staff',
                default => 'machine',
            };

            expect($group)->toBe($expected, "{$method} {$path} is tagged with the wrong group");
        }
    }
});

/*
 * This package publishes no anonymous operation at all, and a consumer must be
 * able to see that without running the code.
 */
it('states on every operation that it needs an actor, and documents the refusal', function () {
    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $statuses = statusesOf($operation);

            expect($operation['x-liberu-anonymous'])->toBeFalse("{$method} {$path} claims to need no actor");

            // `toContain` is variadic, so a message passed to it becomes another
            // value it looks for. The membership test carries the message
            // instead.
            expect(in_array('401', $statuses, true))
                ->toBeTrue("{$method} {$path} does not document its 401");

            expect(in_array('429', $statuses, true))
                ->toBeTrue("{$method} {$path} does not document the rate limiter's refusal");
        }
    }
});

it('is an OpenAPI 3.1 document at the version this package ships', function () {
    $manifest = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2).'/module.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    expect(document()['openapi'])->toStartWith('3.1.')
        ->and(document()['info']['version'])->toBe($manifest['version']);
});

/*
 * The transition table, published so a client does not have to discover it by
 * being refused — and checked against the enumeration, so it cannot quietly go
 * stale.
 */
it('publishes the legal transitions, and publishes the ones the module actually allows', function () {
    $documented = document()['x-liberu-transitions'];

    $actual = [];

    foreach (PaymentStatus::cases() as $status) {
        $actual[$status->value] = array_map(
            fn (PaymentStatus $next): string => $next->value,
            $status->allowedTransitions(),
        );
    }

    expect($documented)->toBe($actual);

    // Eight legal moves out of forty-nine ordered pairs. A document that listed
    // more would be promising a move the module throws on.
    expect(array_sum(array_map(count(...), $documented)))->toBe(8);
});

/*
 * **The failure pair, in the document as well as in the code.**
 *
 * A specification that published one status for both halves would send every
 * consumer back to matching on a message string, which is the exact bug the two
 * exception classes exist to prevent.
 */
it('documents the permanent failure and the transient one as two different answers', function () {
    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            if (! str_contains($path, '/machine/')) {
                continue;
            }

            $statuses = statusesOf($operation);

            expect(in_array('402', $statuses, true))->toBeTrue("{$method} {$path} does not document the permanent failure");
            expect(in_array('503', $statuses, true))->toBeTrue("{$method} {$path} does not document the transient one");
            expect(in_array('409', $statuses, true))->toBeTrue("{$method} {$path} does not document its conflict");

            // The redelivered callback, answered as a success on purpose.
            expect(in_array('200', $statuses, true))->toBeTrue("{$method} {$path} does not document a handled duplicate");
        }
    }

    // And the transient one carries the wait, because "try later" without a
    // moment is a client inventing its own backoff.
    expect(document()['components']['responses']['GatewayUnavailable']['headers'])->toHaveKey('Retry-After');

    // The duplicate is a 2xx and says so in the body, so an integration can
    // tell a replay from a first delivery without parsing a sentence.
    expect(document()['components']['responses']['AlreadyRecorded']['content']['application/json']['schema']['properties']['duplicate']['const'])
        ->toBeTrue();
});

it('publishes only the statuses this transport produces, and never a five hundred', function () {
    /*
     * Every refusal here is the module declining on purpose, having written
     * nothing. The one 5xx in the list is the *transient* failure, and it is a
     * 503 because a provider gave no answer at all — which is a statement about
     * the gateway rather than about this service, and a 4xx would have told a
     * client its request was wrong when it was not.
     */
    $published = ['200', '201', '401', '402', '403', '404', '409', '422', '429', '503'];

    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            foreach (statusesOf($operation) as $status) {
                expect($status)->toBeIn($published, "{$method} {$path} documents an unexpected {$status}");
            }

            expect(in_array('500', statusesOf($operation), true))->toBeFalse("{$method} {$path} documents a five hundred");
        }
    }
});

it('publishes money in exactly one shape', function () {
    $money = document()['components']['schemas']['Money'];

    expect($money['required'])->toBe(['minor', 'currency', 'exponent', 'decimal'])
        ->and($money['properties']['minor']['type'])->toBe('integer')
        // A string, because a JSON number is a float in most parsers and 19.99
        // does not exist as one.
        ->and($money['properties']['decimal']['type'])->toBe('string')
        ->and($money['additionalProperties'])->toBeFalse();
});

it('contains no floating point value anywhere, including in its examples', function () {
    /*
     * The rule the whole money shape exists to hold. A JSON number `19.99` is a
     * float the moment it is parsed on the far side of the wire, and an example
     * carrying one teaches every client written from this document to build the
     * bug the package spent a schema avoiding.
     */
    $floats = [];

    $walk = function (mixed $node, string $path) use (&$walk, &$floats): void {
        if (is_float($node)) {
            $floats[] = $path;

            return;
        }

        if (! is_array($node)) {
            return;
        }

        foreach ($node as $key => $child) {
            $walk($child, $path.'/'.$key);
        }
    };

    $walk(document(), '');

    expect($floats)->toBe([]);
});

it('publishes the closed sets as the module defines them', function () {
    expect(document()['components']['schemas']['PaymentStatus']['enum'])
        ->toBe(array_column(PaymentStatus::cases(), 'value'))
        ->and(document()['components']['schemas']['MovementKind']['enum'])
        ->toBe(array_column(MovementKind::cases(), 'value'))
        ->and(document()['components']['schemas']['FailureKind']['enum'])
        ->toBe(array_column(FailureKind::cases(), 'value'));
});

/*
 * Both projections, documented exactly as they are serialised.
 *
 * Held against a real response rather than against a list typed twice, because
 * two hand-maintained lists drift in opposite directions and both look right.
 */
it('documents the operator projection as the endpoints actually serialise it', function () {
    $payment = aCapturedPayment(10_000, 4_000);

    $body = readStaff($payment->reference);

    $documented = document()['components']['schemas']['Payment'];
    $movement = document()['components']['schemas']['Movement'];

    expect(array_keys($documented['properties']))->toBe(array_keys($body))
        ->and(array_keys($movement['properties']))->toBe(array_keys($body['movements'][0]))
        ->and($documented['additionalProperties'])->toBeFalse()
        ->and($movement['additionalProperties'])->toBeFalse();
});

it('documents the shopper projection as the endpoint actually serialises it', function () {
    $shopper = actor();
    $payment = aPayment(customerId: HostResolves::CUSTOMER);

    $documented = document()['components']['schemas']['CustomerPayment'];

    $body = (array) readCustomer($payment->reference, $shopper)->assertOk()->json('data');

    expect(array_keys($documented['properties']))->toBe(array_keys($body))
        ->and($documented['additionalProperties'])->toBeFalse();

    // And the smaller projection is genuinely smaller, rather than the
    // operator's one with a field blanked.
    expect(count($documented['properties']))
        ->toBeLessThan(count(document()['components']['schemas']['Payment']['properties']));
});

it('refuses in the document what the endpoints refuse in the body', function () {
    foreach (document()['components']['schemas'] as $name => $schema) {
        if (! str_ends_with((string) $name, 'Request')) {
            continue;
        }

        expect($schema['additionalProperties'])->toBeFalse($name.' admits fields nothing binds');
    }

    // Nothing a caller is not entitled to state has a home in any request
    // schema: not the status, not the gateway, not the tenant, not the amount
    // the payment was opened for.
    $encoded = (string) json_encode(array_filter(
        document()['components']['schemas'],
        fn (string $name): bool => str_ends_with($name, 'Request'),
        ARRAY_FILTER_USE_KEY,
    ));

    foreach (['"status"', '"gateway"', '"team_id"', '"customer_id"', '"order_id"', '"reference"'] as $field) {
        expect($encoded)->not->toContain($field);
    }
});

it('publishes no field for a fact this module does not own', function () {
    $encoded = (string) json_encode(document()['components']['schemas']);

    /*
     * No plan, no subscription, no restocking decision, no shipment. Each is
     * another module's, and a schema field here would be a promise this API
     * cannot keep — this one writes down what a provider said about money; it
     * does not bill anybody monthly, and it does not move stock.
     */
    foreach ([
        'plan_id', 'subscription_id', 'next_billing_at', 'interval',
        'restock', 'shipment', 'tracking_number', 'stock_level',
        'transaction_id', 'descriptor', 'failure_message',
    ] as $absent) {
        expect($encoded)->not->toContain($absent);
    }
});

it('says in the document that it publishes no endpoint a provider can post to', function () {
    // The decision, machine-readable rather than only in prose, because a
    // consumer integrating a provider needs to know where the webhook goes and
    // the answer is "not here".
    $ingress = document()['x-liberu-ingress'];

    expect($ingress['publishes_provider_endpoint'])->toBeFalse()
        ->and($ingress['reason'])->toBeString()->not->toBeEmpty();

    // And no route in the package looks like one.
    foreach (array_keys(document()['paths']) as $path) {
        expect($path)->not->toContain('webhook')
            ->and($path)->not->toContain('callback');
    }
});
