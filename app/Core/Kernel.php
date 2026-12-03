<?php

declare(strict_types=1);

namespace Spora\Core;

use DI\Container;
use DI\ContainerBuilder;
use Dotenv\Dotenv;
use Psr\Log\LoggerInterface;
use Spora\Auth\AuthService;
use Spora\Core\Exceptions\BasePathNotDefinedException;
use Spora\Core\Extension\Exceptions\PluginInstallFailedException;
use Spora\Events\EventDispatcherFactory;
use Spora\Extensions\AppLoader;
use Spora\Http\Exceptions\FeatureDisabledException;
use Spora\Http\Exceptions\ForbiddenException;
use Spora\Http\Exceptions\InvalidCsrfTokenException;
use Spora\Http\Exceptions\PluginCatalogNotWiredException;
use Spora\Http\Exceptions\TooManyRequestsException;
use Spora\Http\Exceptions\UnauthenticatedException;
use Spora\I18n\LocaleResolver;
use Spora\I18n\Translator;
use Spora\Models\User;
use Spora\Plugins\PluginLoader;
use Spora\Services\Exceptions\CatalogUnavailableException;
use Spora\Services\Exceptions\MalformedCatalogException;
use Spora\Services\MediaArchive\Exceptions\MediaFolderNotFoundException;
use Spora\Services\MediaArchive\Exceptions\MediaFolderUniquenessException;
use Spora\Services\MediaArchive\MediaCapabilityMismatchException;
use Spora\Services\MediaArchive\MediaNotOwnedException;
use Spora\Settings\SettingsRegistry;
use Spora\Settings\SettingsRepository;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class Kernel implements KernelInterface
{
    /**
     * The application kernel that bootstraps the entire Spora framework.
     *
     * Handles environment loading, dependency injection container setup,
     * HTTP request routing, error handling, and request/response lifecycle.
     * This is the entry point for all HTTP requests to the application.
     */
    private Container $container;
    private bool $errorHandlerInstalled = false;
    private ?string $pluginBootError = null;

    private readonly Paths $paths;
    private readonly AppLoader $appLoader;
    private readonly PluginLoader $pluginLoader;

    public function __construct(?Paths $paths = null)
    {
        $this->paths = $paths ?? new Paths(self::resolveBasePath());
        $this->loadDotEnv();

        $builder = new ContainerBuilder();
        $builder->addDefinitions($this->loadContainerDefinitions());

        // Single dispatcher shared by the loaders AND the `'event_dispatcher'`
        // container entry: subscribers wired by AppLoader/PluginLoader must
        // land on the same instance the container hands out, otherwise
        // `$container->get('event_dispatcher')` would see zero listeners.
        // The ContainerDefinitions default factory is overridden here with
        // the concrete instance.
        $dispatcher = EventDispatcherFactory::create();
        $builder->addDefinitions(['event_dispatcher' => $dispatcher]);

        // AppLoader is owned by the Kernel (not lazily constructed inside a factory)
        // because it must be reachable BEFORE the container is built — the
        // Kernel hands it to the container below so post-build factories
        // (Database → DatabaseSchemaInstaller) can resolve it via DI.
        $this->appLoader = new AppLoader($dispatcher);
        $this->appLoader->load($this->paths);

        // Register the live AppLoader instance so container-managed services
        // (e.g. Database → DatabaseSchemaInstaller) can resolve it later.
        $builder->addDefinitions([AppLoader::class => $this->appLoader]);

        // Eager-construct the PluginLoader (same pattern as AppLoader above) so
        // it can scan manifests and dispatch ContainerBuildingEvent on
        // registerPlugins() BEFORE the container is built. DI bindings from
        // plugin subscribers must be in place first.
        $this->pluginLoader = new PluginLoader(
            [$this->paths->plugins()],
            $this->paths->storage('.plugins_stamp'),
            $dispatcher,
        );
        // A bad manifest should not crash boot — fall through with an empty
        // loader. Mirrors registerPlugins()' per-plugin tolerance below.
        try {
            $this->pluginLoader->boot();
        } catch (\Spora\Plugins\Exceptions\PluginLoadFailedException) {
            $this->pluginBootError = 'Plugin manifest in ' . $this->paths->plugins()
                . ' is not loadable; plugin boot was skipped.';
        }
        // Subscribers MUST be wired before the first ContainerBuildingEvent
        // dispatch in registerPlugins() — otherwise listeners never fire and
        // plugin-supplied DI bindings (e.g. EmailPlugin's ImapClientInterface)
        // are silently missing. Wire once per process; the loaders' wire
        // methods are idempotent, so long-running workers can't accumulate
        // duplicate listeners across requests.
        $this->appLoader->wireEventSubscribers();
        $this->pluginLoader->wireEventSubscribers();
        $this->pluginLoader->registerPlugins($builder);
        $builder->addDefinitions([PluginLoader::class => $this->pluginLoader]);

        $this->container = $builder->build();

        // Read before the container can reach the database, so this sees only
        // the boot layers — which is why SPORA_APP_ENV is declared `bootOnly`.
        $this->configureErrorHandling(
            $this->container->get(Config::class)->getString('SPORA_APP_ENV', 'production'),
        );

        if ($this->pluginBootError !== null) {
            $this->container->get(LoggerInterface::class)->warning($this->pluginBootError);
            $this->pluginBootError = null;
        }
    }

    public function __destruct()
    {
        if ($this->errorHandlerInstalled) {
            restore_error_handler();
            $this->errorHandlerInstalled = false;
        }
    }

    public function handle(Request $request): Response
    {
        try {
            $this->container->get(Database::class)->boot();
            // The settings layer only becomes visible from here. It cannot be
            // part of the `Config` factory: `Kernel::__construct()` reads
            // SPORA_APP_ENV before the container finishes building, and
            // `Database` needs SPORA_DB_* to open the connection these rows
            // live in. Applied here, every read from this point on sees it —
            // including `RouteDefinitions`, built immediately below.
            $this->container->get(Config::class)->applySettingsOverlay(
                $this->container->get(SettingsRepository::class),
                $this->container->get(SettingsRegistry::class),
            );
            $this->bindRequestLocale();
            $router = $this->buildRouter();
            // BootingEvent is dispatched per request once the container is
            // live and the DB is up — services are safe to resolve inside
            // BootingEvent listeners. Idempotent within a process.
            $this->pluginLoader->bootExtensions($this->container);
            return $router->dispatch($request);
        } catch (Throwable $e) {
            return $this->handleException($e);
        }
    }

    public function getContainer(): Container
    {
        return $this->container;
    }

    public function getAppLoader(): AppLoader
    {
        return $this->appLoader;
    }

    /**
     * Resolve BASE_PATH from the constant when defined, or throw a dedicated
     * exception so callers see a clear, actionable message rather than an
     * "undefined constant" fatal.
     */
    private static function resolveBasePath(): string
    {
        if (!defined('BASE_PATH')) {
            throw new BasePathNotDefinedException(
                'BASE_PATH is not defined. Add `define(\'BASE_PATH\', dirname(__FILE__, 2));` '
                . 'to your public/index.php (web entry) and bin/spora (CLI entry) '
                . 'before any Spora framework code runs.',
            );
        }
        return BASE_PATH;
    }

    private function loadDotEnv(): void
    {
        $envFile = $this->paths->env();

        if (!file_exists($envFile)) {
            return;
        }

        $dotenv = Dotenv::createImmutable(dirname($envFile));
        $dotenv->safeLoad();
    }

    private function loadContainerDefinitions(): array
    {
        return ContainerDefinitions::all();
    }

    /**
     * Decide the language this request renders in, before the router runs.
     *
     * `users.locale` → `SPORA_DEFAULT_LANG` → `en`; see
     * {@see \Spora\I18n\LocaleResolver}. Bound here rather than in a
     * middleware because the middleware list is per-route and the boot
     * config is public — a logged-out request still has to render in the
     * instance language for the login screen to match the rest of the SPA.
     */
    private function bindRequestLocale(): void
    {
        $userId = $this->container->get(AuthService::class)->currentUserId();
        $stored = $userId === null
            ? null
            : User::where('id', $userId)->value('locale');

        $this->container->get(Translator::class)->useLocale(
            $this->container->get(LocaleResolver::class)->resolve(
                is_string($stored) ? $stored : null,
            ),
        );
    }

    private function buildRouter(): Router
    {
        // Pass the resolved config down so {@see RouteDefinitions} can
        // pick conditional middleware on boot (e.g. POST /api/v1/groups
        // honours `SPORA_ALLOW_GROUP_CREATION` — admin-only when the operator
        // turns it off, open to all callers otherwise).
        //
        // A change made after this point does not alter this request's
        // middleware list; it applies from the next request.
        $config = $this->container->get(Config::class);
        return new Router(
            $this->container,
            function (RouteCollectorInterface $r) use ($config): void {
                $gated = new ConsoleRouteCollector($r);
                RouteDefinitions::register($gated, $config);
                // PluginLoader::registerRoutes() is the single dispatch
                // site for RoutesRegisteringEvent; plugin subscribers
                // extend the core routes registered above.
                $this->pluginLoader->registerRoutes($gated);
            },
            // The router localizes the operator-facing error message; it is
            // the one place every response passes through.
            $this->container->get(Translator::class),
        );
    }

    private function handleException(Throwable $e): Response
    {
        $response = $this->mapKnownExceptionToResponse($e);
        if ($response !== null) {
            return $response;
        }

        $appEnv  = $this->container->has(Config::class)
            ? (string) $this->container->get(Config::class)->getString('SPORA_APP_ENV', 'production')
            : 'production';
        $isDebug = $appEnv === 'development' || $appEnv === 'local';

        $body = ['error' => [
            'code'    => 'INTERNAL_SERVER_ERROR',
            'message' => $this->trans('An unexpected error occurred.'),
        ]];

        if ($isDebug) {
            $body['debug'] = [
                'exception' => get_class($e),
                'message'   => $e->getMessage(),
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
            ];
        }

        // Fall back to error_log only when no PSR-3 logger is registered
        // (pre-construction paths that need a channel before the container is built).
        $logger = $this->container->has(LoggerInterface::class)
            ? $this->container->get(LoggerInterface::class)
            : null;

        $message = $isDebug
            ? sprintf('[Spora] %s: %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine())
            : sprintf('[Spora] %s: %s', get_class($e), $e->getMessage());

        if ($logger !== null) {
            $logger->error($message, ['exception' => $e]);
        } else {
            error_log($message);
        }

        return new JsonResponse($body, Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    private function mapKnownExceptionToResponse(Throwable $e): ?Response
    {
        return match (true) {
            $e instanceof UnauthenticatedException => new JsonResponse(
                ['error' => ['code' => 'UNAUTHENTICATED', 'message' => $this->trans('Authentication required.')]],
                Response::HTTP_UNAUTHORIZED,
            ),
            $e instanceof ForbiddenException => new JsonResponse(
                ['error' => ['code' => 'FORBIDDEN', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_FORBIDDEN,
            ),
            $e instanceof InvalidCsrfTokenException => new JsonResponse(
                ['error' => ['code' => 'CSRF_INVALID', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_FORBIDDEN,
            ),
            $e instanceof TooManyRequestsException => new JsonResponse(
                ['error' => ['code' => 'TOO_MANY_REQUESTS', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_TOO_MANY_REQUESTS,
            ),
            $e instanceof CatalogUnavailableException => new JsonResponse(
                ['error' => ['code' => 'CATALOG_UNAVAILABLE', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_SERVICE_UNAVAILABLE,
            ),
            $e instanceof MalformedCatalogException => new JsonResponse(
                ['error' => ['code' => 'MALFORMED_CATALOG', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_BAD_GATEWAY,
            ),
            $e instanceof PluginCatalogNotWiredException => new JsonResponse(
                ['error' => ['code' => 'PLUGIN_CATALOG_NOT_WIRED', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            ),
            $e instanceof FeatureDisabledException => new JsonResponse(
                ['error' => ['code' => 'FEATURE_DISABLED', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_FORBIDDEN,
            ),
            $e instanceof PluginInstallFailedException => self::mapPluginInstallFailureToResponse($e),
            $e instanceof MediaCapabilityMismatchException => new JsonResponse(
                ['error' => ['code' => 'MEDIA_CAPABILITY_MISMATCH', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_BAD_REQUEST,
            ),
            $e instanceof MediaNotOwnedException => new JsonResponse(
                ['error' => ['code' => 'FORBIDDEN', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_FORBIDDEN,
            ),
            // The media folder rules are domain rules, so a path that lets
            // them escape still answers with the status the rule asks for
            // instead of a 500.
            $e instanceof MediaFolderUniquenessException => new JsonResponse(
                ['error' => ['code' => 'NOT_UNIQUE', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            ),
            $e instanceof MediaFolderNotFoundException => new JsonResponse(
                ['error' => ['code' => 'NOT_FOUND', 'message' => $this->trans($e->getMessage())]],
                Response::HTTP_NOT_FOUND,
            ),
            default => null,
        };
    }

    /**
     * Localise at serialization, never before.
     *
     * An exception message and everything that classifies on it —
     * {@see \Spora\Agents\ErrorClassifier} matches on the canonical English
     * string — stay English for the life of the row. Only the copy that
     * reaches the browser is translated, and only when a catalogue entry
     * exists; a miss falls through to the English source, which is the
     * right answer anyway.
     */
    private function trans(string $message): string
    {
        if (!$this->container->has(Translator::class)) {
            return $message;
        }

        return $this->container->get(Translator::class)->trans($message);
    }

    /**
     * Map {@see PluginInstallFailedException} to the JSON envelope documented
     * in https://docs.spora-ai.com/develop/plugins/install-api.html
     * § "Composer-failure body (500)".
     *
     * Stderr is truncated to a hard 8 KiB ceiling (suffix included) so a
     * runaway Composer error doesn't blow up the response. The full output
     * is in storage/spora.log.
     *
     * `public static` so unit tests verify the mapping without booting a
     * full Kernel.
     */
    public static function mapPluginInstallFailureToResponse(PluginInstallFailedException $e): JsonResponse
    {
        $stderr = $e->stderr;
        $suffix = '… [truncated; see storage/spora.log]';
        $budget = 8192;
        if (strlen($stderr) > $budget - strlen($suffix)) {
            $stderr = substr($stderr, 0, $budget - strlen($suffix)) . $suffix;
        }

        return new JsonResponse(
            [
                'error'   => [
                    'code'    => 'PLUGIN_INSTALL_FAILED',
                    'message' => sprintf(
                        'composer exited with code %d. See `details.stderr` or storage/spora.log for the full output.',
                        $e->exitCode,
                    ),
                ],
                'details' => [
                    'exit_code' => $e->exitCode,
                    'stderr'    => $stderr,
                ],
            ],
            Response::HTTP_INTERNAL_SERVER_ERROR,
        );
    }

    private function configureErrorHandling(string $appEnv): void
    {
        // In testing mode, don't install a custom error handler — Pest PHPUnit already has one.
        if ($appEnv === 'testing') {
            return;
        }

        if ($appEnv === 'production') {
            error_reporting(E_ALL & ~E_DEPRECATED);
        } else {
            error_reporting(E_ALL);
        }
        ini_set('display_errors', '0');

        // Capture $logger, not $this: a closure on PHP's error-handler
        // stack that captures $this forms an unbreakable cycle, so
        // __destruct can't restore_error_handler().
        $logger = $this->container->get(LoggerInterface::class);
        set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline) use ($logger): bool {
            if (!(error_reporting() & $errno)) {
                return true;
            }

            // Silence delight-im/{auth,db} E_DEPRECATED — implicit-nullable
            // params kept for PHP 7 compat. Mirror: tests/Pest.php.
            if ($errno === E_DEPRECATED && str_contains($errfile, DIRECTORY_SEPARATOR . 'delight-im' . DIRECTORY_SEPARATOR)) {
                return true;
            }

            $logLevel = match ($errno) {
                E_DEPRECATED, E_USER_DEPRECATED => 'warning',
                E_WARNING, E_USER_WARNING => 'warning',
                E_NOTICE, E_USER_NOTICE => 'info',
                default => 'error',
            };
            $logger->$logLevel(
                sprintf('PHP error %d: %s in %s:%d', $errno, $errstr, $errfile, $errline),
            );

            return true;
        });
        $this->errorHandlerInstalled = true;
    }
}
