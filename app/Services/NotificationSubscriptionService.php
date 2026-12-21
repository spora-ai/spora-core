<?php

declare(strict_types=1);

namespace Spora\Services;

use Closure;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Spora\Models\GroupMembership;
use Spora\Models\NotificationSubscription;
use Spora\Models\Principal;
use Spora\Models\Task;

/**
 * Per-user opt-in registry for scheduled-run email notifications.
 *
 * Replaces the previous `tasks.principal->user` routing, which silently
 * dropped emails for group-owned scheduled runs because a `type=group`
 * principal has `user_id IS NULL` (the XOR invariant in
 * {@see Principal::validateXor()}). The new model also makes
 * "unsubscribe" a first-class state instead of something the immutable
 * `trigger_user_id` column structurally couldn't express.
 *
 * Defaults are seeded lazily on the first dispatch for an uninitialized
 * target: subscribe the principal's user (or every
 * current group member) so the first scheduled run dispatches somewhere.
 * Lazy seeding avoids wiring Eloquent model events — Spora runs
 * Eloquent standalone without a wired event dispatcher; see
 * {@see Principal::save()} for the workaround pattern.
 */
final class NotificationSubscriptionService
{
    private const SQL_TIMESTAMP_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private readonly PrincipalResolver $principalResolver = new PrincipalResolver(),
    ) {}

    /**
     * Whether the user may subscribe to the target: an agent they can see,
     * or a principal they can act for.
     *
     * A subscription is a standing opt-in to another party's task prompts,
     * so it may only be taken out for something the subscriber can already
     * reach.
     */
    public function canSubscribeToTarget(int $userId, string $targetType, int $targetId): bool
    {
        if ($targetType === NotificationSubscription::TARGET_AGENT) {
            return $this->principalResolver->isVisibleTo($targetId, $userId);
        }

        return in_array($targetId, $this->principalResolver->visiblePrincipalIds($userId), true);
    }

    /**
     * The subscribers that may still receive this task's content.
     *
     * A subscription row is not a permanent grant: the subscriber has to
     * still act for the task's principal, so a member who left the group
     * (or an agent that was transferred) stops receiving the prompts.
     *
     * @return list<int>
     */
    public function resolveRecipientsForTask(Task $task): array
    {
        $this->ensureDefaultSubscribersExist($task);

        // A group can have many subscribers. Resolve membership once, then apply
        // the same personal-principal requirement as visiblePrincipalIds().
        $visible = $this->principalResolver->visibleUserIds((int) $task->principal_id);
        $optedOut = Capsule::table('notification_subscription_opt_outs')
            ->select('user_id')
            ->where('target_type', NotificationSubscription::TARGET_AGENT)
            ->where('target_id', (int) $task->agent_id);

        return Capsule::table('notification_subscriptions')
            ->where($this->taskTargets($task))
            ->whereIn('user_id', $visible)
            ->whereIn('user_id', Capsule::table('principals')->select('user_id')->where('type', Principal::TYPE_USER))
            ->whereNotIn('user_id', $optedOut)
            ->whereNotExists($this->matchingOptOut())
            ->distinct()
            ->pluck('user_id')
            ->map(static fn($id): int => (int) $id)
            ->all();
    }

    /** A legacy writer can reinsert a subscription during an upgrade. Hide it in both delivery and the API. */
    private function matchingOptOut(): Closure
    {
        return static function (Builder $query): void {
            $query->selectRaw('1')->from('notification_subscription_opt_outs as o')
                ->whereColumn('o.user_id', 'notification_subscriptions.user_id')
                ->whereColumn('o.target_type', 'notification_subscriptions.target_type')
                ->whereColumn('o.target_id', 'notification_subscriptions.target_id');
        };
    }

    private function taskTargets(Task $task): Closure
    {
        return static function (Builder $query) use ($task): void {
            $query->where(['target_type' => NotificationSubscription::TARGET_AGENT, 'target_id' => (int) $task->agent_id])
                ->orWhere(['target_type' => NotificationSubscription::TARGET_PRINCIPAL, 'target_id' => (int) $task->principal_id]);
        };
    }

    private function needsDefaults(Task $task): bool
    {
        // An individual opt-in is not group initialization. If it is removed
        // before dispatch, the other members are still eligible for defaults.
        $principalTarget = ['target_type' => NotificationSubscription::TARGET_PRINCIPAL, 'target_id' => (int) $task->principal_id];
        return Capsule::table('notification_subscription_targets')->where($principalTarget)->doesntExist()
            && Capsule::table('notification_subscriptions')
                ->where($this->taskTargets($task))
                ->whereNotExists($this->matchingOptOut())
                ->doesntExist();
    }

    /** Seed defaults once. An empty subscription list can also mean everyone opted out. */
    public function ensureDefaultSubscribersExist(Task $task): void
    {
        if (!$this->needsDefaults($task)) {
            return;
        }

        Capsule::connection()->transaction(function () use ($task): void {
            $principal = $this->lockPrincipalTarget(NotificationSubscription::TARGET_PRINCIPAL, (int) $task->principal_id);
            // An agent subscription can arrive between the fast path and the principal lock.
            if ($principal === null || !$this->needsDefaults($task)) {
                return;
            }
            $userIds = $this->defaultUserIdsForPrincipal($principal);
            // Only the dispatcher that creates the marker may seed defaults.
            if ($userIds === [] || !$this->markPrincipalInitialized((int) $task->principal_id)) {
                return;
            }
            $excluded = Capsule::table('notification_subscription_opt_outs')
                ->where('target_type', NotificationSubscription::TARGET_PRINCIPAL)
                ->where('target_id', (int) $task->principal_id)
                ->pluck('user_id')
                ->map(static fn($id): int => (int) $id)
                ->all();
            $now = date(self::SQL_TIMESTAMP_FORMAT);
            foreach ($userIds as $userId) {
                if (in_array($userId, $excluded, true)) {
                    continue;
                }
                Capsule::table('notification_subscriptions')->insertOrIgnore([
                    'user_id'     => $userId,
                    'target_type' => NotificationSubscription::TARGET_PRINCIPAL,
                    'target_id'   => (int) $task->principal_id,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);
            }
        });
    }

    /**
     * Store the opt-in. The caller must have cleared the target with
     * {@see self::canSubscribeToTarget()} first — delivery re-checks the
     * access anyway, so a row that skips it never carries content.
     */
    public function subscribeUserToTarget(int $userId, string $targetType, int $targetId): void
    {
        $this->assertTargetType($targetType);
        Capsule::connection()->transaction(function () use ($userId, $targetType, $targetId): void {
            $this->lockPrincipalTarget($targetType, $targetId);
            Capsule::table('notification_subscription_opt_outs')
                ->where('user_id', $userId)
                ->where('target_type', $targetType)
                ->where('target_id', $targetId)
                ->delete();
            Capsule::table('notification_subscriptions')->insertOrIgnore([
                'user_id'     => $userId,
                'target_type' => $targetType,
                'target_id'   => $targetId,
                'created_at'  => date(self::SQL_TIMESTAMP_FORMAT),
                'updated_at'  => date(self::SQL_TIMESTAMP_FORMAT),
            ]);
        });
    }

    public function unsubscribeUserFromTarget(int $userId, string $targetType, int $targetId): void
    {
        $this->assertTargetType($targetType);
        Capsule::connection()->transaction(function () use ($userId, $targetType, $targetId): void {
            $this->lockPrincipalTarget($targetType, $targetId);
            $removed = NotificationSubscription::query()
                ->where('user_id', $userId)
                ->where('target_type', $targetType)
                ->where('target_id', $targetId)
                ->delete();

            // A former member can still remove a stale subscription. Otherwise
            // DELETE for an unreachable target is an idempotent no-op.
            if (!$removed && !$this->canSubscribeToTarget($userId, $targetType, $targetId)) {
                return;
            }
            Capsule::table('notification_subscription_opt_outs')->insertOrIgnore([
                'user_id' => $userId,
                'target_type' => $targetType,
                'target_id' => $targetId,
            ]);
        });
    }

    private function markPrincipalInitialized(int $principalId): bool
    {
        return Capsule::table('notification_subscription_targets')->insertOrIgnore([
            'target_type' => NotificationSubscription::TARGET_PRINCIPAL,
            'target_id' => $principalId,
        ]) === 1;
    }

    /** Serialize both kinds of subscription with the principal's first dispatch. */
    private function lockPrincipalTarget(string $targetType, int $targetId): ?Principal
    {
        if (Capsule::connection()->getDriverName() === 'sqlite') {
            // SQLite ignores FOR UPDATE. Acquire its writer lock before the first read.
            Capsule::connection()->statement('UPDATE notification_subscription_targets SET target_id = target_id WHERE 1 = 0');
        }

        $principalId = $targetType === NotificationSubscription::TARGET_AGENT
            ? Capsule::table('agents')->where('id', $targetId)->lockForUpdate()->value('principal_id')
            : $targetId;

        return Principal::where('id', $principalId)->lockForUpdate()->first();
    }

    /**
     * @return Collection<int, NotificationSubscription>
     */
    public function getSubscriptionsForUser(int $userId): Collection
    {
        return NotificationSubscription::query()
            ->where('user_id', $userId)
            ->whereNotExists($this->matchingOptOut())
            ->orderBy('target_type')
            ->orderBy('target_id')
            ->get();
    }

    /**
     * @return list<int>
     */
    private function defaultUserIdsForPrincipal(Principal $principal): array
    {
        if ($principal->type === Principal::TYPE_USER) {
            return $principal->user_id !== null ? [(int) $principal->user_id] : [];
        }

        if ($principal->type === Principal::TYPE_GROUP && $principal->group_id !== null) {
            return GroupMembership::query()
                ->where('group_id', (int) $principal->group_id)
                ->pluck('user_id')
                ->map(static fn($v) => (int) $v)
                ->all();
        }

        return [];
    }

    private function assertTargetType(string $targetType): void
    {
        if (!in_array($targetType, [
            NotificationSubscription::TARGET_AGENT,
            NotificationSubscription::TARGET_PRINCIPAL,
        ], true)) {
            throw new InvalidArgumentException("Unknown notification target_type: {$targetType}");
        }
    }
}
