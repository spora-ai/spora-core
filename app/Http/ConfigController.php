<?php

declare(strict_types=1);

namespace Spora\Http;

use Spora\Agents\ValueObjects\WorkerRuntimeMode;
use Spora\Core\Config;
use Spora\Services\AgentStepCap;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Returns public application configuration for the frontend.
 *
 * The SPA fetches this on every page reload (`src/stores/runtimeConfig.ts`).
 * All runtime feature flags must flow through here so the frontend never
 * reads from `import.meta.env` for a server-controlled gate — that path
 * silently diverges from production defaults.
 *
 * This controller names the flags the SPA reads and nothing else. Every
 * default belongs to {@see \Spora\Settings\SettingsRegistry}, which is also
 * what {@see Config} resolves them through — including the `filter_var`
 * coercion, so `'false'` from `.env` reads as false here exactly as it does
 * server-side.
 */
final class ConfigController
{
    public function __construct(
        private readonly Config $config,
        private readonly WorkerRuntimeMode $workerRuntimeMode = WorkerRuntimeMode::Server,
        private readonly int $tickLeaseSeconds = 600,
        private readonly ?AgentStepCap $stepCap = null,
    ) {}

    public function index(): JsonResponse
    {
        return new JsonResponse([
            'allow_registration'     => $this->config->getBool('SPORA_ALLOW_REGISTRATION'),
            // The SPA uses these to decide whether non-admin users see
            // "Create group" / "Create agent" affordances — the server
            // enforces the gates independently via the route middleware
            // list and the controller checks in
            // {@see \Spora\Core\RouteDefinitions}.
            'allow_group_creation'  => $this->config->getBool('SPORA_ALLOW_GROUP_CREATION'),
            'allow_agent_creation'  => $this->config->getBool('SPORA_ALLOW_AGENT_CREATION'),
            'allow_agent_edit'      => $this->config->getBool('SPORA_ALLOW_AGENT_EDIT'),
            'allow_agent_deletion'  => $this->config->getBool('SPORA_ALLOW_AGENT_DELETION'),
            'plugin_install_enabled' => $this->config->getBool('SPORA_PLUGIN_INSTALL_ENABLED'),
            'plugin_catalog_enabled' => $this->config->getBool('SPORA_PLUGIN_CATALOG_ENABLED'),
            // The SPA gates the agent's API keys section on this. It mirrors
            // the setting alone, not the worker mode, so an operator who
            // enabled the feature on a client-worker instance still sees the
            // section and the page's warning — hiding it would leave them no
            // way to see that the surface is answering 404 in that mode.
            'agent_api_enabled'     => $this->config->getBool('SPORA_AGENT_API'),
            // The same, for the group's API keys section and the global
            // keys page.
            'group_api_enabled'     => $this->config->getBool('SPORA_GROUP_API'),
            'global_api_enabled'    => $this->config->getBool('SPORA_GLOBAL_API'),
            // Pre-login the SPA has no user preference to fetch, so this is
            // the only thing telling it which language the instance is in.
            // Without it the first paint is English on a German install.
            'default_lang'          => $this->config->getString('SPORA_DEFAULT_LANG'),
            // The largest step cap an agent may carry. The agent settings
            // form needs it to bound its input, and the admin settings are
            // admin-only — a plain user editing their own agent cannot
            // read the bound there.
            'max_agent_steps'        => $this->stepCap?->limit() ?? AgentStepCap::DEFAULT_LIMIT,
            'worker_runtime_mode'    => $this->workerRuntimeMode->value,
            'client_worker'          => [
                'enabled'                       => $this->workerRuntimeMode === WorkerRuntimeMode::Client,
                'tick_endpoint'                 => '/api/v1/tasks/{taskId}/tick',
                'housekeeping_endpoint'         => '/api/v1/worker/housekeeping',
                // The registry declares the default; the coalesce only fires
                // for a hand-built `Config` that omits the key.
                'housekeeping_interval_seconds' => $this->config->getInt('SPORA_WORKER_CLIENT_HOUSEKEEPING_INTERVAL_SECONDS') ?? 300,
                'tick_interval_ms'              => 2000,
                'tick_lease_seconds'            => $this->tickLeaseSeconds,
            ],
        ]);
    }
}
