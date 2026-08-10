<?php

/*
 * **The three pairs, and none of them flattened.**
 *
 * The module publishes two exception classes wherever it has two opposite
 * conditions, because a sibling in this fleet shipped one class for "permanent
 * conflict" and "transient, retry" and every consumer since has rebuilt the
 * distinction by matching on a message string.
 *
 * A transport is where that design either survives or quietly dies. Mapping
 * both halves of a pair to one status undoes the whole thing — and on this
 * module the pair that matters most is the one where flattening abandons a
 * payment the shopper may already have been charged for.
 *
 * One test per refusal, and the pairs are asserted against each other rather
 * than one at a time.
 */

it('answers a decline with 402, and it is permanent', function () {
    $payment = aPayment();

    failOn($payment, ['kind' => 'declined', 'code' => 'do-not-honour'])->assertOk();

    expect(readStaff($payment->reference)['status'])->toBe('failed');

    // Every later attempt to advance it. A provider gave an answer and the
    // answer was no; retrying this payment is wrong, and the body says so.
    $response = captureOn($payment)->assertStatus(402);

    expect((string) $response->json('message'))->toContain('declined')
        ->and($response->headers->get('Retry-After'))->toBeNull();
});

it('answers a gateway that did not answer with 503, a Retry-After, and no movement at all', function () {
    /*
     * The half of the pair that costs money to get wrong. Nothing is known
     * about an attempt that got no answer — it may well have succeeded on the
     * far side — so the module moves the payment nowhere, and this transport
     * must not tell a client anything that reads as final.
     */
    $payment = anAuthorizedPayment(10_000);

    failOn($payment, ['kind' => 'unavailable', 'code' => 'gateway-timeout', 'retry_after_seconds' => 300])
        ->assertOk();

    $body = readStaff($payment->reference);

    // Exactly where it was.
    expect($body['status'])->toBe('authorized')
        ->and($body['settled']['minor'])->toBe(0)
        ->and($body['failure_kind'])->toBe('unavailable');

    $response = captureOn($payment)->assertStatus(503);

    expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and((int) $response->headers->get('Retry-After'))->toBeLessThanOrEqual(300);

    // And still nowhere. A 4xx would have told a client its request was wrong.
    expect(readStaff($payment->reference)['status'])->toBe('authorized');
});

it('gives the two failures two different statuses, which is the whole point of two classes', function () {
    $declined = aPayment();
    $silent = aPayment();

    failOn($declined, ['kind' => 'declined', 'code' => 'lost-card'])->assertOk();
    failOn($silent, ['kind' => 'unavailable', 'code' => 'no-answer', 'retry_after_seconds' => 60])->assertOk();

    expect(captureOn($declined)->getStatusCode())->toBe(402)
        ->and(captureOn($silent)->getStatusCode())->toBe(503);

    // And the difference is behavioural, not documentary: one settled the
    // payment and the other left it alone.
    expect(readStaff($declined->reference)['status'])->toBe('failed')
        ->and(readStaff($silent->reference)['status'])->toBe('pending');
});

it('leaves a payment immediately retryable when no cool-off was given', function () {
    /*
     * The honest default for a module that cannot see the gateway. A package
     * that invented a wait would have written somebody's retry policy into a
     * constant, and one that settled the payment would have abandoned money the
     * shopper may already have parted with.
     */
    $payment = anAuthorizedPayment();

    failOn($payment, ['kind' => 'unavailable', 'code' => 'no-answer'])->assertOk();

    expect(readStaff($payment->reference)['status'])->toBe('authorized');

    captureOn($payment)->assertCreated();

    expect(readStaff($payment->reference)['settled']['minor'])->toBe(10_000);
});

it('answers a redelivered provider reference with 200, the way a provider expects', function () {
    /*
     * A provider redelivers until it gets a 2xx, sometimes for days. Answering
     * 409 to a duplicate means every already-handled capture is retried until
     * the provider gives up, and a queue of pages for movements that were
     * recorded correctly the first time.
     *
     * So the duplicate is a *handled* duplicate: `duplicate` is true so an
     * integration can tell a replay from a first delivery without parsing a
     * sentence, and the payment comes back as it now stands.
     */
    $payment = anAuthorizedPayment(10_000);

    captureOn($payment, ['amount_minor' => 4_000, 'provider_reference' => 'ch-redelivered'])->assertCreated();

    $replay = captureOn($payment, ['amount_minor' => 4_000, 'provider_reference' => 'ch-redelivered'])
        ->assertOk();

    expect($replay->json('duplicate'))->toBeTrue()
        ->and($replay->json('data.captured.minor'))->toBe(4_000);

    // Recorded once. The money did not move twice because the callback did.
    expect(readStaff($payment->reference)['captured']['minor'])->toBe(4_000);
});

