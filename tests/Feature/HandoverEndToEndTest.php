<?php

declare(strict_types=1);

namespace Tests\Feature;

use Fiber;
use Mockery;
use Psr\Log\NullLogger;
use RuntimeException;
use Spora\Agents\Orchestrator;
use Spora\Agents\OrchestratorConfig;
use Spora\Agents\OrchestratorInterface;
use Spora\Core\SecurityManager;
use Spora\Drivers\DriverFactory;
use Spora\Drivers\LLMDriverInterface;
use Spora\Drivers\OpenAICompatibleDriver;
use Spora\Drivers\ValueObjects\LLMResponse;
use Spora\Drivers\ValueObjects\ToolCall as DriverToolCall;
use Spora\Http\AgentTransferController;
use Spora\Metering\UsageDecision;
use Spora\Models\Agent;
use Spora\Models\AgentTool;
use Spora\Models\AgentToolOperationOverride;
use Spora\Models\LLMDriverConfiguration;
use Spora\Models\Task;
use Spora\Models\TaskHistory;
use Spora\Models\ToolCall as ToolCallModel;
use Spora\Services\AgentFavoriteService;
use Spora\Services\AgentPrincipalService;
use Spora\Services\AgentService;
use Spora\Services\GroupService;
use Spora\Services\HandoverService;
use Spora\Services\MercurePublisherInterface;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Services\SubAgentService;
use Spora\Services\TaskCompactionServiceInterface;
use Spora\Services\TaskService;
use Spora\Services\ToolConfigOverrides;
use Spora\Services\ToolConfigService;
use Spora\Services\ToolConfigServiceInterface;
use Spora\Tools\SubAgentTool;
use Symfony\Component\HttpFoundation\Request;
use Tests\Fixtures\StubInputTool;
use Tests\Unit\Metering\StubUsageMeter;

/**
 * End-to-end smoke test for the SubAgentTool feature, per the manual
 * checklist in the plan. Drives the real Orchestrator + real DB, with a
 * Mockery-stubbed LLM driver and a real HandoverService. The
 * ToolConfigService is stubbed to return the configured allowlist so we
 * exercise the full tool -> service -> orchestrator -> new-task pipeline.
 *
 * Per the plan: "No mocks for integration tests that already boot the
 * DB via beforeEach." The DB and Eloquent models are real; only the
 * LLM driver, the inner DriverFactory, and the ToolConfigService are
 * stubbed (the latter because seed-time encryption of the multi-select
 * setting is out of scope for this smoke test).
 */

const HANDOVER_E2E_PROVIDER_CALL_ID = 'pc_handover_e2e';
const HANDOVER_E2E_SUMMARY           = 'User asked for a refund; I do not handle billing, please take over.';
const HANDOVER_E2E_HAPPY_PROMPT      = 'I want a refund please';

/**
 * Seed: a user, a global LLMDriverConfiguration, and two agents
 * (Source, Target) under the same owner. Returns the relevant ids.
 *
 * @return array{userId: int, sourceAgentId: int, targetAgentId: int}
 */
function handoverE2eSeedAgents(): array
{
    $authService = bootAuthLayer();
    static $seq = 0;
    $seq++;
    $userId = $authService->register(
        "handover-e2e-{$seq}@example.com",
        'Password1!',
        "HandoverE2e{$seq}",
    );

    $llmConfig = LLMDriverConfiguration::create([
        'principal_id' => null,
        'name'             => 'HandoverE2e Global Config',
        'driver_class'     => OpenAICompatibleDriver::class,
        'settings'         => json_encode(['api_key' => 'test']),
        'is_global'        => true,
        'is_default'       => true,
        'context_window'   => 128000,
        'max_tokens_output' => 4096,
    ]);

    $sourceAgent = Agent::create([
        'principal_id' => createUserPrincipalPublic($userId),
        'name'                 => 'Source Agent',
        'llm_driver_config_id' => $llmConfig->id,
        'max_steps'            => 10,
        'is_active'            => true,
    ]);
    $targetAgent = Agent::create([
        'principal_id' => createUserPrincipalPublic($userId),
        'name'                 => 'Target Agent',
        'llm_driver_config_id' => $llmConfig->id,
        'max_steps'            => 7,
        'is_active'            => true,
    ]);

    return [
        'userId'        => $userId,
        'sourceAgentId' => $sourceAgent->id,
        'targetAgentId' => $targetAgent->id,
    ];
}

