<?php

declare(strict_types=1);

namespace Tests\Unit\Metering;

use Psr\Log\NullLogger;
use RuntimeException;
use Spora\Agents\ToolOperationResolver;
use Spora\Agents\ToolUsageGate;
use Spora\Metering\MeteringContextFactory;
use Spora\Metering\MeteringGuard;
use Spora\Metering\NullUsageMeter;
use Spora\Models\Agent;
use Spora\Models\LLMDriverConfiguration;
use Spora\Models\Task;
use Tests\Unit\Agents\SpySafeExecuteTool;

/**
 * The gate's own contract.
 *
 * The scope is null when there is no meter to talk to, and that null is what
 * keeps the seam invisible on an install without a metering plugin: no
 * query for the context, no read of the agent's operation overrides, no
 * call the agent turn did not already make.
 */
function toolUsageGateSeed(): array
{
    $userId = bootAuthLayer()->register('metering-gate@example.com', 'Password1!', 'Metering');

    $config = LLMDriverConfiguration::create([
        'principal_id'      => null,
        'name'              => 'Metering Gate Config',
        'driver_class'      => \Spora\Drivers\OpenAICompatibleDriver::class,
        'settings'          => json_encode(['api_key' => 'test']),
        'is_global'         => true,
        'is_default'        => true,
        'context_window'    => 128000,
        'max_tokens_output' => 4096,
    ]);

    $agent = Agent::create([
        'principal_id'         => createUserPrincipalPublic($userId),
        'name'                 => 'Metering Gate Agent',
        'llm_driver_config_id' => $config->id,
        'system_prompt'        => 'You are a helpful AI assistant.',
        'max_steps'            => 10,
        'is_active'            => true,
    ]);

    $task = Task::create([
        'agent_id'        => $agent->id,
        'principal_id'    => createUserPrincipalPublic($userId),
        'trigger_user_id' => $userId,
        'status'          => 'RUNNING',
        'user_prompt'     => 'meter me',
        'step_count'      => 0,
        'max_steps'       => 10,
    ]);

    return [$agent, $task];
}

it('has no scope at all when no meter is installed', function (): void {
    [$agent, $task] = toolUsageGateSeed();

    $gate = new ToolUsageGate(
        new MeteringGuard(new NullUsageMeter(), new NullLogger()),
        new MeteringContextFactory(),
        new ToolOperationResolver(),
    );

    $scope = $gate->scopeFor(
        (int) $task->id,
        'spy_safe_execute',
        SpySafeExecuteTool::class,
        new SpySafeExecuteTool(),
        [],
        (int) $agent->id,
    );

    expect($scope)->toBeNull();
});

it('names the tool and the operation it dispatches to', function (): void {
    [$agent, $task] = toolUsageGateSeed();

    $gate = new ToolUsageGate(
        new MeteringGuard(new StubUsageMeter(), new NullLogger()),
        new MeteringContextFactory(),
        new ToolOperationResolver(),
    );

    $scope = $gate->scopeFor(
        (int) $task->id,
        'spy_safe_execute',
        SpySafeExecuteTool::class,
        new SpySafeExecuteTool(),
        [],
        (int) $agent->id,
    );

    expect($scope)->not->toBeNull()
        ->and($scope->toolName)->toBe('spy_safe_execute')
        ->and($scope->toolClass)->toBe(SpySafeExecuteTool::class)
        ->and($scope->operation)->toBe('default')
        ->and($scope->context->taskId)->toBe((int) $task->id)
        ->and($scope->context->principalId)->toBe((int) $task->principal_id)
        ->and($scope->context->triggerUserId)->toBe((int) $task->trigger_user_id);
});

it('has no scope for a task that does not exist', function (): void {
    $gate = new ToolUsageGate(
        new MeteringGuard(new StubUsageMeter(), new NullLogger()),
        new MeteringContextFactory(),
        new ToolOperationResolver(),
    );

    $scope = $gate->scopeFor(
        999_999_999,
        'spy_safe_execute',
        SpySafeExecuteTool::class,
        new SpySafeExecuteTool(),
        [],
        1,
    );

    expect($scope)->toBeNull();
});

it('classifies the credential source independently of other tool settings', function (): void {
    [$agent, $task] = toolUsageGateSeed();
    $tool = new \Tests\Unit\Tools\AcmeStandaloneTool();
    $config = new \Spora\Services\ToolConfigService(
        new \Spora\Core\SecurityManager(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
        new \Monolog\Logger('metering-test'),
        [$tool::class],
    );
    $principal = new \Spora\Services\PrincipalContext(
        (int) $task->principal_id,
        \Spora\Models\Principal::TYPE_USER,
        (int) $task->trigger_user_id,
        (int) $task->trigger_user_id,
    );
    $meter = new StubUsageMeter();
    $gate = new ToolUsageGate(
        new MeteringGuard($meter),
        new MeteringContextFactory(),
        new ToolOperationResolver(),
        $config,
    );
    $config->putGlobalSettings($tool::class, ['api_key' => 'installation-secret']);
    $config->putPrincipalSettings($tool::class, (int) $task->principal_id, ['retries' => '7']);
    $scope = $gate->scopeFor((int) $task->id, 'acme_standalone', $tool::class, $tool, [], (int) $agent->id, $principal);
    expect($scope->credentialSource)->toBe('installation');

    $config->putPrincipalSettings($tool::class, (int) $task->principal_id, ['api_key' => 'principal-secret']);
    $scope = $gate->scopeFor((int) $task->id, 'acme_standalone', $tool::class, $tool, [], (int) $agent->id, $principal);
    expect($scope->credentialSource)->toBe('principal');
    $gate->enforce($scope);
    $gate->record($scope, true);
    $subject = $meter->evaluations[0][1];
    if (!$subject instanceof \Spora\Metering\ToolSubject) {
        throw new RuntimeException('Expected a tool subject.');
    }
    expect($subject->credentialSource)->toBe('principal')
        ->and($meter->toolUsage[0][1]->credentialSource)->toBe('principal');
});
