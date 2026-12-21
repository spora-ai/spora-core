<?php

declare(strict_types=1);

use Spora\Models\Group;
use Spora\Models\GroupMembership;
use Spora\Models\NotificationSubscription;
use Spora\Models\Principal;
use Spora\Models\Task;
use Spora\Services\NotificationSubscriptionService;

it('keeps the last explicit unsubscribe across dispatches and permits resubscription', function (): void {
    $userId = bootAuth(bootAuthLayer(), 'subscription-last@example.com');
    $principalId = createUserPrincipalPublic($userId);
    $task = new Task();
    $task->forceFill(['principal_id' => $principalId, 'agent_id' => 99999]);
    $service = new NotificationSubscriptionService();

    expect($service->resolveRecipientsForTask($task))->toBe([$userId]);

    $service->unsubscribeUserFromTarget($userId, NotificationSubscription::TARGET_PRINCIPAL, $principalId);
    expect($service->resolveRecipientsForTask($task))->toBe([])
        ->and($service->resolveRecipientsForTask($task))->toBe([]);

    // Simulate an old worker recreating the row during an upgrade.
    NotificationSubscription::create([
        'user_id' => $userId, 'target_type' => NotificationSubscription::TARGET_PRINCIPAL, 'target_id' => $principalId,
    ]);
    expect($service->resolveRecipientsForTask($task))->toBe([]);
    $service->subscribeUserToTarget($userId, NotificationSubscription::TARGET_PRINCIPAL, $principalId);
    expect($service->resolveRecipientsForTask($task))->toBe([$userId]);
});

it('honours an unsubscribe before the first dispatch', function (): void {
    $userId = bootAuth(bootAuthLayer(), 'subscription-before@example.com');
    $principalId = createUserPrincipalPublic($userId);
    $task = new Task();
    $task->forceFill(['principal_id' => $principalId, 'agent_id' => 99998]);
    $service = new NotificationSubscriptionService();

    $service->unsubscribeUserFromTarget($userId, NotificationSubscription::TARGET_PRINCIPAL, $principalId);
    expect($service->resolveRecipientsForTask($task))->toBe([]);
});

it('honours an agent opt-out without removing the principal subscription', function (): void {
    $userId = bootAuth(bootAuthLayer(), 'subscription-agent@example.com');
    $principalId = createUserPrincipalPublic($userId);
    $task = new Task();
    $task->forceFill(['principal_id' => $principalId, 'agent_id' => 99996]);
    $service = new NotificationSubscriptionService();

    $service->unsubscribeUserFromTarget($userId, NotificationSubscription::TARGET_AGENT, 99996);
    expect($service->resolveRecipientsForTask($task))->toBe([]);
    $task->forceFill(['agent_id' => 99995]);
    expect($service->resolveRecipientsForTask($task))->toBe([$userId]);

    $service->subscribeUserToTarget($userId, NotificationSubscription::TARGET_AGENT, 99996);
    $task->forceFill(['agent_id' => 99996]);
    expect($service->resolveRecipientsForTask($task))->toBe([$userId]);
});

it('preserves group defaults after an individual opts out before dispatch', function (bool $agentOnly): void {
    $ownerId = bootAuth(bootAuthLayer(), 'subscription-owner@example.com');
    $memberId = bootAuth(bootAuthLayer(), 'subscription-member@example.com');
    createUserPrincipalPublic($ownerId);
    createUserPrincipalPublic($memberId);
    $group = Group::create(['name' => 'Subscription group', 'created_by_user_id' => $ownerId]);
    GroupMembership::create(['group_id' => $group->id, 'user_id' => $ownerId, 'role' => GroupMembership::ROLE_OWNER]);
    GroupMembership::create(['group_id' => $group->id, 'user_id' => $memberId, 'role' => GroupMembership::ROLE_MEMBER]);
    $principal = Principal::create(['type' => Principal::TYPE_GROUP, 'group_id' => $group->id]);
    $task = new Task();
    $task->forceFill(['principal_id' => $principal->id, 'agent_id' => 99997]);
    $service = new NotificationSubscriptionService();

    $type = $agentOnly ? NotificationSubscription::TARGET_AGENT : NotificationSubscription::TARGET_PRINCIPAL;
    $target = $agentOnly ? (int) $task->agent_id : (int) $principal->id;
    if ($agentOnly) {
        $service->subscribeUserToTarget($memberId, $type, $target);
    }
    $service->unsubscribeUserFromTarget($memberId, $type, $target);
    expect($service->getSubscriptionsForUser($ownerId))->toHaveCount(0)
        ->and($service->resolveRecipientsForTask($task))->toBe([$ownerId])
        ->and($service->resolveRecipientsForTask($task))->toBe([$ownerId]);

    $service->subscribeUserToTarget($memberId, $type, $target);
    expect($service->resolveRecipientsForTask($task))->toEqualCanonicalizing([$ownerId, $memberId]);
})->with(['principal opt-out' => [false], 'removed agent subscription' => [true]]);
