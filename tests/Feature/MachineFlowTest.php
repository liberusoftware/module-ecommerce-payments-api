<?php

/*
 * Writing down what a provider said, end to end.
 *
 * The whole of this suite runs with **no gateway package installed and no HTTP
 * faked, because there is nothing to fake**. Every payment goes through a
 * gateway called `ledger-of-record`, and neither the module nor this package
 * has an opinion about it.
 */

it('records a hold, a capture and a refund, and keeps the arithmetic in the rows', function () {
    $payment = aPayment(10_000);

    $authorized = authorizeOn($payment)->assertCreated()->json('data');

    expect($authorized['status'])->toBe('authorized')
        ->and($authorized['authorized']['minor'])->toBe(10_000)
        ->and($authorized['capturable']['minor'])->toBe(10_000)
        ->and($authorized['authorization_expires_at'])->not->toBeNull();

    $captured = captureOn($payment, ['amount_minor' => 6_000])->assertCreated()->json('data');

    // A partial capture is ordinary. It leaves the payment `captured` with the
    // arithmetic in the movement rows, because progress is not a status.
    expect($captured['status'])->toBe('captured')
        ->and($captured['captured']['minor'])->toBe(6_000)
        ->and($captured['settled']['minor'])->toBe(6_000)
        ->and($captured['capturable']['minor'])->toBe(4_000);

    $refunded = refundOn($payment, ['amount_minor' => 2_500])->assertCreated()->json('data');

    // And a partial refund leaves it `captured` too: `refunded` is reached only
    // when everything captured has gone back.
    expect($refunded['status'])->toBe('captured')
        ->and($refunded['refunded']['minor'])->toBe(2_500)
        ->and($refunded['settled']['minor'])->toBe(3_500);

    expect(array_column($refunded['movements'], 'kind'))->toBe(['authorization', 'capture', 'refund']);
});

it('reaches refunded only when everything captured has gone back', function () {
    $payment = aCapturedPayment(10_000);

    refundOn($payment, ['amount_minor' => 4_000])->assertCreated();

    expect(readStaff($payment->reference)['status'])->toBe('captured');

    $body = refundOn($payment, ['amount_minor' => 6_000])->assertCreated()->json('data');

    expect($body['status'])->toBe('refunded')
        ->and($body['settled']['minor'])->toBe(0);
});

it('records a void, and a void carries the whole hold', function () {
    $payment = anAuthorizedPayment(10_000);

    $body = voidOn($payment)->assertCreated()->json('data');

    expect($body['status'])->toBe('voided');

    $void = collect($body['movements'])->firstWhere('kind', 'void');

    // No amount was sent and none could have been: a void releases the whole
    // hold, which is what a void is. The figure is there so a settlement file's
    // void line has something to match.
    expect($void['amount']['minor'])->toBe(10_000);
});

it('names the verifier on every movement it writes', function () {
    $payment = aCapturedPayment();

    foreach (readStaff($payment->reference)['movements'] as $movement) {
        expect($movement['verified_by'])->toBe(VERIFIER);
    }
});

it('records the provider\'s own reference and never invents one', function () {
    $payment = anAuthorizedPayment();

    captureOn($payment, ['provider_reference' => 'ch_3PxQ2r.settled'])->assertCreated();

    $capture = collect(readStaff($payment->reference)['movements'])->firstWhere('kind', 'capture');

    expect($capture['reference'])->toBe('ch_3PxQ2r.settled');

    // And a body with no reference is refused rather than filled in.
    $another = anAuthorizedPayment();

    captureOn($another, ['provider_reference' => ''])
        ->assertStatus(422)
        ->assertJsonValidationErrors('provider_reference');
});

