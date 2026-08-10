<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Payments\Api\Tests;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A stand-in for the middleware a deployment writes.
 *
 * The shopper group answers nothing until the host says whose payments these
 * are, and this is the piece a host owns: it reads its own session, decides
 * which customer and which order the request is about, and sets two request
 * attributes. Neither value is ever taken from the caller.
 *
 * The state is static so a test can say "this deployment resolves nothing"
 * without rebooting the application to re-register middleware — the composition
 * that has to answer 403 to everything rather than list the payments belonging
 * to nobody.
 */
class HostResolves
{
    /** The shopper the host has decided this request is about. */
    public const CUSTOMER = 9000050;

    /** Somebody else entirely. */
    public const OTHER_CUSTOMER = 9000051;

    /** An order id nothing in this database has heard of, which is the point. */
    public const ORDER = 9000100;

    public static ?int $customerId = self::CUSTOMER;

    public static ?int $orderId = self::ORDER;

    public static function reset(): void
    {
        self::$customerId = self::CUSTOMER;
        self::$orderId = self::ORDER;
    }

    /** A deployment whose middleware resolves nothing at all. */
    public static function nothing(): void
    {
        self::$customerId = null;
        self::$orderId = null;
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (self::$customerId !== null) {
            $request->attributes->set('payments.customer_id', self::$customerId);
        }

        if (self::$orderId !== null) {
            $request->attributes->set('payments.order_id', self::$orderId);
        }

        return $next($request);
    }
}
