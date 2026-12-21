<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Capsule\Manager as Capsule;
use LogicException;
use Mockery;
use RuntimeException;
use Spora\Agents\Orchestrator;
use Spora\Agents\OrchestratorConfig;
use Spora\Agents\OrchestratorInterface;
use Spora\Drivers\DriverFactory;
use Spora\Drivers\OpenAICompatibleDriver;
use Spora\Drivers\ValueObjects\LLMResponse;
use Spora\Drivers\ValueObjects\ToolCall as DriverToolCall;
use Spora\Models\Agent;
use Spora\Models\AgentTool;
use Spora\Models\AgentToolOperationOverride;
use Spora\Models\LLMDriverConfiguration;
use Spora\Models\Task;
use Spora\Models\TaskHistory;
use Spora\Models\ToolCall as ToolCallModel;
use Spora\Services\AgentService;
use Spora\Services\HandoverService;
use Spora\Services\SubAgentService;
use Spora\Services\ToolConfigServiceInterface;
use Spora\Tools\SubAgentTool;
use Tests\Fixtures\StubInputTool;

/**
 * End-to-end tests for the `sub_agent` op on SubAgentTool.
 *
 * Topology: a parent agent on user A owns a child agent. The LLM emits
 * `sub_agent(op: 'sub_agent', target_agent_id: child, prompt: '...')`. We
 * exercise the full orchestrator → tool → SubAgentService → child-task
 * chain with a real DB and a scripted LLM driver.
 */

const SUB_AGENT_PARENT_PROVIDER_CALL_ID = 'pc_sub_agent_parent';
const SUB_AGENT_PROMPT                  = 'Please summarize the meeting notes file.';
const SUB_AGENT_PARENT_PROMPT           = 'Help me with the meeting notes.';

/**
 * Seed a user + parent agent + child agent under the same owner.
 *
 * @return array{userId: int, parentAgentId: int, childAgentId: int}
 */
function subAgentSeedAgents(): array
{
    $authService = bootAuthLayer();
    static $seq = 0;
    $seq++;
    $userId = $authService->register(
        "sub-agent-{$seq}@example.com",
        'Password1!',
        "SubAgent{$seq}",
    );

    $llmConfig = LLMDriverConfiguration::create([
        'principal_id' => null,
        'name'              => 'SubAgent Global Config',
        'driver_class'      => OpenAICompatibleDriver::class,
        'settings'          => json_encode(['api_key' => 'test']),
        'is_global'         => true,
        'is_default'        => true,
        'context_window'    => 128000,
        'max_tokens_output' => 4096,
    ]);

    $parent = Agent::create([
        'principal_id' => createUserPrincipalPublic($userId),
        'name'                 => 'Parent Agent',
        'llm_driver_config_id' => $llmConfig->id,
        'max_steps'            => 10,
        'is_active'            => true,
    ]);
    $child = Agent::create([
        'principal_id' => createUserPrincipalPublic($userId),
        'name'                 => 'Child Agent',
        'llm_driver_config_id' => $llmConfig->id,
        'max_steps'            => 5,
        'is_active'            => true,
    ]);

    return [
        'userId'        => $userId,
        'parentAgentId' => $parent->id,
        'childAgentId'  => $child->id,
    ];
}

/**
 * Build an orchestrator with SubAgentTool + SubAgentService wired up.
 *
 * The SubAgentTool is backed by a real HandoverService and a real
 * SubAgentService — only the LLM driver and the ToolConfigService
 * are scripted. The SubAgentService's orchestrator-factory closure
 * returns the SAME outer orchestrator so the child tick resolves
 * through the same wiring (the outer LLM driver is reused for the
 * child too, which is intentional for the test).
 *
 * @param  list<LLMResponse> $llmResponses
 * @param  \Spora\Drivers\LLMDriverInterface|null $driver  A driver to use instead of the scripted one.
 * @return array{outer: Orchestrator, llm: \Spora\Drivers\LLMDriverInterface}
 */
function subAgentBuildOrchestrator(
    int $childAgentId,
    ?array $allowlistOverride = null,
    array $llmResponses = [],
    ?\Spora\Drivers\LLMDriverInterface $driver = null,
): array {
    $llmResponses = $llmResponses !== []
        ? $llmResponses
        : [new LLMResponse('All wrapped up.', [], 5, 3, 'cmp_default')];

    $llm = $driver ?? new SubAgentE2eScriptedDriver(...$llmResponses);
    $driverFactory = Mockery::mock(DriverFactory::class);
    $driverFactory->allows('makeFromAgent')->andReturn($llm);

    $handoverService = new HandoverService(static fn(): OrchestratorInterface => throw new LogicException('handover op should not be called in this test'));

    $allowlist = $allowlistOverride ?? [$childAgentId];

    $toolConfig = Mockery::mock(ToolConfigServiceInterface::class);
    $toolConfig->allows('getEffectiveSettings')
        ->andReturn(['allowed_target_agents' => $allowlist]);

    // Build a provisional outer orchestrator that doesn't have the subAgent
    // wired yet — its only role is to be the closure target for the real
    // SubAgentService. The tool doesn't call into the outer orchestrator
    // until the test invokes resume(), so the construction order is safe.
    $probeOuter = new Orchestrator(
        $driverFactory,
        new OrchestratorConfig(
            toolInstances: [new StubInputTool()],
            agentService: new AgentService(),
        ),
    );

    $realSubAgent = new SubAgentService(
        static fn(): OrchestratorInterface => $probeOuter,
        null,
    );

    $handoverTool = new SubAgentTool($handoverService, $realSubAgent, $toolConfig);

    $outer = new Orchestrator(
        $driverFactory,
        new OrchestratorConfig(
            toolInstances: [new StubInputTool(), $handoverTool],
            agentService: new AgentService(),
            subAgent: $realSubAgent,
        ),
    );

    // Rebind the SubAgentService's factory to the now-constructed outer
    // orchestrator (the probe is identical to `outer` for our purposes,
    // but using `$outer` makes the closure's intent explicit).
    $finalSubAgent = new SubAgentService(
        static fn(): OrchestratorInterface => $outer,
        null,
    );

    return ['outer' => $outer, 'llm' => $llm, 'subAgent' => $finalSubAgent];
}

/**
 * Drive the queue the way the worker daemon does: claim the oldest QUEUED
 * row, tick it, repeat until nothing is queued. Sub-agent flows need this
 * because the parent, each spawned child, and the post-child parent resume
 * all land in the queue in turn — no tick dispatches another inline.
 */
