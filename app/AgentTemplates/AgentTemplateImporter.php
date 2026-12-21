<?php

declare(strict_types=1);

namespace Spora\AgentTemplates;

use Illuminate\Database\Capsule\Manager as Capsule;
use InvalidArgumentException;
use Spora\AgentTemplates\Exceptions\AgentImportFailedException;
use Spora\AgentTemplates\Exceptions\AgentTemplateNotFoundException;
use Spora\Models\Agent;
use Spora\Plugins\PluginLoader;
use Spora\Plugins\PluginMetadata;
use Spora\Services\AgentAdmissionPolicy;
use Spora\Services\AgentPictures\AgentPictureService;
use Spora\Services\EffortService;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Services\ToolConfigService;

/**
 * Applies an Agent Template to the database: orchestrates the creation of a
 * new Agent row, delegates per-tool writes to {@see AgentTemplateToolsApplier},
 * and writes per-operation auto-approve overrides.
 *
 * Non-password settings may be written from an operator-exported template
 * through ToolConfigService's agent-override path. Missing required settings
 * still produce TOOL_NEEDS_CONFIGURATION warnings.
 *
 * The `agent.default_effort` a template carries is checked against the
 * configuration the target agent resolves to before it is written — the
 * same check the agent service applies to the same column.
 *
 * Plugins are NEVER auto-installed. Each entry of `required_plugins` is
 * a Composer `vendor/name` package string (e.g. `spora-ai/spora-plugin-minimax`);
 * the importer resolves it to the installed plugin's slug via
 * {@see PluginMetadata::getSlugForPackageName()} and emits a `PLUGIN_MISSING`
 * warning when no loaded plugin declares that package. The import is not aborted.
 */
final class AgentTemplateImporter
{
    /**
     * Inline warning surfaced on every export response so operators
     * don't accidentally ship credentials in a template file.
     */
    public const SETTINGS_NOT_EXPORTED_WARNING = 'Settings (passwords, API keys) are NOT included in this export. Recipients must configure them in Settings → Tools after importing.';

    public function __construct(
        private readonly ToolConfigService $toolConfig,
        private readonly PluginLoader $plugins,
        private readonly AgentTemplateScanner $scanner,
        private readonly AgentTemplateToolsApplier $toolsApplier,
        private readonly AgentTemplateAgentCreator $agentCreator,
        private readonly AgentTemplateAgentUpdater $agentUpdater,
        private readonly ?AgentPictureService $pictureService = null,
        private readonly ?EffortService $effortService = null,
    ) {}

    public function admissionPolicy(): AgentAdmissionPolicy
    {
        return $this->agentCreator->admissionPolicy();
    }

    /**
     * Look up a built-in template by id and apply it. Resolves against the
     * same roots the gallery shows, so an id visible there always imports.
     *
     * @throws AgentTemplateNotFoundException when the template id is unknown.
     */
    public function applyTemplate(int $userId, string $templateId, ?int $principalId = null): ImportResult
    {
        foreach ($this->scanner->scan() as $template) {
            if ($template->id() === $templateId) {
                return $this->apply($userId, $template, $principalId);
            }
        }

        throw new AgentTemplateNotFoundException("Agent template '{$templateId}' not found.");
    }

    /**
     * Apply a raw payload (from the upload endpoint). The caller is
     * expected to have already validated it via {@see AgentTemplateValidator}.
     *
     * @param array<string, mixed> $raw
     */
    public function importPayload(int $userId, array $raw, ?int $principalId = null): ImportResult
    {
        $template = new AgentTemplate(raw: $raw, source: 'uploaded');
        return $this->apply($userId, $template, $principalId);
    }

    /**
     * Apply a template to an agent that already exists.
     *
     * The merge counterpart of {@see self::importPayload()}: only the
     * columns the payload names are written, and a tool named in the
     * payload is upserted while a tool it does not name is left alone. The
     * caller is expected to have validated the payload via
     * {@see AgentTemplateValidator::validatePartial()}.
     *
     * @throws AgentImportFailedException when the agent disappears mid-update.
     */
    public function applyToAgent(int $agentId, AgentTemplate $template): ImportResult
    {
        $warnings = $template->warnings();
        $registeredTools = $this->toolConfig->getRegisteredToolClasses();

        $this->collectPluginWarnings($template, $warnings);

        // The agent the default is judged against is the one the update
        // leaves in place: the template names no configuration of its own.
        $this->assertTemplateEffort($template, Agent::find($agentId));

        [$toolsEnabled] = Capsule::connection()->transaction(
            function () use ($agentId, $template, $registeredTools, &$warnings): array {
                $this->agentUpdater->update($agentId, $template);

                $toolsEnabled = array_key_exists('tools', $template->raw())
                    ? $this->toolsApplier->applyTools($agentId, $template, $registeredTools, $warnings)
                    : [];

                return [$toolsEnabled];
            },
        );

        $agent = Agent::find($agentId);
        if ($agent === null) {
            throw new AgentImportFailedException("Agent {$agentId} disappeared mid-update.");
        }

        $this->applyPictureMetadata($agentId, $template, $warnings);

        return new ImportResult(
            agent: $agent,
            toolsEnabled: $toolsEnabled,
            warnings: $warnings,
        );
    }

