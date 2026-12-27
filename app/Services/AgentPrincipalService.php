<?php

declare(strict_types=1);

namespace Spora\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use PDOException;
use Spora\Models\Agent;
use Spora\Models\Principal;
use Spora\Services\Exceptions\DependencyNotWiredException;
use Spora\Tools\SubAgentTool;
use Spora\Tools\ToolSettingSchema;

/**
 * Principal-aware slice of the agent lifecycle: materialising the
 * per-user principal that new agents belong to, and re-keying an
 * existing agent onto a different principal via the transfer endpoint.
 *
 * Split out of {@see AgentService} so the umbrella stays under the
 * SonarCloud S1448 20-method-per-class ceiling. The principal axis is
 * a self-contained responsibility — it talks to `principals` and
 * `PrincipalService::transferAgent()` only — so the boundary is real
 * and not a count-shuffling trait.
 */
final class AgentPrincipalService implements AgentPrincipalServiceInterface
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly ?PrincipalService $principalService = null,
        private readonly ?ToolConfigServiceInterface $toolConfigService = null,
    ) {}

    public function transferAgent(int $agentId, int $targetPrincipalId, int $callerUserId): Agent
    {
        if ($this->principalService === null) {
            throw new DependencyNotWiredException('PrincipalService not wired into AgentPrincipalService — cannot transfer.');
        }

        // Wrap the whole transfer (agent row + task rows + handover
        // allowlist prune) in a single transaction. PrincipalService::
        // transferAgent already opens its own transaction; on Capsule,
        // nested calls become savepoints, so the bulk task UPDATE here
        // rolls back atomically with the agent update if anything below
        // it throws. Result: the agent, its tasks, and the LLM-facing
        // handover allowlist all move to the new principal together — or
        // none of them do.
        return Capsule::connection()->transaction(function () use ($agentId, $targetPrincipalId, $callerUserId): Agent {
            $agent = $this->principalService->transferAgent($agentId, $targetPrincipalId, $callerUserId);

            // Propagate the new ownership to every task row that belongs
            // to this agent. `tasks.principal_id` drives visibility +
            // per-task action gating — without this bulk update the
            // inherited runs would stay attributed to the old principal
            // and the new owner wouldn't see them in their "My Tasks"
            // list.
            //
            // `tasks.trigger_user_id` is intentionally NOT touched: the
            // historical "user X started this chat" attribution outlives
            // ownership changes (post-0073 schema split).
            Capsule::table('tasks')
                ->where('agent_id', $agent->id)
                ->where('principal_id', '!=', $targetPrincipalId)
                ->update([
                    'principal_id' => $targetPrincipalId,
                    // A round trip back to the original owner still invalidates its old work.
                    'execution_revision' => Capsule::raw('execution_revision + 1'),
                ]);

            // After a successful transfer the agent's principal_id may
            // have changed; any per-agent override on SubAgentTool holds
            // a `allowed_target_agents` list that the operator picked
            // before the transfer — those ids now belong to the OLD
            // principal and would be rejected by SubAgentTool::
            // sharePrincipal() at runtime. Prune them up-front so the
            // LLM-facing tool definition reflects the new principal
            // scope immediately, instead of silently failing every
            // handover until the operator notices.
            //
            // No-op when the transfer was a no-op (source == target
            // principal_id) — the prune is a no-op itself when the
            // agent's override doesn't reference any cross-principal ids.
            $this->pruneHandoverAllowlist((int) $agent->id, $targetPrincipalId);

            return $agent;
        }, $this->principalService->admissionPolicy()->attempts());
    }

    /**
     * Prune the per-agent SubAgentTool override so the
     * `allowed_target_agents` list no longer references agents in a
     * principal other than `$newPrincipalId`. Public so the behaviour
     * is unit-testable in isolation; the runtime entry point is
     * {@see transferAgent()}.
     *
     * Returns the number of agent ids removed, or 0 if nothing
     * matched (no override row, no agent-id settings, or every target
     * already shared the new principal).
     */
    public function pruneHandoverAllowlist(int $agentId, int $newPrincipalId): int
    {
        $existing = $this->loadExistingHandoverOverride($agentId);
        if ($existing === null) {
            return 0;
        }

        $agentIdKeys = $this->collectAgentIdSettingKeys(SubAgentTool::class);
        if ($agentIdKeys === []) {
            return 0;
        }

        $removed = $this->filterOutCrossPrincipalTargets($existing, $agentIdKeys, $newPrincipalId);
        if ($removed > 0 && $this->toolConfigService !== null) {
            $this->toolConfigService->putAgentOverride(
                SubAgentTool::class,
                $agentId,
                $existing,
            );
        }
        return $removed;
    }

    /**
     * Returns the decrypted override row for SubAgentTool, or null
     * when there's nothing to prune: no `ToolConfigService` wired
     * (test stubs), no row at all, or a row that decodes to an empty
     * array. Folding all three into a single null sentinel lets
     * {@see pruneHandoverAllowlist()} stay at three returns.
     *
     * @return array<string, mixed>|null
     */
    private function loadExistingHandoverOverride(int $agentId): ?array
    {
        if ($this->toolConfigService === null) {
            return null;
        }
        $existing = $this->toolConfigService->getRawAgentOverride(SubAgentTool::class, $agentId);
        return $existing === [] ? null : $existing;
    }

    /**
     * Walk the tool's `#[ToolSetting]` schema and return the keys of
     * every multi-select setting with `resolveAs === 'agent'` (today
     * that's just SubAgentTool's `allowed_target_agents`, but new tools
     * can declare the same shape without touching this method).
     *
     * @return list<string>
     */
    private function collectAgentIdSettingKeys(string $toolClass): array
    {
        $keys = [];
        foreach (ToolSettingSchema::collect($toolClass) as $setting) {
            if ($setting->type === 'multi-select' && $setting->resolveAs === 'agent') {
                $keys[] = $setting->key;
            }
        }
        return $keys;
    }

    /**
     * Filter each agent-id setting in `$existing` down to entries
     * whose `Agent.principal_id === $newPrincipalId`. Mutates `$existing`
     * in place (callers pass it through to `putAgentOverride`).
     *
     * Short-circuits to 0 when no referenced agent ids were found in
     * the override — saves the `Agent::whereIn` round-trip when the
     * stored list is empty (the common case after a fresh transfer
     * with no operator-configured targets yet).
     *
     * @param  array<string, mixed> $existing
     * @param  list<string> $agentIdKeys
     */
    private function filterOutCrossPrincipalTargets(array &$existing, array $agentIdKeys, int $newPrincipalId): int
    {
        $idsToCheck = [];
        foreach ($agentIdKeys as $key) {
            if (!isset($existing[$key]) || !is_array($existing[$key])) {
                continue;
            }
            foreach ($existing[$key] as $id) {
                $idsToCheck[(int) $id] = true;
            }
        }
        if ($idsToCheck === []) {
            return 0;
        }

        $principalsByAgentId = Agent::whereIn('id', array_keys($idsToCheck))
            ->pluck('principal_id', 'id')
            ->all();

        $totalRemoved = 0;
        foreach ($agentIdKeys as $key) {
            if (!isset($existing[$key]) || !is_array($existing[$key])) {
                continue;
            }
            $before = count($existing[$key]);
            $existing[$key] = array_values(array_filter(
                $existing[$key],
                fn(int $id): bool => isset($principalsByAgentId[$id])
                    && (int) $principalsByAgentId[$id] === $newPrincipalId,
            ));
            $totalRemoved += $before - count($existing[$key]);
        }
        return $totalRemoved;
    }

    /**
     * Resolve the principal id for a new agent when the caller did not
     * supply one explicitly. Prefers the wired `PrincipalService`; falls
     * back to an inline idempotent insert for legacy test paths that
     * construct {@see AgentService} directly without DI.
     */
    public function resolveDefaultPrincipalId(int $userId): int
    {
        if ($this->principalService !== null) {
            return (int) $this->principalService->ensureUserPrincipal($userId)->id;
        }

        return $this->materialiseLegacyUserPrincipal($userId);
    }

    private function materialiseLegacyUserPrincipal(int $userId): int
    {
        $existing = $this->findLegacyUserPrincipal($userId);
        if ($existing !== null) {
            return $existing;
        }

        try {
            return $this->insertLegacyUserPrincipal($userId);
        } catch (PDOException) {
            return $this->recoverLegacyUserPrincipal($userId);
        }
    }

    private function findLegacyUserPrincipal(int $userId): ?int
    {
        $existing = Capsule::table('principals')
            ->where('type', Principal::TYPE_USER)
            ->where('user_id', $userId)
            ->value('id');

        return $existing !== null ? (int) $existing : null;
    }

    private function insertLegacyUserPrincipal(int $userId): int
    {
        return (int) Capsule::table('principals')->insertGetId([
            'type'       => Principal::TYPE_USER,
            'user_id'    => $userId,
            'created_at' => date(self::DATETIME_FORMAT),
            'updated_at' => date(self::DATETIME_FORMAT),
        ]);
    }

    private function recoverLegacyUserPrincipal(int $userId): int
    {
        $existing = $this->findLegacyUserPrincipal($userId);
        if ($existing !== null) {
            return $existing;
        }
        throw new Exceptions\PrincipalMaterialisationException(
            'PrincipalService not wired — could not materialise a user-principal.',
        );
    }
}