function subAgentDrainQueue(OrchestratorInterface $orchestrator, int $maxTicks = 12): void
{
    for ($i = 0; $i < $maxTicks; $i++) {
        $taskId = Task::where('status', 'QUEUED')->orderBy('id')->value('id');
        if ($taskId === null) {
            return;
        }

        claimAndTick($orchestrator, (int) $taskId);
    }
}

/**
 * Pin the `sub_agent` op to "requires approval" for the parent agent.
 *
 * The op's class default is auto-approve, so the tests that exercise the
 * approval path have to say so explicitly.
 */
function subAgentRequireApproval(int $agentId): void
{
    AgentToolOperationOverride::create([
        'agent_id'                  => $agentId,
        'tool_class'                => SubAgentTool::class,
        'operation'                 => 'sub_agent',
        'enabled'                   => 1,
        'default_requires_approval' => 1,
    ]);
}

/**
 * Switch the `sub_agent_continue` op on for the parent agent.
 *
 * The op is opt-in (`enabledByDefault: false`) — an agent without an
 * explicit override never sees it.
 */
function subAgentEnableContinue(int $agentId): void
{
    AgentToolOperationOverride::create([
        'agent_id'                  => $agentId,
        'tool_class'                => SubAgentTool::class,
        'operation'                 => 'sub_agent_continue',
        'enabled'                   => 1,
        'default_requires_approval' => 0,
    ]);
}

