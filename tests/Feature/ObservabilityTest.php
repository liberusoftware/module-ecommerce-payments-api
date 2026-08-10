<?php

/*
 * One structured line per operation, and what is deliberately not in it.
 *
 * The payment's reference is the handle everything here is reached by, and this
 * package answers every failed guess at one identically so that guessing learns
 * nothing. Writing the reference into a log stream would undo that from the
 * other end: a log aggregator's readers are a much wider audience than a
 * payments desk, and the line is written for the failures as well as the hits.
 */

it('writes one line per operation, with the route pattern rather than the URL', function () {
    $payment = aPayment();

    $lines = loggedDuring(fn () => readStaffResponse($payment->reference)->assertOk());

    expect($lines)->toHaveCount(1);

    expect($lines[0])->toHaveKeys(['request_id', 'actor_id', 'operation', 'method', 'route', 'status', 'outcome'])
        ->and($lines[0]['operation'])->toBe('payments.api.v1.staff.payments.show')
        ->and($lines[0]['route'])->toBe('api/v1/staff/payments/{reference}')
        ->and($lines[0]['status'])->toBe(200)
        ->and($lines[0]['outcome'])->toBe('success');
});

it('never writes a payment reference, on a hit or on a miss', function () {
    $payment = aPayment();

    $lines = loggedDuring(function () use ($payment): void {
        readStaffResponse($payment->reference)->assertOk();
        readStaffResponse('PAY-000000000000000A')->assertNotFound();
    });

    expect($lines)->toHaveCount(2);

    foreach ($lines as $line) {
        expect((string) json_encode($line))->not->toContain($payment->reference)
            ->and((string) json_encode($line))->not->toContain('PAY-');
    }
});

it('never writes anything from a body: not an amount, not a provider reference, not a verifier', function () {
    /*
     * Three of the strings moving through these routes come from a provider,
     * and all three are the kind of value that ends up in a log by accident. On
     * this module that is sharper than anywhere else in the fleet, because the
     * fourth thing in a body is an amount of money.
     */
    $payment = anAuthorizedPayment();

    $lines = loggedDuring(function () use ($payment): void {
        captureOn($payment, ['amount_minor' => 7_531, 'provider_reference' => 'ch-3PxQ2r'])->assertCreated();
    });

    foreach ($lines as $line) {
        $encoded = (string) json_encode($line);

        expect($encoded)->not->toContain('ch-3PxQ2r')
            ->and($encoded)->not->toContain('7531')
            ->and($encoded)->not->toContain(VERIFIER)
            ->and($encoded)->not->toContain('amount');
    }
});

it('records a refusal as a failure, so the interesting requests are the findable ones', function () {
    $payment = aCapturedPayment();

    $lines = loggedDuring(fn () => voidOn($payment)->assertStatus(409));

    expect($lines[0]['status'])->toBe(409)
        ->and($lines[0]['outcome'])->toBe('failure');
});

it('records the two failure statuses distinctly, because an operator triages them differently', function () {
    // A 402 is somebody to stop retrying; a 503 is a gateway to go and look at.
    // Answering both with one status would make the log the place where that
    // distinction was lost.
    $declined = aPayment();
    $silent = anAuthorizedPayment();

    failOn($declined, ['kind' => 'declined', 'code' => 'lost-card'])->assertOk();
    failOn($silent, ['kind' => 'unavailable', 'code' => 'no-answer', 'retry_after_seconds' => 120])->assertOk();

    $lines = loggedDuring(function () use ($declined, $silent): void {
        captureOn($declined)->assertStatus(402);
        captureOn($silent)->assertStatus(503);
    });

    expect(array_column($lines, 'status'))->toBe([402, 503]);
});

it('keeps the caller\'s request id and gives one back when they sent none', function () {
    $payment = aPayment();

    $mine = test()->actingAs(actor())
        ->getJson(api('/staff/payments/'.$payment->reference), ['X-Request-Id' => 'trace-000814']);

    expect($mine->headers->get('X-Request-Id'))->toBe('trace-000814');

    $theirs = readStaffResponse($payment->reference);

    expect($theirs->headers->get('X-Request-Id'))->not->toBeEmpty();
});
