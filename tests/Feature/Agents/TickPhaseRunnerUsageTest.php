<?php

declare(strict_types=1);

namespace Tests\Feature\Agents;

use Illuminate\Database\Capsule\Manager as Capsule;
use Mockery;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Spora\Agents\ConversationCompactor;
use Spora\Agents\MessageHistoryBuilder;
use Spora\Agents\Orchestrator;
use Spora\Agents\OrchestratorConfig;
use Spora\Agents\TickPhaseRunner;
use Spora\Agents\ValueObjects\ActiveCompactions;
use Spora\Drivers\AnthropicCompatibleDriver;
use Spora\Drivers\DriverFactory;
use Spora\Drivers\ValueObjects\ContentBlock;
use Spora\Drivers\ValueObjects\LLMResponse;
use Spora\Drivers\ValueObjects\ToolCall as DriverToolCall;
use Spora\Drivers\ValueObjects\Usage;
use Spora\Models\Agent;
use Spora\Models\Task;
use Spora\Models\TaskHistory;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * Verifies that the LLM response (contentBlocks + Usage) flows from the
 * driver through TickPhaseRunner into the task_history.content_blocks
 * column and the usage table via the real Orchestrator transaction.
 *
 * Reasoning lives only inside the structured `content_blocks[]` of
 * `type === "thinking"` — the legacy `displayReasoning`/`reasoning`
 * round-trip was removed when the tag-extractor path was dropped.
 */
test('TickPhaseRunner persists contentBlocks and Usage into the DB', function (): void {
    $auth = bootAuthLayer();
    $userId = $auth->register('usage@example.com', 'Password1!', 'UsageUser');
    simulateLoggedInSession($userId, 'usage@example.com');

    $agent = Agent::create([
        'principal_id' => $this->createUserPrincipal($userId),
        'name' => 'UsageAgent',
        'max_steps' => 5,
        'is_active' => true,
    ]);
    $task = Task::create([
        'principal_id' => createUserPrincipalPublic($userId),
        'trigger_user_id' => $userId,
        'agent_id' => $agent->id,
        'status' => 'RUNNING',
        'user_prompt' => 'hi',
        'max_steps' => 5,
    ]);

    $usage = new Usage(
        inputTokens: 7,
        outputTokens: 11,
        cachedTokens: 4,
        provider: 'openai',
    );
    $blocks = [
        ContentBlock::thinking('plan', 'sig-1'),
        ContentBlock::text('Done.'),
    ];
    $response = new LLMResponse(
        content: 'Done.',
        toolCalls: [],
        inputTokens: 7,
        outputTokens: 11,
        completionId: 'cmp_1',
        contentBlocks: $blocks,
        usage: $usage,
    );

    $driver = new AnthropicCompatibleDriver(
        apiKey: 'k',
        model: 'claude-3-5-sonnet-20241022',
        baseUrl: 'https://api.anthropic.com',
        httpClient: new MockHttpClient(),
        logger: new NullLogger(),
    );

    $driverFactory = Mockery::mock(DriverFactory::class);
    $driverFactory->allows('makeFromAgentWithConfig')->andReturn([$driver, (new \Spora\Models\LLMDriverConfiguration())->forceFill(['id' => 42])]);

    $orchestrator = new Orchestrator(
        $driverFactory,
        new OrchestratorConfig(logger: new NullLogger()),
    );

    $runner = new TickPhaseRunner(
        orchestrator: $orchestrator,
        driverFactory: $driverFactory,
        toolInstances: [],
        logger: new NullLogger(),
    );

    $reflect = new ReflectionMethod($runner, 'recordAssistantToolCallBatch');
    $reflect->invoke($runner, $task, $response);

    $row = TaskHistory::where('task_id', $task->id)->orderByDesc('sequence')->first();
    expect($row)->not->toBeNull();
    expect($row->content_blocks)->toBeArray();
    expect($row->content_blocks)->toHaveCount(2);
    expect($row->content_blocks[0])->toMatchArray(['type' => 'thinking', 'text' => 'plan', 'signature' => 'sig-1']);
    expect($row->content_blocks[1])->toMatchArray(['type' => 'text', 'text' => 'Done.']);

    $persistedUsage = Capsule::table('usage')->where('task_history_id', $row->id)->first();
    expect($persistedUsage)->not->toBeNull();
    expect((int) $persistedUsage->input_tokens)->toBe(7);
    expect((int) $persistedUsage->output_tokens)->toBe(11);
    expect((int) $persistedUsage->cached_tokens)->toBe(4);
    expect($persistedUsage->provider)->toBe('openai');
});

