<?php

declare(strict_types=1);

namespace Spora\Tools;

use Spora\Auth\AuthService;
use Spora\Http\Exceptions\EffortValidationException;
use Spora\Models\Agent;
use Spora\Services\AgentManifest;
use Spora\Services\AgentManifestRenderer;
use Spora\Services\AgentServiceInterface;
use Spora\Services\PrincipalContext;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Tools\AgentTool\AgentPatchValidator;
use Spora\Tools\AgentTool\AgentTargetResolver;
use Spora\Tools\AgentTool\AgentToolCollaborators;
use Spora\Tools\AgentTool\CatalogPresenter;
use Spora\Tools\AgentTool\ConfigurePlanner;
use Spora\Tools\AgentTool\NotesHandler;
use Spora\Tools\AgentTool\SlimPayloadValidator;
use Spora\Tools\Attributes\Tool;
use Spora\Tools\Attributes\ToolOperation;
use Spora\Tools\Attributes\ToolParameter;
use Spora\Tools\ValueObjects\ToolResult;

/**
 * Lets the agent inspect and modify its own configuration, manage its
 * operator-facing notes, discover the tools it could enable, and create
 * new agents on behalf of the current user.
 *
 * Operations carrying an `agent_id` (`read_agent`, `configure_tools`,
 * `update_agent`) accept either the calling agent or any agent owned by a
 * principal the caller controls. Scope follows the principal, not the
 * user: a group agent is in reach when the caller owns or administers the
 * group, and a read outside that scope is refused, never silently
 * substituted. The LLM-facing agent-creation flow is the two-phase
 * create → configure_tools pattern documented in
 * skills/agent-creation/SKILL.md.
 */
