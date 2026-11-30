<?php

declare(strict_types=1);

namespace Spora\OpenApi;

use OpenApi\Annotations as OA;
use OpenApi\Annotations\Components;
use OpenApi\Annotations\Info;
use OpenApi\Annotations\OpenApi;
use OpenApi\Annotations\Parameter;
use OpenApi\Annotations\PathItem;
use OpenApi\Annotations\Response;
use OpenApi\Annotations\SecurityScheme;
use OpenApi\Annotations\Server;
use ReflectionMethod;
use Spora\Core\Config;
use Spora\Core\ConsoleRouteCollector;
use Spora\Core\RouteDefinitions;
use Spora\Http\Middleware\AdminMiddleware;
use Spora\Http\Middleware\AgentApiKeyMiddleware;
use Spora\Http\Middleware\AuthMiddleware;
use Spora\Http\Middleware\CsrfMiddleware;
use Spora\Http\Middleware\GlobalApiKeyMiddleware;
use Spora\Http\Middleware\GroupApiKeyMiddleware;

/**
 * Builds an `OpenApi` document whose paths/methods/security come straight from
 * `RouteDefinitions`, plus root-level metadata (info, servers, security schemes).
 *
 * This is the bridge that lets `RouteDefinitions` stay the only place routes are declared
 * while the OpenAPI spec reflects them without duplication. Body detail (`#[OA\RequestBody]`,
 * `#[OA\Response]`, `#[OA\Schema]`) is added per-controller via attributes on the
 * controller methods themselves — the per-method extraction lives in
 * {@see HandlerOperationExtractor} so this orchestrator stays under the SonarCloud
 * S1448 20-method-per-class ceiling.
 */
final class RouteToOpenApi
{
    public function __construct(
        private readonly HandlerOperationExtractor $operationExtractor = new HandlerOperationExtractor(),
    ) {}

    public function build(?Config $config = null): OpenApi
    {
        $collector = new RouteSpecCollector();
        // Pass the resolved config so {@see RouteDefinitions::register()}
        // picks the open variant for routes whose middleware depends on
        // a runtime flag (e.g. POST /api/v1/groups honours
        // `SPORA_ALLOW_GROUP_CREATION`). The decorator keeps the spec's
        // route list identical to the live one; the gate middleware
        // contributes no security scheme, so the document is unchanged.
        RouteDefinitions::register(new ConsoleRouteCollector($collector), $config);

        $openapi = new OpenApi([]);
        $openapi->openapi = OpenApi::VERSION_3_0_0;
        $openapi->info = $this->buildInfo();
        $openapi->servers = [$this->buildServer()];
        $openapi->paths = $this->buildPaths($collector->routes());

        $components = new Components([]);
        $components->securitySchemes = [
            $this->buildSecurityScheme(
                name: 'cookieAuth',
                type: 'apiKey',
                in: 'cookie',
                keyName: 'PHPSESSID',
                description: 'Session cookie issued by `delight-im/auth`. Required by `AuthMiddleware`.',
            ),
            $this->buildSecurityScheme(
                name: 'csrfToken',
                type: 'apiKey',
                in: 'header',
                keyName: 'X-CSRF-Token',
                description: 'CSRF token issued alongside the session. Required by `CsrfMiddleware` on every write method.',
            ),
            $this->buildSecurityScheme(
                name: 'bearerAuth',
                type: 'http',
                scheme: 'bearer',
                description: 'API key (`spk_<id>_<secret>`), scoped to one agent, one group or the whole install. Required by the API key middleware; no session or CSRF token is accepted on those surfaces.',
            ),
        ];
        $openapi->components = $components;

        return $openapi;
    }

    private function buildInfo(): Info
    {
        return new Info([
            'title' => 'Spora API',
            'version' => $this->buildVersion(),
            'description' => 'HTTP API for the Spora AI agent orchestration platform. Paths are derived from `Spora\\Core\\RouteDefinitions`; body schemas are added incrementally via `#[\OpenApi\...]` attributes on controllers.',
            'contact' => new OA\Contact(['name' => 'Spora', 'url' => 'https://spora-ai.com']),
        ]);
    }