test('Orchestrator::appendHistory persists a plain assistant message without a reasoning column', function (): void {
    $auth = bootAuthLayer();
    $userId = $auth->register('nores@example.com', 'Password1!', 'NoResUser');
    simulateLoggedInSession($userId, 'nores@example.com');

    $agent = Agent::create([
        'principal_id' => $this->createUserPrincipal($userId),
        'name' => 'NoResAgent',
        'max_steps' => 5,
        'is_active' => true,
    ]);
    $task = Task::create([
        'principal_id' => createUserPrincipalPublic($userId),
        'trigger_user_id' => $userId,
        'agent_id' => $agent->id,
        'status' => 'RUNNING',
        'user_prompt' => 'hi',
        'max_steps' => 5,
    ]);

    $driverFactory = Mockery::mock(DriverFactory::class);
    $orchestrator = new Orchestrator(
        $driverFactory,
        new OrchestratorConfig(logger: new NullLogger()),
    );

    // The legacy `reasoning` column was dropped from `task_history` —
    // appendHistory persists only `content` and any structured
    // `content_blocks[]` provided by the caller. No `reasoning` key
    // exists on either the model or the wire payload.
    $orchestrator->appendHistory(
        taskId: $task->id,
        role: 'assistant',
        content: 'Just a plain answer.',
    );

    $row = TaskHistory::where('task_id', $task->id)->orderByDesc('sequence')->first();
    expect($row)->not->toBeNull();
    expect($row->content)->toBe('Just a plain answer.');
    expect($row->content_blocks)->toBeNull();
});

/**
 * @return array{0: Task, 1: TickPhaseRunner}
 */
function makeTickToolCallTask(string $label): array
{
    $auth = bootAuthLayer();
    $email = $label . '@example.com';
    $userId = $auth->register($email, 'Password1!', 'TickUser');
    simulateLoggedInSession($userId, $email);
    $principalId = createUserPrincipalPublic($userId);

    $agent = Agent::create([
        'principal_id' => $principalId,
        'name' => 'TickAgent-' . $label,
        'max_steps' => 5,
        'is_active' => true,
    ]);
    $task = Task::create([
        'principal_id' => $principalId,
        'trigger_user_id' => $userId,
        'agent_id' => $agent->id,
        'status' => 'RUNNING',
        'user_prompt' => 'hi',
        'max_steps' => 5,
    ]);

    $driverFactory = Mockery::mock(DriverFactory::class);
    $orchestrator = new Orchestrator(
        $driverFactory,
        new OrchestratorConfig(logger: new NullLogger()),
    );
    $runner = new TickPhaseRunner(
        orchestrator: $orchestrator,
        driverFactory: $driverFactory,
        toolInstances: [],
        logger: new NullLogger(),
    );

    return [$task, $runner];
}

/**
 * @param  list<ContentBlock>   $blocks
 * @param  list<DriverToolCall> $toolCalls
 */
function recordTickToolCallBatch(TickPhaseRunner $runner, Task $task, ?string $content, array $blocks, array $toolCalls): TaskHistory
{
    $response = new LLMResponse(
        content: $content,
        toolCalls: $toolCalls,
        inputTokens: 7,
        outputTokens: 11,
        completionId: 'cmp_tick',
        contentBlocks: $blocks,
        usage: new Usage(inputTokens: 7, outputTokens: 11, provider: 'openai'),
    );

    (new ReflectionMethod($runner, 'recordAssistantToolCallBatch'))->invoke($runner, $task, $response);

    $row = TaskHistory::where('task_id', $task->id)->orderByDesc('sequence')->first();
    expect($row)->not->toBeNull();

    return $row;
}

function tickReadUrlCall(): DriverToolCall
{
    return new DriverToolCall(
        providerCallId: 'call_1',
        toolName: 'read_url',
        arguments: ['url' => 'https://example.test'],
    );
}

