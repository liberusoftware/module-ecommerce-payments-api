# Ecommerce Payments API

Optional HTTP presentation for the [Payments](https://github.com/liberusoftware/module-ecommerce-payments)
module.

**The module records what a provider said about money; it does not move any.** It
owns the state machine, the amounts, the evidence and the reconciliation, and it
never makes a network call — a gateway is a string it has no opinion about. This
package inherits that whole. There is no SDK here, no HTTP client, no signature
scheme and no provider name anywhere in `src/`.

Ten operations across four grants, and none of them opens a payment.

```bash
composer require liberusoftware/ecommerce-payments-api:^0.1
```

Installing it publishes nothing. See [docs/adoption.md](docs/adoption.md).

---

## What it does

| Operation | Route | Grant |
|---|---|---|
| The payments on my order | `GET /payments` | `payments:customer.read` |
| One of my payments | `GET /payments/{reference}` | `payments:customer.read` |
| The queue | `GET /staff/payments` | `payments:staff.read` |
| One payment, in full | `GET /staff/payments/{reference}` | `payments:staff.read` |
| Mark a lapsed hold expired | `POST /staff/payments/{reference}/expiry` | `payments:staff.write` |
| Record a hold | `POST /machine/payments/{reference}/authorizations` | `payments:machine.write` |
| Record a capture | `POST /machine/payments/{reference}/captures` | `payments:machine.write` |
| Record a void | `POST /machine/payments/{reference}/voids` | `payments:machine.write` |
| Record a failure | `POST /machine/payments/{reference}/failures` | `payments:machine.write` |
| Record a refund | `POST /machine/payments/{reference}/refunds` | **`payments:refunds.write`** |

---

## The five things worth knowing before you read the code

### A shopper can cause nothing

Not "each write is carefully authorised" — **there is no write**. `Scopes::ALL`
contains no `payments:customer.write`, because no route in the customer group
would issue one, so there is no credential a shopper could be over-provisioned
with that reaches a movement.

Authorising, capturing, voiding, refunding and recording a failure are each
refused by name, with a test apiece, and each is refused three times over: no
route, no scope, and the module's own policy.

### There is no endpoint a provider can post to, and that is the interesting bit

A provider posts a provider-shaped body signed a provider-specific way. A package
that could parse that would be a package that names a provider — and could not be
installed by a host using a different one. So the only reachable version of that
endpoint is one receiving an *already translated* body, from a host that has
already verified the signature and is one in-process call from the module's own
action. What the extra hop would add is a publicly routable URL, named after
webhooks, that cannot verify anything.

What ships instead is the **machine group**: authenticated, scoped, and refusing
to record anything that does not name a verifier from a list the deployment wrote
down. **That list ships empty**, so a group opted in with nothing configured
records nothing at all. A guard that opened on an unconfigured input would be
pointing the wrong way. Full reasoning in [docs/domain.md](docs/domain.md) §2, and
the webhook controller you write instead is in
[docs/adoption.md](docs/adoption.md) §5.

### Recording is a machine's job, and a refund is a third authority

Every machine body carries two values that do not exist on a form: the provider's
own reference for the movement, and the name of the check that admitted the
report. A staff credential that could post a capture with a reference of its
choosing could write a row into an accounting record for money that never moved.

And `payments:refunds.write` is not part of the machine grant either. Recording
that money arrived and recording that money left are different-sized mistakes.

### Three pairs of opposite refusals, and none of them flattened

| Permanent | Transient / opposite |
|---|---|
| `PaymentDeclined` — **402**, terminal | `PaymentGatewayUnavailable` — **503** + `Retry-After`, **and the payment has not moved** |
| `VoidWindowClosed` — 409, "use a refund" | `RefundWithoutCapture` — 409, "use a void" |
| `MissingProviderReference` — 422 | `DuplicateProviderReference` — **200**, a redelivered callback |

The first pair is the one that costs money. A single status would say "the payment
failed", and for a gateway that gave no answer that is **not known to be true** —
the attempt may well have succeeded on the far side, so settling it abandons a
payment the shopper has already been charged for.

The duplicate is a 200 because providers redeliver until they get a 2xx.
`duplicate` is `true` in the body so an integration can tell a replay from a first
delivery without parsing a sentence.

The mapping lives in the base controller's `callAction()`, **not middleware**:
`Illuminate\Routing\Pipeline` renders a route's throwable through the application
handler before the surrounding middleware resumes, so a middleware mapper never
sees it and every refusal becomes a 500.

### No request schema binds a card number

Not to validate one, not to truncate one, not to reject one helpfully. A surface
that accepts a PAN in order to refuse it has already logged it and dragged the
host into PCI scope.

`CardDataTest` asserts it in the strongest form available: **exactly fourteen field
names are bound and nothing else**, with the list extracted from the validation
rules themselves rather than written down twice. Plus a runtime test that a card
number sent anyway is neither read, echoed nor logged.

---

## Money

```json
{ "minor": 1999, "currency": "GBP", "exponent": 2, "decimal": "19.99" }
```

`decimal` is a **string**, because a JSON number `19.99` is a float the moment it
is parsed on the far side of the wire. A test walks the whole OpenAPI document and
asserts there is no floating point value anywhere in it, examples included.

An amount may be sent as `amount_minor` or as `amount_decimal`, and never both: a
caller holding `"19.99"` off an invoice should not have to multiply it, because
`19.99 * 100` cast to an integer is `1998`. The conversion is the module's own
string arithmetic and constructs no float.

All five sums — authorized, captured, refunded, settled, capturable — are the
module's, derived from the movement rows every time. Nothing is computed here.

---

## Identifiers

Every URL carries the payment's `reference`: `PAY-` and sixteen hex characters
from the CSPRNG, never chosen by a client. No row id appears in any projection.

**Every failed lookup answers identically**, byte for byte — no such payment,
somebody else's, another business's. A differing answer would turn a guess into an
oracle. The rate limiter is the other half of that control, and the two only work
together.

---

## Configuration

Everything is off until you say otherwise.

```dotenv
PAYMENTS_API_GROUPS=staff,machine
PAYMENTS_API_VERIFIERS=stripe-webhook-signature,settlement-import
```

`payments-api.groups` is empty in the shipped config: installing an API package
must not publish an API. `payments-api.verifiers` is empty too, and that is the
setting the whole machine surface rests on.

Per-group middleware, a per-actor rate limiter that steps aside if you have
registered your own, pagination bounds, and a log channel. The config file
explains each one where it lives.

---

## Documentation

- [docs/domain.md](docs/domain.md) — every decision and its reasoning: the webhook
  answer, the four grants, the refusal mapping, the card-number rule, the boundary.
- [docs/adoption.md](docs/adoption.md) — installing it, wiring the guards, the
  webhook controller you write, the listeners, and what the host has to delete.
- [docs/runbook.md](docs/runbook.md) — what each status is telling you, the queue
  worth watching, and the symptoms with their causes.
- `resources/openapi/payments.json` — an OpenAPI 3.1 fragment, held against the
  registered routes by the suite in both directions.

## Licence

MIT. See [LICENSE.md](LICENSE.md).
