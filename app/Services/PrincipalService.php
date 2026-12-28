<?php

declare(strict_types=1);

namespace Spora\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use PDOException;
use Spora\Agents\AgentTurnGuard;
use Spora\Models\Agent;
use Spora\Models\Group;
use Spora\Models\Principal;
use Spora\Services\Exceptions\AgentBusyException;
use Spora\Services\Exceptions\PrincipalMaterialisationException;
use Spora\Services\Exceptions\TransferTargetNotFoundException;
use Spora\Services\Exceptions\UnauthorizedTransferException;

/**
 * The ownership seam: ensures every user has a user-principal, every group
 * has a group-principal, and mediates agent ownership transfers.
 *
 * `transferAgent()` is the only path through which an agent's `principal_id`
 * changes after creation. The method takes a `lockForUpdate` lock so two
 * concurrent transfers can't both succeed against the same source, and it
 * enforces the "caller must admin source AND own/control target" gate as
 * a single decision so the source and target principals can't be evaded
 * one-at-a-time.
 *
 * Used by `AgentService::createAgent()` to materialise the principal for an
 * agent owner, by `GroupService` to materialise the principal for a new
 * group, and by the controller layer (agent transfer) to satisfy HTTP
 * requests.
 */
final class PrincipalService
{
    private const DB_TIMESTAMP_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly PrincipalResolver $resolver,
        private readonly AgentAdmissionPolicy $admission = new AgentAdmissionPolicy(),
    ) {}

    public function admissionPolicy(): AgentAdmissionPolicy
    {
        return $this->admission;
    }

    /**
     * Get the principal for the given user, creating the row if missing.
     * Idempotent: callers may invoke this on every request without locking.
     *
     * @throws PrincipalMaterialisationException When the user row does
     *         not exist (the FK on `principals.user_id` would otherwise
     *         fail; the principals-and-groups model has no concept of a
     *         "stub user" so we refuse instead of fabricating one).
     */
    public function ensureUserPrincipal(int $userId): Principal
    {
        $existing = Principal::where('type', Principal::TYPE_USER)
            ->where('user_id', $userId)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        if (!Capsule::table('users')->where('id', $userId)->exists()) {
            throw new PrincipalMaterialisationException(
                "Cannot materialise user-principal for user {$userId}: user row does not exist.",
            );
        }

        // The UNIQUE(user_id) index protects against a race; if two parallel
        // requests both find no row and both attempt to insert, only one
        // will commit and the other will throw a duplicate-key error which
        // we catch and re-read.
        try {
            $id = (int) Capsule::table('principals')->insertGetId([
                'type'       => Principal::TYPE_USER,
                'user_id'    => $userId,
                'created_at' => date(self::DB_TIMESTAMP_FORMAT),
                'updated_at' => date(self::DB_TIMESTAMP_FORMAT),
            ]);
        } catch (PDOException) {
            $existing = Principal::where('type', Principal::TYPE_USER)
                ->where('user_id', $userId)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
            throw new PrincipalMaterialisationException("Failed to materialise user-principal for user {$userId}");
        }

        return Principal::findOrFail($id);
    }

    /**
     * Get the principal for the given group, creating it if missing.
     * Group creation is gated upstream — group-principals only exist once
     * the group itself exists (and the row in `group_memberships` that
     * grants the creator the `owner` role has been inserted by the caller).
     */
    public function ensureGroupPrincipal(int $groupId): Principal
    {
        $existing = Principal::where('type', Principal::TYPE_GROUP)
            ->where('group_id', $groupId)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        try {
            $id = Capsule::table('principals')->insertGetId([
                'type'       => Principal::TYPE_GROUP,
                'group_id'   => $groupId,
                'created_at' => date(self::DB_TIMESTAMP_FORMAT),
                'updated_at' => date(self::DB_TIMESTAMP_FORMAT),
            ]);
        } catch (PDOException) {
            $existing = Principal::where('type', Principal::TYPE_GROUP)
                ->where('group_id', $groupId)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
            throw new PrincipalMaterialisationException("Failed to materialise group-principal for group {$groupId}");
        }

        return Principal::findOrFail($id);
    }

    /**
     * Transfer an agent's ownership. The caller must control both source
     * and target principal — control means either the principal is a
     * user-principal the caller owns, the caller is an `owner` or `admin`
     * of the underlying group, or the caller is a global admin (delegated
     * upstream; this method only models the principal axis).
     *
     * Concurrency: a `lockForUpdate` lock on the agent row is held for the
     * duration of the transaction so two parallel transfers cannot both
     * succeed against the same source principal.
     *
     * @throws AgentBusyException When a task may still dispatch a request under the old principal.
     * @throws UnauthorizedTransferException When the caller controls neither side
     */
    public function transferAgent(int $agentId, int $targetPrincipalId, int $callerUserId): Agent
    {
        return Capsule::connection()->transaction(
            function () use ($agentId, $targetPrincipalId, $callerUserId): Agent {
                $agent = Agent::where('id', $agentId)->lockForUpdate()->first();
                if ($agent === null) {
                    throw new TransferTargetNotFoundException("Agent {$agentId} not found");
                }

                $sourcePrincipalId = (int) $agent->principal_id;
                $targetPrincipal = Principal::find($targetPrincipalId);
                if ($targetPrincipal === null) {
                    throw new TransferTargetNotFoundException("Target principal {$targetPrincipalId} not found");
                }

                if (!$this->callerControlsPrincipal($callerUserId, $sourcePrincipalId)) {
                    throw new UnauthorizedTransferException(
                        "Caller {$callerUserId} does not control source principal {$sourcePrincipalId}",
                    );
                }
                if (!$this->callerControlsPrincipal($callerUserId, $targetPrincipalId)) {
                    throw new UnauthorizedTransferException(
                        "Caller {$callerUserId} does not control target principal {$targetPrincipalId}",
                    );
                }

                if ($sourcePrincipalId !== $targetPrincipalId) {
                    $this->lockTasksForTransfer($agentId);
                    $this->admission->authorize($targetPrincipalId, AgentAdmissionPolicy::TRANSFER_IN, $agentId);
                    $agent->principal_id = $targetPrincipalId;
                    $agent->save();
                }

                return $agent;
            },
            $this->admission->attempts(),
        );
    }

    private function lockTasksForTransfer(int $agentId): void
    {
        // SQLite ignores FOR UPDATE. Take its write lock before reading task
        // statuses so an abort followed by a claim cannot slip into the transfer.
        if (Capsule::connection()->getDriverName() === 'sqlite') {
            Capsule::table('agents')->where('id', $agentId)->update(['id' => Capsule::raw('id')]);
        }

        // Lock queued rows too: a worker must not claim one between this
        // check and the ownership update. A running tick may already have
        // assembled its request, including the old owner's target descriptions.
        $statuses = Capsule::table('tasks')->where('agent_id', $agentId)
            ->orderBy('id')->lockForUpdate()->pluck('status');
        if ($statuses->contains('RUNNING') || AgentTurnGuard::isExecuting($agentId)) {
            throw new AgentBusyException('The agent is still running a task or finishing a previous turn. Retry the transfer once it stops.');
        }
    }

    /**
     * Whether the caller is an ordinary member of the principal's group
     * and the group lets members create agents. Owner/admin membership
     * is handled by {@see callerControlsPrincipal()}; this is the opt-in
     * path below it.
     */
    public function memberMayCreateInGroup(int $callerUserId, Principal $principal): bool
    {
        return $this->memberMayManageInGroup($callerUserId, $principal, 'allow_member_agent_creation');
    }

    /**
     * Whether the caller is an ordinary member of the principal's group
     * and the group lets members delete agents. Owner/admin membership
     * is handled by {@see callerControlsPrincipal()}.
     */
    public function memberMayDeleteInGroup(int $callerUserId, Principal $principal): bool
    {
        return $this->memberMayManageInGroup($callerUserId, $principal, 'allow_member_agent_deletion');
    }

    /**
     * Whether the caller is an ordinary member of the principal's group
     * and the group lets members edit agents. Owner/admin membership
     * is handled by {@see callerControlsPrincipal()}.
     */
    public function memberMayEditInGroup(int $callerUserId, Principal $principal): bool
    {
        return $this->memberMayManageInGroup($callerUserId, $principal, 'allow_member_agent_edit');
    }

    private function memberMayManageInGroup(int $callerUserId, Principal $principal, string $column): bool
    {
        if ($principal->group_id === null) {
            return false;
        }

        $group = Group::find((int) $principal->group_id);

        return $group !== null
            && $group->{$column}
            && Capsule::table('group_memberships')
                ->where('group_id', $group->id)
                ->where('user_id', $callerUserId)
                ->exists();
    }

    /**
     * Whether the caller may manage an agent owned by the given principal.
     * The owner of a personal agent always manages it; only creating one
     * needs the CREATE_AGENT bit (or ADMIN). Group agents need
     * owner/admin membership, or ordinary membership with the group's
     * opt-in for that action. Non-members never manage.
     */
    public function mayManagePrincipal(int $callerUserId, ?Principal $principal, string $action): bool
    {
        $user = \Spora\Models\User::find($callerUserId);

        return $user !== null && ($user->isAdmin()
            || ($principal === null || $principal->type === Principal::TYPE_USER
                ? ($principal !== null
                    && (int) $principal->user_id === $callerUserId
                    && $action !== 'create')
                    || $user->canCreateAgent()
                : $this->mayManageGroupPrincipal($callerUserId, $principal, $action)));
    }

    private function mayManageGroupPrincipal(int $callerUserId, Principal $principal, string $action): bool
    {
        return $this->callerControlsPrincipal($callerUserId, (int) $principal->id)
            || match ($action) {
                'create' => $this->memberMayCreateInGroup($callerUserId, $principal),
                'edit' => $this->memberMayEditInGroup($callerUserId, $principal),
                'delete' => $this->memberMayDeleteInGroup($callerUserId, $principal),
                default => false,
            };
    }

    /**
     * Does the caller have at least `admin` rights on the given principal?
     * True if the principal is the caller's user-principal, or the caller
     * is `admin`/`owner` of the underlying group. Global admin (system-level)
     * is delegated upstream.
     */
    public function callerControlsPrincipal(int $callerUserId, int $principalId): bool
    {
        $principal = Principal::find($principalId);
        if ($principal === null) {
            return false;
        }

        if ($principal->type === Principal::TYPE_USER) {
            return (int) $principal->user_id === $callerUserId;
        }

        // Group-principal: caller must be in the group at `admin` or `owner`.
        $role = Capsule::table('group_memberships')
            ->where('group_id', $principal->group_id)
            ->where('user_id', $callerUserId)
            ->value('role');

        return $role === \Spora\Models\GroupMembership::ROLE_OWNER
            || $role === \Spora\Models\GroupMembership::ROLE_ADMIN;
    }

    /**
     * Resolve the principal IDs visible to a user (own user-principal +
     * group-principals the user belongs to). Used by AgentService and the
     * dashboard controllers in place of the old `where('user_id', $userId)`
     * predicate.
     *
     * @return list<int>
     */
    public function visiblePrincipalIdsFor(int $userId): array
    {
        return $this->resolver->visiblePrincipalIds($userId);
    }

    /**
     * Resolve the principal ids a user can act as, ordered for cascade
     * resolution: the user's own user-principal first, followed by every
     * group-principal the user is a member of (stable order — group id
     * ascending).
     *
     * Used by the speech provider cascade (and any future cascaded
     * setting) to walk `defaults → global → group[0..N] → user →
     * agent_override` without re-deriving the membership list. The
     * returned list intentionally places the user-principal at index 0
     * so callers that just want "what principals exist" get a stable
     * order; the cascade reorders into `group[0..N] → user` so the
     * user-principal wins on conflict (last write wins).
     *
     * Does NOT auto-materialise the user-principal row — returns `[]`
     * when no user-principal exists yet. The cascade callers
     * (`ToolConfigService::getEffectiveSettings` family) call
     * {@see self::ensureUserPrincipal()} first so the principal row is
     * guaranteed to exist by the time this method is consulted.
     *
     * @return list<int>
     */
    public function principalIdsForUser(int $userId): array
    {
        $userPrincipalId = Principal::where('type', Principal::TYPE_USER)
            ->where('user_id', $userId)
            ->value('id');

        if ($userPrincipalId === null) {
            return [];
        }

        $groupPrincipalIds = Capsule::table('principals')
            ->join('group_memberships', 'group_memberships.group_id', '=', 'principals.group_id')
            ->where('principals.type', Principal::TYPE_GROUP)
            ->where('group_memberships.user_id', $userId)
            ->orderBy('principals.id')
            ->pluck('principals.id')
            ->all();

        $groupIds = array_map(static fn($v): int => (int) $v, $groupPrincipalIds);
        $groupIds = array_values(array_unique($groupIds));
        sort($groupIds);

        return array_merge([(int) $userPrincipalId], $groupIds);
    }

    /**
     * Resolve the principal for the given group, returning null if no
     * principal exists yet (i.e. a freshly-created group whose
     * `Principal` insert was rolled back or never made).
     */
    public function principalForGroup(int $groupId): ?Principal
    {
        return Principal::where('type', Principal::TYPE_GROUP)
            ->where('group_id', $groupId)
            ->first();
    }

    /**
     * Pre-flight check for destructive operations (delete group, remove
     * the last admin, etc.). Returns the list of agent IDs that would
     * become orphaned; the caller throws {@see PrincipalHasDependentsException}
     * so the controller can surface a 409 with a `reassign_endpoint` hint.
     *
     * @param  list<int> $principalIds Principals to inspect (one or many)
     * @return list<int>
     */
    public function dependentAgentIds(array $principalIds): array
    {
        if ($principalIds === []) {
            return [];
        }
        return Agent::whereIn('principal_id', $principalIds)->pluck('id')->all();
    }

    /**
     * A folder is a metadata container the operator curates freely, so a
     * principal that owns one cannot be deleted before the folder is
     * gone — the same shape as the agent guard. `media_folders.principal_id`
     * is `ON DELETE RESTRICT`, so the delete would otherwise die on an
     * unhandled constraint violation.
     *
     * @param  list<int> $principalIds Principals to inspect (one or many)
     * @return list<string>
     */
    public function dependentMediaFolderIds(array $principalIds): array
    {
        if ($principalIds === []) {
            return [];
        }

        // The table arrives with migration 0097; a schema that predates
        // it has no folders to depend on.
        if (!Capsule::schema()->hasTable('media_folders')) {
            return [];
        }

        $ids = Capsule::table('media_folders')
            ->whereIn('principal_id', $principalIds)
            ->pluck('id')
            ->all();

        return array_values(array_map(static fn($id): string => (string) $id, $ids));
    }
}
