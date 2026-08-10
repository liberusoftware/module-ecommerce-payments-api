<?php

namespace Liberu\Ecommerce\Payments\Api\Tests;

/**
 * A deployment that publishes the operator's surface and nothing else.
 *
 * A plausible composition and a safe one: payments are opened and advanced by
 * the host's own adapter — in-process calls, not HTTP ones — and staff read the
 * queue over the wire. The shopper and machine routes are then not merely
 * denied, they are not registered, so there is no surface to find a hole in.
 *
 * Not `final`: Pest subclasses the case it binds to a directory.
 */
class StaffOnlyTestCase extends TestCase
{
    /** @return list<string> */
    protected function enabledGroups(): array
    {
        return ['staff'];
    }
}
