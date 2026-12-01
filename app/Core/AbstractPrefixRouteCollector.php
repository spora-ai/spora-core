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
    use RouteCollectorShortcuts;

    private string $prefix = '';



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
