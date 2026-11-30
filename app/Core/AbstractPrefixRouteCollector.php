<?php

declare(strict_types=1);

namespace Spora\Core;

/**
 * Shared `get`/`post`/`addGroup` plumbing for collectors that track a
 * group prefix themselves instead of delegating it to FastRoute.
 *
 * The live {@see MiddlewareRouteCollector} inherits these from FastRoute, so
 * this base serves the decorator and the spec recorder only: each implements
 * `addRoute()` (gate vs record) and inherits the registration syntax plus the
 * prefix stack.
 */
abstract class AbstractPrefixRouteCollector implements RouteCollectorInterface
{
    private string $prefix = '';

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function get(string $route, array $handler, array $middleware = []): void
    {
        $this->addRoute('GET', $route, $handler, $middleware);
    }

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function post(string $route, array $handler, array $middleware = []): void
    {
        $this->addRoute('POST', $route, $handler, $middleware);
    }

    public function addGroup($prefix, callable $callback)
    {
        $previous = $this->prefix;
        $this->prefix .= $prefix;
        try {
            $callback($this);
        } finally {
            $this->prefix = $previous;
        }
    }

    protected function prefix(): string
    {
        return $this->prefix;
    }
}
