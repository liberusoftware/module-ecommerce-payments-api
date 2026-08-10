<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Payments\Api\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * One structured line per operation, through the host's own logger.
 *
 * No metrics stack, no storage, no dashboard: a deployment that wants counters
 * derives them from these lines, and one that has a log pipeline already does
 * not want a second one shipped inside a route package.
 *
 * First in the group so that it also sees what the host's guard refuses — an
 * operation rejected at authentication is exactly the one an operator wants in
 * the log — and because `Illuminate\Routing\Pipeline` renders a throwable from
 * anything further in as a response, so `$next()` returns the 401, 402, 403,
 * 404, 409, 422, 429 or 503 rather than throwing past this.
 *
 * **What is deliberately absent is the point of this file**, and on a payments
 * module it is sharper than anywhere else in the fleet. Three of the strings
 * moving through these routes come from a provider — a reference, a failure
 * code and whatever a body calls a source — and all three are the kind of value
 * that ends up in a log by accident.
 *
 * So the logged path is the route's *pattern* and never the URL as it arrived,
 * because the URL carries the payment's reference, which this package treats as
 * close enough to a credential that every failed guess at one is answered
 * identically. Writing it into a log stream would hand it to a much wider
 * audience than a payments desk, and would do it for the failures as well as
 * the hits. And nothing from a body is logged at all: a body here names an
 * amount of money, a provider's handle on a movement of it, and the check that
 * admitted the report.
 *
 * The request id is the caller's when they sent one, so a line here joins up
 * with the same request in the host's own logs, and comes back on the response
 * either way so a caller reporting a failure can quote it.
 */
final class LogOperation
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = trim((string) $request->header('X-Request-Id')) ?: (string) Str::uuid();

        $response = $next($request);
        $status = $response->getStatusCode();

        $response->headers->set('X-Request-Id', $requestId);

        Log::channel(config('payments-api.log_channel'))->info('payments.api', [
            'request_id' => $requestId,
            'actor_id' => $request->user()?->getAuthIdentifier(),
            'operation' => Route::currentRouteName(),
            'method' => $request->method(),
            // The pattern, not the path. `machine/payments/{reference}/captures`.
            'route' => Route::current()?->uri(),
            'status' => $status,
            'outcome' => $status < 400 ? 'success' : 'failure',
        ]);

        return $response;
    }
}
