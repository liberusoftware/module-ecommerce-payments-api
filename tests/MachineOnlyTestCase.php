<?php

namespace Liberu\Ecommerce\Payments\Api\Tests;

/**
 * The machine group, opted in by a deployment that wrote down no verifier.
 *
 * **The closed default, proved rather than described.** The module refuses a
 * movement that does not name the check which admitted it, and this package
 * refuses to let a caller invent that name: `verified_by` is validated against
 * `payments-api.verifiers`, which ships empty. So this composition — routes
 * registered, credentials good, scopes correct, nothing configured — records
 * nothing at all.
 *
 * That is the direction a mistake in a webhook path has to fail in. A default
 * that accepted any string would be a guard opening on a bad input, which is
 * the shape of every silent failure this fleet has paid for.
 *
 * Not `final`: Pest subclasses the case it binds to a directory.
 */
class MachineOnlyTestCase extends TestCase
{
    /** @return list<string> */
    protected function enabledGroups(): array
    {
        return ['staff', 'machine'];
    }

    /** @return list<string> */
    protected function verifiers(): array
    {
        return [];
    }
}