    /**
     * Returns a version string for the `info.version` field. `git describe` is the
     * preferred source because it tracks tags across both the merge commit and the
     * branch ref; falls back to `'dev'` for tarball checkouts without tags.
     */
    private function buildVersion(): string
    {
        $root = dirname(__DIR__, 2);
        $describe = @shell_exec(sprintf('cd %s && git describe --tags --always 2>/dev/null', escapeshellarg($root)));
        if (is_string($describe) && ($describe = trim($describe)) !== '') {
            return ltrim($describe, 'v');
        }

        return 'dev';
    }

    private function buildServer(): Server
    {
        return new Server(['url' => '/', 'description' => 'Same-origin']);
    }

    private function buildSecurityScheme(
        string $name,
        string $type,
        ?string $description,
        ?string $in = null,
        ?string $keyName = null,
        ?string $scheme = null,
    ): SecurityScheme {
        return new SecurityScheme([
            'securityScheme' => $name,
            'type' => $type,
            'in' => $in,
            'name' => $keyName,
            'description' => $description,
            'scheme' => $scheme,
        ]);
    }

    /**
     * @param list<array{method:string, route:string, handler:array{0:string,1:string}, middleware:list<string>}> $routes
     * @return array<string, PathItem>
     */
    private function buildPaths(array $routes): array
    {
        $byPath = [];
        foreach ($routes as $entry) {
            $openApiPath = $this->normalisePath($entry['route']);

            $pathItem = $byPath[$openApiPath] ?? new PathItem(['path' => $openApiPath]);

            $this->buildAndAttach($pathItem, $entry);
            $byPath[$openApiPath] = $pathItem;
        }

        return $byPath;
    }

    /**
     * Converts FastRoute patterns like `/api/v1/agent-templates/{id:.+}` to OpenAPI's
     * `{id}` form. The regex constraint stays a server-side concern; OpenAPI's curly-brace
     * templating doesn't carry regex.
     */
    private function normalisePath(string $route): string
    {
        return preg_replace('/\{([a-zA-Z_]\w*):[^\}]+\}/', '{$1}', $route) ?? $route;
    }

    /**
     * Builds the operation for this entry and attaches it onto the matching `PathItem`
     * property. Doing both in one method keeps the per-method-operation subclass narrow
     * throughout (PHPStan assigns the right concrete type per match arm), so each
     * `PathItem::{get|post|...}` setter accepts the value.
     *
     * The handler's method-level `#[OA\Get] / #[OA\Post] / ...` attribute is consulted
     * first: when present, its `summary`, `description`, `tags`, `requestBody`, and
     * `responses` are folded into the operation so controller-side documentation lands
     * on the wire without duplicating the route metadata. The synthesised defaults
     * (`humaniseHandler`, `tagsFromPath`, `defaultResponses`) are only used when the
     * handler didn't declare an OA operation attribute.
     *
     * @param array{method:string, route:string, handler:array{0:string,1:string}, middleware:list<string>} $entry
     */
    private function buildAndAttach(PathItem $pathItem, array $entry): void
    {
        $handlerOp = $this->operationExtractor->operationFromHandler($entry['handler'], strtolower($entry['method']));

        $summary = $handlerOp['summary'] ?? $this->humaniseHandler($entry['handler']);
        $tags = $handlerOp['tags'] ?? $this->tagsFromPath($entry['route']);
        $parameters = array_merge(
            $this->parametersFromPath($entry),
            $handlerOp['parameters'] ?? $this->operationExtractor->parametersFromHandler($entry['handler']),
        );
        $security = $this->securityFromMiddleware($entry['middleware'], $entry['method']);
        $responses = $handlerOp['responses'] ?? $this->operationExtractor->responsesFromHandler($entry['handler']) ?: $this->defaultResponses();

        $operation = [
            'method' => strtolower($entry['method']),
            'summary' => $summary,
            'tags' => $tags,
            'parameters' => $parameters,
            'security' => $security,
            'responses' => $responses,
        ];
        if (isset($handlerOp['description'])) {
            $operation['description'] = $handlerOp['description'];
        }
        if (isset($handlerOp['requestBody'])) {
            $operation['requestBody'] = $handlerOp['requestBody'];
        } elseif ($entry['method'] === 'POST' || $entry['method'] === 'PUT' || $entry['method'] === 'PATCH') {
            $requestBody = $this->operationExtractor->requestBodyFromHandler($entry['handler']);
            if ($requestBody !== null) {
                $operation['requestBody'] = $requestBody;
            }
        }

        match ($entry['method']) {
            'GET' => $pathItem->get = new OA\Get($operation),
            'POST' => $pathItem->post = new OA\Post($operation),
            'PUT' => $pathItem->put = new OA\Put($operation),
            'PATCH' => $pathItem->patch = new OA\Patch($operation),
            'DELETE' => $pathItem->delete = new OA\Delete($operation),
            'HEAD' => $pathItem->head = new OA\Head($operation),
            'OPTIONS' => $pathItem->options = new OA\Options($operation),
            default => null,
        };
    }

