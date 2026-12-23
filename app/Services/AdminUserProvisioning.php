<?php

declare(strict_types=1);

namespace Spora\Services;

use Delight\Auth\Auth;
use Delight\Auth\Status;
use Illuminate\Database\Capsule\Manager as Capsule;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
use Spora\Auth\AuthService;
use Spora\Models\Group;
use Spora\Models\GroupMembership;
use Spora\Models\User;

/** Creates privileged accounts and their group memberships in one transaction. */
final class AdminUserProvisioning
{
    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private readonly AuthService $authService,
        private readonly ?GroupService $groupService = null,
    ) {}

    /**
     * @param list<int> $groupIds
     * @return array{id: int, verification_email_sent?: false}|null
     */
    public function register(string $email, #[SensitiveParameter] string $password, bool $verified, array $groupIds): ?array
    {
        $callerId = $this->authService->currentUserId();
        if ($callerId === null) {
            return null;
        }

        $result = Capsule::connection()->transaction(function () use ($email, $password, $verified, $groupIds, $callerId): ?array {
            // Each retry must discard callbacks from the rolled-back attempt.
            $deliveries = [];
            $caller = User::query()->lockForUpdate()->find($callerId);
            if ($caller === null || !$caller->isAdmin() || (int) $caller->status === Status::SUSPENDED
                || (int) $caller->force_logout !== (int) ($_SESSION[Auth::SESSION_FIELD_FORCE_LOGOUT] ?? 0)) {
                return null;
            }

            $this->lockSelectedGroups($groupIds);
            $id = $this->authService->register(
                $email,
                $password,
                $email,
                $verified,
                static function (callable $deliver) use (&$deliveries): void {
                    $deliveries[] = $deliver;
                },
            );
            $this->assignSelectedGroups($groupIds, $id, $callerId);
            return ['id' => $id, 'deliveries' => $deliveries];
        }, self::TRANSACTION_ATTEMPTS);
        if ($result === null) {
            return null;
        }

        $response = ['id' => $result['id']];
        foreach ($result['deliveries'] as $deliver) {
            if (!$deliver()) {
                $response['verification_email_sent'] = false;
            }
        }
        return $response;
    }

    /** @param list<int> $groupIds */
    private function lockSelectedGroups(array $groupIds): void
    {
        if ($groupIds === []) {
            return;
        }

        // Lock in a consistent order before registration can send mail.
        $existing = Group::query()->whereIn('id', $groupIds)->orderBy('id')->lockForUpdate()->pluck('id');
        if ($existing->count() !== count($groupIds)) {
            throw new InvalidArgumentException('One or more selected groups do not exist.');
        }
    }

    /** @param list<int> $groupIds */
    private function assignSelectedGroups(array $groupIds, int $userId, int $callerId): void
    {
        if ($groupIds === []) {
            return;
        }

        $groups = $this->groupService ?? throw new LogicException('Group service is required to assign memberships.');
        foreach ($groupIds as $groupId) {
            $groups->addMember($groupId, $userId, GroupMembership::ROLE_MEMBER, $callerId, true);
        }
    }
}
