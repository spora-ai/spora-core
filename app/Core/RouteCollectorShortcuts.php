<?php

declare(strict_types=1);

namespace Spora\Core;

/**
 * The `get`/`post`/`put`/`delete`/`patch`/`head`/`options` shortcuts every
 * {@see RouteCollectorInterface} consumer expects from the FastRoute
 * collector it replaces.
 *
 * Each one registers a single-method route through `addRoute()`, so the
 * console gate and the spec recorder see it like any other registration.
 */
trait RouteCollectorShortcuts
{
    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function get($route, $handler, array $middleware = []): void
    {
        $this->addRoute('GET', $route, $handler, $middleware);
    }

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function post($route, $handler, array $middleware = []): void
    {
        $this->addRoute('POST', $route, $handler, $middleware);
    }

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function put($route, $handler, array $middleware = []): void
    {
        $this->addRoute('PUT', $route, $handler, $middleware);
    }

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function delete($route, $handler, array $middleware = []): void
    {
        $this->addRoute('DELETE', $route, $handler, $middleware);
    }

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function patch($route, $handler, array $middleware = []): void
    {
        $this->addRoute('PATCH', $route, $handler, $middleware);
    }

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function head($route, $handler, array $middleware = []): void
    {
        $this->addRoute('HEAD', $route, $handler, $middleware);
    }

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function options($route, $handler, array $middleware = []): void
    {
        $this->addRoute('OPTIONS', $route, $handler, $middleware);
    }
}