#[Tool(
    name: 'agent',
    description: 'Inspect or modify this agent: read/write its configuration, manage its '
               . 'operator-facing notes, list available tools (with details such as '
               . 'description, source plugin, per-operation enablement and approval state, '
               . 'and any missing required configuration), and create new agents. '
               . 'See the agent-tool skill for which operations write, how to grant '
               . 'yourself a skill, and the traps; use the agent-creation skill for the '
               . 'new-agent protocol.',
    displayName: 'Agent',
    category: 'agent',
    icon: 'bot',
    // Both skills, not one. The list is per-tool with no per-operation
    // granularity, and `agent` is the only tool with two skills written about
    // it, so this is the first declaration that could be two.
    //
    // `agent-creation` was missing here while six of this tool's nine operations
    // told the LLM to read it — four through AGENT_CREATION_SKILL_HINT, plus
    // `get_available_tools` and `configure_tools`, which spell the hint inline.
    // The tool description and the class docblock point at it too.
    //
    // The cost of the omission was in the SPA, not for the model:
    // `AgentToolsSection.vue` attributes a skill to a tool with
    // `recommends_skills.includes(slug)`, so `agent-creation` matched no tool
    // and was orphaned from every row. The precision this cannot express — that
    // only `create_agent`/`configure_tools` want the creation protocol — is
    // inherent to a per-tool list, not to listing both.
    recommendsSkills: ['agent-tool', 'agent-creation'],
)]
#[ToolOperation(
    name: 'update_agent',
    description: 'Update editable fields on this agent (name, description, system_prompt, max_steps, '
               . 'default_effort, allow_followup, retry_after_minutes, max_retries, is_pinned, is_archived). '
               . '`default_effort` is the reasoning effort the agent runs with when nobody names one; '
               . 'null means it inherits the LLM configuration\'s default, and a level the configuration '
               . 'does not offer is refused. '
               . 'Notes MUST go through write_notes / write_notes_overwrite — they are stripped from '
               . 'this patch. llm_driver_config_id, speech_driver_config_id and '
               . 'voice_message_retention_count are REFUSED along with the whole patch — they decide '
               . 'which model, credentials or retention window the agent runs on, and an operator sets '
               . 'them; there is no way to read the valid ids from here, so a guess would be consequential. '
               . 'Any other key outside the allowlist is dropped — it never reaches the agent row — '
               . 'so call read_agent afterwards to confirm the change took effect. For full allowlist '
               . 'and common pitfalls, read the '
               . 'agent-creation skill ' . self::AGENT_CREATION_SKILL_HINT . '. '
               . 'Pass `agent_id` (numeric pk returned by `create_agent` / `list_agents`) to target a '
               . 'specific agent; omit to patch the calling agent.',
    operatorDescription: 'Update editable agent fields (name, description, system_prompt, …). Notes go through write_notes, not here.',
    enabledByDefault: false,
    requiresApprovalByDefault: true,
)]
#[ToolOperation(
    name: 'read_notes',
    description: 'Read the markdown notes attached to the calling agent.',
    operatorDescription: 'Read the markdown notes attached to this agent.',
    enabledByDefault: true,
    requiresApprovalByDefault: false,
)]
#[ToolOperation(
    name: 'write_notes',
    description: 'Append (default) or prepend markdown notes on the calling agent. '
               . 'Segments are joined with a blank line. The destructive `overwrite` '
               . 'mode is a separate `write_notes_overwrite` operation that requires '
               . 'operator approval.',
    operatorDescription: 'Append (default) or prepend markdown notes.',
    enabledByDefault: true,
    requiresApprovalByDefault: false,
)]
#[ToolOperation(
    name: 'write_notes_overwrite',
    description: 'Replace the agent\'s markdown notes wholesale. Destructive — wipes any '
               . 'operator-curated notes. Disabled by default and requires explicit '
               . 'operator approval per call so an LLM cannot wipe notes without '
               . 'operator sign-off.',
    operatorDescription: 'Replace the agent notes wholesale. Destructive; per-call approval.',
    enabledByDefault: false,
    requiresApprovalByDefault: true,
)]
#[ToolOperation(
    name: 'get_available_tools',
    description: 'List every registered tool as a compact, versioned JSON payload '
               . '(version 2 — `tool_class`, `display_name`, `description`, `plugin_slug`, '
               . 'current enablement, missing required configuration, and per-operation '
               . 'enabled/requires_approval state). Tools that need configuration to '
               . 'become activatable are flagged via `ready_to_enable: false`. '
               . 'The payload also carries a `skills` block: `allowed` is the calling agent\'s '
               . 'effective `allowed_skills` list after the whole settings cascade, and '
               . '`visible` is every skill the current principal can see '
               . '(`{name, description, active}` each). Read `visible` to pick names, then '
               . 'set them via `configure_tools` with a `settings.allowed_skills` array on the '
               . 'SkillTool entry — that write replaces the list wholesale. '
               . 'Use this to plan a sub-agent via `create_agent`. When planning a sub-agent, '
               . 'also read the agent-creation skill (skill action: read, name: agent-creation).',
    operatorDescription: 'List every registered tool as a compact JSON payload.',
    enabledByDefault: false,
    requiresApprovalByDefault: false,
)]
#[ToolOperation(
    name: 'create_agent',
    description: 'Create a new agent from a slim payload: `name` (required, top level), '
               . '`description`, `system_prompt`, `max_steps`, `default_effort`, `allow_followup`, '
               . '`retry_after_minutes`, `max_retries`. Do NOT wrap fields in an `agent{}` '
               . 'block; do NOT send a `tools[]` block here — after the agent row exists, '
               . 'call `configure_tools(agent_id: N, tools: [...])` to apply a toolset, '
               . 'then `read_agent(agent_id: N)` to verify. The full '
               . 'agent-template schema (id/version/agent{}/tools[]/required_plugins) is '
               . 'reserved for the operator-upload endpoint at '
               . 'POST /api/v1/agent-templates/import and will be rejected on this surface. '
               . 'Read the agent-creation skill first ' . self::AGENT_CREATION_SKILL_HINT . '.',
    operatorDescription: 'Create a new agent from a slim payload. Tools go through configure_tools after.',
    enabledByDefault: false,
    requiresApprovalByDefault: true,
)]
#[ToolOperation(
    name: 'configure_tools',
    description: 'Enable or disable tools and per-operation overrides on an agent, and write a tool\'s '
               . 'settings. '
               . 'Takes `agent_id` (the numeric pk returned by `create_agent`; '
               . 'omit to operate on the calling agent) and a `tools` list of '
               . '`{ tool_class, enabled, settings, operations: [{name, enabled?, auto_approve?}] }`. '
               . 'A tool with `enabled: false` removes it from the agent. '
               . 'Omit `operations` to inherit defaults; pass `[{name:"now"}]` to enable one, '
               . '`[{name:"now", enabled:false}]` to disable one, '
               . '`[{name:"now", auto_approve:true}]` to enable auto-approve. '
               . '`settings` writes the tool\'s own settings — e.g. '
               . '`{tool_class: "Spora\\Tools\\SkillTool", settings: {allowed_skills: ["time-arithmetic"]}}` '
               . 'replaces that agent\'s `allowed_skills` list wholesale. Use `get_available_tools`\'s `skills` '
               . 'block to see which skills exist before naming them. '
               . 'Returns the canonical agent manifest (Markdown wrapper + '
               . 'structured JSON) so you can verify what landed without a '
               . 'follow-up `read_agent` call. See the agent-creation skill '
               . '(skill action: read, name: agent-creation, filename: SKILL.md) '
               . 'for the slim two-phase flow.',
    operatorDescription: 'Enable or disable tools, per-op overrides, and tool settings on an agent.',
    enabledByDefault: false,
    requiresApprovalByDefault: true,
)]
#[ToolOperation(
    name: 'read_agent',
    description: 'Read the configuration of a specific agent — `agent_id`, `name`, `description`, '
               . '`system_prompt`, `notes`, and every registered tool with its `enabled` flag and '
               . 'per-operation `enabled` / `requires_approval` state. The manifest is slim: it '
               . 'carries no setting values and no per-tool display metadata, so it is not a way to '
               . 'read a tool\'s settings. '
               . 'Use this to verify what was actually committed by `create_agent` and `configure_tools` — '
               . 'silent drops do occur, so the read-back is the source of truth. '
               . 'Identify the target by `agent_id` (the numeric primary key returned by `create_agent`). '
               . 'Omit `agent_id` to read the calling agent (same as the deprecated '
               . '`read_agent_configuration` operation). For the slim two-phase agent-creation '
               . 'flow, see the agent-creation skill ' . self::AGENT_CREATION_SKILL_HINT . '.',
    operatorDescription: 'Read the configuration of a specific agent.',
    enabledByDefault: false,
    requiresApprovalByDefault: false,
)]
#[ToolOperation(
    name: 'list_agents',
    description: 'List every agent visible to the current user — their own agents, plus the '
               . 'agents of every group they belong to — as a slim payload '
               . '(`agent_id`, `name`, `description`, `is_archived`). Useful as a discovery surface '
               . 'before `read_agent(agent_id: N)` or `configure_tools(agent_id: N, '
               . 'tools: [...])` — `create_agent` returns an `agent_id` you need for '
               . 'follow-up operations, and this is the cheapest way to recover it after '
               . 'a turn boundary. Archived agents are listed and flagged, not hidden. '
               . 'Being listed is not the same as being reachable: a group agent you are only a '
               . 'member of appears here, but reading or reconfiguring it needs you to own or '
               . 'administer the group. '
               . 'Empty when the user has no agents. '
               . 'See the agent-creation skill ' . self::AGENT_CREATION_SKILL_HINT . '.',
    operatorDescription: 'List every agent visible to the current user — their own, and their groups\' (slim payload).',
    enabledByDefault: true,
    requiresApprovalByDefault: false,
)]
#[ToolParameter(
    name: 'agent',
    type: 'object',
    description: 'ONLY for `update_agent`: a partial agent with the fields to update. '
               . 'Allowed keys: name, description, system_prompt, max_steps, default_effort, '
               . 'allow_followup, retry_after_minutes, max_retries, is_pinned, is_archived. '
               . 'Booleans take true / false or the strings "true" / "false" / 0 / 1, and numbers '
               . 'may be quoted — both are read as the value they name, then range-checked, so '
               . '"25" is accepted for max_steps and "999" is not. '
               . 'The largest cap the instance allows is its SPORA_MAX_STEPS setting. '
               . '`description` is capped at 2000 chars; `system_prompt` is NOT capped here or on '
               . '`create_agent`, so any prompt you could create an agent with, you can send back to '
               . 'edit it. '
               . 'llm_driver_config_id, speech_driver_config_id and voice_message_retention_count are '
               . 'refused, and the whole patch is refused with them. '
               . '`notes` is intentionally not accepted here — use write_notes. '
               . '`is_favorite` is not accepted either — the favourite toggle is per-user '
               . '(POST/DELETE /api/v1/agents/{id}/favorite). '
               . 'Ignored by every other operation; omit this key entirely when calling '
               . 'read_notes, write_notes, write_notes_overwrite, get_available_tools, '
               . 'configure_tools, read_agent, list_agents, or create_agent.',
    required: ['update_agent'],
)]
#[ToolParameter(
    name: 'content',
    type: 'string',
    description: 'ONLY for write_notes and write_notes_overwrite: the markdown segment to '
              . 'write. Combined with `mode` against the current notes. Ignored by every '
              . 'other operation; omit this key entirely when calling read_notes, '
              . 'update_agent, get_available_tools, configure_tools, create_agent, '
              . 'read_agent, or list_agents.',
    required: ['write_notes', 'write_notes_overwrite'],
)]
#[ToolParameter(
    name: 'mode',
    type: 'string',
    description: 'ONLY for write_notes: how to combine `content` with the existing notes. '
              . '`append` (default, safe) keeps existing notes and adds new content; '
              . '`prepend` puts new content before. Wholesale replacement is a separate '
              . '`write_notes_overwrite` operation (requires operator approval). Ignored by '
              . 'every other operation.',
    required: false,
    enum: ['append', 'prepend'],
    default: 'append',
)]
#[ToolParameter(
    name: 'payload',
    type: 'object',
    description: 'ONLY for create_agent: a slim Agent record — top-level '
              . '`name` (required), `description`, `system_prompt`, `max_steps`, '
              . '`default_effort`, `allow_followup`, `retry_after_minutes`, `max_retries`. '
              . 'Do NOT nest fields under `agent{}` and do NOT send `tools[]` or '
              . '`required_plugins` — the LLM-facing flow is two-phase '
              . '(create_agent → configure_tools(agent_id: N) → '
              . 'read_agent(agent_id: N)). The full Agent Template shape '
              . '(with id/version/agent{}/tools[]/required_plugins) is reserved '
              . 'for the operator-upload endpoint at '
              . 'POST /api/v1/agent-templates/import. '
              . 'See the agent-creation skill (skill action: read, name: '
              . 'agent-creation, filename: SKILL.md) for the exact shape and '
              . 'Common-mistakes table. Ignored by every other operation.',
    required: ['create_agent'],
)]
#[ToolParameter(
    name: 'tools',
    type: 'array',
    description: 'ONLY for configure_tools: a list of `{ tool_class, enabled, settings, operations: [...] }` entries. '
              . '`tool_class` is the FQCN of a tool this install has — take it from `get_available_tools`, '
              . 'since a name that resolves to no class is refused. '
              . 'Each operation entry may set `enabled` (default true) and `auto_approve` (default false). '
              . 'A tool with `enabled: false` removes it from the agent; OMITTING `enabled` leaves the tool '
              . 'as it is, so an entry carrying only `settings` or `operations` never grants the tool by accident. '
              . '`enabled` takes true / false, the strings "true" / "false", or 0 / 1 — some providers '
              . 'flatten scalars into strings, and a quoted value is read as the value it names rather than '
              . 'as truthy, so a revocation still revokes. A value naming no flag ("yes", 2) is refused. '
              . '`settings` is an object of `{setting_key: value}` for the tool\'s own settings (keys are validated; '
              . 'a multi-select such as the skill tool\'s `allowed_skills` takes an array of strings, a '
              . 'toggle takes the same spellings as `enabled`, and a select takes only one of the '
              . 'option keys it declares — anything else is refused, naming the legal ones). '
              . 'IMPORTANT: a settings write REPLACES the value at that key outright — it does not merge or append. '
              . 'Send the whole list you want, and remember that the value lands at the agent level, so entries '
              . 'inherited from a group or user level stop being inherited from here on. '
              . 'An empty list changes nothing. To revoke everything, read the current tools and send each one '
              . 'with `enabled: false`. '
              . 'Ignored by every other operation; omit this key entirely when calling '
              . 'read_notes, write_notes, write_notes_overwrite, update_agent, '
              . 'get_available_tools, create_agent, list_agents, or read_agent.',
    required: ['configure_tools'],
    items: [
        'type' => 'object',
        'properties' => [
            'tool_class' => ['type' => 'string', 'description' => 'FQCN of the tool to configure, from `get_available_tools`.'],
            'enabled'    => ['type' => 'boolean', 'description' => 'Enable the tool; `false` removes it. Boolean, but the strings "true"/"false" and 0/1 are also accepted. Omit to leave enablement unchanged.'],
            'settings'   => ['type' => 'object', 'description' => 'Tool setting key => value pairs; replaces each named key outright.'],
            'operations' => [
                'type'        => 'array',
                'description' => 'Per-operation enablement overrides for this tool.',
                'items'       => [
                    'type'       => 'object',
                    'properties' => [
                        'name'         => ['type' => 'string', 'description' => 'Operation name as declared on the tool.'],
                        'enabled'      => ['type' => 'boolean', 'description' => 'Enable this operation (default true). Strings "true"/"false" and 0/1 also accepted.'],
                        'auto_approve' => ['type' => 'boolean', 'description' => 'Auto-approve calls to this operation (default false). Strings "true"/"false" and 0/1 also accepted.'],
                    ],
                    'required' => ['name'],
                ],
            ],
        ],
        'required' => ['tool_class'],
    ],
)]
#[ToolParameter(
    name: 'agent_id',
    type: 'integer',
    description: 'Optional target for read_agent, configure_tools, update_agent. '
              . 'For read_agent: numeric primary key returned by `create_agent`; omit to read the calling agent. '
              . 'For configure_tools: numeric primary key of the agent to configure (default: the calling agent). '
              . 'For update_agent: numeric primary key of the agent to patch (default: the calling agent); '
              . 'use this to edit the name / description / system_prompt of any agent whose principal '
              . 'you control — your own, or a group you own or administer. '
              . 'Pass the value from `create_agent` (or `list_agents`) to target a freshly-created agent. '
              . 'An agent id outside that scope returns "agent not found or not owned by this user". '
              . 'Ignored by every other operation.',
    required: false,
)]
final class AgentTool extends AbstractTool
{
    private const AGENT_NOT_FOUND = 'Agent not found.';

