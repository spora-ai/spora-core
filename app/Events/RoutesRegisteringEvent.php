<?php

declare(strict_types=1);

namespace Spora\Events;

use Spora\Core\RouteCollectorInterface;

/**
 * Dispatched per request, after core and App routes are registered,
 * before the router is built. Listeners add routes via
 * {@see routes()}.
 *
 * @example
 * ```php
 * public function onRoutesRegistering(RoutesRegisteringEvent $event): void {
 *     $event->routes()->addRoute('GET', '/api/v1/things', [ThingsController::class, 'index']);
 * }
 * ```
 */
final class RoutesRegisteringEvent
{
    public function __construct(private readonly RouteCollectorInterface $routes) {}

    public function routes(): RouteCollectorInterface
    {
        return $this->routes;
    }
}
