<?php

declare(strict_types=1);

namespace Spora\Core;

use Spora\Http\Middleware\ConsoleAccessMiddleware;

/**
 * Wraps a collector and appends the console gate to every non-exempt
 * registration, whatever the registration site.
 *
 * The exempt list is matched on segment boundaries, so a bearer
 * surface (`/api/v1/group-api/...`) stays reachable while a console
 * route that merely starts with the same characters
 * (`/api/v1/global-api-keys`) stays gated. Assets stay reachable for
 * ownership-checked reads, and `/api/v1/portal` is reserved for the
 * Phase 2 customer surface.
 */
final class ConsoleRouteCollector implements RouteCollectorInterface
{
    /**
     * @var list<string>
     */
    private const EXEMPT_PREFIXES = [
        '/api/health',
        '/api/v1/config',
        '/api/v1/auth',
        '/api/v1/assets',
        '/api/v1/public/media',
        '/api/v1/group-api',
        '/api/v1/global-api',
        '/api/v1/agent-api',
        '/api/v1/portal',
    ];

    private string $prefix = '';

    public function __construct(private readonly RouteCollectorInterface $inner) {}

    /**
     * @param string|list<string> $httpMethod
     * @param array{0: string, 1: string} $handler
     * @param list<string> $middleware
     */
    public function addRoute(string|array $httpMethod, string $route, array $handler, array $middleware = []): void
    {
        $route = $this->prefix . $route;

        if (!self::isExempt($route)) {
            $middleware[] = ConsoleAccessMiddleware::class;
        }

        $this->inner->addRoute($httpMethod, $route, $handler, $middleware);
    }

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
        $callback($this);
        $this->prefix = $previous;
    }

    public function isSpecMode(): bool
    {
        return $this->inner->isSpecMode();
    }

    private static function isExempt(string $route): bool
    {
        foreach (self::EXEMPT_PREFIXES as $prefix) {
            if ($route === $prefix || str_starts_with($route, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }
}
