<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Route groups
    |--------------------------------------------------------------------------
    |
    | Empty by design. Installing an API package must not publish an API — the
    | deployment decides which operations it is prepared to answer for, and a
    | package over the module that records movements of money should not start
    | answering for any of them because Composer ran.
    |
    | Recognised groups:
    |
    |   customer  reads, and nothing else. A shopper sees the payments on the
    |             order the host resolved for them and reads one back by its
    |             reference. There is no write in this group at all, and so no
    |             `payments:customer.write` scope exists to be over-issued.
    |   staff     the operator's queue: the payments still capable of moving
    |             money in the actor's own team, one of them by reference, and
    |             the one state change a host may make on the strength of its
    |             own clock — marking a lapsed hold expired.
    |   machine   recording what a provider said: an authorization, a capture,
    |             a void, a refund, a failure. Every one of them names the
    |             verifier that admitted it, and that name has to appear in
    |             `verifiers` below.
    |
    | The refund route is registered with the machine group and carries a scope
    | of its own. See `docs/domain.md` §3.
    |
    | None of the three is reachable anonymously.
    |
    */

    'groups' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('PAYMENTS_API_GROUPS', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Verifiers
    |--------------------------------------------------------------------------
    |
    | **The closed default, and the most important setting in this file.**
    |
    | The module refuses to record a movement that does not name the check which
    | admitted it: `verified_by` is a required argument and a `not null` column,
    | because the module verifies nothing itself and so the caller has to state
    | that it did. This package will not let a caller invent that name. Every
    | movement endpoint validates `verified_by` against this list, and the list
    | **ships empty** — so a deployment that opts the machine group in and names
    | no verifier publishes routes that record nothing at all.
    |
    | That is the direction a mistake here has to fail in. A default that
    | accepted any string would be a guard that opens on a bad input, which is
    | the shape of every silent failure this fleet has paid for.
    |
    | A name is a lowercase slug and it should say which door a movement came
    | through, so an incident can ask that question per row:
    |
    |     PAYMENTS_API_VERIFIERS=stripe-webhook-signature,settlement-import,console
    |
    | Nothing here verifies anything. Naming `stripe-webhook-signature` is your
    | integration's statement that it checked one before it called; this package
    | only insists that the statement is made, and made from a list somebody
    | wrote down on purpose.
    |
    */

    'verifiers' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('PAYMENTS_API_VERIFIERS', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Version and prefix
    |--------------------------------------------------------------------------
    |
    | Routes are registered under `{prefix}/{version}` and named
    | `payments.api.{version}.*`, so a host serving two versions at once
    | publishes this file twice over rather than renaming anybody's routes.
    |
    */

    'prefix' => env('PAYMENTS_API_PREFIX', 'api'),

    'version' => env('PAYMENTS_API_VERSION', 'v1'),

    /*
    |--------------------------------------------------------------------------
    | Middleware — staff
    |--------------------------------------------------------------------------
    |
    | Your guard for the operator's surface. Empty by default because this
    | package has no opinion on whether you authenticate with Sanctum, Passport
    | or something of your own. A typical composition sets
    | `['api', 'auth:sanctum']`.
    |
    | Authentication is still required with none configured — every endpoint
    | resolves the actor itself and answers 401 without one. This list is how
    | you say *which* mechanism, not whether.
    |
    */

    'middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Middleware — machine
    |--------------------------------------------------------------------------
    |
    | Its own list, because the caller is a credential rather than a person: the
    | adapter that talks to your provider, the job that imports a settlement
    | file, the console command somebody runs during an incident.
    |
    | **The module's policy scopes on `team_id`, so a machine actor needs a
    | team.** A payment filed under nobody is nobody's, and a credential in no
    | team can see none of them. Whatever you authenticate here has to answer
    | `current_team_id`; `docs/adoption.md` §4 has the composition written out.
    |
    */

    'machine_middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Middleware — customer
    |--------------------------------------------------------------------------
    |
    | Its own list again, because the caller is a shopper with a session or a
    | first-party token.
    |
    | **This is also where the host says whose payments these are.** Both values
    | are read from request attributes your middleware sets, and never from a
    | body or a query string:
    |
    |     $request->attributes->set('payments.customer_id', $request->user()?->id);
    |     $request->attributes->set('payments.order_id', $order->id);
    |
    | A shopper is not entitled to state either. A caller that could send its own
    | `customer_id` would be reading somebody else's payment, and one that could
    | send its own `order_id` would be reading somebody else's order. A
    | deployment that wires this group and resolves neither publishes a surface
    | that answers 403 to everything, which is the safe direction to fail in.
    |
    */

    'customer_middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Rate limiting
    |--------------------------------------------------------------------------
    |
    | `limiter` names the limiter applied to every route group. The package
    | registers a per-actor, per-minute limiter under the default name, but only
    | if nothing else has claimed that name — so a deployment with an opinion
    | registers its own `RateLimiter::for('payments-api', …)` and this one steps
    | aside. Set `limiter` empty to apply none at all.
    |
    | **This limit is a security control here, not a capacity one.** A payment's
    | reference is the handle a support desk takes over a telephone, and every
    | failed read of one is answered identically so that a guess confirms
    | nothing. Identical answers make guessing uninformative; the limiter is what
    | makes it slow.
    |
    | A deployment recording captures at volume through the machine group will
    | outgrow the shared default. Register your own limiter rather than raising
    | this one, so the read surface keeps the tighter number.
    |
    | Responses carry `X-RateLimit-Limit` and `X-RateLimit-Remaining`, and a
    | refusal carries `Retry-After`. Laravel's own throttle middleware does that
    | and nothing here reimplements it.
    |
    */

    'rate_limit' => [

        'limiter' => env('PAYMENTS_API_RATE_LIMITER', 'payments-api'),

        'per_minute' => (int) env('PAYMENTS_API_RATE_LIMIT_PER_MINUTE', 60),

    ],

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    |
    | The operator listing only. `per_page` is a caller-chosen page size and
    | `max_per_page` is the ceiling it is validated against.
    |
    */

    'pagination' => [

        'per_page' => (int) env('PAYMENTS_API_PER_PAGE', 25),

        'max_per_page' => (int) env('PAYMENTS_API_MAX_PER_PAGE', 100),

    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    |
    | One structured line per operation — request id, actor, operation, method,
    | route pattern, status, outcome. Null uses the application's default
    | channel, which is almost always what you want: this is the host's log
    | pipeline, not a second one.
    |
    | **What is deliberately never written is the point.** Not the payment's
    | reference, because it is the handle a support surface takes and every
    | failed guess at one is answered identically — writing it to a log stream
    | would undo that from the other end. Not the provider's reference, which
    | names a movement inside somebody else's ledger. And nothing from a body at
    | all: on this API a body carries an amount of money, a provider handle and
    | a failure code. The logged path is the route's *pattern*,
    | `machine/payments/{reference}/captures`, never the URL as it arrived.
    |
    */

    'log_channel' => env('PAYMENTS_API_LOG_CHANNEL'),

];
