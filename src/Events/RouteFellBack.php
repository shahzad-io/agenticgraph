<?php

declare(strict_types=1);

namespace Shahzad\AgenticGraph\Events;

/**
 * Dispatched when a router's default route is taken instead of its decision. PrismRouter: the reply had no route key
 * (missing_route_key), named an unknown route (invalid_route), or every attempt failed (routing_failed). Any router:
 * it returned an empty route (empty_route) or a node the graph does not have (unknown_route).
 */
final class RouteFellBack
{
    /** The last attempt's error message for routing_failed; null otherwise. Invalid UTF-8 bytes are replaced. */
    public readonly ?string $error;

    public function __construct(
        public readonly string $router,
        public readonly string $route,
        public readonly string $reason,
        ?string $error = null,
    ) {
        $this->error = $error === null ? null : mb_scrub($error, 'UTF-8');
    }
}
