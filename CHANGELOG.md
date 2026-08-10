# Changelog

All notable changes to `liberusoftware/ecommerce-payments-api` are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
this package adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.1.0] - 2026-08-10

First release. An optional HTTP presentation for the Payments module.

### Added

- **Ten operations across four grants**, opted in per group and publishing nothing
  until a deployment names one.
  - `customer` — the payments on the shopper's resolved order, and one of them by
    reference. Two reads and no write of any kind.
  - `staff` — the queue of payments still capable of moving money, one payment in
    full, and marking a lapsed hold expired.
  - `machine` — recording an authorization, a capture, a void or a failure, plus
    the refund route, which carries a grant of its own.
- **No ingress a provider can post to**, and the reasoning written down in
  `docs/domain.md` §2. What ships instead is a machine surface that refuses to
  record anything not naming a verifier from `payments-api.verifiers` — a list
  that **ships empty**, so a group opted in with nothing configured records
  nothing at all.
- **No create, update or delete operation in any group.** A payment is opened from
  an intent the host builds in-process; the movements table is what an accountant
  reconciles against a bank.
- **Four scopes derived from the route name**, with no `payments:customer.write`
  in existence at all, `payments:machine.write` separate from the operator grant,
  and `payments:refunds.write` separate from both. Enforced with `tokenCan()`.
- **Exception mapping in the base controller's `callAction()`**, not middleware.
  All three of the module's opposite pairs survive it: 402 against 503 with
  `Retry-After`, 409 against 409 with each naming the other operation, and 422
  against a **200** for a redelivered provider reference.
- **A transient failure leaves the payment exactly where it was**, and a test
  asserts both the status and the fact that nothing moved.
- **No request schema binds a card number**, asserted as an exact allow-list of
  the fourteen fields the package reads, plus a runtime test that one sent anyway
  is neither read, echoed nor logged.
- Money as `{"minor", "currency", "exponent", "decimal"}` with `decimal` a string,
  amounts accepted as minor units or as a decimal string converted without a
  float, and a test that no floating point value appears anywhere in the OpenAPI
  document including its examples.
- Opaque references in every URL, and every failed lookup answered identically.
- An OpenAPI 3.1 fragment held against the registered routes in both directions,
  with the advertised scope asserted to be the enforced one and the transition
  table asserted against the module's enumeration.
- Per-group middleware, a per-actor rate limiter that steps aside for a
  host-registered one, pagination bounds, and structured operation logging that
  records the route pattern rather than the URL and nothing from a body.

[0.1.0]: https://github.com/liberusoftware/module-ecommerce-payments-api/releases/tag/0.1.0
