# Domain

Why this package is shaped the way it is. The decisions here are the ones that were
easy to get wrong, written down with the reasoning rather than the conclusion.

The module it presents, `liberusoftware/ecommerce-payments`, has its own
`docs/domain.md` and it is the authority on everything about payments. This file
only covers what a transport over it had to decide.

---

## 1. What this package is, in one line

**It writes down what a provider said, and it can cause nothing else.**

The module records; it does not move money. It owns the state machine, the amounts,
the evidence and the reconciliation, and it never makes a network call — a gateway
is a string it has no opinion about. This package inherits that whole: there is no
SDK here, no HTTP client, no signature scheme and no provider name anywhere in
`src/`. `BoundaryTest` asserts that nothing in the package reaches the network at
all, which is a stronger statement than a list of vendors it does not import and
needs no vendor's name written into this repository to say it.

Ten operations across four grants:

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

**There is no create operation in any group, and that is a decision the module
made rather than an omission here.** `Policies\PaymentPolicy::create()` answers
false permanently: a payment is opened from a `Data\PaymentIntent` the host builds
in-process, before it has talked to anybody, so that a provider which answers
slowly — or not at all — still has a row for a callback to land on. An endpoint
over an ability nobody granted is an endpoint whose authorization answer nobody
chose. There is no update and no delete either, for a stronger reason:
`ecommerce_payments_movements` is the table an accountant reconciles against a
bank, and an operator who needs a correction records another movement.

---

## 2. The webhook, and why there is no ingress route

**This package publishes no endpoint a provider can post to.** The document says
so machine-readably as `x-liberu-ingress`, and a test asserts that no path
contains `webhook` or `callback`.

### The requirement

The module requires `verified_by` on every movement and verifies nothing itself.
So an ingress route here would have to make it *impossible* for an unverified
caller to advance a payment. The obvious shape is a contract this package
publishes, a binding the host provides, and a default binding that refuses
everything. That is a legitimate design and it was the starting point. It is not
what shipped, and the reason is worth stating properly, because "we did not build
it" and "building it would have been worse" are different claims.

### Why it would have been worse

**A provider does not post this package's JSON.** It posts a provider-shaped body,
signed a provider-specific way, with provider-specific event names, retry
semantics and idempotency keys. Nothing here can parse that without becoming the
thing the module spent its whole design refusing to be — and a `--prefer-lowest`
compatibility matrix that starts resolving a payment SDK's release history is a
package nobody can install.

So the only reachable version of that endpoint is one that receives an *already
translated* body. Which means the request path is:

```
provider → host's translator (verifies the signature, maps the event)
         → HTTP → this package → the module's action
```

Look at what the middle hop buys. The host has already verified. The host has
already translated. The host is one in-process call from `Actions\RecordCapture`.
What the hop adds is a second network boundary, a second place authentication has
to be right, and a **publicly routable URL named after webhooks that cannot verify
anything**. A URL that looks like an ingress and is not one is worse than no URL:
it is the thing somebody points a provider at during an incident, at three in the
morning, because the name matched.

The contract-and-default-binding design would have been correct and it would still
have shipped that URL.

### What shipped instead

The **machine group**, which is honest about being a machine credential's surface.
It is authenticated, it is scoped, it addresses payments by their opaque reference,
and it refuses to record anything that does not name a verifier from a list the
deployment wrote down.

**That list ships empty.** `payments-api.verifiers` is `[]` by default, and
`verified_by` is validated with `Rule::in` against it. A deployment that opts the
machine group in and configures no verifier publishes routes that record nothing at
all — every write is a 422 naming the field.

This is the same closed default the contract design would have given, expressed as
configuration rather than as a container binding, and it fails in the same
direction. It is deliberately **not a format check**: a name that merely parses is
exactly the value an integration invents under time pressure, and `stripe-webhook-signature`
is refused unless somebody wrote it down. `tests/Closed` holds the whole property.

The name is not decoration either. It is what makes "which door did this capture
come through" answerable per row, six weeks later, by somebody who was not there.

**What the host writes** is a small controller that verifies its provider's
signature and calls the module's action directly. `docs/adoption.md` §5 carries it.
That controller is provider-specific, which is exactly why it belongs to the host.

---

## 3. Four grants, and why recording is not staff's

The scope for an operation is derived from the audience segment of its route name,
never declared per route — a per-route argument is a per-route opportunity to write
the wrong one, and a scope that does not match the operation it guards is worse
than no scope at all.