    /**
     * Internal: apply an AgentTemplate to the database. The implementation
     * is split into small helpers so each method stays under the cognitive
     * complexity ceiling; the orchestration lives here.
     *
     * @throws AgentImportFailedException when the post-insert sanity check fails.
     */
    private function apply(int $userId, AgentTemplate $template, ?int $principalId = null): ImportResult
    {
        $warnings = $template->warnings();
        $registeredTools = $this->toolConfig->getRegisteredToolClasses();

        $this->collectPluginWarnings($template, $warnings);

        $resolvedPrincipalId = $this->resolvePrincipalId($userId, $principalId);

        // The agent the default is judged against is the one the import
        // would produce: it has no configuration of its own, so the level
        // set is the one its principal's effective configuration offers.
        $this->assertTemplateEffort($template, new Agent(['principal_id' => $resolvedPrincipalId]));

        // Each transaction attempt starts with the same warnings. Discard
        // warnings from rolled-back attempts when a deadlock is retried.
        [$agentId, $toolsEnabled, $warnings] = Capsule::connection()->transaction(
            function () use ($resolvedPrincipalId, $template, $registeredTools, $warnings): array {
                $attemptWarnings = $warnings;
                $agentId = $this->agentCreator->create($resolvedPrincipalId, $template);
                $toolsEnabled = array_key_exists('tools', $template->raw())
                    ? $this->toolsApplier->applyTools($agentId, $template, $registeredTools, $attemptWarnings)
                    : [];
                return [$agentId, $toolsEnabled, $attemptWarnings];
            },
            $this->admissionPolicy()->attempts(),
        );

        $agent = Agent::find($agentId);
        if ($agent === null) {
            throw new AgentImportFailedException("Agent {$agentId} disappeared mid-import.");
        }

        $this->applyPictureMetadata($agentId, $template, $warnings);

        return new ImportResult(
            agent: $agent,
            toolsEnabled: $toolsEnabled,
            warnings: $warnings,
        );
    }

    /**
     * Refuse a default the agent's configuration does not offer.
     *
     * The template's `agent.default_effort` lands on the same column the
     * agent service writes, so it gets the same check: a level the
     * configuration cannot express would be stored, ignored at runtime,
     * and the run would happen at a depth nobody asked for.
     *
     * @throws \Spora\Http\Exceptions\EffortValidationException
     */
    private function assertTemplateEffort(AgentTemplate $template, ?Agent $agent): void
    {
        $this->effortService?->assertAgentDefault(
            $template->agent()['default_effort'] ?? null,
            $agent,
        );
    }

    /**
     * Resolve the principal id for a new agent. When the caller
     * passes an explicit principalId, use it directly; otherwise
     * materialise the operator's user-principal so the import
     * succeeds even on a fresh install whose seed step hasn't yet
     * run.
     */
    private function resolvePrincipalId(int $userId, ?int $principalId): int
    {
        if ($principalId !== null && $principalId > 0) {
            return $principalId;
        }

        return (int) (new PrincipalService(new PrincipalResolver()))
            ->ensureUserPrincipal($userId)
            ->id;
    }

    /**
     * Apply the `metadata.archetype` / `variant_key` / `palette_key`
     * fields to the new agent's picture row. Unknown archetype / palette
     * values are already surfaced as warnings by {@see AgentTemplateValidator}
     * before this method runs; we silently skip them here so the import
     * still creates a usable agent (with the default picture).
     *
     * @param array<int, array{code: string, severity: string, message: string, path?: string}> $warnings
     */
    private function applyPictureMetadata(int $agentId, AgentTemplate $template, array &$warnings): void
    {
        if ($this->pictureService === null) {
            return;
        }

        $metadata = $template->raw()['metadata'] ?? null;
        if (!is_array($metadata)) {
            return;
        }

        $pictureFields = array_intersect_key($metadata, array_flip(['archetype', 'variant_key', 'palette_key']));
        if ($pictureFields === []) {
            return;
        }

        try {
            $this->pictureService->applyTemplateMetadata($agentId, $pictureFields);
        } catch (InvalidArgumentException $e) {
            $warnings[] = [
                'code'     => 'PICTURE_METADATA_INVALID',
                'severity' => 'warning',
                'message'  => $e->getMessage(),
                'path'     => 'metadata',
            ];
        }
    }

    /**
     * Aggregate PLUGIN_MISSING warnings for any `required_plugins` Composer
     * package name that does not resolve to a loaded plugin. Each entry is
     * a `vendor/name` string (e.g. `spora-ai/spora-plugin-minimax`); the
     * importer resolves it to the on-disk slug via
     * {@see PluginMetadata::getSlugForPackageName()} before comparing
     * against the installed set. Non-fatal — operators install plugins
     * manually.
     *
     * @param array<int, array{code: string, severity: string, message: string, path?: string}> $warnings
     */
    private function collectPluginWarnings(AgentTemplate $template, array &$warnings): void
    {
        foreach ($template->requiredPlugins() as $package) {
            if ($this->plugins->metadata()->getSlugForPackageName($package) !== null) {
                continue;
            }
            $warnings[] = [
                'code'     => 'PLUGIN_MISSING',
                'severity' => 'warning',
                'message'  => sprintf("Plugin '%s' is required but not installed.", $package),
                'path'     => 'required_plugins',
            ];
        }
    }
}
