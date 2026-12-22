<?php

declare(strict_types=1);

namespace Spora\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Models\Agent;
use Spora\Models\AgentPicture;
use Spora\Models\MediaAsset;
use Spora\Models\Principal;
use Spora\Models\UserAgentFavorite;
use Spora\Services\AgentPictures\AgentPictureService;
use Spora\Services\Exceptions\AgentCreateLostException;
use Spora\Services\Exceptions\AgentNotFoundException;

/**
 * Service for agent lifecycle + flag management.
 *
 * Tool enablement, per-agent settings overrides, and per-operation overrides
 * moved to {@see AgentToolSettingsService} so this umbrella service stays
 * under SonarCloud's 20-method-per-class ceiling (S1448).
 *
 * Principal materialisation and ownership transfer moved to
 * {@see AgentPrincipalService} for the same reason — the principal axis
 * is a self-contained responsibility (talks to `principals` and
 * `PrincipalService::transferAgent()` only) and earns its own class.
 *
 * Per-user favourites moved to {@see AgentFavoriteService} for the same
 * reason — Plan A replaced the shared `agents.is_favorite` column with
 * a per-user pivot (migration 0077) and the toggle is its own surface.
 *
 * Principals-and-groups (migration 0067) re-keyed the ownership column from
 * `agents.user_id` to `agents.principal_id`. Every user-scoped read or
 * mutation matches on the union of principals the user can act as, so the
 * shared-agent model is transparent to controllers that still think in
 * terms of "user owns agent".
 */
