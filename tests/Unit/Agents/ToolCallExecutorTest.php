<?php

declare(strict_types=1);

use Spora\Agents\Orchestrator;
use Spora\Agents\OrchestratorConfig;
use Spora\Agents\ToolCallDisposition;
use Spora\Agents\ToolCallExecutor;
use Spora\Drivers\DriverFactory;
use Spora\Drivers\ValueObjects\ToolCall as DriverToolCall;
use Spora\Models\Agent;
use Spora\Models\AgentTool;
use Spora\Models\AgentToolOperationOverride;
use Spora\Models\LLMDriverConfiguration;
use Spora\Models\Task;
use Spora\Models\TaskHistory;
use Spora\Models\ToolCall as ToolCallModel;
use Spora\Tools\Attributes\Tool;
use Spora\Tools\TimeTool;
use Spora\Tools\Traits\HasOperations;
use Tests\Fixtures\StubInputTool;
use Tests\Fixtures\StubOutputTool;
use Tests\Fixtures\StubOutputToolWithSchema;
use Tests\Fixtures\ThrowingTool;

defined('TEST_PASSWORD') || define('TEST_PASSWORD', 'Password1!');

/**
 * Create an Orchestrator that hosts a ToolCallExecutor. The DriverFactory is not
 * exercised by these tests because they invoke the executor directly.
 */
function makeExecutorHost(array $toolInstances = []): Orchestrator
{
    $factory = Mockery::mock(DriverFactory::class);

    return new Orchestrator(
        $factory,
        new OrchestratorConfig(toolInstances: $toolInstances),
    );
}

/**
 * Build an agent + task pair ready for executor tests.
 *
 * @return array{0: int, 1: Task}
 */
