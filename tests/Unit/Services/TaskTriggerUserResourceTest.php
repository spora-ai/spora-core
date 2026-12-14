<?php

declare(strict_types=1);

use Spora\Models\Agent;
use Spora\Models\Task;
use Spora\Services\TaskResourceBuilder;

/**
 * `trigger_user` names the user who sent a task, so a chat surface can
 * show who wrote each message instead of a bare bubble.
 *
 * Detail-only, like `data` and `pending_questions`: the list payload
 * stays minimal and avoids a per-task user lookup.
 */

function triggerUserSeedTask(bool $withUser): Task
{
    $authService = bootAuthLayer();
    static $seq = 0;
    $seq++;
    $userId = $authService->register(
        sprintf('trigger-user-%d@example.com', $seq),
        'Password1!',
        'Trigger User',
    );

    $agent = Agent::create([
        'principal_id' => createUserPrincipalPublic($userId),
        'name'         => 'Trigger User Agent',
        'max_steps'    => 10,
        'is_active'    => true,
    ]);

    return Task::create([
        'agent_id'        => $agent->id,
        'principal_id'    => createUserPrincipalPublic($userId),
        'trigger_user_id' => $withUser ? $userId : null,
        'status'          => 'COMPLETED',
        'user_prompt'     => 'Angebot bitte',
        'max_steps'       => 10,
        'step_count'      => 1,
    ]);
}

it('the detail payload names the user who sent the task', function (): void {
    $task = triggerUserSeedTask(true);

    $resource = (new TaskResourceBuilder())->taskDetailResource($task);

    expect($resource['trigger_user']['id'])->toBe($task->trigger_user_id)
        ->and($resource['trigger_user']['name'])->toBe('Trigger User')
        ->and($resource['trigger_user']['email'])
        ->toMatch('/^trigger-user-\d+@example\.com$/');
});

it('the detail payload omits trigger_user without a sending user', function (): void {
    $task = triggerUserSeedTask(false);

    $resource = (new TaskResourceBuilder())->taskDetailResource($task);

    expect($resource)->not->toHaveKey('trigger_user');
});

it('the list payload never carries trigger_user', function (): void {
    $task = triggerUserSeedTask(true);

    $resource = (new TaskResourceBuilder())->taskListResource($task);

    expect($resource)->not->toHaveKey('trigger_user');
});