    /**
     * @param array{0:string, 1:string} $handler
     */
    private function humaniseHandler(array $handler): string
    {
        $controller = $handler[0];
        $action = $handler[1];

        $base = substr($controller, strrpos($controller, '\\') + 1);
        $base = preg_replace('/Controller$/', '', $base) ?? $base;

        return ucfirst($action) . ' ' . $base;
    }

    /**
     * @return list<string>
     */
    private function tagsFromPath(string $route): array
    {
        if (!str_starts_with($route, '/api/v1/')) {
            return [];
        }

        $segment = substr($route, strlen('/api/v1/'));
        $segment = explode('/', $segment)[0];

        return $segment !== '' ? [ucfirst($segment)] : [];
    }

    /**
     * @param array{method:string, route:string, handler:array{0:string,1:string}, middleware:list<string>} $entry
     * @return list<Parameter>
     */
    private function parametersFromPath(array $entry): array
    {
        preg_match_all('/\{([a-zA-Z_]\w*)(?::[^\}]+)?\}/', $entry['route'], $matches);

        $names = $matches[1];
        $types = $this->resolveParamTypes($entry['handler']);

        $out = [];
        foreach ($names as $name) {
            $out[] = new Parameter([
                'name' => $name,
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => $types[$name] ?? 'string'],
            ]);
        }

        return $out;
    }

    /**
     * @param array{0:string, 1:string} $handler
     * @return array<string, string>
     */
    private function resolveParamTypes(array $handler): array
    {
        [$class, $method] = $handler;
        if (!class_exists($class)) {
            return [];
        }

        $reflection = new ReflectionMethod($class, $method);
        $out = [];
        foreach ($reflection->getParameters() as $param) {
            $type = (string) ($param->getType()?->__toString() ?: '');
            $out[$param->getName()] = match ($type) {
                'int' => 'integer',
                'float' => 'number',
                'bool' => 'boolean',
                default => 'string',
            };
        }

        return $out;
    }

    /**
     * The security an operation's middleware demands.
     *
     * One requirement object, not one per scheme: the schemes inside an
     * object are ANDed and the objects are ORed. The middleware chain
     * demands every one of them, so a write route that registers the
     * session cookie *and* the CSRF token needs both — and a spec that
     * says "either" tells a generated client to send one.
     *
     * @param list<string> $middleware
     * @return list<array<string, list<string>>>
     */
    private function securityFromMiddleware(array $middleware, string $method): array
    {
        $schemes = [];

        foreach ($middleware as $class) {
            $name = match ($class) {
                AuthMiddleware::class => 'cookieAuth',
                // CsrfMiddleware is a no-op on safe methods (see CsrfMiddleware::SAFE_METHODS);
                // mirror that here so the spec doesn't advertise a requirement that the
                // middleware itself enforces as a skip.
                CsrfMiddleware::class => $this->isSafeMethod($method) ? null : 'csrfToken',
                AdminMiddleware::class => 'cookieAuth',
                AgentApiKeyMiddleware::class => 'bearerAuth',
                GroupApiKeyMiddleware::class => 'bearerAuth',
                GlobalApiKeyMiddleware::class => 'bearerAuth',
                default => null,
            };
            if ($name !== null) {
                $schemes[$name] = [];
            }
        }

        return $schemes === [] ? [] : [$schemes];
    }

    private function isSafeMethod(string $method): bool
    {
        return in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    /**
     * @return array<string, Response>
     */
    private function defaultResponses(): array
    {
        return [
            'default' => new Response([
                'response' => 'default',
                'description' => 'JSON envelope: `{data: ...}` on success, `{error: {code, message}}` on error.',
            ]),
        ];
    }
}