    // Centralised so consumers can locate every fail site with a single grep.
    private const CONFIGURE_TOOLS_ERR_PREFIX = 'configure_tools: ';
    private const WRITE_AGENT_ERR_PREFIX     = 'update_agent: ';

    private const AGENT_CREATION_SKILL_HINT      = '(skill action: read, name: agent-creation, filename: SKILL.md)';

    private readonly NotesHandler $notesHandler;

    private readonly CatalogPresenter $catalogPresenter;

    private readonly ConfigurePlanner $configurePlanner;

    private readonly SlimPayloadValidator $payloadValidator;

    private readonly AgentPatchValidator $patchValidator;

    private readonly AgentTargetResolver $targetResolver;

    private readonly PrincipalService $principalService;
    private readonly PrincipalResolver $principalResolver;

    public function __construct(
        private readonly AgentServiceInterface $agentService,
        \Spora\Services\AgentToolSettingsServiceInterface $toolSettings,
        private readonly AgentManifest $manifest,
        ?AgentToolCollaborators $collaborators = null,
        ?PrincipalResolver $principalResolver = null,
        private readonly ?AuthService $authService = null,
        ?PrincipalService $principalService = null,
    ) {
        $this->principalResolver = $principalResolver ?? new PrincipalResolver();
        $principalResolver ??= new PrincipalResolver();
        $collaborators      ??= new AgentToolCollaborators();
        $this->principalService   = $principalService ?? new PrincipalService($principalResolver);
        $this->notesHandler      = $collaborators->notesHandler($agentService);
        $this->catalogPresenter  = $collaborators->catalogPresenter(
            $agentService,
            $toolSettings,
            $principalResolver,
        );
        $this->configurePlanner  = $collaborators->configurePlanner($toolSettings);
        $this->payloadValidator  = $collaborators->payloadValidator();
        $this->patchValidator    = $collaborators->patchValidator();
        $this->targetResolver    = $collaborators->targetResolver();
    }

