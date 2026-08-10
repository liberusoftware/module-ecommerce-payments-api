# Adoption

What a host has to do to use this package, in the order it has to do it.

---

## 1. Install it, and tell Composer where the module lives

Neither package is on Packagist yet, and **Composer honours `repositories` only
from the root manifest**. This package declares a VCS entry for the module it
presents, which works for its own CI — because it is root there — and does
nothing at all for you. So your application's `composer.json` needs both:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/liberusoftware/module-ecommerce-payments" },
    { "type": "vcs", "url": "https://github.com/liberusoftware/module-ecommerce-payments-api" }
]
```

```bash
composer require liberusoftware/ecommerce-payments-api:^0.1
```

Remove both entries once the packages are published.

## 2. Enable the modules

Neither package ships `extra.laravel.providers`, so installing them boots
nothing. The host's `ModuleManagerServiceProvider` globs `config('modules.paths')`
for `*/module.json` and registers only what is named:

```dotenv
MODULES_ENABLED=ecommerce-payments,ecommerce-payments-api
```

The domain module has to be enabled too. Enabling the API alone gives you a
transport over a module that is not running.

## 3. Publish the config and choose your groups

```bash
php artisan vendor:publish --tag=payments-api-config
```

**Nothing is published until you name a group.** That is deliberate: installing an
API package must not publish an API, and this one writes rows into the table an
accountant reconciles against a bank.

```dotenv
PAYMENTS_API_GROUPS=staff,machine
```

| Group | What it is | Who holds the credential |
|---|---|---|
| `customer` | Two reads, and no write of any kind. | Whoever holds a shopper session. |
| `staff` | The queue, one payment, and marking a lapsed hold expired. | An operator. |
| `machine` | Recording an authorization, a capture, a void, a failure — and, behind a separate scope, a refund. | Your provider adapter, your settlement importer, a console command. |

The safest composition is `staff` alone, with your own adapter calling the
module's actions in-process. Add `machine` when something outside the application
needs to record movements. Add `customer` when a shopper-facing client needs to
read a payment status and your own pages cannot.

## 4. Wire the guards

Each group has its own middleware list, because the callers are different. All
three are empty by default — this package has no opinion on whether you use
Sanctum, Passport or something of your own. **Authentication is still required
with none configured**: every endpoint resolves the actor itself and answers 401
without one. These lists say *which* mechanism, not whether.

```php
// config/payments-api.php
'middleware'         => ['api', 'auth:sanctum'],                    // staff
'machine_middleware' => ['api', 'auth:sanctum'],                    // machine
'customer_middleware' => ['api', 'auth:sanctum', ResolveShopper::class],
```

### Tenancy, and the thing that will surprise you

**The module's policy scopes on `team_id`.** A payment filed under no team is
nobody's, and an actor in no team can see none of them. So whatever you
authenticate — including a machine credential — has to answer `current_team_id`,
or the staff and machine groups will refuse everything with a 403 that looks like
a scope problem and is not.

### The shopper group needs you to say whose payments these are

This package refuses to take either value from the caller. Set them as request
attributes:

```php
final class ResolveShopper
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('payments.customer_id', $request->user()?->customer_id);
        $request->attributes->set('payments.order_id', $request->route('order')?->id);

        return $next($request);
    }
}
```

Resolve nothing and the group answers 403 to everything, which is the safe
direction to fail in. It will never fall back to listing the payments that belong
to nobody.

## 5. Write down your verifiers — **this is the setting that matters**

The module refuses to record a movement that does not name the check which
admitted it, because it verifies nothing itself. This package refuses to let a
caller invent that name.

```dotenv
PAYMENTS_API_VERIFIERS=stripe-webhook-signature,settlement-import,console
```

**The list ships empty and an empty list admits nothing.** A deployment that opts
the machine group in and configures no verifier publishes routes that record
nothing at all — every write is a 422 naming `verified_by`. That is not a bug to
work around; it is the guard, and it fails closed on purpose.

Naming `stripe-webhook-signature` is *your* statement that you checked one before
you called. This package checks nothing. What it insists on is that the statement
is made, and made from a list somebody wrote down deliberately — so that six weeks
later an incident can ask which door every capture came through and get an answer
per row.

### There is no webhook endpoint here, and you have to write one

See `docs/domain.md` §2 for why. The short version: a provider posts a
provider-shaped body signed a provider-specific way, and a package that could
parse it would be a package that names a provider. You own that translation, so
you own the route:

```php
Route::post('webhooks/stripe', function (Request $request, PaymentQuery $payments) {
    // 1. Verify. Your provider's SDK, your secret, your problem — deliberately.
    $event = $this->verifySignature($request);

    // 2. Find the payment. Your metadata carries the module's own reference,
    //    which is what it exists for; never an incrementing id.
    $payment = $payments->byReference($event->metadata['payment_reference']);

    if ($payment === null) {
        return response()->noContent();   // 204: nothing to do, stop redelivering.
    }

    // 3. Record it, naming the check you just performed.
    try {
        (new RecordCapture())->handle(
            payment: $payment,
            amountMinor: $event->amountMinor,
            reference: $event->id,
            verifiedBy: 'stripe-webhook-signature',
        );
    } catch (DuplicateProviderReference) {
        // A redelivery. Already done. Answer 2xx or it will keep coming.
    }

    return response()->noContent();
})->withoutMiddleware(VerifyCsrfToken::class);
```

Answer a duplicate with a 2xx. Providers redeliver until they get one.

## 6. Subscribe the events you care about

Nothing in either package subscribes to another module's event — the host is the
only party entitled to know that two modules exist.

### Settling a checkout tender

A checkout module records a tender at `pending` with a server-computed amount and
says in its own documentation that only your server-side confirmation can settle
it. A capture here is that confirmation:

```php
Event::listen(MovementRecorded::class, function (MovementRecorded $event): void {
    if ($event->movement->kind !== MovementKind::Capture || $event->payment->tenderId === null) {
        return;
    }

    // Your call into whatever owns tenders. A tender id is a number.
    app(SettleTender::class)->handle($event->payment->tenderId, $event->movement->amountMinor);
});
```

### Joining a refund back to the decision that caused it

The returns module holds the merchant's decision; this one holds the movement, and
the identifier points from the movement to the decision. Send both fields when you
record the refund:

```json
{ "amount_minor": 1999, "provider_reference": "re_3PxQ", "verified_by": "console",
  "source": "return", "source_reference": "17402" }
