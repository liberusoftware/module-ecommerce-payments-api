<?php

namespace Liberu\Ecommerce\Payments\Api\Tests;

/**
 * A deployment that installed the package and named no group — which is the
 * shape every deployment starts in, because `payments-api.groups` is empty in
 * the shipped config.
 *
 * **It also names no verifier**, which is the other empty default and the more
 * important one. A deployment that later opts the machine group in without
 * writing a verifier down publishes routes that record nothing, and the test in
 * this directory pins both halves of that.
 *
 * Not `final`: Pest subclasses the case it binds to a directory.
 */
class NoGroupsTestCase extends TestCase
{
    /** @return list<string> */
    protected function enabledGroups(): array
    {
        return [];
    }

    /** @return list<string> */
    protected function verifiers(): array
    {
        return [];
    }
}