### A shopper has no write grant at all

Not a narrow one. **None.** `Scopes::ALL` contains no `payments:customer.write`,
because no route in the customer group would issue one. So there is no credential a
shopper could be over-provisioned with that reaches a movement by accident.

Five things are refused, each by name and each with a test of its own, and each is
refused three times over — no route, no scope, and the module's own policy:

- **Authorising.** A shopper who could record a hold could tell a merchant that
  funds are held which are not.
- **Capturing.** The single most consequential row in the module, and the one an
  order is marked paid from.
- **Voiding.** A merchant's decision about its own exposure.
- **Refunding.** The one write with a grant of its own, which the operator grant
  does not include either.
- **Recording a failure.** It decides whether a payment is finished or merely
  unknown, and one of those two answers stops a merchant retrying.

What a shopper gets is two reads, narrowed to what the host resolved. See §6.

### Recording is a machine's job, not an operator's

Every body in the machine group carries two values that **do not exist on a form**:
the provider's own reference for the movement, and the name of the check that
admitted the report. A member of staff pressing "capture" causes their host to call
a provider; it is the thing that got the answer which records it.

Giving that its own grant means an operator token cannot mint evidence by hand. A
staff credential that could `POST` a capture with a reference of its choosing is a
staff credential that can write a row into an accounting record for money that
never moved.

### And a refund is a different authority again

`payments:refunds.write` is not part of `payments:machine.write` and not part of
the operator grant. The route is registered *with* the machine group — it is the
same kind of caller — but it is **named outside that segment** (`refunds.store`,
not `machine.refunds.store`) precisely so the name-derived rule keeps them apart.

The sibling `ecommerce-returns-api` did exactly this and for exactly this reason,
and it is followed here rather than re-argued. Recording that money arrived and
recording that money left are different-sized mistakes. A deployment that wants one
credential for both now has to say so rather than get it by default.

### What an operator's write grant actually is

One route: marking a lapsed hold expired. It is the **only state change in the
package that carries no provider reference and no verifier**, and that is why it
belongs to an operator rather than to a machine. Every other write here is a report
about something a provider did; a lapsed authorization is not a report at all —
nothing happened, the hold simply stopped existing, and the module works it out
from its own clock.

`Actions\ExpireAuthorization` refuses a hold that has **not** run out, so an
impatient queue cannot release live funds through it. That would be a void, and a
void is a different fact with a different window.

---

## 4. The refusal mapping, and the three pairs that survive it

Exception mapping lives in `Http\Controllers\Controller::callAction()`, **not in
middleware**. `Illuminate\Routing\Pipeline` catches a throwable from the route
itself and renders it through the application's exception handler *before* the
surrounding middleware resumes, so a middleware `try` around `$next($request)`
never fires for anything a controller throws — and an uncaught `RuntimeException`
is then a 500: an alert, a log line and a pager, for a request that was only asking
for something the rules do not allow.

It is not in the host's exception handler either, because the mapping is this
transport's opinion and only this transport's. A queued expiry sweep seeing a
refused transition should fail the job, not answer 409, and a `renderable()`
callback registered from a provider cannot tell the difference.

| Refusal | Status | Why that one |
|---|---|---|
| `PaymentDeclined` | **402** | A provider gave an answer and the answer was no. Permanent. Not 409, because the state is not the problem — the money is. Not 503, because waiting will not help. |
| `PaymentGatewayUnavailable` | **503** + `Retry-After` | A provider gave **no answer at all**. Nothing is known, and the module has moved nothing. |
| `DuplicateProviderReference` | **200** | A redelivered callback. See below. |
| `MissingProviderReference` | 422 | Its opposite. Nothing was sent, and a different body would be accepted. |
| `VoidWindowClosed` | 409 | Money moved; the caller wanted a refund, and the message says so. |
| `RefundWithoutCapture` | 409 | Money never moved; the caller wanted a void, and the message says so. |
| `AuthorizationExpired` | 409 | The clock refuses it, not the body. |
| `IllegalPaymentTransition` | 409 | A move the machine does not have, or a hold still running. |
| `PaymentAmountExceeded` | 422 | Correctable: ask for less and it works. |
| `InvalidMoney` | 422 | A currency the payment is not in, or an amount that is not one. |
| `UnverifiedSource` | 422 | Unreachable through these routes, which validate against the deployment's list first. Mapped so it cannot become a 500 if it ever is. |

### Why the first pair must not be flattened

