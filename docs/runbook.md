# Runbook

What goes wrong with this surface, how to tell which thing it is, and what to do.

The module's own runbook covers the payments themselves. This one covers the
transport.

---

## The queue worth watching

**Payments a gateway failed to answer about.** Each of these may have taken money
the merchant does not know about, and this API deliberately cannot see them in a
listing — `PaymentQuery::awaitingRetry()` is scoped to no tenant, so exposing it
would have made this package a second place the tenancy rule is written.

Read it on a schedule, in-process:

```php
app(PaymentQuery::class)->awaitingRetry()->count();
```

Anything above your normal background is a provider having a bad afternoon. Every
row is a payment that is `pending` or `authorized` with a failure recorded and no
successful movement since.

**Holds about to lapse.**

```php
app(PaymentQuery::class)->authorizationsLapsingBefore(now()->addDay())->count();
```

Nothing in either package runs on a timer. What to do about these is your
schedule and your policy; `POST /staff/payments/{reference}/expiry` is how
something that is not your scheduler acts on the answer, and it refuses a hold
that has not actually run out.

---

## Reading the log

One structured line per operation, on the host's own channel:

```json
{"request_id":"…","actor_id":41,"operation":"payments.api.v1.machine.captures.store",
 "method":"POST","route":"api/v1/machine/payments/{reference}/captures",
 "status":201,"outcome":"success"}
```

`route` is the **pattern**, never the URL, because the URL carries the payment's
reference. Nothing from a body is logged either — not an amount, not a provider
reference, not a verifier.

That means **you cannot find a specific payment in these lines, on purpose.** To
trace one, take the `X-Request-Id` from the response (or send your own; it comes
back either way) and join against your own application logs, where you decide what
is safe to write.

### Statuses, and what each one is telling you

| Status | What happened | What to do |
|---|---|---|
| **402** | A provider declined. Permanent — the payment is `failed`. | Nothing here. Stop retrying; a new attempt is a new payment. |
| **503** | A provider gave no answer. **The payment has not moved.** | Retry after the `Retry-After` header. Do not settle anything downstream on the strength of this. |
| **200 with `duplicate: true`** | A redelivered callback. Already recorded. | Nothing. This is the healthy answer to a replay. |
| **409** | The resource refuses it: a lapsed hold, a hold still running, a void after money moved, a refund before it did. The message names the operation you probably wanted. | Read the message. Nothing in the body fixes it. |
| **422** | A different body would be accepted: over-capture, over-refund, a currency the payment is not in, a verifier not on the list. | Read the message and send a different body. |
| **404** | No such payment, somebody else's, or another business's. **All three are identical**, on purpose. | Check the reference. The answer will not tell you which it was. |
| **403** | The credential: a missing scope, an ability the deployment has not granted, or a shopper the host resolved nothing for. | Check the scope named in the message, then the policy, then your resolver middleware. |
| **401** | No actor at all. | Your guard is not running, or the caller sent no credential. Every endpoint resolves the actor itself, so this fires even with `middleware` empty. |
| **429** | The limiter. | Back off. Consider whether the traffic is a client or a scanner. |

**A sustained rise in 503s is a provider incident**, not an application one. A
sustained rise in 402s is a fraud rule or a card scheme change somewhere. They are
different pages, which is the whole reason they are different statuses.

---

## Symptoms

### "Every write returns 422 on `verified_by`"

`payments-api.verifiers` is empty, or the name being sent is not on it. **This is
the guard working**, not a bug. Write the name down:

```dotenv
PAYMENTS_API_VERIFIERS=stripe-webhook-signature,settlement-import,console
```

It is deliberately not a format check. A name that merely parses is exactly the
value an integration invents under time pressure.

### "Everything is 403 and the scopes look right"

The module's policy scopes on `team_id`. Check that the authenticated actor —
including a machine credential — answers `current_team_id`, and that it matches
the payment's team. A payment filed under no team is nobody's, and an actor in no
team can see none of them.

### "The routes are 404 and the module is enabled"

Two decisions, not one. `MODULES_ENABLED` boots the provider;
`payments-api.groups` publishes the routes. An enabled module with no group named
answers nothing, which is the shipped default.

Check both are named, and that the domain module is enabled too:

```bash
php artisan route:list --path=payments
```

### "A provider keeps redelivering the same event"

It is not getting a 2xx. Check that your webhook controller answers 204 or 200
for a `DuplicateProviderReference` rather than letting it become a 500. If you are
posting through the machine group instead, a duplicate is already a 200 — so the
redelivery is coming from something upstream of it.

### "A capture was recorded twice"

It was not. The module's unique index on `(payment, kind, reference)` makes that
impossible, and two concurrent deliveries both passing the check before either
inserts is exactly the case it exists for.

What is possible is a capture recorded twice with **two different provider
references**, which is two real captures as far as the module can tell. Sum the
movements and compare against the settlement file: `Actions\Reconcile` will report
it as `amount_mismatch` or `missing_in_statement`. It will never correct it — a
reconciliation is a comparison, not a correction, and a job that silently adopted a
third party's export could rewrite a month of captures overnight.

### "The totals disagree with what our reports say"

The module stores no totals. Every figure this API publishes is a sum over
`ecommerce_payments_movements`, computed on the read. If a report disagrees, the
report has a cached copy, and the rows are the answer.

### "A shopper says they were charged and the order is not paid"

Look for a 503 in the log around that time. A gateway that gave no answer leaves
the payment exactly where it was, on purpose, because the attempt may well have
succeeded on the far side. That is the case reconciliation exists to catch:
`missing_in_ledger` means money moved and this module never heard.

Do not resolve it by settling the payment. Record the capture with the provider's
own reference from the settlement file, verified by `settlement-import`.

---

## Rotating a scope

The four grants are derived from route names and are not configurable. To narrow
what an integration can do, issue a token with fewer of them:

| Grant | Reaches |
|---|---|
| `payments:customer.read` | Two reads, scoped to a resolved shopper. Nothing else exists for it to reach. |
| `payments:staff.read` | The queue and one payment. |
| `payments:staff.write` | Marking a lapsed hold expired. Nothing else. |
| `payments:machine.write` | Recording a hold, a capture, a void, a failure. **Not a refund.** |
| `payments:refunds.write` | Recording a refund. Nothing else. |

A first-party caller with a session carries no scope list at all and is governed
by the module's policy alone. That is not a hole — the policy decides on every
operation either way, and the scope check is a narrowing rather than a widening.

---

## Deploying a change to the document

`resources/openapi/payments.json` is held against the registered routes by the
suite, in both directions, and the scope each operation advertises is asserted
against the one the middleware enforces. A route added without an operation fails
the build, and so does an operation with no route.

If you fork this package and add an operation, expect to touch three things: the
service provider, the document, and — if the audience is new — `Http\Scopes`.