/**
 * Enable the SubAgentTool on the source agent, with the `handover`
 * operation switched on.
 *
 * `handover` is opt-in (`enabledByDefault: false`) — an agent without an
 * explicit override never sees it. The override also pins the approval
 * default to auto-approve, which is the shipped default for the op.
 */
function handoverE2eEnableTool(int $sourceAgentId): void
{
    AgentTool::insert([
        'agent_id'   => $sourceAgentId,
        'tool_class' => SubAgentTool::class,
        'tool_name'  => 'sub_agent',
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);

    AgentToolOperationOverride::create([
        'agent_id'                  => $sourceAgentId,
        'tool_class'                => SubAgentTool::class,
        'operation'                 => 'handover',
        'enabled'                   => 1,
        'default_requires_approval' => 0,
    ]);
}

/**
 * Build an Orchestrator configured with:
 *   - the SubAgentTool (real, with allowlist set to [$targetAgentId])
 *   - a StubInputTool (so tool-class resolution works)
 *   - scripted LLM drivers (real implementations, not Mockery, so PHPStan is happy)
 * The SubAgentTool is backed by a real HandoverService, which is in turn
 * backed by an INNER Orchestrator that drives the new task created on the
 * target agent.
 *
 * @param  list<LLMResponse>  $llmResponses       Sequence of responses for the outer driver (defaults to one text).
 * @param  list<LLMResponse>  $llmInnerResponses  Sequence for the inner driver (default one text).
 * @return array{outer: Orchestrator, llm: HandoverE2eScriptedDriver, llmInner: HandoverE2eScriptedDriver}
 */
function handoverE2eBuildOrchestrator(
    int $targetAgentId,
    ?array $allowlistOverride = null,
    array $llmResponses = [],
    array $llmInnerResponses = [],
): array {
    $llmResponses = $llmResponses !== []
        ? $llmResponses
        : [new LLMResponse('Done.', [], 5, 3, 'cmp_default_outer')];
    $llmInnerResponses = $llmInnerResponses !== []
        ? $llmInnerResponses
        : [new LLMResponse('Got it.', [], 5, 3, 'cmp_default_inner')];

    $llm = new HandoverE2eScriptedDriver(...$llmResponses);
    $driverFactory = Mockery::mock(DriverFactory::class);
    $driverFactory->allows('makeFromAgent')->andReturn($llm);

    $llmInner = new HandoverE2eScriptedDriver(...$llmInnerResponses);
    $driverFactoryInner = Mockery::mock(DriverFactory::class);
    $driverFactoryInner->allows('makeFromAgent')->andReturn($llmInner);

    $innerOrchestrator = new Orchestrator(
        $driverFactoryInner,
        new OrchestratorConfig(
            toolInstances: [new StubInputTool()],
            agentService: new AgentService(),
        ),
    );

    $handoverService = new HandoverService(static fn(): OrchestratorInterface => $innerOrchestrator);

    $allowlist = $allowlistOverride ?? [$targetAgentId];

    $toolConfig = Mockery::mock(ToolConfigServiceInterface::class);
    $toolConfig->allows('getEffectiveSettings')
        ->andReturn(['allowed_target_agents' => $allowlist]);

    $subAgentService = Mockery::mock(\Spora\Services\SubAgentServiceInterface::class);
    $subAgentService->shouldNotReceive('spawn');

    $handoverTool = new SubAgentTool($handoverService, $subAgentService, $toolConfig);

    $outer = new Orchestrator(
        $driverFactory,
        new OrchestratorConfig(
            toolInstances: [new StubInputTool(), $handoverTool],
            agentService: new AgentService(),
        ),
    );

    return ['outer' => $outer, 'llm' => $llm, 'llmInner' => $llmInner];
}

describe('SubAgentTool end-to-end (orchestrator + service + DB)', function (): void {

    it('protects the prepared tool context during an ownership transfer', function (bool $abort, bool $restart, bool $metered, ?string $failure = null, bool $pauseDuringPreparation = false): void {
        $seed = handoverE2eSeedAgents();
        $source = $seed['sourceAgentId'];
        $target = $seed['targetAgentId'];
        handoverE2eEnableTool($source);
        Agent::whereKey($target)->update(['description' => 'Original owner only']);
        $resolver = new PrincipalResolver();
        $principals = new PrincipalService($resolver);
        $group = (new GroupService($principals))->createGroup($seed['userId'], 'Receiving group');
        $destination = (int) $principals->ensureGroupPrincipal($group->id)->id;
        $config = new ToolConfigService(
            new SecurityManager(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
            new NullLogger(),
            [SubAgentTool::class],
            new ToolConfigOverrides(principalResolver: $resolver),
        );
        $config->putAgentOverride(SubAgentTool::class, $source, ['allowed_target_agents' => [$target]]);
        $transfers = new AgentPrincipalService($principals, $config);
        $controller = new AgentTransferController(
            bootAuthLayer(),
            $transfers,
            new AgentFavoriteService(new AgentService()),
        );
        simulateLoggedInSession($seed['userId'], 'handover@example.com');
        $request = new Request([], [], ['id' => $source], [], [], [], json_encode(['principal_id' => $destination]));

        // Pause during request preparation or after the definition has been built, before dispatch.
        $driver = new HandoverE2eScriptedDriver(new LLMResponse('Done.', [], 5, 3, 'cmp_transfer'));
        $factory = new class ($driver, $pauseDuringPreparation) extends DriverFactory {
            public function __construct(
                private readonly HandoverE2eScriptedDriver $driver,
                private readonly bool $pauseDuringPreparation,
            ) {}

            public function makeFromAgent(Agent $agent): LLMDriverInterface
            {
                // Building message history also resolves a driver, before the step starts.
                if (Fiber::getCurrent() !== null) {
                    $stepStarted = Task::where('agent_id', $agent->id)->where('step_count', '>', 0)->exists();
                    if ($stepStarted !== $this->pauseDuringPreparation) {
                        Fiber::suspend();
                    }
                }
                return $this->driver;
            }
        };
        $getOrchestrator = static fn(): Orchestrator => new Orchestrator($factory, new OrchestratorConfig());
        $tool = new SubAgentTool(new HandoverService($getOrchestrator), new SubAgentService($getOrchestrator), $config);
        $meter = $metered ? new StubUsageMeter() : null;
        $orchestrator = new Orchestrator($factory, new OrchestratorConfig(
            toolInstances: [$tool],
            toolConfigService: $config,
            usageMeter: $meter,
        ));
        $active = $orchestrator->start($source, 'First');
        $queued = $orchestrator->start($source, 'Next');
        $tick = new Fiber(static fn() => claimAndTick($orchestrator, $active->id));
        $tick->start();
        expect($tick->isSuspended())->toBeTrue();
        $response = $controller->transferPrincipal($request);
        expect($response->getStatusCode())->toBe(409)
            ->and(json_decode($response->getContent(), true)['error']['code'])->toBe('AGENT_BUSY')
            ->and(Agent::findOrFail($source)->principal_id)->toBe($active->principal_id)
            ->and($queued->fresh()->principal_id)->toBe($active->principal_id)
            ->and($driver->callCount)->toBe(0);
        if ($abort) {
            $orchestrator->abort($active->id);
            $transfers->transferAgent($source, $destination, $seed['userId']);
            if ($restart) {
                $orchestrator->continue($active->id, 'New owner continues');
                Task::whereKey($active->id)->where('status', 'QUEUED')->update(['status' => 'RUNNING']);
            }
            if ($failure === 'driver') {
                $tick->throw(new RuntimeException('Driver setup failed on the old turn.'));
            } else {
                if ($failure === 'meter' && $meter !== null) {
                    $meter->decisionSequence = [new UsageDecision('Old owner is out of credits.')];
                }
                $tick->resume();
            }
            expect($driver->callCount)->toBe(0)
                ->and($active->fresh()->status)->toBe($restart ? 'RUNNING' : 'ABORTED')
                ->and($active->fresh()->error_code)->toBeNull()
                ->and($active->fresh()->failure_reason)->toBeNull();
            if ($meter !== null) {
                expect($meter->llmUsage)->toBeEmpty();
            }
        } else {
            $tick->resume();
            expect($active->fresh()->status)->toBe('COMPLETED')
                ->and($driver->lastRequest->tools[0]['function']['description'])->toContain('Original owner only');
            $transfers->transferAgent($source, $destination, $seed['userId']);
        }
        expect((int) $queued->fresh()->principal_id)->toBe($destination);
        claimAndTick($orchestrator, $queued->id);
        expect($driver->callCount)->toBe($abort ? 1 : 2)
            ->and($driver->lastRequest->tools[0]['function']['description'])->not->toContain('Original owner only');
    })->with([
        'completed turn' => [false, false, false],
        'aborted before dispatch' => [true, false, false],
        'transferred during preparation before the step starts' => [true, true, false, null, true],
        'reclaimed by the new owner with metering' => [true, true, true],
        'late driver setup error after the new owner claims the task' => [true, true, false, 'driver'],
        'late usage denial after the new owner claims the task' => [true, true, true, 'meter'],
    ]);

    it('blocks a transfer after abort until the model call releases the turn', function (bool $fails, bool $resumeTask = false): void {
        $seed = handoverE2eSeedAgents();
        $source = $seed['sourceAgentId'];
        $principalService = new PrincipalService(new PrincipalResolver());
        $group = (new GroupService($principalService))->createGroup($seed['userId'], 'Receiving group');
        $destination = $principalService->ensureGroupPrincipal($group->id)->id;
        $transfers = new AgentPrincipalService($principalService);
        $controller = new AgentTransferController(bootAuthLayer(), $transfers, new AgentFavoriteService(new AgentService()));
        simulateLoggedInSession($seed['userId'], 'handover@example.com');
        $request = new Request([], [], ['id' => $source], [], [], [], json_encode(['principal_id' => $destination]));

        $driver = new HandoverE2eScriptedDriver(new LLMResponse('Old result.', [], 5, 3, 'cmp_old_turn'));
        $driver->beforeComplete = static function () use ($fails): void {
            Fiber::suspend();
            if ($fails) {
                throw new RuntimeException('The old model call failed.');
            }
        };
        $factory = new class ($driver) extends DriverFactory {
            public function __construct(private readonly HandoverE2eScriptedDriver $driver) {}

            public function makeFromAgent(Agent $agent): LLMDriverInterface
            {
                return $this->driver;
            }
        };
        $orchestrator = new Orchestrator($factory, new OrchestratorConfig());
        $task = $orchestrator->start($source, 'Old turn');
        $tick = new Fiber(static fn() => claimAndTick($orchestrator, $task->id));
        $tick->start();
        expect($tick->isSuspended())->toBeTrue();
        $orchestrator->abort($task->id);
        $response = $controller->transferPrincipal($request);
        expect($response->getStatusCode())->toBe(409)
            ->and(json_decode($response->getContent(), true)['error']['code'])->toBe('AGENT_BUSY')
            ->and($task->fresh()->principal_id)->toBe($task->principal_id);

        if ($resumeTask) {
            $orchestrator->continue($task->id, 'Continue under the same owner');
            Task::whereKey($task->id)->where('status', 'QUEUED')->update(['status' => 'RUNNING']);
        }
        $tick->resume();
        expect($task->fresh()->status)->toBe($resumeTask ? 'RUNNING' : 'ABORTED')
            ->and($task->fresh()->error_code)->toBeNull()
            ->and(TaskHistory::where('task_id', $task->id)->where('role', 'assistant')->exists())->toBeFalse();
        if ($resumeTask) {
            $orchestrator->abort($task->id);
        }
        expect($controller->transferPrincipal($request)->getStatusCode())->toBe(200)
            ->and((int) $task->fresh()->principal_id)->toBe((int) $destination);
    })->with([
        'provider returns' => [false],
        'provider throws' => [true],
        'provider returns after the same owner resumes' => [false, true],
        'provider throws after the same owner resumes' => [true, true],
    ]);

    it('full happy-path: the handover delegates in the background and the source ends on its own words', function (): void {
        $seed   = handoverE2eSeedAgents();
        $userId = $seed['userId'];
        $sourceAgentId = $seed['sourceAgentId'];
        $targetAgentId = $seed['targetAgentId'];

        handoverE2eEnableTool($sourceAgentId);

        $built    = handoverE2eBuildOrchestrator(
            $targetAgentId,
            llmResponses: [
                // tick 1: emit the handover tool call
                new LLMResponse(
                    content: null,
                    toolCalls: [new DriverToolCall(
                        HANDOVER_E2E_PROVIDER_CALL_ID,
                        'sub_agent',
                        [
                            'op' => 'handover',
                            'target_agent_id' => $targetAgentId,
                            'prompt' => HANDOVER_E2E_SUMMARY,
                        ],
                    )],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_source_1',
                ),
                // tick 2: the source takes its own next turn.
                new LLMResponse(
                    content: 'All wrapped up.',
                    toolCalls: [],
                    inputTokens: 5,
                    outputTokens: 3,
                    completionId: 'cmp_source_2',
                ),
            ],
        );
        $orch = $built['outer'];

        // Step 3: Start the chat with Source agent. The handover op is
        // auto-approved, so the call runs inline and the source keeps
        // going — it takes one more LLM turn and ends on its own words.
        $source = $orch->start($sourceAgentId, HANDOVER_E2E_HAPPY_PROMPT, maxSteps: 10);
        claimAndTick($orch, $source->id);
        $source->refresh();

        // Step 4: A new task is owned by the target agent, with
        // parent_task_id = source. It is a background delegation: the
        // source never waits for it, so it is still queued.
        $newTask = Task::where('agent_id', $targetAgentId)
            ->where('principal_id', createUserPrincipalPublic($userId))
            ->where('parent_task_id', $source->id)
            ->first();
        expect($newTask)->not->toBeNull();
        expect($newTask->parent_task_id)->toBe($source->id);
        expect($newTask->user_prompt)->toBe(HANDOVER_E2E_SUMMARY);
        expect($newTask->status)->toBe('QUEUED');

        // Step 5: The source is NOT closed by the handover. It took its own
        // next LLM turn and ended with the LLM's text — not with a canned
        // "Handed off to …" note.
        expect($source->status)->toBe('COMPLETED');
        expect($source->final_response)->toBe('All wrapped up.');

        // Step 6: The breadcrumb records the delegation.
        expect($source->data['handover']['target_task_id'])->toBe($newTask->id);
        expect($source->data['handover']['target_agent_id'])->toBe($targetAgentId);
        expect($source->data['handover']['target_agent_name'])->toBe('Target Agent');

        // Step 7: The tool_call row's result_data flows through the task
        // detail API and includes new_task_id + handover=>true.
        $mercure_mock = Mockery::mock(MercurePublisherInterface::class)->shouldIgnoreMissing();
        /** @var Mockery\MockInterface&MercurePublisherInterface $mercure_mock */
        $taskService = new TaskService($orch, $mercure_mock, Mockery::mock(TaskCompactionServiceInterface::class), null, new PrincipalResolver());
        $detail = $taskService->getTaskWithHistory($source->id, $userId);
        expect($detail)->not->toBeNull();

        $handoverCall = collect($detail['tool_calls'])
            ->first(fn($tc) => $tc['tool_name'] === 'sub_agent');
        expect($handoverCall)->not->toBeNull();
        expect($handoverCall['result_data'])->toBeArray();
        expect($handoverCall['result_data']['handover'])->toBeTrue();
        expect($handoverCall['result_data']['new_task_id'])->toBe($newTask->id);
        expect($handoverCall['result_data']['target_agent_id'])->toBe($targetAgentId);
    });

    it('rejects handover to a target not in the allowlist (no new task created)', function (): void {
        $seed   = handoverE2eSeedAgents();
        $sourceAgentId = $seed['sourceAgentId'];
        $targetAgentId = $seed['targetAgentId'];

        handoverE2eEnableTool($sourceAgentId);

        // Build with an EMPTY allowlist so any target_agent_id is rejected.
        $built = handoverE2eBuildOrchestrator(
            $targetAgentId,
            allowlistOverride: [],
            llmResponses: [
                // tick 1: LLM emits the handover tool call (target not in empty allowlist)
                new LLMResponse(
                    content: null,
                    toolCalls: [new DriverToolCall(
                        HANDOVER_E2E_PROVIDER_CALL_ID,
                        'sub_agent',
                        [
                            'op' => 'handover',
                            'target_agent_id' => $targetAgentId, // NOT in allowlist (it's empty)
                            'prompt' => HANDOVER_E2E_SUMMARY,
                        ],
                    )],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_blocked_1',
                ),
                // tick 2: text after the rejected tool call
                new LLMResponse('Done.', [], 5, 3, 'cmp_blocked_2'),
            ],
        );
        $orch = $built['outer'];

        $source = $orch->start($sourceAgentId, HANDOVER_E2E_HAPPY_PROMPT, maxSteps: 10);
        claimAndTick($orch, $source->id);
        $source->refresh();

        // No new task for the target agent.
        $newTaskCount = Task::where('agent_id', $targetAgentId)->count();
        expect($newTaskCount)->toBe(0);

        $toolCall = ToolCallModel::where('task_id', $source->id)
            ->where('tool_name', 'sub_agent')
            ->first();
        expect($toolCall)->not->toBeNull();
        expect($toolCall->result_content)->toContain('not in the allowed_target_agents list');
    });

    it('first history row of the new task carries the LLM-supplied prompt', function (): void {
        $seed   = handoverE2eSeedAgents();
        $sourceAgentId = $seed['sourceAgentId'];
        $targetAgentId = $seed['targetAgentId'];

        handoverE2eEnableTool($sourceAgentId);

        $built = handoverE2eBuildOrchestrator(
            $targetAgentId,
            llmResponses: [
                new LLMResponse(
                    content: null,
                    toolCalls: [new DriverToolCall(
                        HANDOVER_E2E_PROVIDER_CALL_ID,
                        'sub_agent',
                        [
                            'op' => 'handover',
                            'target_agent_id' => $targetAgentId,
                            'prompt' => HANDOVER_E2E_SUMMARY,
                        ],
                    )],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_source_1',
                ),
                new LLMResponse('Done.', [], 5, 3, 'cmp_source_2'),
            ],
        );
        $orch = $built['outer'];

        $source = $orch->start($sourceAgentId, HANDOVER_E2E_HAPPY_PROMPT, maxSteps: 10);
        claimAndTick($orch, $source->id);

        $newTask = Task::where('parent_task_id', $source->id)->first();
        expect($newTask)->not->toBeNull();

        $firstHistory = TaskHistory::where('task_id', $newTask->id)
            ->orderBy('sequence')
            ->first();
        expect($firstHistory)->not->toBeNull();
        expect($firstHistory->role)->toBe('user');
        expect($firstHistory->content)->toBe(HANDOVER_E2E_SUMMARY);
    });
});
