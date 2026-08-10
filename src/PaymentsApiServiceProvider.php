<?php

namespace Liberu\Ecommerce\Payments\Api;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Liberu\Ecommerce\Payments\Api\Http\Controllers\CustomerController;
use Liberu\Ecommerce\Payments\Api\Http\Controllers\MachineController;
use Liberu\Ecommerce\Payments\Api\Http\Controllers\StaffController;
use Liberu\Ecommerce\Payments\Api\Http\Middleware\EnforceScope;
use Liberu\Ecommerce\Payments\Api\Http\Middleware\LogOperation;

/**
 * Registered by `ModuleManagerServiceProvider` from `module.json`, never by
 * Composer discovery — this package ships no `extra.laravel.providers`, so
 * installing it boots nothing until the deployment names the module in
 * `MODULES_ENABLED`.
 *
 * Enablement is only the first of two decisions. An enabled module still
 * publishes no routes until `payments-api.groups` names some. One of these
 * groups is reachable by whoever holds a shopper session and another writes
 * rows into the table an accountant reconciles against a bank; a package that
 * starts answering for either because Composer ran has made those commitments
 * on the operator's behalf.
 *
 * **There is no ingress route here for a provider to post to, and its absence
 * is the decision this package thought hardest about.** `docs/domain.md` §2
 * carries the reasoning in full. The short version: a provider posts a
 * provider-shaped body signed a provider-specific way, so an endpoint here
 * could only ever be reached by a host-owned translator — and a host that is
 * already translating and already verifying is one in-process call from the
 * module's own action. What this package offers instead is the machine group,
 * which is honest about being a machine credential's surface and refuses to
 * record anything that does not name a verifier the deployment listed.
 *
 * Nothing here subscribes to another module's event and nothing here calls a
 * provider. Either would be an import, and this package has none: it presents
 * exactly one module, and the suite asserts that every commerce namespace it
 * mentions is that one.
 */