    public function execute(
        array $arguments,
        int $agentId,
        ?int $taskId = null,
        ?PrincipalContext $context = null,
    ): ToolResult {
        $userId = $context?->ownerUserId;
        $operation = $this->getOperationName($arguments);

        if ($operation === 'read_agent_configuration') {
            return $this->redirectReadAgentConfiguration($agentId, $userId);
        }

        try {
            return match ($operation) {
                'update_agent'              => $this->writeConfiguration($agentId, $userId, $arguments),
                'read_notes'                => $this->notesHandler->read($agentId),
                'write_notes'               => $this->notesHandler->write($agentId, $arguments, 'append'),
                'write_notes_overwrite'     => $this->notesHandler->write($agentId, $arguments, 'overwrite'),
                'get_available_tools'       => $this->catalogPresenter->present($agentId, $userId, $context),
                'create_agent'              => $this->createAgent($agentId, $arguments, $context),
                'configure_tools'           => $this->configureTools($agentId, $userId, $arguments, $context),
                'read_agent'                => $this->readAgent($agentId, $userId, $arguments),
                'list_agents'               => $this->listAgents($agentId, $context),
                default                     => ToolResult::fail("Invalid action '{$operation}'."),
            };
        } catch (EffortValidationException $e) {
            return ToolResult::fail(sprintf('%s: %s', $operation, $e->getMessage()));
        }
    }