function seedAgentAndTask(array $toolInstances = []): array
{
    $authService = bootAuthLayer();
    $userId      = $authService->register('exec@example.com', TEST_PASSWORD, 'Exec');

    $config = LLMDriverConfiguration::create([
        'principal_id' => null,
        'name'              => 'Executor Test Config',
        'driver_class'      => Spora\Drivers\OpenAICompatibleDriver::class,
        'settings'          => json_encode(['api_key' => 'test']),
        'is_global'         => true,
        'is_default'        => true,
        'context_window'    => 128000,
        'max_tokens_output' => 4096,
    ]);

    $agent = Agent::create([
        'principal_id' => createUserPrincipalPublic($userId),
        'name'                 => 'Executor Test Agent',
        'llm_driver_config_id' => $config->id,
        'max_steps'            => 10,
        'is_active'            => true,
    ]);

    foreach ($toolInstances as $instance) {
        AgentTool::insert([
            'agent_id'   => $agent->id,
            'tool_class' => get_class($instance),
            'tool_name'  => 'test_tool',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    $task = Task::create([
        'agent_id'    => $agent->id,
        'principal_id' => createUserPrincipalPublic($userId),
        'trigger_user_id' => $userId,
        'status'      => 'RUNNING',
        'user_prompt' => 'executor test',
        'step_count'  => 0,
        'max_steps'   => 10,
    ]);

    return [$agent->id, $task];
}

// ---------------------------------------------------------------------------
// Happy path
// ---------------------------------------------------------------------------

it('executor returns Executed for an auto-approved input tool and records the result', function (): void {
    [$agentId, $task] = seedAgentAndTask([new StubInputTool()]);
    $agent = Agent::find($agentId);

    $orch = makeExecutorHost([new StubInputTool()]);
    $executor = new ToolCallExecutor($orch);

    $toolCall = new DriverToolCall('call_exec', 'stub_input', []);
    $disposition = $executor->executeOrQueue($toolCall, $agent, $task);

    expect($disposition)->toBe(ToolCallDisposition::Executed);

    $record = ToolCallModel::where('task_id', $task->id)->first();
    expect($record)->not->toBeNull()
        ->and($record->status)->toBe('APPROVED')
        ->and($record->tool_type)->toBe('input')
        ->and($record->result_content)->toBe('input_result');

    $history = TaskHistory::where('task_id', $task->id)
        ->where('role', 'tool')
        ->where('tool_call_id', 'call_exec')
        ->first();
    expect($history)->not->toBeNull()
        ->and($history->content)->toBe('input_result');
})->afterEach(fn() => Spora\Core\Database::resetBootState());

// ---------------------------------------------------------------------------
// Awaiting approval
// ---------------------------------------------------------------------------

it('executor returns AwaitingApproval for an output tool and leaves the record PENDING_APPROVAL', function (): void {
    [$agentId, $task] = seedAgentAndTask([new StubOutputTool()]);
    $agent = Agent::find($agentId);

    $orch = makeExecutorHost([new StubOutputTool()]);
    $executor = new ToolCallExecutor($orch);

    $toolCall = new DriverToolCall('call_out', 'stub_output', ['key' => 'val']);
    $disposition = $executor->executeOrQueue($toolCall, $agent, $task);

    expect($disposition)->toBe(ToolCallDisposition::AwaitingApproval);

    $record = ToolCallModel::where('task_id', $task->id)->first();
    expect($record)->not->toBeNull()
        ->and($record->status)->toBe('PENDING_APPROVAL')
        ->and($record->tool_type)->toBe('output')
        ->and($record->result_content)->toBeNull()
        ->and($record->executed_at)->toBeNull();
})->afterEach(fn() => Spora\Core\Database::resetBootState());

// ---------------------------------------------------------------------------
// Validation failure
// ---------------------------------------------------------------------------

it('executor returns ValidationFailed and records the validation error atomically', function (): void {
    [$agentId, $task] = seedAgentAndTask([new StubOutputToolWithSchema()]);
    $agent = Agent::find($agentId);

    $orch = makeExecutorHost([new StubOutputToolWithSchema()]);
    $executor = new ToolCallExecutor($orch);

    // Missing required 'recipient' field triggers SchemaValidator.
    $toolCall = new DriverToolCall('call_val_fail', 'stub_output_with_schema', []);
    $disposition = $executor->executeOrQueue($toolCall, $agent, $task);

    expect($disposition)->toBe(ToolCallDisposition::ValidationFailed);

    $record = ToolCallModel::where('task_id', $task->id)->first();
    expect($record)->not->toBeNull()
        ->and($record->status)->toBe('APPROVED')
        ->and($record->result_content)->toContain('Validation Error');

    $history = TaskHistory::where('task_id', $task->id)
        ->where('role', 'tool')
        ->where('tool_call_id', 'call_val_fail')
        ->first();
    expect($history)->not->toBeNull()
        ->and($history->content)->toContain('Validation Error');
})->afterEach(fn() => Spora\Core\Database::resetBootState());

// ---------------------------------------------------------------------------
// Disabled operation (HasOperations)
// ---------------------------------------------------------------------------

it('executor returns OperationDisabled and writes a DISABLED record when the operation is disabled for the agent', function (): void {
    [$agentId, $task] = seedAgentAndTask([new StubInputTool()]);
    $agent = Agent::find($agentId);

    AgentToolOperationOverride::create([
        'agent_id'                  => $agentId,
        'tool_class'                => StubInputTool::class,
        'operation'                 => 'default',
        'enabled'                   => 0,
        'default_requires_approval' => null,
    ]);

    $orch = makeExecutorHost([new StubInputTool()]);
    $executor = new ToolCallExecutor($orch);

    $toolCall = new DriverToolCall('call_disabled', 'stub_input', ['action' => 'default']);
    $disposition = $executor->executeOrQueue($toolCall, $agent, $task);

    expect($disposition)->toBe(ToolCallDisposition::OperationDisabled);

    $record = ToolCallModel::where('task_id', $task->id)->first();
    expect($record)->not->toBeNull()
        ->and($record->status)->toBe('DISABLED')
        ->and($record->tool_type)->toBe('operation');

    $history = TaskHistory::where('task_id', $task->id)
        ->where('role', 'tool')
        ->where('tool_call_id', 'call_disabled')
        ->first();
    expect($history)->not->toBeNull()
        ->and($history->content)->toContain('disabled');
})->afterEach(fn() => Spora\Core\Database::resetBootState());

// ---------------------------------------------------------------------------
// safeExecute catches throwables
// ---------------------------------------------------------------------------

it('executor still returns Executed when the tool throws — safeExecute converts it to a failed ToolResult', function (): void {
    [$agentId, $task] = seedAgentAndTask([new ThrowingTool()]);
    $agent = Agent::find($agentId);

    $orch = makeExecutorHost([new ThrowingTool()]);
    $executor = new ToolCallExecutor($orch);

    $toolCall = new DriverToolCall('call_throw', 'throwing_tool', []);
    $disposition = $executor->executeOrQueue($toolCall, $agent, $task);

    expect($disposition)->toBe(ToolCallDisposition::Executed);

    $record = ToolCallModel::where('task_id', $task->id)->first();
    expect($record)->not->toBeNull()
        ->and($record->status)->toBe('APPROVED')
        ->and($record->result_content)->toContain('System Error')
        ->and($record->result_content)->toContain('Community plugin exploded');

    $history = TaskHistory::where('task_id', $task->id)
        ->where('role', 'tool')
        ->where('tool_call_id', 'call_throw')
        ->first();
    expect($history)->not->toBeNull()
        ->and($history->content)->toContain('System Error');
})->afterEach(fn() => Spora\Core\Database::resetBootState());

// ---------------------------------------------------------------------------
// Disabled tool (not enabled for the agent) — executor throws
// ---------------------------------------------------------------------------

it('executor throws when the LLM invokes a tool that is not enabled for the agent', function (): void {
    [$agentId, $task] = seedAgentAndTask(); // no tools enabled
    $agent = Agent::find($agentId);

    $orch = makeExecutorHost([new StubInputTool()]);
    $executor = new ToolCallExecutor($orch);

    $toolCall = new DriverToolCall('call_unauth', 'stub_input', []);

    expect(fn() => $executor->executeOrQueue($toolCall, $agent, $task))
        ->toThrow(RuntimeException::class, 'not enabled');
})->afterEach(fn() => Spora\Core\Database::resetBootState());

// ---------------------------------------------------------------------------
// Per-op `required[]` narrowing at the runtime validator
// ---------------------------------------------------------------------------
//
// Regression: a `time(action: "now")` call used to fail with
// "Validation Error: Required argument 'epoch' is missing" because
// SchemaValidator was reading the unfiltered schema. The fix narrows
// `required[]` against the operation the LLM actually dispatched so
// `epoch` — bound only to `format` — is no longer required for `now`.

it('time(action: "now") without epoch executes without validation failure', function (): void {
    [$agentId, $task] = seedAgentAndTask([new TimeTool()]);
    $agent = Agent::find($agentId);

    $orch = makeExecutorHost([new TimeTool()]);
    $executor = new ToolCallExecutor($orch);

    // No 'epoch' supplied — would fail under the old unfiltered validator.
    $toolCall = new DriverToolCall('call_time_now', 'time', ['action' => 'now']);

    $disposition = $executor->executeOrQueue(
        $toolCall,
        $agent,
        $task,
    );

    expect($disposition)->toBe(ToolCallDisposition::Executed);

    $record = ToolCallModel::where('task_id', $task->id)->first();
    expect($record)->not->toBeNull()
        ->and($record->status)->toBe('APPROVED')
        ->and($record->operation)->toBe('now')
        // Result must be the tool's success content — `doNow()` returns
        // a JSON string with `datetime`, `timezone`, `epoch`. We don't
        // pin the exact timestamp, only that the executor reached the
        // tool (i.e. validation did not block it).
        ->and($record->result_content)->not->toContain('Validation Error');
})->afterEach(fn() => Spora\Core\Database::resetBootState());

it('time(action: "format") without epoch still fails validation (epoch is required for format)', function (): void {
    [$agentId, $task] = seedAgentAndTask([new TimeTool()]);
    $agent = Agent::find($agentId);

    $orch = makeExecutorHost([new TimeTool()]);
    $executor = new ToolCallExecutor($orch);

    // Missing `epoch` for the `format` op is a genuine validation error —
    // the narrowing must NOT drop required params that ARE bound to the
    // dispatched op.
    $toolCall = new DriverToolCall('call_time_format', 'time', ['action' => 'format']);

    $disposition = $executor->executeOrQueue(
        $toolCall,
        $agent,
        $task,
    );

    expect($disposition)->toBe(ToolCallDisposition::ValidationFailed);

    $record = ToolCallModel::where('task_id', $task->id)->first();
    expect($record)->not->toBeNull()
        ->and($record->operation)->toBe('format')
        ->and($record->result_content)->toContain("Required argument 'epoch' is missing");
})->afterEach(fn() => Spora\Core\Database::resetBootState());

// ---------------------------------------------------------------------------
// A missing per-op argument must read like something the model can act on
// ---------------------------------------------------------------------------
//
// The `sub_agent_continue` op takes `task_id` and no `target_agent_id`; the
// `sub_agent` op takes the reverse. A model that mixes them up sends the
// parameter it has context for and omits the one it has to recall. The
// executor rejects the call before it runs and hands the error back to the
// model — so the message has to say what is missing AND which operation wants
// it. "from the approved arguments" was wrong here: nothing was approved.

it('a sub_agent_continue call without task_id tells the model what to add', function (): void {
    $handover = Mockery::mock(Spora\Services\HandoverServiceInterface::class);
    $subAgent = Mockery::mock(Spora\Services\SubAgentServiceInterface::class);
    $subAgent->shouldNotReceive('continueChild');
    $config = Mockery::mock(Spora\Services\ToolConfigServiceInterface::class);
    $tool = new Spora\Tools\SubAgentTool($handover, $subAgent, $config);

    [$agentId, $task] = seedAgentAndTask([$tool]);
    $agent = Agent::find($agentId);

    // `sub_agent_continue` is opt-in; without the override the call would be
    // refused as a disabled operation before validation ever ran.
    AgentToolOperationOverride::create([
        'agent_id'                  => $agentId,
        'tool_class'                => Spora\Tools\SubAgentTool::class,
        'operation'                 => 'sub_agent_continue',
        'enabled'                   => 1,
        'default_requires_approval' => 0,
    ]);

    $orch = makeExecutorHost([$tool]);
    $executor = new ToolCallExecutor($orch);

    // What the model actually sent: the target agent it had context for, and
    // no `task_id` at all.
    $toolCall = new DriverToolCall('call_continue', 'sub_agent', [
        'op'              => 'sub_agent_continue',
        'target_agent_id' => 'Image Agent (#4)',
        'prompt'          => 'change the heading',
    ]);

    $disposition = $executor->executeOrQueue($toolCall, $agent, $task);

    expect($disposition)->toBe(ToolCallDisposition::ValidationFailed);

    $record = ToolCallModel::where('task_id', $task->id)->first();
    expect($record)->not->toBeNull()
        ->and($record->operation)->toBe('sub_agent_continue')
        ->and($record->result_content)->toContain("Required argument 'task_id' is missing.")
        // The operation and its required arguments are named, so the model
        // can re-issue without guessing.
        ->and($record->result_content)->toContain("Operation 'sub_agent_continue' requires: task_id, prompt.")
        // Nothing was approved — the call never reached an operator.
        ->and($record->result_content)->not->toContain('approved arguments');
})->afterEach(fn() => Spora\Core\Database::resetBootState());

// ---------------------------------------------------------------------------
// ask_user_question: recursively nested envelope parks flat options
// ---------------------------------------------------------------------------

it('executor parks a recursively nested questions payload with flat options', function (): void {
    $tool = new Spora\Tools\AskUserQuestionTool();
    [$agentId, $task] = seedAgentAndTask([$tool]);
    $agent = Agent::find($agentId);

    $orch = makeExecutorHost([$tool]);
    $executor = new ToolCallExecutor($orch);

    // Task-877 shape: envelopes nested around the list and around elements.
    // parkQuestionBatch re-unwraps the raw arguments independently of the
    // tool's validation, so a one-level unwrap here would park 1 option
    // under a header the tool validated with 3.
    $toolCall = new DriverToolCall('call_ask_nested', 'ask_user_question', [
        'questions' => ['item' => ['item' => [[
            'question' => 'Pick one',
            'header'   => 'Pick',
            'options'  => ['item' => ['item' => [
                ['label' => 'A', 'description' => 'first'],
                ['item' => [
                    ['label' => 'B', 'description' => 'second'],
                    ['item' => ['label' => 'C', 'description' => 'third']],
                ]],
            ]]],
        ]]]],
    ]);

    $disposition = $executor->executeOrQueue($toolCall, $agent, $task);

    expect($disposition)->toBe(ToolCallDisposition::AwaitingInput);

    $task->refresh();
    expect($task->status)->toBe('AWAITING_INPUT');

    $state = Spora\Agents\ValueObjects\AgentState::fromJson((string) $task->pending_state);
    $options = $state->pendingQuestions[0]->questions[0]->options;

    expect(array_column($options, 'label'))->toBe(['A', 'B', 'C']);
})->afterEach(fn() => Spora\Core\Database::resetBootState());