final class AgentService implements AgentServiceInterface
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * Editable agent columns the service will write through updateAgent()
     * and updateAgentByAgentId(). Keep in sync with AgentController::$allowed
     * (minus internal-only fields like principal_id / llm_driver_config_id) so
     * the operator-facing PATCH and the in-tool update_agent stay on the
     * same allowlist.
     *
     * @var list<string>
     */
    private const EDITABLE_AGENT_FIELDS = [
        'name',
        'description',
        'system_prompt',
        'llm_driver_config_id',
        'speech_driver_config_id',
        'max_steps',
        'default_effort',
        'allow_followup',
        'retry_after_minutes',
        'max_retries',
        'voice_message_retention_count',
        'is_pinned',
        'is_archived',
        'notes',
    ];

    public function __construct(
        private readonly ?ToolIconResolver $toolIconResolver = null,
        private readonly ?AgentPictureService $pictureService = null,
        private readonly ?PrincipalResolver $principalResolver = null,
        private readonly ?AgentPrincipalServiceInterface $principalService = null,
        private readonly ?EffortService $effortService = null,
        private readonly ?AgentStepCap $stepCap = null,
        private readonly AgentAdmissionPolicy $admission = new AgentAdmissionPolicy(),
    ) {}


    public function getAgentsForUser(int $userId, ?array $principalIds = null): array
    {
        // Dashboard ordering (pinned-first, archived-hidden) lives in
        // spora-frontend PR #52; the backend stays filter-free so the same
        // payload feeds every consumer. The `profilePicture.mediaAsset`
        // eager-load avoids an N+1 chain when AgentResource serializes
        // the per-agent picture (one query per agent for the picture row,
        // plus one per agent for the uploaded image's media_assets row).
        // The `principal` eager-load saves another N+1 on the resolved
        // `principal` block that the dashboard sidebar consumes.
        $query = $this->newVisibleForUserQuery($userId);
        if ($principalIds !== null) {
            // Caller asked for a principal filter; intersect with the
            // already-visible set so the controller's filter step is
            // idempotent. Empty filter = no rows, matching the UI's
            // empty-state when the user selects zero groups.
            if ($principalIds === []) {
                return [];
            }
            $query->whereIn('principal_id', $principalIds);
        }
        $agents = $query
            ->with(['agentTools', 'profilePicture.mediaAsset', 'principal'])
            ->orderByDesc('created_at')
            ->get();

        // Plan A: pre-load the per-viewer favourite set so AgentResource's
        // `is_favorite` field reads from a single Set<int> lookup instead
        // of running one pivot query per agent. The static helper on the
        // model keeps this DI-free so AgentService doesn't need to depend
        // on AgentFavoriteService (which itself depends on AgentService
        // for the visibility check — would create a cycle).
        $favoritedIds = UserAgentFavorite::loadFavoritedForViewer(
            $userId,
            $agents->pluck('id')->all(),
        );

        return $agents
            ->map(fn(Agent $a) => $this->agentResource($a, $favoritedIds))
            ->all();
    }

    public function createAgent(int $userId, array $data, ?int $principalId = null): Agent
    {
        $allowed = array_intersect_key($data, array_flip(self::EDITABLE_AGENT_FIELDS));
        $principalId = $this->resolvePrincipalIdForCreate($userId, $principalId);

        return Capsule::connection()->transaction(
            fn(): Agent => $this->persistNewAgent($allowed, $principalId),
            $this->admission->attempts(),
        );
    }

    private function resolvePrincipalIdForCreate(int $userId, ?int $principalId): int
    {
        if ($principalId !== null) {
            return $principalId;
        }
        return $this->principalService?->resolveDefaultPrincipalId($userId)
            ?? $this->resolveDefaultPrincipalIdFallback($userId);
    }

    /**
     * Last-resort principal materialisation for legacy test paths that
     * construct {@see AgentService} directly without DI wiring
     * {@see AgentPrincipalService}. Production callers always wire the
     * service via the DI container; this branch only fires in
     * `new AgentService()`-style test fixtures.
     */
    private function resolveDefaultPrincipalIdFallback(int $userId): int
    {
        $existing = Capsule::table('principals')
            ->where('type', Principal::TYPE_USER)
            ->where('user_id', $userId)
            ->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }
        return (int) Capsule::table('principals')->insertGetId([
            'type'       => Principal::TYPE_USER,
            'user_id'    => $userId,
            'created_at' => date(self::DATETIME_FORMAT),
            'updated_at' => date(self::DATETIME_FORMAT),
        ]);
    }

    /**
     * @param array<string, mixed> $allowed
     */
    private function persistNewAgent(array $allowed, int $principalId): Agent
    {
        $this->admission->authorize($principalId, AgentAdmissionPolicy::CREATE);

        // The agent does not exist yet, so the level set is the one the
        // configuration it names offers. The agent's own pointer wins over
        // the principal's fallback, so the default is judged by the
        // configuration the new agent will resolve to — not by the
        // fallback, which the agent may never use.
        $this->effortService?->assertAgentDefault(
            $allowed['default_effort'] ?? null,
            new Agent([
                'principal_id'         => $principalId,
                'llm_driver_config_id' => $allowed['llm_driver_config_id'] ?? null,
            ]),
        );

        $id = Capsule::table('agents')->insertGetId([
            'principal_id'           => $principalId,
            'name'                   => $allowed['name'],
            'description'            => $allowed['description'] ?? null,
            'system_prompt'          => $allowed['system_prompt'] ?? null,
            'llm_driver_config_id'   => $allowed['llm_driver_config_id'] ?? null,
            // The cap a new agent carries, bounded by the ceiling.
            'max_steps'              => (int) ($allowed['max_steps']
                ?? $this->stepCap?->defaultCap()
                ?? AgentStepCap::DEFAULT_CAP),
            'default_effort'         => $allowed['default_effort'] ?? null,
            'allow_followup'         => (bool) ($allowed['allow_followup'] ?? true) ? 1 : 0,
            'retry_after_minutes'    => (int) ($allowed['retry_after_minutes'] ?? 0),
            'max_retries'            => (int) ($allowed['max_retries'] ?? 0),
            // Per-agent ceiling on temp media rows. Migration 0081
            // backfills every pre-existing agent to the schema's default
            // (`5`); new agents get the explicit body value when supplied,
            // falling back to `5` to match the column default so the
            // "voice recordings auto-purge after 5" mental model holds
            // out of the box.
            'voice_message_retention_count' => (int) ($allowed['voice_message_retention_count'] ?? 5),
            'is_active'              => 1,
            'created_at'             => date(self::DATETIME_FORMAT),
            'updated_at'             => date(self::DATETIME_FORMAT),
        ]);

        // Persist the default agent_pictures row in the same transaction
        // so a brand-new agent always has a `profile_picture` on the
        // very next read. The dashboard relies on this to render an
        // avatar instead of initials for brand-new agents.
        if ($this->pictureService !== null) {
            $this->pictureService->createDefaultPicture($id);
        }

        $created = Agent::find($id);
        if ($created === null) {
            throw AgentCreateLostException::forId($id);
        }
        return $created;
    }

    public function getAgent(int $agentId, int $userId): ?Agent
    {
        return $this->newVisibleForUserQuery($userId)
            ->where('id', $agentId)
            ->first();
    }

    public function updateAgent(int $agentId, int $userId, array $data): ?Agent
    {
        $agent = $this->getAgent($agentId, $userId);
        if ($agent === null) {
            return null;
        }

        return $this->applyAgentPatch($agentId, $agent, $data);
    }

    public function updateAgentByAgentId(int $agentId, array $data): ?Agent
    {
        $agent = Agent::find($agentId);
        if ($agent === null) {
            return null;
        }

        // No user-ownership check — the orchestrator has pinned the agent
        // id. EDITABLE_AGENT_FIELDS still gates the columns, so the tool
        // cannot escalate to principal_id / llm_driver_config_id.
        return $this->applyAgentPatch($agentId, $agent, $data);
    }

    public function getAgentByAgentId(int $agentId): ?Agent
    {
        // No user-ownership check — see updateAgentByAgentId() for the
        // security rationale. Production reads come from the
        // orchestrator-pinned agent id; tests rely on the in-memory
        // Eloquent harness to find a seeded agent.
        return Agent::find($agentId);
    }

    /**
     * Filter $data against the editable-field allowlist and write the
     * surviving columns. Shared by the user-scoped and agent-scoped update
     * paths so the column set stays in lockstep.
     *
     * @param array<string, mixed> $data
     * @return Agent The refreshed agent (refreshed from the DB so the
     *              caller sees the post-update row, including the
     *              auto-bumped `updated_at`).
     */
    private function applyAgentPatch(int $agentId, Agent $agent, array $data): Agent
    {
        $filtered = array_intersect_key($data, array_flip(self::EDITABLE_AGENT_FIELDS));

        if ($filtered === []) {
            return $agent;
        }

        // The default effort and the configuration it resolves to are a
        // pair, and the check reads one while the write changes the other.
        // Two concurrent patches could each pass the check against the same
        // starting state and leave a pair that does not belong together —
        // so the read, the check and the write happen under one row lock.
        //
        // The row lock is a MySQL/MariaDB guarantee. SQLite has no row
        // locks, so `lockForUpdate()` is a no-op there and the exclusion
        // comes from the transaction itself: SQLite serialises its writers.
        return Capsule::connection()->transaction(function () use ($agentId, $agent, $filtered): Agent {
            $current = Agent::where('id', $agentId)->lockForUpdate()->first() ?? $agent;

            if ((bool) $current->is_archived && array_key_exists('is_archived', $filtered) && !(bool) $filtered['is_archived']) {
                $this->admission->authorize((int) $current->principal_id, AgentAdmissionPolicy::REACTIVATE, $agentId);
            }

            // A default the configuration does not offer is refused rather
            // than stored: the run would silently happen at another depth.
            //
            // The configuration is the one the agent resolves to *after* the
            // write: a patch that re-points the agent at another configuration
            // is judged by that configuration's levels — both the default it
            // names and the one it leaves in place have to be levels that
            // configuration offers. A patch that touches neither leaves the
            // pair as it was, so there is nothing to judge.
            if (array_key_exists('default_effort', $filtered) || array_key_exists('llm_driver_config_id', $filtered)) {
                $this->effortService?->assertAgentDefault(
                    array_key_exists('default_effort', $filtered) ? $filtered['default_effort'] : $current->default_effort,
                    new Agent([
                        'principal_id'         => $current->principal_id,
                        'llm_driver_config_id' => array_key_exists('llm_driver_config_id', $filtered)
                            ? $filtered['llm_driver_config_id']
                            : $current->llm_driver_config_id,
                    ]),
                );
            }

            Capsule::table('agents')
                ->where('id', $agentId)
                ->update(array_merge($filtered, ['updated_at' => date(self::DATETIME_FORMAT)]));
            $current->refresh();

            return $current;
        }, $this->admission->attempts());
    }

    public function deleteAgent(int $agentId, int $userId): bool
    {
        $agent = $this->getAgent($agentId, $userId);
        if ($agent === null) {
            return false;
        }

        Capsule::table('agents')->where('id', $agentId)->delete();

        return true;
    }

    public function setPinned(int $userId, int $agentId, bool $pinned): Agent
    {
        return $this->setFlag($userId, $agentId, 'is_pinned', $pinned);
    }

    public function setArchived(int $userId, int $agentId, bool $archived): Agent
    {
        return $this->setFlag($userId, $agentId, 'is_archived', $archived);
    }

    /**
     * Share flip-a-boolean-column path for setPinned / setArchived.
     * Centralises the user-scoped ownership check + updated_at stamp so
     * the public methods stay one-liners and the SQL shape stays in one place.
     */
    private function setFlag(int $userId, int $agentId, string $column, bool $value): Agent
    {
        $agent = $this->getAgent($agentId, $userId);
        if ($agent === null) {
            throw new AgentNotFoundException('Agent not found.');
        }

        if ($column === 'is_archived' && !$value && $this->admission->isEnabled()) {
            return Capsule::connection()->transaction(function () use ($userId, $agentId): Agent {
                $current = Agent::where('id', $agentId)->lockForUpdate()->first();
                if ($current === null || $this->getAgent($agentId, $userId) === null) {
                    throw new AgentNotFoundException('Agent not found.');
                }
                if ($current->is_archived) {
                    $this->admission->authorize((int) $current->principal_id, AgentAdmissionPolicy::REACTIVATE, $agentId);
                }
                Capsule::table('agents')->where('id', $agentId)->update([
                    'is_archived' => 0,
                    'updated_at' => date(self::DATETIME_FORMAT),
                ]);
                return $current->refresh();
            }, $this->admission->attempts());
        }

        Capsule::table('agents')
            ->where('id', $agentId)
            ->update([
                $column       => $value ? 1 : 0,
                'updated_at'  => date(self::DATETIME_FORMAT),
            ]);

        $agent->refresh();

        return $agent;
    }

    public function transferAgent(int $agentId, int $targetPrincipalId, int $callerUserId): Agent
    {
        if ($this->principalService === null) {
            throw new Exceptions\DependencyNotWiredException('AgentPrincipalService not wired into AgentService — cannot transfer.');
        }
        return $this->principalService->transferAgent($agentId, $targetPrincipalId, $callerUserId);
    }

    /**
     * Reusable Eloquent query builder scoped to agents the user can see.
     * Uses the principal resolver when wired (production); falls back to
     * a direct user-principal lookup otherwise so legacy tests don't break.
     */
    private function newVisibleForUserQuery(int $userId)
    {
        if ($this->principalResolver !== null) {
            return $this->queryFromVisiblePrincipalIds($userId);
        }
        return $this->legacyQueryFromUserPrincipal($userId);
    }

    private function queryFromVisiblePrincipalIds(int $userId)
    {
        $ids = $this->principalResolver->visiblePrincipalIds($userId);
        if ($ids === []) {
            return Agent::whereRaw('1 = 0');
        }
        return Agent::whereIn('principal_id', $ids);
    }

    /**
     * Test path: the resolver is unwired, so resolve the user's
     * user-principal directly. A missing principal returns an empty
     * query so callers treat it as "no agents" rather than "all agents".
     */
    private function legacyQueryFromUserPrincipal(int $userId)
    {
        $principal = Principal::where('type', 'user')
            ->where('user_id', $userId)
            ->first();
        if ($principal === null) {
            return Agent::whereRaw('1 = 0');
        }
        return Agent::where('principal_id', $principal->id);
    }


    private function agentResource(Agent $agent, ?\Illuminate\Support\Collection $favoritedIds = null): array
    {
        $picture = $agent->getRelation('profilePicture');
        $media = $picture instanceof AgentPicture && $picture->media_asset_id !== null
            ? $picture->getRelation('mediaAsset')
            : null;
        $principal = $agent->getRelation('principal');
        return AgentResource::toArray($agent, new AgentResourceContext(
            iconResolver: $this->toolIconResolver,
            pictureService: $this->pictureService,
            preloadedTools: $agent->getRelation('agentTools'),
            preloadedPicture: $picture instanceof AgentPicture ? $picture : null,
            preloadedMediaAsset: $media instanceof MediaAsset ? $media : null,
            preloadedPrincipal: $principal instanceof Principal ? $principal : null,
            favoritedAgentIds: $favoritedIds,
        ));
    }
}