it('converts a decimal amount without ever building a float', function () {
    /*
     * `19.99 * 100` cast to an integer is `1998`, because `19.99` is not
     * representable in binary floating point and the cast truncates what is
     * left. The module's conversion is string arithmetic — split on the point,
     * pad the fraction to the currency's exponent, concatenate — and it cannot
     * lose a penny because no float is ever constructed.
     */
    expect((int) (19.99 * 100))->toBe(1998);

    $payment = anAuthorizedPayment(1_999);

    $body = captureOn($payment, ['amount_decimal' => '19.99'])
        ->assertCreated()
        ->json('data');

    expect($body['captured']['minor'])->toBe(1999)
        ->and($body['captured']['decimal'])->toBe('19.99')
        // A string, because a JSON number is a float in most parsers.
        ->and($body['captured']['decimal'])->toBeString();
});

it('refuses an amount more precise than its currency rather than rounding it', function () {
    // Rounding needs a rule, and picking one silently on somebody's card is
    // nobody's decision to make quietly.
    $payment = anAuthorizedPayment();

    captureOn($payment, ['amount_decimal' => '19.999'])->assertStatus(422);
});

it('refuses a body that sends an amount both ways, and one that sends neither', function () {
    // A caller that has not decided which number it means; picking one for it
    // is how the wrong amount gets taken.
    $payment = anAuthorizedPayment();

    machine($payment->reference, 'captures', [
        'amount_minor' => 1_999,
        'amount_decimal' => '19.99',
        'provider_reference' => 'ref-both',
        'verified_by' => VERIFIER,
    ])->assertStatus(422)->assertJsonValidationErrors('amount_minor');

    machine($payment->reference, 'captures', [
        'provider_reference' => 'ref-neither',
        'verified_by' => VERIFIER,
    ])->assertStatus(422)->assertJsonValidationErrors('amount_minor');
});

it('publishes money in one shape, with the decimal always a string', function () {
    $payment = aCapturedPayment(10_000, 4_250);

    $money = readStaff($payment->reference)['captured'];

    expect(array_keys($money))->toBe(['minor', 'currency', 'exponent', 'decimal'])
        ->and($money)->toBe(['minor' => 4250, 'currency' => 'GBP', 'exponent' => 2, 'decimal' => '42.50']);
});

it('carries the decision a refund is executing, without interpreting it', function () {
    /*
     * A returns module holds the merchant's decision to refund; this holds the
     * movement. The identifier points from here to there, because the movement
     * is the later fact and can name the earlier one without anything being
     * back-filled — and a pointer that has to be back-filled is one that gets
     * forgotten the first time a provider is slow.
     */
    $payment = aCapturedPayment();

    refundOn($payment, [
        'amount_minor' => 2_000,
        'source' => 'return',
        'source_reference' => GHOST_RETURN,
    ])->assertCreated();

    $refund = collect(readStaff($payment->reference)['movements'])->firstWhere('kind', 'refund');

    expect($refund['source'])->toBe('return')
        ->and($refund['source_reference'])->toBe(GHOST_RETURN);
});

it('refuses a source that is a sentence rather than a slug', function () {
    // A free-text field next to an event logger is where personal details get
    // typed, and this module's own rule is that no such field exists.
    $payment = aCapturedPayment();

    refundOn($payment, ['amount_minor' => 100, 'source' => 'customer said it arrived broken'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('source');
});

it('accepts no free text for a failure, only a slug', function () {
    $payment = aPayment();

    // The provider's own sentence has no field here at all. The code is
    // constrained because it is copied onto an event and grouped by.
    failOn($payment, ['code' => 'Card was declined by the issuing bank'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('code');
});

it('records a provider\'s own moment when it sends one', function () {
    $payment = anAuthorizedPayment();
    $moment = now()->subHours(6)->startOfSecond();

    captureOn($payment, ['occurred_at' => $moment->toIso8601String()])->assertCreated();

    $capture = collect(readStaff($payment->reference)['movements'])->firstWhere('kind', 'capture');

    expect($capture['occurred_at'])->toBe($moment->toImmutable()->format(DATE_ATOM));
});

it('opens no payment over HTTP, so every movement needs one that already exists', function () {
    // The reference space is not walkable either: a reference that names
    // nothing gets the same answer as one that names somebody else's payment.
    machine('PAY-000000000000000A', 'captures', recordBody())->assertNotFound();
});