test('persists assistant text alongside tool calls', function (): void {
    [$task, $runner] = makeTickToolCallTask('tick-text');

    $row = recordTickToolCallBatch(
        $runner,
        $task,
        'Hallo Lena, ich prüfe das kurz.',
        [ContentBlock::thinking('plan', 'sig-1'), ContentBlock::text('Hallo Lena, ich prüfe das kurz.')],
        [tickReadUrlCall()],
    );

    expect($row->content)->toBe('Hallo Lena, ich prüfe das kurz.')
        ->and($row->content_blocks)->toBeArray()->toHaveCount(2)
        ->and($row->content_blocks[0])->toMatchArray(['type' => 'thinking', 'text' => 'plan'])
        ->and($row->content_blocks[1])->toMatchArray(['type' => 'text', 'text' => 'Hallo Lena, ich prüfe das kurz.'])
        ->and($row->tool_call_payload)->not->toBeNull()
        ->and($row->tool_call_payload)->toContain('call_1');
});

test('persists null content for a tool-call-only turn', function (): void {
    [$task, $runner] = makeTickToolCallTask('tick-tool-only');

    $row = recordTickToolCallBatch($runner, $task, null, [], [tickReadUrlCall()]);

    expect($row->content)->toBeNull()
        ->and($row->tool_call_payload)->not->toBeNull();
});

test('persists reasoning without promoting it to content on a tool-call turn', function (): void {
    [$task, $runner] = makeTickToolCallTask('tick-reasoning');

    $row = recordTickToolCallBatch(
        $runner,
        $task,
        null,
        [ContentBlock::thinking('secret plan', 'sig-1')],
        [tickReadUrlCall()],
    );

    expect($row->content)->toBeNull()
        ->and($row->content_blocks[0])->toMatchArray(['type' => 'thinking', 'text' => 'secret plan']);
});

test('normalises blank content to null on a tool-call turn', function (): void {
    [$task, $runner] = makeTickToolCallTask('tick-blank');

    $empty = recordTickToolCallBatch($runner, $task, '', [], [tickReadUrlCall()]);
    $blank = recordTickToolCallBatch($runner, $task, "  \n ", [], [tickReadUrlCall()]);

    expect($empty->content)->toBeNull()
        ->and($blank->content)->toBeNull();
});

test('scrubs invalid UTF-8 out of persisted assistant text on a tool-call turn', function (): void {
    [$task, $runner] = makeTickToolCallTask('tick-utf8');

    $row = recordTickToolCallBatch(
        $runner,
        $task,
        "Hallo \xFF\xFE Lena",
        [ContentBlock::text('Hallo Lena')],
        [tickReadUrlCall()],
    );

    expect($row->content)->not->toBeNull()
        ->and(mb_check_encoding((string) $row->content, 'UTF-8'))->toBeTrue()
        ->and($row->content)->toContain('Hallo')
        ->and($row->content)->toContain('Lena')
        ->and($row->content)->not->toContain("\xFF");
});

test('scrubs data URLs out of persisted assistant text on a tool-call turn', function (): void {
    [$task, $runner] = makeTickToolCallTask('tick-dataurl');

    $row = recordTickToolCallBatch(
        $runner,
        $task,
        'Bild: data:image/png;base64,iVBORw0KGgo= Ende',
        [ContentBlock::text('Bild')],
        [tickReadUrlCall()],
    );

    expect($row->content)->toContain('[data-omitted]')
        ->and($row->content)->not->toContain('data:image/png;base64');
});