    public function describeAction(array $arguments): string
    {
        $operation = (string) ($arguments['action'] ?? $this->getOperationName($arguments));

        return match ($operation) {
            'read_agent_configuration'  => 'Read this agent\'s configuration.',
            'update_agent'              => sprintf(
                'Update agent fields (%s).',
                isset($arguments['agent_id']) && is_scalar($arguments['agent_id']) && (int) $arguments['agent_id'] > 0
                    ? 'agent_id: ' . (int) $arguments['agent_id']
                    : 'calling agent',
            ),
            'read_notes'                => 'Read this agent\'s markdown notes.',
            'write_notes'               => sprintf(
                'Write notes on this agent (mode: %s).',
                (string) ($arguments['mode'] ?? 'append'),
            ),
            'write_notes_overwrite'     => 'Replace the agent\'s notes wholesale (destructive).',
            'get_available_tools'       => 'List available tools with configuration status.',
            'create_agent'              => 'Create a new agent from the provided slim payload.',
            'configure_tools'           => sprintf(
                'Configure this agent\'s toolset (%d entries).',
                is_array($arguments['tools'] ?? null) ? count($arguments['tools']) : 0,
            ),
            'read_agent'                => sprintf(
                'Read agent state (%s).',
                isset($arguments['agent_id']) && is_scalar($arguments['agent_id']) && (int) $arguments['agent_id'] > 0
                    ? 'agent_id: ' . (int) $arguments['agent_id']
                    : 'calling agent',
            ),
            'list_agents'               => 'List every agent visible to the current user — their own, and their groups\'.',
            default                     => sprintf('Agent tool: %s', $operation),
        };
    }