class PaymentsApiServiceProvider extends ServiceProvider
{
    /**
     * What a payment reference can look like.
     *
     * The module mints `PAY-` plus sixteen hex characters from the CSPRNG and
     * stores it in a `varchar(32)`; the bound here is the conservative 32 the
     * fleet uses for a public reference. Constraining the segment means a URL
     * carrying anything else is a 404 from the router rather than a query, so a
     * scanner walking the path space never reaches the database.
     */
    private const REFERENCE = '[A-Za-z0-9-]{1,32}';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/payments-api.php', 'payments-api');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/payments-api.php' => config_path('payments-api.php'),
        ], 'payments-api-config');

        /** @var list<string> $groups */
        $groups = (array) config('payments-api.groups', []);

        if ($groups === []) {
            return;
        }

        if (in_array('customer', $groups, true)) {
            $this->group('customer_middleware', $this->customerRoutes(...));
        }

        if (in_array('staff', $groups, true)) {
            $this->group('middleware', $this->staffRoutes(...));
        }

        if (in_array('machine', $groups, true)) {
            $this->group('machine_middleware', $this->machineRoutes(...));
        }
    }

    private function group(string $guard, callable $routes): void
    {
        $version = (string) config('payments-api.version', 'v1');

        Route::prefix(trim((string) config('payments-api.prefix', 'api'), '/').'/'.$version)
            ->middleware($this->middleware($guard))
            ->name('payments.api.'.$version.'.')
            ->group($routes);
    }

    /**
     * What every route in a group runs through, in order.
     *
     * The logger is first so that it also records what the host's guard turns
     * away; the host's own middleware next, because everything after it wants
     * an actor — and, for the shopper group, because that is where the host
     * resolves whose payments these are; the limiter after that, so a refusal
     * is cheap and per-actor; and the scope check last, because narrowing a
     * token is only meaningful once the request is going to be answered at all.
     *
     * @return array<int, mixed>
     */
    private function middleware(string $guard): array
    {
        $limiter = trim((string) config('payments-api.rate_limit.limiter', ''));

        // Only if nothing else has claimed the name. A deployment with an
        // opinion registers its own and this leaves it alone — the alternative
        // is a package overwriting the host's rate limiting because it booted
        // later.
        if ($limiter !== '' && RateLimiter::limiter($limiter) === null) {
            RateLimiter::for($limiter, fn (Request $request): Limit => Limit::perMinute((int) config('payments-api.rate_limit.per_minute', 60))
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }

        return [
            LogOperation::class,
            ...array_values((array) config('payments-api.'.$guard, [])),
            ...($limiter === '' ? [] : ['throttle:'.$limiter]),
            EnforceScope::class,
        ];
    }

    /**
     * The shopper's surface: **two reads, and no write of any kind.**
     *
     * Not "a write that is carefully authorised" — none at all. There is no
     * route in this group that advances a payment, and consequently no
     * `payments:customer.write` scope in the whole package, so there is no
     * credential a shopper could be over-issued that reaches a movement by
     * accident. `Http\Controllers\CustomerController` names each of the five
     * things a shopper cannot cause, and there is a test apiece.
     *
     * Both reads are narrowed to what the host resolved. A shopper who holds
     * a reference for somebody else's payment gets the same answer as one who
     * invented it.
     */
    private function customerRoutes(): void
    {
        Route::get('payments', [CustomerController::class, 'index'])
            ->name('customer.payments.index');

        Route::get('payments/{reference}', [CustomerController::class, 'show'])
            ->name('customer.payments.show')->where('reference', self::REFERENCE);
    }

    /**
     * The operator's surface: **the queue, one payment, and the clock.**
     *
     * There is no `POST /payments` here and there will not be. **A payment
     * cannot be opened over HTTP**, because the module's policy answers false
     * to `create` permanently: a payment is opened from a `Data\PaymentIntent`
     * the host builds, in-process, before it talks to anybody. A blank create
     * form over the wire would mint a payment for money nobody sent, and an
     * endpoint over an ability nobody granted is an endpoint whose
     * authorization answer nobody chose.
     *
     * What is here beyond the two reads is `expiry`, and it is the only state
     * change in the package that carries no provider reference and no verifier.
     * That is exactly why it belongs to an operator rather than to a machine:
     * a lapsed hold is a fact about the module's own clock, not a report from
     * anybody. `Actions\ExpireAuthorization` refuses a hold that has not
     * actually run out, so an impatient queue cannot release live funds through
     * it — that would be a void, and a void is a different fact.
     */
    private function staffRoutes(): void
    {
        Route::get('staff/payments', [StaffController::class, 'index'])
            ->name('staff.payments.index');

        Route::get('staff/payments/{reference}', [StaffController::class, 'show'])
            ->name('staff.payments.show')->where('reference', self::REFERENCE);

        Route::post('staff/payments/{reference}/expiry', [StaffController::class, 'expire'])
            ->name('staff.expiry.store')->where('reference', self::REFERENCE);
    }

    /**
     * The machine's surface: **writing down what a provider said.**
     *
     * One resource per movement, each a `POST` that appends. None of them is a
     * `PUT`, because none replaces anything: the evidence table is append-only,
     * and an operator who needs a correction records another movement.
     *
     * Recording is a machine credential's job rather than an operator's, and
     * the split is not decorative. Every body here carries a **provider's own
     * reference** and the name of the check that admitted it — values that come
     * out of an integration, not off a form. A member of staff pressing a
     * button causes their host to call a provider; it is the thing that got the
     * answer which records it.
     *
     * **The refund route is named outside the `machine` segment on purpose.**
     * Scopes are derived from the route name, so being `refunds.store` rather
     * than `machine.refunds.store` is what makes sending money back a separate
     * grant from recording that it arrived. It is registered with this group
     * because it is the same kind of caller — but it is not the same
     * permission, and a token issued the whole of `payments:machine.write`
     * still cannot reach it.
     */
    private function machineRoutes(): void
    {
        Route::post('machine/payments/{reference}/authorizations', [MachineController::class, 'authorize'])
            ->name('machine.authorizations.store')->where('reference', self::REFERENCE);

        Route::post('machine/payments/{reference}/captures', [MachineController::class, 'capture'])
            ->name('machine.captures.store')->where('reference', self::REFERENCE);

        Route::post('machine/payments/{reference}/voids', [MachineController::class, 'void'])
            ->name('machine.voids.store')->where('reference', self::REFERENCE);

        Route::post('machine/payments/{reference}/failures', [MachineController::class, 'fail'])
            ->name('machine.failures.store')->where('reference', self::REFERENCE);

        Route::post('machine/payments/{reference}/refunds', [MachineController::class, 'refund'])
            ->name('refunds.store')->where('reference', self::REFERENCE);
    }
}