This is the one that costs money. A single status for both would tell a consumer
that "the payment failed" — and for `unavailable` that is **not known to be true**.
The attempt got no answer and may well have succeeded on the far side, so settling
it abandons a payment the shopper has already been charged for. Two statuses, two
behaviours: 402 says stop and open a new payment; 503 says the payment is exactly
where it was and here is when to try again. A test asserts both the statuses and
the fact that the transient one moved nothing.

`Retry-After` carries the module's own cool-off rather than a number invented here.
Left unset by the caller, a payment is immediately retryable — the honest default
for a module that cannot see the gateway.

### Why a duplicate is a success

`DuplicateProviderReference` is the redelivered-callback case, and it is answered
**200** — the only refusal in the table published as a success.

The reasoning is about what a provider does next rather than about what is true.
Providers redeliver, sometimes for days, and they stop when they get a 2xx.
Answering 409 means every already-handled capture is retried until the provider
gives up, plus a queue of pages for movements that were recorded correctly the
first time. A duplicate here is a *handled* duplicate: the movement exists, it was
recorded with that exact provider reference, and nothing needed doing. The module's
unique index on `(payment, kind, reference)` is what guarantees it — two concurrent
deliveries both pass the check before either inserts, and the loser lands here.

The body is not a bare acknowledgement. `duplicate` is `true` so an integration can
tell a replay from a first delivery without parsing a sentence, and `data` is the
payment as it now stands — re-read after the refusal — so a caller that lost a race
sees the winner's work. The success it shadows is a 201, so the two are also
distinguishable by status alone.

---

## 5. No card number, anywhere

**No request schema in this package binds a card number.** Not to validate one, not
to truncate one, not to reject one helpfully.

A surface that accepts a primary account number in order to refuse it has already
put it in a request body, already had it pass through a validator, and already had
it available to anything that logs — and it has dragged the host into PCI scope on
the way. Tokenisation happens between a client and a provider. What reaches a
server is a token.

`CardDataTest` asserts it in the strongest form available: not "no forbidden name
is bound" but **"exactly these fourteen names are bound, and nothing else"**, with
the list extracted from the validation rules themselves rather than written down
twice. A field cannot be added anywhere in the package without that test failing.

The other half is a runtime test: a caller that sends one regardless is neither
refused with a message quoting it back nor accepted with it stored. It is simply
not a thing this package knows about — the request succeeds or fails entirely on
its own merits, and the value appears in no response and in no log line.

The module is the deeper defence. Its instruments table has no `text`, `json` or
`blob` column at all, `last_four` is `char(4)`, and a whole card number is refused
rather than truncated with an exception that deliberately does not echo it back.

**There is no stored-instrument endpoint here, and that is a boundary decision
rather than a security one.** A shopper choosing among their own saved tenders is a
reasonable thing for an API to offer, and the module publishes no instrument query
and no instrument read model — only the display string that hangs off a payment. An
adapter that reached into `Models\PaymentInstrument` to build one would be reaching
past the boundary into the module's rows, which is the thing an `-api` package is
specifically forbidden from doing. The host's own account page holds those rows.
What a shopper does see is which instrument each of their payments went through.

---

## 6. Whose payments these are, and how a miss is answered

Both facts about a shopper — which customer, which order — arrive on request
attributes the deployment's own middleware sets, and **neither is ever read from a
body or a query string**. A caller that could state its own `customer_id` would be
reading somebody else's payments; one that could state its own `order_id` would be
reading somebody else's order.

**Unresolved means refused, never unfiltered.** A deployment that wires the shopper
group and resolves nothing publishes a surface that answers 403 to everything,
rather than one that lists the payments belonging to nobody. A guard that treats an
absent value as "no filter" is a guard pointing the wrong way, and here the rows it
would hand back are payments. The ownership comparison downstream is a bound one
for the same reason: a payment whose `customer_id` is null must never match a
caller the host resolved nothing for, and `null === null` is how that leak gets
shipped as a tautology.

**Every failed lookup answers identically**, byte for byte: a reference that names
no payment, one that names another shopper's, one that names another business's.
The reference is `PAY-` and sixteen hex characters from the CSPRNG, it is never
chosen by a client, and it is close enough to a credential to be treated as one. A
differing answer would turn it into an oracle — walk the space, keep the hits. The
rate limiter is the other half of that control: identical answers make guessing
uninformative, and the limiter is what makes it slow. They only work together.

A refusal of a *named ability* on a payment the actor can already see is still a
403, because that one is about the credential and confirms nothing about the
reference.

