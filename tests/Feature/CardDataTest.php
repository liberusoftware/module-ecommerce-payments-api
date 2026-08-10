<?php

use Symfony\Component\Finder\Finder;

/*
 * **No request schema in this package binds a card number.**
 *
 * Not to validate one. Not to truncate one. Not to reject one with a helpful
 * message. A surface that accepts a primary account number in order to refuse
 * it has already put it in a request body, already had it pass through a
 * validator, and already had it available to anything that logs — and it has
 * dragged the host into PCI scope on the way.
 *
 * Tokenisation happens between a client and a provider. What reaches a server
 * is a token, and the module behind this package holds no card data at all: its
 * instruments table has no text, JSON or blob column to put one in, and a
 * last-four longer than four digits is refused rather than truncated.
 *
 * So this file asserts the *absence*, in the strongest form available: not "no
 * forbidden name is bound" but **"exactly these fourteen names are bound, and
 * nothing else"**. A field cannot be added anywhere in the package without this
 * test failing, which is a build somebody fixes rather than a review somebody
 * skims.
 */

/**
 * Every field name this package will read out of a request body or a query.
 *
 * Extracted from the validation rules themselves rather than written down
 * twice, because two hand-maintained lists drift in opposite directions and
 * both look right.
 *
 * @return list<string>
 */
function boundFields(): array
{
    $names = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 2).'/src/Http/Controllers')->name('*Controller.php') as $file) {
        if ($file->getFilename() === 'Controller.php') {
            continue;
        }

        preg_match_all(
            '/\'([a-z_]+)\'\s*=>\s*(?:\[|self::|\$this->)/',
            (string) file_get_contents((string) $file->getRealPath()),
            $matches,
        );

        $names = [...$names, ...$matches[1]];
    }

    $names = array_values(array_unique($names));
    sort($names);

    return $names;
}

it('binds exactly the fields it means to, and no field that could hold a card number', function () {
    expect(boundFields())->toBe([
        // An amount, either way round, and never both.
        'amount_decimal',
        'amount_minor',
        // A failure's slug, and the two opposite kinds it can be.
        'code',
        'currency',
        // A hold's own clock.
        'expires_at',
        'kind',
        'occurred_at',
        'per_page',
        // The provider's own handle on the movement. Opaque, no whitespace.
        'provider_reference',
        'retry_after_seconds',
        // The decision a movement carries out, and the row that holds it.
        'source',
        'source_reference',
        'store_id',
        // The check that admitted the report, from a list the deployment wrote.
        'verified_by',
    ]);
});

it('publishes no schema property for anything a provider holds behind a token', function () {
    /** @var array<string, mixed> $document */
    $document = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2).'/resources/openapi/payments.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    $properties = [];

    $walk = function (mixed $node) use (&$walk, &$properties): void {
        if (! is_array($node)) {
            return;
        }

        if (isset($node['properties']) && is_array($node['properties'])) {
            $properties = [...$properties, ...array_keys($node['properties'])];
        }

        foreach ($node as $child) {
            $walk($child);
        }
    };

    $walk($document['components']['schemas']);

    expect($properties)->not->toBeEmpty();

    // Named rather than derived, because this is the one list where being
    // explicit is the point: every one of these is a field somebody has put on
    // a payments API before, and every one of them is somebody else's to hold.
    foreach ([
        'card_number', 'cardholder', 'card', 'number', 'pan', 'cvv', 'cvc',
        'security_code', 'expiry', 'iban', 'account_number', 'sort_code',
        'routing_number', 'details', 'payload', 'metadata', 'token',
    ] as $forbidden) {
        expect($properties)->not->toContain($forbidden);
    }

    // And every documented request property is one the code actually binds, so
    // the document cannot advertise a field the package would not read.
    $bound = [...boundFields(), 'per_page', 'store_id'];

    foreach ($document['components']['schemas'] as $name => $schema) {
        if (! str_ends_with((string) $name, 'Request')) {
            continue;
        }

        foreach (array_keys($schema['properties']) as $property) {
            expect($property)->toBeIn($bound, $name.' documents a field nothing binds');
        }
    }
});

it('neither reads, echoes nor logs a card number a caller sends anyway', function () {
    /*
     * The other half of the rule. Nothing binds the field — so a caller that
     * sends one regardless is not refused with a message quoting it back, and
     * is not accepted with it stored: it is simply not a thing this package
     * knows about. The request succeeds or fails entirely on its own merits.
     *
     * A refusal would have been the tempting design and it is the wrong one. To
     * refuse a value you have to look at it, and by then it is in a validator,
     * an exception message and a stack trace.
     */
    $payment = anAuthorizedPayment();
    $pan = '4111111111111111';

    $records = loggedDuring(function () use ($payment, $pan): void {
        captureOn($payment, ['card_number' => $pan, 'cvv' => '123'])->assertCreated();
    });

    $body = (string) readStaffResponse($payment->reference)->assertOk()->getContent();

    expect($body)->not->toContain($pan)
        ->and($body)->not->toContain('card_number');

    expect($records)->not->toBeEmpty();

    foreach ($records as $record) {
        expect((string) json_encode($record))->not->toContain($pan)
            ->and((string) json_encode($record))->not->toContain('card_number')
            ->and((string) json_encode($record))->not->toContain('cvv');
    }
});