    private function writeConfiguration(int $callingAgentId, ?int $userId, array $arguments): ToolResult
    {
        $targetId = $this->targetResolver->resolveWriteConfigurationTargetId(
            $userId ?? 0,
            $callingAgentId,
            $arguments,
        );
        if ($targetId instanceof ToolResult) {
            return $targetId;
        }
        $patch = $this->normalisedPatch($arguments);
        if ($patch instanceof ToolResult) {
            return $patch;
        }
        $agent = $this->agentService->updateAgentByAgentId($targetId, $patch);

        return $agent === null
            ? ToolResult::fail(self::AGENT_NOT_FOUND)
            : $this->renderManifestResult($agent);
    }

    /**
     * The patch to write, with every field coerced and range-checked.
     *
     * @param  array<string, mixed> $arguments
     * @return array<string, mixed>|ToolResult
     */
    private function normalisedPatch(array $arguments): array|ToolResult
    {
        $patch = self::buildWriteConfigurationPatch($arguments);
        if ($patch === null) {
            return $this->notesOnlyPatchFail($arguments);
        }

        return $this->patchValidator->normalise($patch);
    }

    private function notesOnlyPatchFail(array $arguments): ToolResult
    {
        // `notes` is intentionally not writable through this surface — it
        // goes through write_notes / write_notes_overwrite. The "only
        // notes" distinction tells the LLM which retry to send.
        $patch = (array) ($arguments['agent'] ?? []);
        $hadOnlyNotes = array_keys($patch) === ['notes'];
        $message = $hadOnlyNotes
            ? 'no editable fields after `notes` was stripped. Use write_notes to mutate notes.'
            : 'agent object is required.';
        return ToolResult::fail(self::WRITE_AGENT_ERR_PREFIX . $message);
    }

    /**
     * @param  array<string, mixed> $arguments
     * @return array<string, mixed>|null
     */
    private static function buildWriteConfigurationPatch(array $arguments): ?array
    {
        $patch = (array) ($arguments['agent'] ?? []);
        unset($patch['notes']);
        return $patch === [] ? null : $patch;
    }

    private function renderManifestResult(Agent $agent): ToolResult
    {
        $manifest = $this->manifest->toArray($agent);
        return ToolResult::ok(AgentManifestRenderer::markdown($manifest), $manifest);
    }

    /**
     * Enumerate the calling agent's owner agents as a slim
     * {agent_id, name, description}[] list. The user scope is
     * derived from the supplied `PrincipalContext` (`runnerUserId`
     * so the LLM sees the agents owned by the user who triggered
     * this turn) and falls back to a fresh resolver + agent row
     * lookup for the legacy code path. The only nullable path is a
     * missing agent row, which is already a system-level error.
     */
    private function listAgents(int $agentId, ?PrincipalContext $context): ToolResult
    {
        $agent = $this->agentService->getAgentByAgentId($agentId);
        if ($agent === null) {
            return ToolResult::fail(self::AGENT_NOT_FOUND);
        }

        $resolver = $this->principalResolver;
        if ($context === null) {
            $context = $resolver->resolveForToolExecute($agentId);
        }

        $userId = $context->runnerUserId
            ?? $resolver->ownerUserId((int) $agent->principal_id)
            ?? $this->authService?->currentUserId();

        if ($userId === null) {
            return ToolResult::fail(self::AGENT_NOT_FOUND);
        }

        $rows = $this->agentService->getAgentsForUser($userId);
        $slim = array_map(
            static function (array $a): array {
                return [
                    'agent_id'    => $a['id'] ?? null,
                    'name'        => $a['name'] ?? null,
                    'description' => $a['description'] ?? null,
                    'is_archived' => (bool) ($a['is_archived'] ?? false),
                ];
            },
            $rows,
        );

        $content = $slim === []
            ? 'No agents visible to the current user.'
            : $this->renderAgentsList($slim);

        return ToolResult::ok($content, ['agents' => $slim]);
    }