test('scrubs unsigned block text on a persisted tool-call row and preserves signed thinking byte-identical', function (): void {
    [$task, $runner] = makeTickToolCallTask('tick-block-scrub');

    // Scrub coverage stays on unsigned blocks (signature ''); the signed
    // thinking block must persist text+signature byte-identical or
    // Anthropic replay would send modified text with the original
    // signature. Its text is valid UTF-8 here because content_blocks is
    // a JSON column; invalid-UTF-8 preservation is pinned in
    // HistoryRowWriterTest::buildRow.
    $signedText = 'Plan Bild: data:image/png;base64,iVBORw0KGgo= Ende';

    $row = recordTickToolCallBatch(
        $runner,
        $task,
        'Hallo Lena',
        [
            ContentBlock::thinking("Plan \xFF\xFE Bild: data:image/png;base64,iVBORw0KGgo= Ende", ''),
            ContentBlock::thinking($signedText, 'sig-1'),
            ContentBlock::text("Hallo \xFF Lena data:image/png;base64,iVBORw0KGgo= Ende"),
            ContentBlock::toolUse('call_1', 'read_url', ['url' => 'https://example.test']),
        ],
        [tickReadUrlCall()],
    );

    expect($row->content_blocks)->toBeArray()->toHaveCount(4)
        ->and($row->content_blocks[0]['type'])->toBe('thinking')
        ->and($row->content_blocks[0]['signature'])->toBe('')
        ->and(mb_check_encoding((string) $row->content_blocks[0]['text'], 'UTF-8'))->toBeTrue()
        ->and($row->content_blocks[0]['text'])->toContain('Plan')
        ->and($row->content_blocks[0]['text'])->toContain('[data-omitted]')
        ->and($row->content_blocks[0]['text'])->not->toContain('data:image/png;base64')
        ->and($row->content_blocks[0]['text'])->not->toContain("\xFF")
        ->and($row->content_blocks[1]['type'])->toBe('thinking')
        ->and($row->content_blocks[1]['signature'])->toBe('sig-1')
        ->and($row->content_blocks[1]['text'])->toBe($signedText)
        ->and($row->content_blocks[2]['type'])->toBe('text')
        ->and(mb_check_encoding((string) $row->content_blocks[2]['text'], 'UTF-8'))->toBeTrue()
        ->and($row->content_blocks[2]['text'])->toContain('[data-omitted]')
        ->and($row->content_blocks[2]['text'])->not->toContain('data:image/png;base64')
        ->and($row->content_blocks[3])->toMatchArray([
            'type' => 'tool_use',
            'text' => null,
            'toolUseId' => 'call_1',
            'toolName' => 'read_url',
            'toolInput' => ['url' => 'https://example.test'],
        ]);
});

test('round-trips a tool-call row with text through MessageHistoryBuilder without pairing faults', function (): void {
    [$task, $runner] = makeTickToolCallTask('tick-roundtrip');

    $row = recordTickToolCallBatch(
        $runner,
        $task,
        'Hallo Lena, ich prüfe das kurz.',
        [ContentBlock::thinking('plan', 'sig-1'), ContentBlock::text('Hallo Lena, ich prüfe das kurz.')],
        [tickReadUrlCall()],
    );
    TaskHistory::create([
        'task_id' => $task->id,
        'sequence' => (int) $row->sequence + 1,
        'role' => 'tool',
        'content' => 'Fetched.',
        'tool_call_id' => 'call_1',
        'tool_name' => 'read_url',
    ]);

    $messages = (new MessageHistoryBuilder())->build($task->id);
    $assistant = null;
    foreach ($messages as $message) {
        if (($message['role'] ?? null) === 'assistant') {
            $assistant = $message;
            break;
        }
    }

    expect($assistant)->not->toBeNull()
        ->and($assistant['content'])->toBeArray()
        ->and($assistant['content'][1]['text'] ?? null)->toBe('Hallo Lena, ich prüfe das kurz.')
        ->and($assistant['tool_calls'][0]['id'] ?? null)->toBe('call_1')
        ->and(toolCallPairingFaults($messages))->toBe([]);
});

test('tool-call text enters the compactor summarizer input', function (): void {
    [$task, $runner] = makeTickToolCallTask('tick-compaction');

    $row = recordTickToolCallBatch(
        $runner,
        $task,
        'Hallo Lena, ich prüfe das kurz.',
        [ContentBlock::text('Hallo Lena, ich prüfe das kurz.')],
        [tickReadUrlCall()],
    );

    // summarizerInput() skips rows whose content is ''/null, so a persisted
    // text row must surface here as an assistant message.
    $compactor = new ConversationCompactor(Mockery::mock(DriverFactory::class));
    $input = (new ReflectionMethod($compactor, 'summarizerInput'))->invoke(
        $compactor,
        ActiveCompactions::find(collect([$row])),
        collect([$row]),
    );

    expect($input)->toContain(['role' => 'assistant', 'content' => 'Hallo Lena, ich prüfe das kurz.']);
});