```

`PaymentQuery::movementsForSource('return', '17402')` then answers "how much
actually went back", in the module that owns the money, while the returns module
keeps its own total of what it agreed. Two answers to two different questions,
which is the point.

### Marking an order paid

An orders module in this fleet refused every `payment_*` column, on the grounds
that they are not an order's facts. So an order **asks**:

```php
app(PaymentQuery::class)->isOrderPaid($orderId, $expectedMinor);
```

The expected amount is an argument because this module holds no order totals and
refuses to hold a copy. A non-positive expectation answers **false**.

## 7. Rate limiting

A per-actor, per-minute limiter is registered under `payments-api` — but only if
nothing else has claimed that name, so a deployment with an opinion registers its
own `RateLimiter::for('payments-api', …)` and this one steps aside.

**Treat the default as a security control rather than a capacity one.** Identical
answers to a bad reference make guessing uninformative; the limiter is what makes
it slow. Lower it before you raise it. If you record captures at volume through
the machine group, register your own limiter for that traffic rather than raising
the shared one — the read surface should keep the tighter number.

## 8. What the host has to delete

The module replaces existing application code. None of it is deleted for you.

| Delete | Why |
|---|---|
| `app/Interfaces/PaymentGatewayInterface.php` | `float $amount` for money, and an untyped `array` in and out. This fleet is integer minor units everywhere. |
| `app/Factories/PaymentGatewayFactory.php`, `app/Services/PaymentGatewayService.php`, `app/Services/PaymentGateways/*` | Provider SDK code. It is the host's — keep it, but move it out of anything a module can see, and point it at the module's actions. |
| `app/Models/PaymentMethod.php` and its migration | `details` is an untyped `text` blob on a table about payment instruments. Nothing put a card number in it on purpose; nothing stopped one either, and every backup and staging refresh inherited the scope. The module's instruments table has no text column at all. |
| `app/Models/Refund.php` and its migration | `amount` cast `decimal:2`, and `restock_items` — an inventory decision living on a payment row, which belongs to a returns inspection. |
| `database/migrations/*_add_transaction_id_to_orders_table.php` | A provider reference denormalised onto `orders`. A payment has as many references as it has captures and refunds; one column holds the first and is then wrong. |

**`processSubscription()` has no home here and will not get one.** Taking a
payment and billing somebody every month are different capabilities: a
subscription has a plan, a cadence, a dunning policy, a proration rule and a
cancellation window, none of which this module has an opinion about. Recurring
Orders is a separate module. A recurring charge, when it arrives, opens an
ordinary payment per cycle — which is what it is.

The module invents all four of its tables, so all four carry the
`ecommerce_payments_` prefix and none collides with anything you already have.
There is no `Schema::hasTable()` guard to worry about and no bare name kept.

## 9. Serving two versions at once

Routes are registered under `{prefix}/{version}` and named
`payments.api.{version}.*`, so publish the config twice over rather than renaming
anybody's routes. The scope rule matches on the audience segment rather than on
position, so a version segment containing a dot does not shift the answer.

## 10. The OpenAPI document

`resources/openapi/payments.json` is a **fragment**, not a whole document: merge
it into whatever else you serve. It is held against the registered routes by a
test in this package, in both directions, so it cannot quietly go stale — and the
scope each operation advertises is asserted to be the one the middleware enforces.