    /**
     * Archived agents stay in the list, flagged rather than hidden: the
     * service layer is deliberately filter-free so the dashboard and this
     * tool share one payload, and `update_agent` can unarchive — so hiding
     * them would make an archived agent unreachable and permanent. The flag
     * is what stops a retired agent reading as a normal candidate.
     *
     * @param  list<array{agent_id: int|string|null, name: string|null, description: string|null, is_archived: bool}> $slim
     */
    private function renderAgentsList(array $slim): string
    {
        $lines = [count($slim) . ' agent(s) visible to the current user:'];
        foreach ($slim as $row) {
            $name = (string) ($row['name'] ?? '(unnamed)');
            $id   = $row['agent_id'] === null ? '#?' : '#' . (int) $row['agent_id'];
            $desc = isset($row['description']) && $row['description'] !== ''
                ? ' — ' . $row['description']
                : '';
            $archived = $row['is_archived'] ? ' (archived)' : '';
            $lines[] = "- {$id} {$name}{$archived}{$desc}";
        }
        return implode("\n", $lines);
    }

    /**
     * The new agent inherits the calling agent's principal — async callers
     * don't have a session, and the owner is the principal that
     * "created" the agent. The trust anchor is the calling agent row; the
     * principal/owner user id are derived from `PrincipalContext` so the
     * agent is owned by the same principal the calling agent belongs to.
     *
     * @param array<string, mixed> $arguments
     */
    private function createAgent(int $callingAgentId, array $arguments, ?PrincipalContext $context): ToolResult
    {
        $prepared = $this->prepareCreateAgentInputs($callingAgentId, $arguments, $context);
        if ($prepared instanceof ToolResult) {
            return $prepared;
        }
        [$userId, $principalId, $data] = $prepared;

        $agent = $this->agentService->createAgent($userId, $data, $principalId);
        $intro = "Created agent #{$agent->id} ('{$agent->name}'). "
               . "Configure tools next with `configure_tools(agent_id: {$agent->id}, tools: [...])` "
               . "and verify with `read_agent(agent_id: {$agent->id})`.";
        $manifest = $this->manifest->toArray($agent);
        return ToolResult::ok(
            $intro . "\n\n" . AgentManifestRenderer::markdown($manifest),
            $manifest,
        );
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{0: int, 1: int, 2: array<string, mixed>}|ToolResult
     */
    private function prepareCreateAgentInputs(int $callingAgentId, array $arguments, ?PrincipalContext $context): array|ToolResult
    {
        $callingAgent = $this->agentService->getAgentByAgentId($callingAgentId);
        if ($callingAgent === null) {
            return ToolResult::fail(self::AGENT_NOT_FOUND);
        }

        return $this->resolveCreateAgentInputs($callingAgent, $callingAgentId, $arguments, $context);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{0: int, 1: int, 2: array<string, mixed>}|ToolResult
     */
    private function resolveCreateAgentInputs(Agent $callingAgent, int $callingAgentId, array $arguments, ?PrincipalContext $context): array|ToolResult
    {
        $data = $this->payloadValidator->validateCreateAgentPayload($arguments);
        if ($data instanceof ToolResult) {
            return $data;
        }

        $resolver = $this->principalResolver;
        if ($context === null) {
            $context = $resolver->resolveForToolExecute($callingAgentId);
        }

        $principalId = $context->principalId ?: (int) $callingAgent->principal_id;
        $userId = $context->ownerUserId
            ?? $resolver->ownerUserId($principalId)
            ?? $this->authService?->currentUserId();

        if ($userId === null) {
            return ToolResult::fail(self::AGENT_NOT_FOUND);
        }

        return [$userId, $principalId, $data];
    }

    /**
     * Two-phase complement to {@see self::createAgent()}: the LLM creates
     * the skeletal agent first, then calls `configure_tools` to enable
     * tools and per-operation overrides — avoids forcing N nested
     * decisions (one per `tools[i].operations[j]`) inside a single
     * approved call.
     *
     * @param array<string, mixed> $arguments
     */
    private function configureTools(
        int $agentId,
        ?int $userId,
        array $arguments,
        ?PrincipalContext $context,
    ): ToolResult {
        $prepared = $this->resolveConfigureToolsContext($userId, $agentId, $arguments, $context);
        if ($prepared instanceof ToolResult) {
            return $prepared;
        }

        [$target, $plan] = $prepared;
        $applied = $this->configurePlanner->apply($target->id, $userId, $plan);
        if ($applied instanceof ToolResult) {
            return $applied;
        }
        return $this->renderFreshAgentAfterConfigure($userId, $target->id);
    }

    /**
     * @param  array<string, mixed> $arguments
     * @return array{0: Agent, 1: list<mixed>}|ToolResult
     */
    private function resolveConfigureToolsContext(
        ?int $userId,
        int $agentId,
        array $arguments,
        ?PrincipalContext $context,
    ): array|ToolResult {
        $entries = $this->runConfigureToolsPrecheck($userId, $arguments);
        if ($entries instanceof ToolResult) {
            return $entries;
        }

        $plan = $this->configurePlanner->buildPlan(
            $entries,
            $this->executingPrincipalId($agentId, $context),
        );
        if ($plan instanceof ToolResult) {
            return $plan;
        }

        $target = $this->targetResolver->resolveAgentToolTarget($userId, $agentId, $arguments);
        return $target instanceof ToolResult ? $target : [$target, $plan];
    }

    /**
     * The principal whose skills a `configure_tools` write may name.
     *
     * Same resolution as the `skill` tool's read gate: the execution's context,
     * else the calling agent's own principal, and an unresolvable one becomes
     * `null` so every name fails closed. No user id is consulted — a group agent
     * triggered by one member must resolve against the group, not that
     * member's personal principal.
     */
    private function executingPrincipalId(int $callingAgentId, ?PrincipalContext $context): ?int
    {
        $resolved = $context ?? $this->principalResolver->resolveForToolExecute($callingAgentId);

        return $resolved->isResolvable() ? $resolved->principalId : null;
    }

    /**
     * Original check order: userId, then `tools` array shape.
     *
     * @param  array<string, mixed>          $arguments
     * @return list<mixed>|ToolResult
     */
    private function runConfigureToolsPrecheck(?int $userId, array $arguments): array|ToolResult
    {
        if ($userId === null) {
            return ToolResult::fail('configure_tools requires an authenticated user.');
        }

        $entries = WrappedList::unwrapToList($arguments['tools'] ?? []);
        if (!is_array($entries) || ($entries !== [] && !array_is_list($entries))) {
            return ToolResult::fail(self::CONFIGURE_TOOLS_ERR_PREFIX . '`tools` must be an array.');
        }

        return $entries;
    }

    private function renderFreshAgentAfterConfigure(int $userId, int $agentId): ToolResult
    {
        // Migration 0067: an agent is owned by a principal, not a user.
        // Re-read by id and verify the caller controls its principal.
        $fresh = Agent::where('id', $agentId)->first();
        if ($fresh === null) {
            return ToolResult::fail(self::AGENT_NOT_FOUND);
        }
        if (!$this->principalService->callerControlsPrincipal($userId, (int) $fresh->principal_id)) {
            return ToolResult::fail(self::AGENT_NOT_FOUND);
        }
        return $this->renderManifestResult($fresh);
    }

    /**
     * Cross-user reads are refused; omitted `agent_id` resolves to the
     * calling agent.
     *
     * @param array<string, mixed> $arguments
     */
    private function readAgent(int $callingAgentId, ?int $userId, array $arguments): ToolResult
    {
        if ($userId === null) {
            return ToolResult::fail('read_agent requires an authenticated user.');
        }
        $target = $this->targetResolver->resolveAgentToolTarget($userId, $callingAgentId, $arguments);
        return $target instanceof ToolResult
            ? $target
            : $this->renderManifestResult($target);
    }

    /**
     * Soft-redirect for the deprecated `read_agent_configuration` name;
     * hard-remove in a later release.
     */
    private function redirectReadAgentConfiguration(int $callingAgentId, ?int $userId): ToolResult
    {
        $result = $this->readAgent($callingAgentId, $userId, []);
        if (!$result->success) {
            return $result;
        }
        return ToolResult::ok(
            "_(deprecated: read_agent_configuration — use `read_agent` without `agent_id`)_\n\n"
            . $result->content,
            $result->data,
        );
    }
}
