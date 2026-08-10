<?php

namespace Liberu\Ecommerce\Payments\Api\Tests;

use Liberu\Ecommerce\Payments\PaymentsServiceProvider;
use Liberu\PackageTestbench\PackageTestCase;
use Monolog\Handler\NullHandler;

/**
 * Boots the presented module alongside this one.
 *
 * `PackageTestCase` finds sibling providers through `extra.laravel.providers`
 * and through `require-dev` manifests. Neither reaches a module declared in
 * `require`, and by design: a runtime requirement is not a statement that the
 * module should boot. Here it has to — this package is an adapter over that
 * module's actions, queries and policies, and without it there is nothing to
 * adapt.
 *
 * All three route groups are enabled, because the interesting question in
 * almost every test is what an endpoint does rather than whether it exists. The
 * two tests about opt-in bring their own cases.
 *
 * **Nothing that owns an order, a checkout session or a tender is installed and
 * none is required.** Every payment in this suite is opened over identifiers
 * nothing in the database has heard of, which is exactly the shape the boundary
 * rule requires.
 *
 * **No gateway package is installed and no HTTP is faked, because there is
 * nothing to fake.** Every payment here goes through a gateway called
 * `ledger-of-record`, and the module has no opinion about it.
 */
abstract class TestCase extends PackageTestCase
{
    /**
     * The tenant every fixture in this suite is filed under.
     *
     * Nine million and change, and not `1`, on purpose: `TestUser::factory()`
     * hands out small incrementing ids, and a team id that collides with a user
     * id makes an authorization test pass for the wrong reason — a stranger's
     * payment becomes the actor's own and the assertion still goes green.
     */
    public const TEAM_ID = 9000001;

    /** Another business entirely. Same reasoning, one apart. */
    public const OTHER_TEAM_ID = 9000002;

    public const STORE_ID = 9000010;

    /**
     * The names this deployment has written down as verifiers.
     *
     * The shipped default is **empty**, and one test case boots with it that
     * way to prove that a machine group with no verifier configured records
     * nothing at all.
     *
     * @return list<string>
     */
    protected function verifiers(): array
    {
        return ['suite-webhook', 'settlement-import'];
    }

    /** @return list<string> */
    protected function enabledGroups(): array
    {
        return ['customer', 'staff', 'machine'];
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return array_values(array_unique([
            PaymentsServiceProvider::class,
            ...parent::getPackageProviders($app),
        ]));
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('payments-api.groups', $this->enabledGroups());
        $app['config']->set('payments-api.verifiers', $this->verifiers());

        // What a deployment has to write for itself: whose payments these are.
        // This package refuses to take either value from a caller.
        $app['config']->set('payments-api.customer_middleware', [HostResolves::class]);

        // The rate limiter needs a cache, and an in-memory one is the only kind
        // that starts empty for every test.
        $app['config']->set('cache.default', 'array');

        // A null log channel still fires `MessageLogged`, so the observability
        // test sees every line while nothing writes a file into a skeleton
        // application that exists for the length of one test.
        $app['config']->set('logging.default', 'null');
        $app['config']->set('logging.channels.null', ['driver' => 'monolog', 'handler' => NullHandler::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The stand-in for the host's own resolution carries static state, so
        // that a test can say "this deployment resolves nothing" without
        // rebooting the application to re-register middleware.
        HostResolves::reset();
    }
}
