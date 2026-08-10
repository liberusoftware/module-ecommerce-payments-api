<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Payments\Api\Http;

/**
 * The scopes this package publishes, and the one rule that assigns them.
 *
 * Derived from the route name rather than declared per route, because a
 * per-route argument is a per-route opportunity to write the wrong one — and a
 * scope that does not match the operation it guards is worse than no scope at
 * all. The rule is the whole of it: the audience segment of the route name
 * decides the grant, and the HTTP method's safety decides read or write.
 *
 * **There are four audiences, and three of the four facts about them are the
 * point.**
 *
 * A shopper has **no write grant at all**. Not a narrow one — none. There is no
 * `payments:customer.write` in this list because there is no route that would
 * issue it, and a scope with nothing behind it is a promise to a token issuer
 * that nothing checks. So there is no credential a shopper could be
 * over-provisioned with that reaches a movement.
 *
 * An operator's write grant covers the module's own clock and nothing else.
 * Recording what a provider said is `machine`, because every one of those
 * bodies carries a provider reference and the name of a check — values that
 * come out of an integration rather than off a form.
 *
 * And sending money back is a fourth grant. A token that may write down that
 * money arrived is not a token that may write down that money left; those are
 * different-sized mistakes, and a deployment that wants one credential for both
 * now has to say so rather than get it by default.
 *
 * Both the middleware that enforces these and the test that checks the OpenAPI
 * document read them here, so a document naming a scope this class does not
 * issue fails the suite rather than a consumer's integration.
 */
final class Scopes
{
    /**
     * Every scope the document is allowed to name.
     *
     * There is no `payments:machine.read`: the machine group publishes no safe
     * method, because reading a payment back is what the operator surface is
     * for. There is no `payments:refunds.read` for the same shape of reason — a
     * refund is read inside the payment it belongs to.
     *
     * @var list<string>
     */
    public const ALL = [
        'payments:customer.read',
        'payments:staff.read',
        'payments:staff.write',
        'payments:machine.write',
        'payments:refunds.write',
    ];

    /**
     * The scope an operation requires, or null when the route is not this
     * package's.
     *
     * Matched on the audience segment rather than on position, so the
     * configurable version segment — which a host may set to anything,
     * including something with a dot in it — cannot shift the answer. None of
     * the four segments appears anywhere else in a route name: the prefix is
     * `payments.api.` and the resource segments are `payments`,
     * `authorizations`, `captures`, `voids`, `failures` and `expiry`.
     */
    public static function forRoute(string $routeName, string $method): ?string
    {
        if (preg_match('/\.(customer|staff|machine|refunds)\./', $routeName, $matches) !== 1) {
            return null;
        }

        $safe = in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true);

        return 'payments:'.$matches[1].'.'.($safe ? 'read' : 'write');
    }
}
