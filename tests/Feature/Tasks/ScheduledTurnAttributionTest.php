<?php

declare(strict_types=1);

namespace Tests\Feature\Tasks;

use LogicException;
use Psr\Log\NullLogger;
use Spora\Agents\Orchestrator;
use Spora\Agents\OrchestratorConfig;
use Spora\Agents\TaskStartOptions;
use Spora\Core\SecurityManager;
use Spora\Drivers\DriverFactory;
use Spora\Metering\MeteringContextFactory;
use Spora\Models\Agent;
use Spora\Models\Group;
use Spora\Models\GroupMembership;
use Spora\Services\HandoverService;
use Spora\Services\LLMConfigService;
use Spora\Services\MercurePublisher;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Services\SubAgentService;
use Spora\Services\TaskCompactionServiceInterface;
use Spora\Services\TaskResourceBuilder;
use Spora\Services\TaskService;
use Symfony\Component\HttpClient\HttpClient;
use Tests\Unit\Metering\StubUsageMeter;

function turnOrchestrator(bool $metered): Orchestrator
{
    $config = new LLMConfigService(new SecurityManager(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
    return new Orchestrator(
        new DriverFactory(new NullLogger(), $config),
        new OrchestratorConfig(usageMeter: $metered ? new StubUsageMeter() : null),
    );
}

it('meters the sender of a scheduled follow-up while preserving the original task and credentials', function (bool $delegate): void {
    $auth = bootAuthLayer();
    $owner = $auth->register('turn-owner@example.com', 'Password1!', 'Owner');
    $sender = $auth->register('turn-member@example.com', 'Password1!', 'Member');
    $group = Group::create(['name' => 'Team', 'created_by_user_id' => $owner]);
    foreach ([$owner => GroupMembership::ROLE_OWNER, $sender => GroupMembership::ROLE_MEMBER] as $user => $role) {
        GroupMembership::create(['group_id' => $group->id, 'user_id' => $user, 'role' => $role]);
    }
    $resolver = new PrincipalResolver();
    $principals = new PrincipalService($resolver);
    $principals->ensureUserPrincipal($owner);
    $principals->ensureUserPrincipal($sender);
    $principal = $principals->ensureGroupPrincipal((int) $group->id);
    $agent = Agent::create(['principal_id' => $principal->id, 'name' => 'Shared', 'is_active' => true]);
    $runner = turnOrchestrator(true);
    $tasks = new TaskService(
        $runner,
        new MercurePublisher(HttpClient::create()),
        new class implements TaskCompactionServiceInterface {
            public function compact(int $taskId): bool
            {
                throw new LogicException('Unexpected compaction');
            }
        },
        principalResolver: $resolver,
    );
    $root = $runner->start($agent->id, 'Scheduled', options: new TaskStartOptions(runId: 321, userId: $owner));
    $handover = new HandoverService(static fn() => $runner);
    $task = $delegate ? $handover->handover($root->id, $agent->id, 'Delegate', $owner) : $root;
    $contexts = new MeteringContextFactory();
    $task->update(['status' => 'FAILED']);
    $retry = $runner->retry($task->id);
    expect($contexts->forTask($retry)->isSystemRun)->toBeTrue()
        ->and($contexts->forTaskId($task->id)->triggerUserId)->toBeNull();

    $task->update(['status' => 'COMPLETED']);
    $tasks->continueTask($task->id, $sender, 'A human reply');
    $task->refresh();
    $turn = $contexts->forTask($task);
    expect($turn->triggerUserId)->toBe($sender)
        ->and($turn->isSystemRun)->toBeFalse()
        ->and($turn->principalId)->toBe((int) $principal->id)
        ->and($contexts->forTaskId($task->id))->toEqual($turn)
        ->and($task->triggerUserId())->toBe($owner)
        ->and($task->hasScheduledOrigin())->toBeTrue()
        ->and($task->data['run_id'] ?? null)->toBe($delegate ? null : 321)
        ->and((new TaskResourceBuilder())->taskDetailResource($task)['data'])->toBe($delegate ? [] : ['run_id' => 321]);

    $task->update(['status' => 'FAILED']);
    expect($contexts->forTask($runner->retry($task->id)))->toEqual($turn);
    $child = $handover->handover($task->id, $agent->id, 'Delegate again', $owner);
    expect($contexts->forTask($child)->triggerUserId)->toBe($sender)
        ->and($child->triggerUserId())->toBe($owner);

    if ($delegate) {
        $task->update(['status' => 'COMPLETED']);
        $resumed = (new SubAgentService(static fn() => $runner))->continueChild($root->id, $task->id, 'Automated', $owner);
        expect($contexts->forTask($resumed)->isSystemRun)->toBeTrue()
            ->and($contexts->forTask($resumed)->triggerUserId)->toBeNull();
    }
})->with(['scheduled task' => false, 'scheduled delegate' => true]);

it('keeps task data unchanged without a meter', function (): void {
    $owner = bootAuthLayer()->register('unmetered@example.com', 'Password1!', 'Owner');
    $agent = $this->makeAgentWithPrincipal([], $owner);
    $runner = turnOrchestrator(false);
    $root = $runner->start($agent, 'Scheduled', options: new TaskStartOptions(runId: 321, userId: $owner));
    $child = $runner->start($agent, 'Automated', parentTaskId: $root->id, options: TaskStartOptions::forDelegation($root, $owner));
    $root->update(['status' => 'COMPLETED']);
    $continued = $runner->continue($root->id, 'Reply', userId: $owner);
    expect($child->data)->toBe([])
        ->and($continued->data)->toBe(['run_id' => 321]);

    // A site may disable the meter after a turn was attributed.
    $continued->update(['status' => 'COMPLETED', 'data' => ['run_id' => 321, 'metering_user_id' => $owner]]);
    $next = $runner->continue($root->id, 'Unmetered turn', userId: $owner);
    expect($next->data)->toBe(['run_id' => 321]);
});