---

## 7. What travels, and what does not

**Money is an object, always.** `{"minor": 1999, "currency": "GBP", "exponent": 2,
"decimal": "19.99"}`, with `decimal` a **string**, because a JSON number `19.99` is
a float the moment it is parsed on the far side of the wire. A test walks the whole
OpenAPI document and asserts there is no floating point value anywhere in it,
examples included — an example carrying one teaches every client written from the
document to build the bug the schema exists to avoid.

An amount may be sent as minor units **or** as a decimal string. A caller holding
`"19.99"` off an invoice should not have to multiply it, because multiplying is
where the money goes wrong: `19.99 * 100` cast to an integer is `1998`. The
conversion is the module's own string arithmetic and constructs no float. A body
carrying both is refused rather than resolved by precedence — a caller that has not
decided which number it means is how the wrong amount gets taken.

**Five sums travel and not one is computed here.** `authorized`, `captured`,
`refunded`, `settled` and `capturable` are all the module's, derived from the
movement rows every time. A transport that subtracted refunds from captures itself
would be a second implementation of the arithmetic, and the day it disagreed it
would be the one somebody's report was cut from.

**No row id appears in any projection.** The reference is the public handle, and
publishing an incrementing id would hand back the enumeration it exists to avoid. A
movement has no public handle at all — it is identified by the provider's
reference, which is the string a settlement file is indexed by.

**Three strings here come from a provider**, and all three are the kind of value
that ends up in a log by accident: a reference, a failure code, and whatever a body
calls a source. So:

- The provider's own **sentence has no field on this API at all.** The module keeps
  a `failure_message` column for a human with a database console, and this surface
  will not fill it. The `code` is a slug because it is copied onto an event and
  grouped by, and one that will not parse is refused rather than treated as absent.
- `source` is a slug and `source_reference` admits no whitespace, which is what
  stops either becoming the free-text box the rest of the package refuses.
- `LogOperation` writes the route's **pattern** and never the URL, because the URL
  carries the reference — and nothing from a body at all.

**The shopper's projection carries nothing about a failure.** That is a decision, not
an omission. "The card was declined" and "the gateway did not answer" are different
facts to an operator and the same apology to a shopper, and the second is the one
where money may already have moved. A self-service page that named which it was
would be telling somebody something the merchant has not finished finding out.

---

## 8. Where the refund identifier points

A returns module in this fleet records a refund as an amount and a reference and
explicitly does not take the money, "because the money belongs to whoever owns the
tender". The payments module is that owner. **Both must not be authoritative for
the same refund**, so they are authoritative for different halves: the return holds
the merchant's *decision*, and payments holds the *movement*.

**The identifier points from the movement to the decision**, which is the module's
choice and not this package's. A refund recorded here carries `source` (a short
slug — `return`, `chargeback`, `goodwill`) and `source_reference` (whatever that
system calls the row). The movement is the later fact and can name the earlier one
at the moment it is written; pointing the other way means back-filling the decision
once the money moves, and a pointer that must be back-filled is one that gets
forgotten the first time a provider is slow.

Neither string is interpreted, here or in the module. This package exposes both as
optional fields on the capture and refund bodies and does nothing else with them.
The host writes the listener that joins the two; `docs/adoption.md` §6 carries it.

---

## 9. Boundary

**This package imports nothing but the module it presents.** It requires no sibling
`liberusoftware/ecommerce-*` package, and `src/` names no commerce namespace but
`Payments` — asserted as a *set*, so a sibling appearing in so much as a docblock
fails the build. That assertion is written as a general property rather than as a
list of forbidden names, because the fleet's own check is a text grep and a test
that spells out a forbidden token puts that token in the repository in order to
look for it.

**Nothing in `src/` reaches into the module's storage namespace.** The boundary
suite greps for it, and the reason is sound: a transport coupled to somebody else's
rows breaks the day a column is renamed, and a read model is the thing whose shape
the module promised to keep. Every import is from `Actions`, `Data`, `Enums`,
`Exceptions`, `Queries` or `Support`, and a test asserts that as a property of
every import in the package. The one place a model class name appears at all is a
string constant, for the class-level `viewAny` check that Laravel's gate needs a
name for.

**Nothing here registers a listener**, because subscribing to another module's
event is an import. The host is the only party entitled to know that two modules
exist.

The whole suite runs with **no gateway package installed and no HTTP faked, because
there is nothing to fake**, and over order, checkout-session and tender identifiers
that nothing in the database has heard of.