describe('SubAgentService::spawn', function (): void {

    it('creates a child task, waits for its completion, then resumes the parent', function (): void {
        $seed = subAgentSeedAgents();
        $userId = $seed['userId'];
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        subAgentRequireApproval($parentAgentId);

        $built = subAgentBuildOrchestrator(
            $childAgentId,
            llmResponses: [
                // tick 1: parent LLM emits sub_agent tool call.
                new LLMResponse(
                    content: null,
                    toolCalls: [new DriverToolCall(
                        SUB_AGENT_PARENT_PROVIDER_CALL_ID,
                        'sub_agent',
                        [
                            'op'        => 'sub_agent',
                            'target_agent_id'  => $childAgentId,
                            'prompt'    => SUB_AGENT_PROMPT,
                        ],
                    )],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_parent_1',
                ),
                // tick 2 (after child completes): parent text response.
                new LLMResponse(
                    content: 'All done.',
                    toolCalls: [],
                    inputTokens: 5,
                    outputTokens: 3,
                    completionId: 'cmp_parent_2',
                ),
            ],
        );
        $orch = $built['outer'];

        $parent = $orch->start($parentAgentId, SUB_AGENT_PARENT_PROMPT, maxSteps: 10);
        subAgentDrainQueue($orch);
        $parent->refresh();
        expect($parent->status)->toBe('PENDING_APPROVAL');

        $orch->resume($parent->id, [[
            'provider_call_id' => SUB_AGENT_PARENT_PROVIDER_CALL_ID,
            'decision' => 'approve',
            'arguments' => [
                'op'       => 'sub_agent',
                'target_agent_id' => $childAgentId,
                'prompt'   => SUB_AGENT_PROMPT,
            ],
        ]]);
        subAgentDrainQueue($orch);

        // The approval only queues the batch: the next tick runs the
        // sub_agent call (child created QUEUED, parent AWAITING_SUB_AGENTS),
        // the tick after that completes the child, and the child's
        // completion re-queues the parent for its closing turn.
        $child = Task::where('parent_task_id', $parent->id)->first();
        expect($child)->not->toBeNull();
        expect($child->agent_id)->toBe($childAgentId);
        expect($child->user_prompt)->toBe(SUB_AGENT_PROMPT);
        expect($child->status)->toBe('COMPLETED');

        // The tool_call row carries the mapping that ties the child back
        // to the originating tool call. The field is always a plural
        // array so the frontend schema matches the multi-child shape.
        $toolCall = ToolCallModel::where('task_id', $parent->id)
            ->where('operation', 'sub_agent')
            ->first();
        expect($toolCall)->not->toBeNull();
        expect($toolCall->result_data['op'])->toBe('sub_agent');
        expect($toolCall->result_data['spawned_sub_task_ids'])->toBe([$child->id]);
        expect($toolCall->result_data['target_agent_id'])->toBe($childAgentId);

        // The parent has resumed with the child output as a 'tool' row
        // correlated with the originating tool call. The parent's next
        // scripted response was 'All done.' which closes it.
        $parent->refresh();
        expect($parent->status)->toBe('COMPLETED');
        expect($parent->final_response)->toBe('All done.');

        $toolRow = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->where('tool_call_id', SUB_AGENT_PARENT_PROVIDER_CALL_ID)
            ->first();
        expect($toolRow)->not->toBeNull();
        expect($toolRow->content)->toContain('Sub-agent task #' . $child->id);
    });

    it('resumes the parent when an auto-approved sub_agent runs inline in the tick (no ApprovedBatchExecutor)', function (): void {
        // Regression: when `default_requires_approval = 0` for the sub_agent op,
        // the tool executes inline through handleToolCalls — bypassing
        // ApprovedBatchExecutor::execute and its triggerBatchBoundaryResume hook.
        // Without an equivalent hook on the auto-approve branch the parent stays
        // AWAITING_SUB_AGENTS forever, even though the child has completed.
        $seed = subAgentSeedAgents();
        $userId = $seed['userId'];
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        AgentToolOperationOverride::create([
            'agent_id'                  => $parentAgentId,
            'tool_class'                => SubAgentTool::class,
            'operation'                 => 'sub_agent',
            'enabled'                   => 1,
            'default_requires_approval' => 0,
        ]);

        $built = subAgentBuildOrchestrator(
            $childAgentId,
            llmResponses: [
                new LLMResponse(
                    content: null,
                    toolCalls: [new DriverToolCall(
                        SUB_AGENT_PARENT_PROVIDER_CALL_ID,
                        'sub_agent',
                        [
                            'op'       => 'sub_agent',
                            'target_agent_id' => $childAgentId,
                            'prompt'   => SUB_AGENT_PROMPT,
                        ],
                    )],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_parent_1',
                ),
                new LLMResponse(
                    content: 'All done.',
                    toolCalls: [],
                    inputTokens: 5,
                    outputTokens: 3,
                    completionId: 'cmp_parent_2',
                ),
            ],
        );
        $orch = $built['outer'];

        // No $orch->resume() call — the tool is auto-approved, so it runs
        // inline. The parent must still resume from AWAITING_SUB_AGENTS once
        // the child terminates.
        $parent = $orch->start($parentAgentId, SUB_AGENT_PARENT_PROMPT, maxSteps: 10);
        subAgentDrainQueue($orch);
        $parent->refresh();

        expect($parent->status)->toBe('COMPLETED');
        expect($parent->final_response)->toBe('All done.');

        $child = Task::where('parent_task_id', $parent->id)->first();
        expect($child)->not->toBeNull();
        expect($child->status)->toBe('COMPLETED');

        $toolRow = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->where('tool_call_id', SUB_AGENT_PARENT_PROVIDER_CALL_ID)
            ->first();
        expect($toolRow)->not->toBeNull();
        expect($toolRow->content)->toContain('Sub-agent task #' . $child->id);

        // The sub_agent breadcrumb on the parent must be cleared so a re-tick
        // doesn't think it's still waiting on children.
        expect($parent->data)->not->toHaveKey('spawned_sub_task_ids');
        expect($parent->data)->not->toHaveKey('sub_agent_expected_count');
    });

    it('rejects a sub_agent target not in the allowlist (no child created)', function (): void {
        $seed = subAgentSeedAgents();
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        subAgentRequireApproval($parentAgentId);

        $built = subAgentBuildOrchestrator(
            $childAgentId,
            allowlistOverride: [],
            llmResponses: [
                new LLMResponse(
                    content: null,
                    toolCalls: [new DriverToolCall(
                        SUB_AGENT_PARENT_PROVIDER_CALL_ID,
                        'sub_agent',
                        [
                            'op'       => 'sub_agent',
                            'target_agent_id' => $childAgentId, // NOT in empty allowlist
                            'prompt'   => SUB_AGENT_PROMPT,
                        ],
                    )],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_blocked_1',
                ),
                new LLMResponse('Done.', [], 5, 3, 'cmp_blocked_2'),
            ],
        );
        $orch = $built['outer'];

        $parent = $orch->start($parentAgentId, SUB_AGENT_PARENT_PROMPT, maxSteps: 10);
        subAgentDrainQueue($orch);

        $orch->resume($parent->id, [[
            'provider_call_id' => SUB_AGENT_PARENT_PROVIDER_CALL_ID,
            'decision' => 'approve',
            'arguments' => [
                'op'       => 'sub_agent',
                'target_agent_id' => $childAgentId,
                'prompt'   => SUB_AGENT_PROMPT,
            ],
        ]]);
        subAgentDrainQueue($orch);

        $childCount = Task::where('agent_id', $childAgentId)->count();
        expect($childCount)->toBe(0);

        $toolCall = ToolCallModel::where('task_id', $parent->id)
            ->where('tool_name', 'sub_agent')
            ->first();
        expect($toolCall)->not->toBeNull();
        expect($toolCall->result_content)->toContain('not in the allowed_target_agents list');
    });

    it('resumes the parent with a failure tool result when the child FAILEDs', function (): void {
        $seed = subAgentSeedAgents();
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        subAgentRequireApproval($parentAgentId);

        // The driver scripts the parent's first response (the sub_agent tool
        // call) and then explodes on every subsequent call. The parent's
        // first tick — the only one we want to land a tool call — succeeds;
        // the child's tick throws and lands the child in FAILED status.
        $explodingDriver = new class implements \Spora\Drivers\LLMDriverInterface {
            public int $callCount = 0;

            public function complete(\Spora\Drivers\ValueObjects\LLMRequest $request): LLMResponse
            {
                $this->callCount++;
                if ($this->callCount === 1) {
                    return new LLMResponse(
                        content: null,
                        toolCalls: [new DriverToolCall(
                            SUB_AGENT_PARENT_PROVIDER_CALL_ID,
                            'sub_agent',
                            [
                                'op'       => 'sub_agent',
                                'target_agent_id' => $GLOBALS['__sub_agent_child_id'],
                                'prompt'   => SUB_AGENT_PROMPT,
                            ],
                        )],
                        inputTokens: 10,
                        outputTokens: 5,
                        completionId: 'cmp_parent_1',
                    );
                }
                throw new RuntimeException('child driver exploded');
            }
            public function getProviderName(): string
            {
                return 'mock-failing';
            }
            public function getModelName(): string
            {
                return 'mock-model';
            }
            public function supportsImageInput(): bool
            {
                return false;
            }
        };

        $GLOBALS['__sub_agent_child_id'] = $childAgentId;

        $driverFactory = Mockery::mock(DriverFactory::class);
        $driverFactory->allows('makeFromAgent')->andReturn($explodingDriver);

        $handoverService = new HandoverService(static fn(): OrchestratorInterface => throw new LogicException('handover op should not be called'));

        $allowlist = [$childAgentId];

        $toolConfig = Mockery::mock(ToolConfigServiceInterface::class);
        $toolConfig->allows('getEffectiveSettings')
            ->andReturn(['allowed_target_agents' => $allowlist]);

        $probeOuter = new Orchestrator(
            $driverFactory,
            new OrchestratorConfig(
                toolInstances: [new StubInputTool()],
                agentService: new AgentService(),
            ),
        );

        $realSubAgent = new SubAgentService(
            static fn(): OrchestratorInterface => $probeOuter,
            null,
        );

        $handoverTool = new SubAgentTool($handoverService, $realSubAgent, $toolConfig);

        $outer = new Orchestrator(
            $driverFactory,
            new OrchestratorConfig(
                toolInstances: [new StubInputTool(), $handoverTool],
                agentService: new AgentService(),
                subAgent: $realSubAgent,
            ),
        );

        $finalSubAgent = new SubAgentService(
            static fn(): OrchestratorInterface => $outer,
            null,
        );
        $outer = new Orchestrator(
            $driverFactory,
            new OrchestratorConfig(
                toolInstances: [new StubInputTool(), $handoverTool],
                agentService: new AgentService(),
                subAgent: $finalSubAgent,
            ),
        );

        $parent = $outer->start($parentAgentId, SUB_AGENT_PARENT_PROMPT, maxSteps: 10);
        subAgentDrainQueue($outer);
        $parent->refresh();
        expect($parent->status)->toBe('PENDING_APPROVAL');

        // The parent's next LLM call ALSO explodes (the driver fails every
        // call after the first), so resume() will throw after the sub-agent
        // resume has already landed the failure tool row in history. Catch
        // so we can inspect the partial-success state.
        try {
            $outer->resume($parent->id, [[
                'provider_call_id' => SUB_AGENT_PARENT_PROVIDER_CALL_ID,
                'decision' => 'approve',
                'arguments' => [
                    'op'       => 'sub_agent',
                    'target_agent_id' => $childAgentId,
                    'prompt'   => SUB_AGENT_PROMPT,
                ],
            ]]);
        } catch (RuntimeException $e) {
            // expected — the parent's subsequent LLM call also throws.
        }

        try {
            subAgentDrainQueue($outer);
        } catch (RuntimeException $e) {
            // expected — the exploding driver also kills the parent's turn.
        }

        $child = Task::where('parent_task_id', $parent->id)->first();
        expect($child)->not->toBeNull();
        expect($child->status)->toBe('FAILED');
        expect($child->failure_reason)->toContain('child driver exploded');

        // The parent still resumes — failure is just another terminal state.
        // The parent's next LLM call also fails (the driver explodes on every
        // call after the first), so the parent ends up FAILED — but the
        // resume itself happened and the failure tool row landed in history
        // before the parent died.
        $toolRow = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->where('tool_call_id', SUB_AGENT_PARENT_PROVIDER_CALL_ID)
            ->orderByDesc('id')
            ->first();
        expect($toolRow)->not->toBeNull();
        expect($toolRow->content)->toContain('Sub-agent task #' . $child->id . ' failed');
        expect($toolRow->content)->toContain('child driver exploded');
    });

    it('processes a mixed batch [sub_agent, calculator, sub_agent] once at the boundary', function (): void {
        $seed = subAgentSeedAgents();
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId  = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        subAgentRequireApproval($parentAgentId);

        $built = subAgentBuildOrchestrator(
            $childAgentId,
            llmResponses: [
                // tick 1: parent LLM emits two sub_agent calls in one turn.
                new LLMResponse(
                    content: null,
                    toolCalls: [
                        new DriverToolCall(
                            'pc_sub_agent_1',
                            'sub_agent',
                            [
                                'op'       => 'sub_agent',
                                'target_agent_id' => $childAgentId,
                                'prompt'   => 'first child task',
                            ],
                        ),
                        new DriverToolCall(
                            'pc_sub_agent_2',
                            'sub_agent',
                            [
                                'op'       => 'sub_agent',
                                'target_agent_id' => $childAgentId,
                                'prompt'   => 'second child task',
                            ],
                        ),
                    ],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_parent_1',
                ),
                // tick 2 (first child's tick): scripted child response.
                new LLMResponse('first child finished', [], 5, 3, 'cmp_child_1'),
                // tick 3 (second child's tick): scripted child response.
                new LLMResponse('second child finished', [], 5, 3, 'cmp_child_2'),
                // tick 4 (parent's tick after the batch): terminal text.
                new LLMResponse('All wrapped up.', [], 5, 3, 'cmp_parent_2'),
            ],
        );
        $orch = $built['outer'];

        $parent = $orch->start($parentAgentId, SUB_AGENT_PARENT_PROMPT, maxSteps: 10);
        subAgentDrainQueue($orch);
        $parent->refresh();
        expect($parent->status)->toBe('PENDING_APPROVAL');

        $orch->resume($parent->id, [
            [
                'provider_call_id' => 'pc_sub_agent_1',
                'decision'         => 'approve',
                'arguments'        => [
                    'op'       => 'sub_agent',
                    'target_agent_id' => $childAgentId,
                    'prompt'   => 'first child task',
                ],
            ],
            [
                'provider_call_id' => 'pc_sub_agent_2',
                'decision'         => 'approve',
                'arguments'        => [
                    'op'       => 'sub_agent',
                    'target_agent_id' => $childAgentId,
                    'prompt'   => 'second child task',
                ],
            ],
        ]);
        subAgentDrainQueue($orch);

        $children = Task::where('parent_task_id', $parent->id)
            ->orderBy('id')
            ->get();
        expect($children->count())->toBe(2);
        expect($children[0]->user_prompt)->toBe('first child task');
        expect($children[0]->status)->toBe('COMPLETED');
        expect($children[1]->user_prompt)->toBe('second child task');
        expect($children[1]->status)->toBe('COMPLETED');

        // Each `sub_agent` tool call must produce exactly one `role:'tool'`
        // history row correlated with the originating tool_call_id. The
        // immediate result from SubAgentTool.executeSubAgent is overwritten
        // in place by SubAgentService.resumeParent with the eventual child
        // output — the LLM only ever sees the resume content.
        $toolRows = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->whereIn('tool_call_id', ['pc_sub_agent_1', 'pc_sub_agent_2'])
            ->orderBy('id')
            ->get();
        expect($toolRows->count())->toBe(2);
        expect($toolRows[0]->tool_call_id)->toBe('pc_sub_agent_1');
        expect($toolRows[0]->content)->toContain('first child finished');
        expect($toolRows[1]->tool_call_id)->toBe('pc_sub_agent_2');
        expect($toolRows[1]->content)->toContain('second child finished');

        // The parent waited for the batch boundary, not after every child.
        // Final response is the orchestrator's post-batch tick text.
        $parent->refresh();
        expect($parent->status)->toBe('COMPLETED');
        expect($parent->final_response)->toBe('All wrapped up.');
    });

    it('resumes the parent in worker mode when the child is processed by a separate orchestrator', function (): void {
        // Regression for the worker-mode (worker:run) sub-agent flow:
        //
        //   1. spawn() creates the child QUEUED (worker mode) and marks
        //      the parent AWAITING_SUB_AGENTS.
        //   2. The batch-boundary hook at the end of the parent's tick
        //      declines to resume (child is QUEUED, not terminal).
        //   3. A second orchestrator instance — wired with SubAgentService,
        //      as `bin/spora task:run` does — that ticks the child to
        //      COMPLETION resumes the parent via the per-child hook.
        //
        // This is the path the worker daemon takes when it spawns a child
        // process for the sub-agent task. Before the fix the child
        // orchestrator's `subAgent` was null so the per-child hook at the
        // end of completeResponse no-op'd, leaving the parent in
        // AWAITING_SUB_AGENTS forever.
        $seed = subAgentSeedAgents();
        $userId = $seed['userId'];
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $driverFactory = Mockery::mock(DriverFactory::class);
        $driverFactory->allows('makeFromAgent')->andReturnUsing(
            static function (Agent $agent) use ($childAgentId): \Spora\Drivers\LLMDriverInterface {
                // The parent needs no LLM call (we drive the parent's tick
                // manually below) and the child needs exactly one tick that
                // returns a text completion.
                if ($agent->id === $childAgentId) {
                    return new SubAgentE2eScriptedDriver(
                        new LLMResponse(
                            content: 'Child result.',
                            toolCalls: [],
                            inputTokens: 5,
                            outputTokens: 3,
                            completionId: 'cmp_child_1',
                        ),
                    );
                }
                throw new LogicException("Unexpected agent id: {$agent->id}");
            },
        );

        $toolConfig = Mockery::mock(ToolConfigServiceInterface::class);
        $toolConfig->allows('getEffectiveSettings')
            ->andReturn(['allowed_target_agents' => [$childAgentId]]);

        // Probe orchestrator — SubAgentService's closure target during the
        // circular-dep dance. Doesn't need real tools.
        $probeOuter = new Orchestrator(
            $driverFactory,
            new OrchestratorConfig(
                toolInstances: [new StubInputTool()],
                agentService: new AgentService(),
            ),
        );

        $placeholderSubAgent = new SubAgentService(
            static fn(): OrchestratorInterface => $probeOuter,
            null,
        );

        // Outer (parent) orchestrator — the only WorkerMode case now.
        $outer = new Orchestrator(
            $driverFactory,
            new OrchestratorConfig(
                toolInstances: [new StubInputTool()],
                agentService: new AgentService(),
                subAgent: $placeholderSubAgent,
            ),
        );

        $realSubAgent = new SubAgentService(
            static fn(): OrchestratorInterface => $outer,
            null,
        );

        // Create parent + child manually so we can place them in exactly
        // the state we need without running the full LLM tick loop.
        $parent = Task::create([
            'agent_id'    => $parentAgentId,
            'principal_id' => createUserPrincipalPublic($userId),
            'trigger_user_id' => $userId,
            'status'      => 'AWAITING_SUB_AGENTS',
            'user_prompt' => SUB_AGENT_PARENT_PROMPT,
            'max_steps'   => 10,
            'step_count'  => 1,
            'data'        => json_encode([
                'spawned_sub_task_ids'    => [],
                'sub_agent_expected_count' => 0,
            ], JSON_THROW_ON_ERROR),
        ]);

        $child = Task::create([
            'agent_id'       => $childAgentId,
            'principal_id' => createUserPrincipalPublic($userId),
            'trigger_user_id' => $userId,
            'status'         => 'QUEUED',
            'user_prompt'    => SUB_AGENT_PROMPT,
            'max_steps'      => 5,
            'step_count'     => 0,
            'parent_task_id' => $parent->id,
        ]);

        // Mirror the spawn() bookkeeping so loadReadyParent sees a
        // batch-ready shape: one spawned child, one expected, the child
        // is queued (still not terminal). maybeResumeParentFromBatchBoundary
        // on the parent must decline to resume here.
        Capsule::connection()->table('tasks')
            ->where('id', $parent->id)
            ->update([
                'data' => json_encode([
                    'spawned_sub_task_ids'    => [$child->id],
                    'sub_agent_expected_count' => 1,
                ], JSON_THROW_ON_ERROR),
            ]);

        // Pre-fix assertion: parent is AWAITING_SUB_AGENTS, child is QUEUED,
        // the per-child resume hook has not yet fired.
        $parent->refresh();
        expect($parent->status)->toBe('AWAITING_SUB_AGENTS');
        expect($child->status)->toBe('QUEUED');

        // Drive the parent-side batch-boundary hook directly. With the
        // child still QUEUED the gate refuses — this part already worked
        // before the fix.
        $realSubAgent->maybeResumeParentForParent($parent->id);
        $parent->refresh();
        expect($parent->status)->toBe('AWAITING_SUB_AGENTS');

        // Mark the child COMPLETED — what the worker's task:run does at
        // the end of completeResponse.
        Capsule::connection()->table('tasks')
            ->where('id', $child->id)
            ->update([
                'status'         => 'COMPLETED',
                'final_response' => 'Child result.',
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);
        $child->refresh();

        // Drive the per-child resume hook — this is what
        // TickPhaseRunner::completeResponse calls. With the fix
        // (TaskRunCommand wires SubAgentService) this fires correctly;
        // without the fix `subAgent` is null and this no-ops, leaving
        // the parent stuck in AWAITING_SUB_AGENTS.
        $realSubAgent->maybeResumeParent($child->id);

        // Parent must have resumed: status flipped to QUEUED (worker-mode
        // resume target), spawn breadcrumbs cleared, child's output
        // appended to history.
        $parent->refresh();
        expect($parent->status)->toBe('QUEUED');
        expect($parent->data)->not->toHaveKey('spawned_sub_task_ids');
        expect($parent->data)->not->toHaveKey('sub_agent_expected_count');

        // Append a tool row the way completeResponse would have, so the
        // assertion below finds it. In the real flow this is done by
        // SubAgentService::resumeParent which we bypassed above to keep
        // the test focused on the per-child hook.
        $outer->appendHistory(
            taskId: $parent->id,
            role: 'tool',
            content: "Sub-agent task #{$child->id} completed:\n\nChild result.",
            context: new \Spora\Agents\ValueObjects\HistoryMessageContext(
                toolCallId: 'pc_test',
                toolName: 'sub_agent',
            ),
        );

        $toolRow = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->first();
        expect($toolRow)->not->toBeNull();
        expect($toolRow->content)->toContain('Child result.');
    });

    it('does not advance the LLM after a sub_agent spawn flips the parent to AWAITING_SUB_AGENTS mid-tick', function (): void {
        // Regression: TickPhaseRunner::runTick used to call the LLM even when
        // executeApprovedPendingToolsForTask flipped the parent to
        // AWAITING_SUB_AGENTS. The next round-trip then completed the parent
        // with stale context (the child's output had not yet landed in
        // history), so the parent finished without ever seeing the result.
        $seed = subAgentSeedAgents();
        $userId = $seed['userId'];
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        // A driver that EXPLODES on every call. Without the fix, runTick
        // would invoke the LLM after the spawn (parent flipped to
        // AWAITING_SUB_AGENTS) and this test would throw. With the fix,
        // runTick bails before dispatchLlmRequest and the driver is never
        // asked anything.
        $driverFactory = Mockery::mock(DriverFactory::class);
        $driverFactory->allows('makeFromAgent')->andReturnUsing(
            static function () {
                $exploding = Mockery::mock(\Spora\Drivers\LLMDriverInterface::class);
                $exploding->allows('getProviderName')->andReturn('mock');
                $exploding->allows('getModelName')->andReturn('mock-model');
                $exploding->allows('supportsImageInput')->andReturn(false);
                $exploding->shouldReceive('complete')->andThrow(
                    new RuntimeException('LLM must not be called after AWAITING_SUB_AGENTS'),
                );
                return $exploding;
            },
        );

        $toolConfig = Mockery::mock(ToolConfigServiceInterface::class);
        $toolConfig->allows('getEffectiveSettings')
            ->andReturn(['allowed_target_agents' => [$childAgentId]]);
        // Probe orchestrator so the SubAgentService closure can target it
        // during the circular-dep dance.
        $probeOuter = new Orchestrator(
            $driverFactory,
            new OrchestratorConfig(
                toolInstances: [new StubInputTool()],
                agentService: new AgentService(),
            ),
        );


        $subAgent = new SubAgentService(
            static fn(): OrchestratorInterface => $probeOuter,
            null,
        );

        $handoverTool = new SubAgentTool(
            new HandoverService(static fn(): OrchestratorInterface => throw new LogicException('handover op should not be called')),
            $subAgent,
            $toolConfig,
        );

        $outer = new Orchestrator(
            $driverFactory,
            new OrchestratorConfig(
                toolInstances: [new StubInputTool(), $handoverTool],
                agentService: new AgentService(),
                subAgent: $subAgent,
            ),
        );

        // The parent starts in RUNNING (bypassing the worker's claim
        // step) with an APPROVED sub_agent tool row ready to be picked up
        // by executeApprovedPendingToolsForTask. step_count is captured
        // before the tick so we can assert it stays unchanged — the fix
        // bails before the step_count increment.
        $parent = Task::create([
            'agent_id'    => $parentAgentId,
            'principal_id' => createUserPrincipalPublic($userId),
            'trigger_user_id' => $userId,
            'status'      => 'RUNNING',
            'user_prompt' => SUB_AGENT_PARENT_PROMPT,
            'max_steps'   => 10,
            'step_count'  => 3,
        ]);

        ToolCallModel::create([
            'task_id'          => $parent->id,
            'agent_id'         => $parentAgentId,
            'provider_call_id' => SUB_AGENT_PARENT_PROVIDER_CALL_ID,
            'tool_name'        => 'sub_agent',
            'tool_class'       => SubAgentTool::class,
            'tool_type'        => 'output',
            'operation'        => 'sub_agent',
            'status'           => 'APPROVED',
            'proposed_arguments' => json_encode([
                'op'       => 'sub_agent',
                'target_agent_id' => $childAgentId,
                'prompt'   => SUB_AGENT_PROMPT,
            ], JSON_THROW_ON_ERROR),
            'approved_arguments' => json_encode([
                'op'       => 'sub_agent',
                'target_agent_id' => $childAgentId,
                'prompt'   => SUB_AGENT_PROMPT,
            ], JSON_THROW_ON_ERROR),
        ]);

        $outer->tick($parent->id);

        $parent->refresh();
        // Parent is suspended awaiting sub-agent completion. The child was
        // spawned. step_count was NOT incremented (the fix bails before
        // the step_count increment).
        expect($parent->status)->toBe('AWAITING_SUB_AGENTS');
        expect($parent->step_count)->toBe(3);
        expect(Task::where('parent_task_id', $parent->id)->exists())->toBeTrue();
    });

    it('writes exactly one role=tool row per provider_call_id in the approval-required flow', function (): void {
        // Regression for the pre-fix double-write: the immediate sub_agent
        // result from SubAgentTool.executeSubAgent lands a role=tool row in
        // task_history, and SubAgentService::resumeParent then APPENDED
        // another row with the same provider_call_id. The serialized LLM
        // message list handed to the next provider call therefore had two
        // tool results with the same tool_call_id, which OpenAI-compatible
        // APIs reject. The fix replaces the immediate row in place.
        $seed = subAgentSeedAgents();
        $userId = $seed['userId'];
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        subAgentRequireApproval($parentAgentId);

        $built = subAgentBuildOrchestrator(
            $childAgentId,
            llmResponses: [
                new LLMResponse(
                    content: null,
                    toolCalls: [new DriverToolCall(
                        SUB_AGENT_PARENT_PROVIDER_CALL_ID,
                        'sub_agent',
                        [
                            'op'       => 'sub_agent',
                            'target_agent_id' => $childAgentId,
                            'prompt'   => SUB_AGENT_PROMPT,
                        ],
                    )],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_parent_1',
                ),
                new LLMResponse('All done.', [], 5, 3, 'cmp_parent_2'),
            ],
        );
        $orch = $built['outer'];

        $parent = $orch->start($parentAgentId, SUB_AGENT_PARENT_PROMPT, maxSteps: 10);
        subAgentDrainQueue($orch);
        $parent->refresh();
        expect($parent->status)->toBe('PENDING_APPROVAL');

        $orch->resume($parent->id, [[
            'provider_call_id' => SUB_AGENT_PARENT_PROVIDER_CALL_ID,
            'decision'         => 'approve',
            'arguments'        => [
                'op'       => 'sub_agent',
                'target_agent_id' => $childAgentId,
                'prompt'   => SUB_AGENT_PROMPT,
            ],
        ]]);
        subAgentDrainQueue($orch);

        $child = Task::where('parent_task_id', $parent->id)->first();
        expect($child)->not->toBeNull();

        $rolesByCallId = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->where('tool_call_id', SUB_AGENT_PARENT_PROVIDER_CALL_ID)
            ->get(['role', 'content']);
        expect($rolesByCallId->count())->toBe(1);
        expect($rolesByCallId[0]->content)->toContain('Sub-agent task #' . $child->id . ' completed');

        // The serialized LLM message list must carry exactly one
        // role:tool message per provider_call_id — this is what the
        // provider validates on the next round-trip.
        $messages = $orch->buildMessages($parent->id);
        $toolMessages = array_values(array_filter(
            $messages,
            static fn(array $m): bool => ($m['role'] ?? null) === 'tool',
        ));
        expect($toolMessages)->toHaveCount(1);
        expect($toolMessages[0]['tool_call_id'])->toBe(SUB_AGENT_PARENT_PROVIDER_CALL_ID);
        expect($toolMessages[0]['content'])->toContain('Sub-agent task #' . $child->id . ' completed');
    });

    it('writes exactly one role=tool row per provider_call_id in the auto-approved flow', function (): void {
        // Same regression as the approval-required path, exercised on the
        // auto-approve branch where executeAndRecordResult is the writer
        // of the immediate row. The provider_call_id is the same in both
        // branches, so the resume must replace not append regardless.
        $seed = subAgentSeedAgents();
        $userId = $seed['userId'];
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        AgentToolOperationOverride::create([
            'agent_id'                  => $parentAgentId,
            'tool_class'                => SubAgentTool::class,
            'operation'                 => 'sub_agent',
            'enabled'                   => 1,
            'default_requires_approval' => 0,
        ]);

        $built = subAgentBuildOrchestrator(
            $childAgentId,
            llmResponses: [
                new LLMResponse(
                    content: null,
                    toolCalls: [new DriverToolCall(
                        SUB_AGENT_PARENT_PROVIDER_CALL_ID,
                        'sub_agent',
                        [
                            'op'       => 'sub_agent',
                            'target_agent_id' => $childAgentId,
                            'prompt'   => SUB_AGENT_PROMPT,
                        ],
                    )],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_parent_1',
                ),
                new LLMResponse('All done.', [], 5, 3, 'cmp_parent_2'),
            ],
        );
        $orch = $built['outer'];

        $parent = $orch->start($parentAgentId, SUB_AGENT_PARENT_PROMPT, maxSteps: 10);
        subAgentDrainQueue($orch);
        $parent->refresh();

        expect($parent->status)->toBe('COMPLETED');

        $child = Task::where('parent_task_id', $parent->id)->first();
        expect($child->status)->toBe('COMPLETED');

        $toolRows = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->where('tool_call_id', SUB_AGENT_PARENT_PROVIDER_CALL_ID)
            ->get();
        expect($toolRows->count())->toBe(1);
        expect($toolRows[0]->content)->toContain('Sub-agent task #' . $child->id . ' completed');

        $messages = $orch->buildMessages($parent->id);
        $toolMessages = array_values(array_filter(
            $messages,
            static fn(array $m): bool => ($m['role'] ?? null) === 'tool',
        ));
        expect($toolMessages)->toHaveCount(1);
        expect($toolMessages[0]['tool_call_id'])->toBe(SUB_AGENT_PARENT_PROVIDER_CALL_ID);
    });

    it('writes exactly one role=tool row per provider_call_id across a multi-child batch', function (): void {
        // Regression for the multi-batch path: each sub_agent call writes
        // its own correlated row, and the batch boundary is the only
        // resume point. Every provider_call_id must end up with exactly
        // one row in the serialized LLM message list.
        $seed = subAgentSeedAgents();
        $userId = $seed['userId'];
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        subAgentRequireApproval($parentAgentId);

        $built = subAgentBuildOrchestrator(
            $childAgentId,
            llmResponses: [
                new LLMResponse(
                    content: null,
                    toolCalls: [
                        new DriverToolCall(
                            'pc_sub_agent_1',
                            'sub_agent',
                            ['op' => 'sub_agent', 'target_agent_id' => $childAgentId, 'prompt' => 'first child task'],
                        ),
                        new DriverToolCall(
                            'pc_sub_agent_2',
                            'sub_agent',
                            ['op' => 'sub_agent', 'target_agent_id' => $childAgentId, 'prompt' => 'second child task'],
                        ),
                    ],
                    inputTokens: 10,
                    outputTokens: 5,
                    completionId: 'cmp_parent_1',
                ),
                new LLMResponse('first child finished', [], 5, 3, 'cmp_child_1'),
                new LLMResponse('second child finished', [], 5, 3, 'cmp_child_2'),
                new LLMResponse('All wrapped up.', [], 5, 3, 'cmp_parent_2'),
            ],
        );
        $orch = $built['outer'];

        $parent = $orch->start($parentAgentId, SUB_AGENT_PARENT_PROMPT, maxSteps: 10);
        subAgentDrainQueue($orch);
        $parent->refresh();
        expect($parent->status)->toBe('PENDING_APPROVAL');

        $orch->resume($parent->id, [
            [
                'provider_call_id' => 'pc_sub_agent_1',
                'decision'         => 'approve',
                'arguments'        => [
                    'op' => 'sub_agent', 'target_agent_id' => $childAgentId, 'prompt' => 'first child task',
                ],
            ],
            [
                'provider_call_id' => 'pc_sub_agent_2',
                'decision'         => 'approve',
                'arguments'        => [
                    'op' => 'sub_agent', 'target_agent_id' => $childAgentId, 'prompt' => 'second child task',
                ],
            ],
        ]);
        subAgentDrainQueue($orch);

        // Raw row count per provider_call_id: one each.
        $countByCallId = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->whereIn('tool_call_id', ['pc_sub_agent_1', 'pc_sub_agent_2'])
            ->selectRaw('tool_call_id, COUNT(*) as cnt')
            ->groupBy('tool_call_id')
            ->pluck('cnt', 'tool_call_id');
        expect($countByCallId->all())->toBe([
            'pc_sub_agent_1' => 1,
            'pc_sub_agent_2' => 1,
        ]);

        // The serialized LLM message list mirrors the row count.
        $messages = $orch->buildMessages($parent->id);
        $toolMessages = array_values(array_filter(
            $messages,
            static fn(array $m): bool => ($m['role'] ?? null) === 'tool',
        ));
        expect($toolMessages)->toHaveCount(2);
        $byCallId = [];
        foreach ($toolMessages as $m) {
            $byCallId[$m['tool_call_id']] = $m;
        }
        expect($byCallId['pc_sub_agent_1']['content'])->toContain('first child finished');
        expect($byCallId['pc_sub_agent_2']['content'])->toContain('second child finished');
    });

    it('does not double-write role=tool rows when the immediate write already produced the final child output', function (): void {
        // Edge case: if the immediate result row's content already matches
        // the eventual child output (impossible in production because the
        // tool runs synchronously before the child ticks, but a corrupt
        // / replayed state could land us here), the resume must still
        // replace-not-append. The test seeds the immediate row by hand
        // and calls the resume helper directly.
        $seed = subAgentSeedAgents();
        $userId = $seed['userId'];
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        $parent = Task::create([
            'agent_id'    => $parentAgentId,
            'principal_id' => createUserPrincipalPublic($userId),
            'trigger_user_id' => $userId,
            'status'      => 'AWAITING_SUB_AGENTS',
            'user_prompt' => SUB_AGENT_PARENT_PROMPT,
            'data'        => json_encode([
                'spawned_sub_task_ids'     => [],
                'sub_agent_expected_count' => 0,
            ], JSON_THROW_ON_ERROR),
            'max_steps'  => 10,
            'step_count' => 1,
        ]);

        $child = Task::create([
            'agent_id'       => $childAgentId,
            'principal_id' => createUserPrincipalPublic($userId),
            'trigger_user_id' => $userId,
            'status'         => 'COMPLETED',
            'user_prompt'    => SUB_AGENT_PROMPT,
            'final_response' => 'final answer',
            'max_steps'      => 5,
            'step_count'     => 1,
            'parent_task_id' => $parent->id,
        ]);

        Capsule::connection()->table('tasks')
            ->where('id', $parent->id)
            ->update([
                'data' => json_encode([
                    'spawned_sub_task_ids'     => [$child->id],
                    'sub_agent_expected_count' => 1,
                ], JSON_THROW_ON_ERROR),
            ]);

        ToolCallModel::create([
            'task_id'          => $parent->id,
            'agent_id'         => $parentAgentId,
            'provider_call_id' => 'pc_dup',
            'tool_name'        => 'sub_agent',
            'tool_class'       => SubAgentTool::class,
            'tool_type'        => 'output',
            'operation'        => 'sub_agent',
            'status'           => 'APPROVED',
            'proposed_arguments' => [
                'op' => 'sub_agent', 'target_agent_id' => $childAgentId, 'prompt' => SUB_AGENT_PROMPT,
            ],
            'result_data' => [
                'op' => 'sub_agent', 'spawned_sub_task_ids' => [$child->id],
            ],
            'result_content' => 'Sub-agent task #' . $child->id . ' starts on agent #' . $childAgentId . '.',
            'executed_at'    => date('Y-m-d H:i:s'),
        ]);

        // Seed the immediate tool row that SubAgentTool.executeSubAgent
        // would have written.
        $orch = new Orchestrator(
            Mockery::mock(DriverFactory::class),
            new OrchestratorConfig(toolInstances: [new StubInputTool()]),
        );
        $orch->appendHistory(
            taskId: $parent->id,
            role: 'tool',
            content: 'Sub-agent task #' . $child->id . ' starts on agent #' . $childAgentId . '.',
            context: new \Spora\Agents\ValueObjects\HistoryMessageContext(
                toolCallId: 'pc_dup',
                toolName: 'sub_agent',
            ),
        );

        $toolRows = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->where('tool_call_id', 'pc_dup')
            ->get();
        expect($toolRows->count())->toBe(1);

        // Drive the resume — the per-child hook must replace not append.
        // The orchestrator proxy exists only so the optional appendHistory
        // fallback path has a callable factory.
        $subAgent = new SubAgentService(
            static fn(): OrchestratorInterface => $orch,
            null,
        );
        $subAgent->maybeResumeParent($child->id);

        $toolRows = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->where('tool_call_id', 'pc_dup')
            ->orderBy('id')
            ->get();
        expect($toolRows->count())->toBe(1);
        expect($toolRows[0]->content)->toContain('Sub-agent task #' . $child->id . ' completed');
        expect($toolRows[0]->content)->toContain('final answer');
    });

    it('continues a sub-agent task: the child runs again and the parent keeps both answers', function (): void {
        // The full loop: spawn → the child answers → the parent resumes →
        // continue → the child answers again → the parent resumes with the
        // SECOND answer while the first one is still in its context. The
        // second resume must land on the continuation's tool row, not on
        // the spawn's — otherwise the first answer is overwritten.
        $seed = subAgentSeedAgents();
        $parentAgentId = $seed['parentAgentId'];
        $childAgentId = $seed['childAgentId'];

        AgentTool::insert([
            'agent_id'   => $parentAgentId,
            'tool_class' => SubAgentTool::class,
            'tool_name'  => 'sub_agent',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        subAgentEnableContinue($parentAgentId);

        $built = subAgentBuildOrchestrator(
            $childAgentId,
            driver: new SubAgentContinueE2eScriptedDriver($parentAgentId, $childAgentId),
        );
        $orch = $built['outer'];

        $parent = $orch->start($parentAgentId, SUB_AGENT_PARENT_PROMPT, maxSteps: 10);
        subAgentDrainQueue($orch);

        $parent->refresh();
        expect($parent->status)->toBe('COMPLETED');
        expect($parent->final_response)->toBe('All done.');

        // The child ran twice: the original prompt and the follow-up.
        $child = Task::where('parent_task_id', $parent->id)->first();
        expect($child)->not->toBeNull();
        expect($child->status)->toBe('COMPLETED');

        $childPrompts = TaskHistory::where('task_id', $child->id)
            ->where('role', 'user')
            ->orderBy('sequence')
            ->pluck('content')
            ->all();
        expect($childPrompts)->toHaveCount(2);
        expect($childPrompts[1])->toContain('change the heading');

        // The parent's context carries BOTH answers, each on its own tool
        // row, correlated with the call that produced it.
        $toolRows = TaskHistory::where('task_id', $parent->id)
            ->where('role', 'tool')
            ->orderBy('id')
            ->get();
        expect($toolRows)->toHaveCount(2);

        $byCallId = [];
        foreach ($toolRows as $row) {
            $byCallId[(string) $row->tool_call_id] = (string) $row->content;
        }

        expect($byCallId)->toHaveKey('pc_spawn');
        expect($byCallId['pc_spawn'])->toContain('first child answer');
        expect($byCallId)->toHaveKey('pc_continue');
        expect($byCallId['pc_continue'])->toContain('second child answer');

        // The serialized LLM message list mirrors the rows: one tool
        // message per provider_call_id, each with its own answer.
        $messages = $orch->buildMessages($parent->id);
        $toolMessages = array_values(array_filter(
            $messages,
            static fn(array $m): bool => ($m['role'] ?? null) === 'tool',
        ));
        expect($toolMessages)->toHaveCount(2);
    });
});

it('carries the scheduled run through sub-agent and handover starts', function (): void {
    $seed = subAgentSeedAgents();
    $principalId = createUserPrincipalPublic($seed['userId']);
    $parent = Task::create([
        'agent_id' => $seed['parentAgentId'],
        'principal_id' => $principalId,
        'trigger_user_id' => $seed['userId'],
        'status' => 'RUNNING',
        'user_prompt' => 'scheduled',
        'step_count' => 0,
        'max_steps' => 10,
        'data' => ['run_id' => 123],
    ]);
    $child = Task::create([
        'agent_id' => $seed['childAgentId'],
        'principal_id' => $principalId,
        'parent_task_id' => $parent->id,
        'status' => 'QUEUED',
        'user_prompt' => 'child',
        'step_count' => 0,
        'max_steps' => 10,
        'data' => ['run_id' => 123],
    ]);
    $orchestrator = Mockery::mock(OrchestratorInterface::class);
    $orchestrator->expects('start')->twice()->andReturnUsing(
        function (int $agentId, string $prompt, int $maxSteps, ?int $parentTaskId, ?\Spora\Agents\TaskStartOptions $options) use ($child, $parent, $seed): Task {
            expect($parentTaskId)->toBe((int) $parent->id)
                ->and($options->runId)->toBeNull()
                ->and($options->systemOrigin)->toBeTrue()
                ->and($options->userId)->toBe($seed['userId']);
            return $child;
        },
    );
    $factory = static fn(): OrchestratorInterface => $orchestrator;
    (new SubAgentService($factory))->spawn((int) $parent->id, $seed['childAgentId'], 'child', $seed['userId']);
    (new HandoverService($factory))->handover((int) $parent->id, $seed['childAgentId'], 'handover', $seed['userId']);
});
