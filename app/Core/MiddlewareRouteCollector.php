<?php

declare(strict_types=1);

namespace Spora\Core;

use FastRoute\RouteCollector;

/**
 * Extended RouteCollector that captures a 4th middleware argument per route.
 */
final class MiddlewareRouteCollector extends RouteCollector implements RouteCollectorInterface
{
    public function addRoute($httpMethod, $route, $handler, array $middleware = []): void
    {
        parent::addRoute($httpMethod, $route, ['handler' => $handler, 'middleware' => $middleware]);
    }

    public function get($route, $handler, array $middleware = []): void
    {
        $this->addRoute('GET', $route, $handler, $middleware);
    }

    public function post($route, $handler, array $middleware = []): void
    {
        $this->addRoute('POST', $route, $handler, $middleware);
    }

    public function isSpecMode(): bool
    {
        return false;
    }
}
