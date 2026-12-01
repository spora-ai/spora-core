<?php

declare(strict_types=1);

namespace Spora\Core;

/**
 * A route registration sink.
 *
 * Implemented by the live FastRoute collector and by the spec collector
 * that records registrations for OpenAPI generation; decorated by
 * {@see ConsoleRouteCollector} so the console gate attaches to the
 * collector rather than to one registration site.
 */
interface RouteCollectorInterface
{
    /**
     * @param string|list<string> $httpMethod one method or several (registers each)
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function addRoute(string|array $httpMethod, string $route, array $handler, array $middleware = []): void;

    public function addGroup($prefix, callable $callback);

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function get(string $route, array $handler, array $middleware = []): void;

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function post(string $route, array $handler, array $middleware = []): void;

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function put(string $route, array $handler, array $middleware = []): void;

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function delete(string $route, array $handler, array $middleware = []): void;

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function patch(string $route, array $handler, array $middleware = []): void;

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function head(string $route, array $handler, array $middleware = []): void;

    /**
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function options(string $route, array $handler, array $middleware = []): void;

    /**
     * Whether registrations are being recorded for spec generation
     * rather than dispatching live traffic.
     */
    public function isSpecMode(): bool;
}