it('tells a missing reference from a duplicate one, because callers do different things about them', function () {
    $payment = anAuthorizedPayment();

    // Nothing sent: a programming error, and a different body would be
    // accepted.
    captureOn($payment, ['provider_reference' => ''])->assertStatus(422);

    // One already on file: a redelivered webhook, and a handler should treat it
    // as done.
    captureOn($payment, ['amount_minor' => 1_000, 'provider_reference' => 'ch-once'])->assertCreated();
    captureOn($payment, ['amount_minor' => 1_000, 'provider_reference' => 'ch-once'])->assertOk();
});

it('refuses a void after money moved, and names the refund', function () {
    $payment = aCapturedPayment();

    $response = voidOn($payment)->assertStatus(409);

    expect((string) $response->json('message'))->toContain('refund');
});

it('refuses a refund before money moved, and names the void', function () {
    $payment = anAuthorizedPayment();

    $response = refundOn($payment, ['amount_minor' => 1_000])->assertStatus(409);

    expect((string) $response->json('message'))->toContain('void');
});

it('refuses a capture against a hold that lapsed, on the clock rather than the status', function () {
    // A payment can be `authorized` and uncapturable because the hold ran out
    // at four this morning and no sweep has caught it. A guard trusting a stale
    // status would be pointing the wrong way.
    $payment = aLapsedPayment();

    expect(readStaff($payment->reference)['status'])->toBe('authorized');

    captureOn($payment)->assertStatus(409);
});

it('refuses a hold whose expiry has already passed', function () {
    // A hold that has expired was never a hold.
    $payment = aPayment();

    authorizeOn($payment, ['expires_at' => now()->subHour()->toIso8601String()])->assertStatus(409);

    expect(readStaff($payment->reference)['status'])->toBe('pending');
});

it('refuses a move the machine does not have', function () {
    $payment = anAuthorizedPayment();

    voidOn($payment)->assertCreated();

    // Voided is terminal.
    authorizeOn($payment)->assertStatus(409);
    captureOn($payment)->assertStatus(409);
});

it('refuses expiring a hold that is still running, because that would be a void', function () {
    // Marking a live authorization expired records that the provider released
    // funds when nobody asked it to, and six weeks later the two facts read
    // identically.
    $payment = anAuthorizedPayment();

    $response = expireOn($payment)->assertStatus(409);

    expect((string) $response->json('message'))->toContain('void');
});

it('refuses over-capture and over-refund with 422, because asking for less works', function () {
    $payment = aPayment(10_000);

    authorizeOn($payment, ['amount_minor' => 5_000])->assertCreated();

    captureOn($payment, ['amount_minor' => 6_000])->assertStatus(422);

    // Refused rather than clamped: the module will not take a different amount
    // from the one somebody asked for.
    expect(readStaff($payment->reference)['captured']['minor'])->toBe(0);

    captureOn($payment, ['amount_minor' => 5_000])->assertCreated();
    refundOn($payment, ['amount_minor' => 5_001])->assertStatus(422);
});

it('refuses a currency the payment is not in rather than converting it', function () {
    // A rate is a price with a date and a source, and inventing one puts a
    // made-up number on somebody's statement.
    $payment = aCapturedPayment();

    refundOn($payment, ['amount_minor' => 1_000, 'currency' => 'USD'])->assertStatus(422);

    expect(readStaff($payment->reference)['refunded']['minor'])->toBe(0);
});

it('publishes no five hundred for anything the rules refuse', function () {
    /*
     * Every refusal above is the module declining on purpose, having written
     * nothing. A 500 for one of them would be an alert, a log line and a pager
     * for a request that was only asking for something the rules do not allow —
     * which is what happens when the mapping lives in middleware, because the
     * routing pipeline renders a route's throwable before the surrounding
     * middleware resumes.
     */
    $captured = aCapturedPayment();
    $held = anAuthorizedPayment();
    $lapsed = aLapsedPayment();

    $statuses = [
        voidOn($captured)->getStatusCode(),
        refundOn($held, ['amount_minor' => 1])->getStatusCode(),
        captureOn($lapsed)->getStatusCode(),
        expireOn($held)->getStatusCode(),
        captureOn($captured, ['amount_minor' => 999_999])->getStatusCode(),
        refundOn($captured, ['amount_minor' => 1_000, 'currency' => 'EUR'])->getStatusCode(),
    ];

    foreach ($statuses as $status) {
        expect($status)->toBeLessThan(500);
    }
});
