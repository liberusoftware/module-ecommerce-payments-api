<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Payments\Api\Http;

use Illuminate\Http\Request;

/**
 * Whose payments these are, as the host resolved it.
 *
 * Both values arrive on request attributes that the deployment's own middleware
 * sets, and **neither is ever read from a body or a query string.** That is the
 * whole of this file's job and the reason it exists as a type rather than as
 * two `data_get` calls at two call sites.
 *
 * A caller that could state its own `customer_id` would be reading somebody
 * else's payments, and one that could state its own `order_id` would be reading
 * somebody else's order. Neither is a thing a shopper is entitled to assert,
 * and the module cannot tell the difference — it holds a `customer_id` as a
 * plain indexed column with no foreign key and no opinion about who the host
 * thinks is logged in.
 *
 * **Unresolved means refused, never unfiltered.** A deployment that wires the
 * shopper group and resolves nothing publishes a surface that answers 403 to
 * everything, rather than one that lists every payment belonging to nobody. A
 * guard that treats an absent value as "no filter" is a guard pointing the
 * wrong way, and on this module the rows it would hand back are payments.
 *
 * The comparison downstream is a bound one for the same reason: a payment whose
 * `customer_id` is null must never match a caller the host resolved nothing
 * for, and `null === null` is how that leak gets written as a tautology.
 */
final readonly class Shopper
{
    public function __construct(
        public ?int $customerId,
        public ?int $orderId,
    ) {}

    public static function forRequest(Request $request): self
    {
        return new self(
            self::attribute($request, 'payments.customer_id'),
            self::attribute($request, 'payments.order_id'),
        );
    }

    /** Whether the host resolved a shopper at all. Nothing is answered without one. */
    public function isKnown(): bool
    {
        return $this->customerId !== null;
    }

    /** Whether the host also resolved which order is being asked about. */
    public function hasOrder(): bool
    {
        return $this->orderId !== null;
    }

    /**
     * One resolved identifier, or null.
     *
     * A value that will not parse as a positive integer is **null**, which this
     * surface treats as unresolved and therefore refuses. It is not coerced to
     * zero: a zero would be a filter matching nothing on a good day and matching
     * every orphan row on a bad one, and neither is an answer anybody chose.
     */
    private static function attribute(Request $request, string $key): ?int
    {
        $value = $request->attributes->get($key);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
