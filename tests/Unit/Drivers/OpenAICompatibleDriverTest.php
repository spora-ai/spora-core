<?php

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Spora\Drivers\Exceptions\LLMProviderException;
use Spora\Drivers\Exceptions\LLMRateLimitException;
use Spora\Drivers\Exceptions\LLMRetryableException;
use Spora\Drivers\OpenAICompatibleDriver;
use Spora\Drivers\OpenAIDriverOptions;
use Spora\Drivers\ValueObjects\ContentBlock;
use Spora\Drivers\ValueObjects\LLMRequest;
use Spora\Drivers\ValueObjects\LLMResponse;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Unit\Scheduling\DueWorkCapturingLogger;

// Helpers

function makeOpenAIDriver(MockHttpClient $client): OpenAICompatibleDriver
{
    return new OpenAICompatibleDriver(
        apiKey: 'test-key',
        model: 'gpt-4o',
        baseUrl: 'https://api.openai.com/v1',
        httpClient: $client,
    );
}

function makeOpenAIDriverWithLogger(MockHttpClient $client, LoggerInterface $logger): OpenAICompatibleDriver
{
    return new OpenAICompatibleDriver(
        apiKey: 'test-key',
        model: 'gpt-4o',
        baseUrl: 'https://api.openai.com/v1',
        httpClient: $client,
        logger: $logger,
    );
}

/**
 * Log records at one level with an exact message (the driver also logs
 * request/response debug lines, so level+message filtering is required).
 *
 * @return list<array{level: mixed, message: string, context: array<string, mixed>}>
 */
function openAILogRecords(DueWorkCapturingLogger $logger, string $level, string $message): array
{
    return array_values(array_filter(
        $logger->records,
        static fn(array $record): bool => $record['level'] === $level && $record['message'] === $message,
    ));
}

/**
 * @param array<string, mixed> $payload
 */
function openAIDriverComplete(array $payload, ?LoggerInterface $logger = null): LLMResponse
{
    $client = new MockHttpClient(new MockResponse(json_encode($payload), ['http_code' => 200]));
    $driver = $logger !== null
        ? makeOpenAIDriverWithLogger($client, $logger)
        : makeOpenAIDriver($client);

    return $driver->complete(makeRequest());
}

function openAIToolCallArgumentsResponse(mixed $arguments, ?LoggerInterface $logger = null): LLMResponse
{
    return openAIDriverComplete([
        'id'      => 'chatcmpl-args',
        'choices' => [[
            'finish_reason' => 'tool_calls',
            'message'       => [
                'role'       => 'assistant',
                'content'    => null,
                'tool_calls' => [[
                    'id'       => 'call_1',
                    'type'     => 'function',
                    'function' => ['name' => 'do_thing', 'arguments' => $arguments],
                ]],
            ],
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
    ], $logger);
}

function makeRequest(array $messages = []): LLMRequest
{
    return new LLMRequest(
        systemPrompt: 'You are helpful.',
        messages: $messages,
        tools: [],
    );
}

/**
 * @param list<array<string, mixed>> $tools
 */
function makeToolRequest(array $tools, ?string $effort = null): LLMRequest
{
    return new LLMRequest(
        systemPrompt: 'You are helpful.',
        messages: [['role' => 'user', 'content' => 'hi']],
        tools: $tools,
        effort: $effort,
    );
}

/**
 * @return list<array<string, mixed>>
 */
function openAITestTools(): array
{
    return [[
        'type' => 'function',
        'function' => [
            'name' => 'do_thing',
            'description' => 'Does a thing',
            'parameters' => ['type' => 'object', 'properties' => []],
        ],
    ]];
}

/**
 * Send a request through the driver and return the body that reached
 * the wire.
 *
 * @return array<string, mixed>
 */
function captureOpenAIBody(string $model, LLMRequest $request, array $effortLevels = [], ?bool $supportsEffort = null): array
{
    $captured = [];

    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$captured): MockResponse {
        $captured = json_decode($options['body'], true);

        return new MockResponse(json_encode([
            'id'      => 'cmp',
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'ok']]],
            'usage'   => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]), ['http_code' => 200]);
    });

    (new OpenAICompatibleDriver(
        apiKey: 'test-key',
        model: $model,
        baseUrl: 'https://api.openai.com/v1',
        httpClient: $client,
        options: new OpenAIDriverOptions(
            configuredEffortLevels: $effortLevels,
            supportsEffort: $supportsEffort,
        ),
    ))->complete($request);

    return $captured;
}

// Provider / model metadata

test('getProviderName returns openai_compatible', function (): void {
    $driver = makeOpenAIDriver(new MockHttpClient());
    expect($driver->getProviderName())->toBe('openai_compatible');
});

test('getModelName returns the model passed at construction', function (): void {
    $driver = makeOpenAIDriver(new MockHttpClient());
    expect($driver->getModelName())->toBe('gpt-4o');
});

// Text response path

test('complete returns LLMResponse with text content when finish_reason is stop', function (): void {
    $payload = json_encode([
        'id'      => 'chatcmpl-abc',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => ['role' => 'assistant', 'content' => 'Hello!'],
        ]],
        'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5],
    ]);

    $client = new MockHttpClient(new MockResponse($payload, ['http_code' => 200]));
    $driver = makeOpenAIDriver($client);

    $response = $driver->complete(makeRequest());

    expect($response->content)->toBe('Hello!')
        ->and($response->toolCalls)->toBeEmpty()
        ->and($response->inputTokens)->toBe(20)
        ->and($response->outputTokens)->toBe(5)
        ->and($response->completionId)->toBe('chatcmpl-abc')
        ->and($response->hasToolCalls())->toBeFalse();
});

// Tool call response path

test('complete returns tool calls when finish_reason is tool_calls', function (): void {
    $payload = json_encode([
        'id'      => 'chatcmpl-xyz',
        'choices' => [[
            'finish_reason' => 'tool_calls',
            'message'       => [
                'role'       => 'assistant',
                'content'    => null,
                'tool_calls' => [
                    [
                        'id'       => 'call_001',
                        'type'     => 'function',
                        'function' => [
                            'name'      => 'send_email',
                            'arguments' => '{"to":"user@example.com","subject":"Hi"}',
                        ],
                    ],
                ],
            ],
        ]],
        'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 10],
    ]);

    $client = new MockHttpClient(new MockResponse($payload, ['http_code' => 200]));
    $driver = makeOpenAIDriver($client);

    $response = $driver->complete(makeRequest());

    expect($response->hasToolCalls())->toBeTrue()
        ->and($response->content)->toBeNull()
        ->and($response->toolCalls)->toHaveCount(1);

    $tc = $response->toolCalls[0];
    expect($tc->providerCallId)->toBe('call_001')
        ->and($tc->toolName)->toBe('send_email')
        ->and($tc->arguments)->toBe(['to' => 'user@example.com', 'subject' => 'Hi']);
});

test('complete handles multiple parallel tool calls', function (): void {
    $payload = json_encode([
        'id'      => 'chatcmpl-parallel',
        'choices' => [[
            'finish_reason' => 'tool_calls',
            'message'       => [
                'role'       => 'assistant',
                'content'    => null,
                'tool_calls' => [
                    ['id' => 'call_a', 'type' => 'function', 'function' => ['name' => 'tool_a', 'arguments' => '{}']],
                    ['id' => 'call_b', 'type' => 'function', 'function' => ['name' => 'tool_b', 'arguments' => '{"x":1}']],
                ],
            ],
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
    ]);

    $client = new MockHttpClient(new MockResponse($payload, ['http_code' => 200]));
    $driver = makeOpenAIDriver($client);

    $response = $driver->complete(makeRequest());

    expect($response->toolCalls)->toHaveCount(2)
        ->and($response->toolCalls[0]->providerCallId)->toBe('call_a')
        ->and($response->toolCalls[1]->providerCallId)->toBe('call_b')
        ->and($response->toolCalls[1]->arguments)->toBe(['x' => 1]);
});

// Error handling

test('complete throws LLMRateLimitException on HTTP 429', function (): void {
    $client = new MockHttpClient(new MockResponse('{"error":"rate limited"}', ['http_code' => 429]));
    $driver = makeOpenAIDriver($client);

    expect(fn() => $driver->complete(makeRequest()))->toThrow(LLMRateLimitException::class);
});

test('complete throws LLMProviderException on HTTP 401', function (): void {
    $client = new MockHttpClient(new MockResponse('{"error":"unauthorized"}', ['http_code' => 401]));
    $driver = makeOpenAIDriver($client);

    expect(fn() => $driver->complete(makeRequest()))->toThrow(LLMProviderException::class);
});

test('complete throws LLMRetryableException on HTTP 500', function (): void {
    $client = new MockHttpClient(new MockResponse('Internal Server Error', ['http_code' => 500]));
    $driver = makeOpenAIDriver($client);

    expect(fn() => $driver->complete(makeRequest()))->toThrow(LLMRetryableException::class);
});

// Request construction — system prompt prepended

test('complete prepends the system prompt as the first message', function (): void {
    $capturedBody = [];

    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedBody): MockResponse {
        $capturedBody = json_decode($options['body'], true);

        return new MockResponse(json_encode([
            'id'      => 'cmp',
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'ok']]],
            'usage'   => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]), ['http_code' => 200]);
    });

    $driver  = makeOpenAIDriver($client);
    $request = new LLMRequest(
        systemPrompt: 'Be concise.',
        messages: [['role' => 'user', 'content' => 'Hello']],
        tools: [],
    );

    $driver->complete($request);

    expect($capturedBody['messages'][0])->toBe(['role' => 'system', 'content' => 'Be concise.'])
        ->and($capturedBody['messages'][1])->toBe(['role' => 'user', 'content' => 'Hello']);
});

test('a compacted task never places a role:summary message on the wire', function (): void {
    // Asserting on the captured body covers the full wire path.
    $userId = bootAuthLayer()->register('wire@example.com', 'Password1!', 'Wire');
    $config = Spora\Models\LLMDriverConfiguration::create([
        'principal_id'      => null,
        'name'              => 'Wire Test Config',
        'driver_class'      => OpenAICompatibleDriver::class,
        'settings'          => json_encode(['api_key' => 'test']),
        'is_global'         => true,
        'is_default'        => true,
        'context_window'    => 128000,
        'max_tokens_output' => 4096,
    ]);
    $agent = Spora\Models\Agent::create([
        'principal_id'        => createUserPrincipalPublic($userId),
        'name'                => 'Wire Test Agent',
        'llm_driver_config_id' => $config->id,
        'max_steps'           => 10,
        'is_active'           => true,
    ]);
    $task = Spora\Models\Task::create([
        'agent_id'        => $agent->id,
        'principal_id'    => (int) $agent->principal_id,
        'trigger_user_id' => $userId,
        'status'          => 'RUNNING',
        'user_prompt'     => 'wire test',
        'step_count'      => 0,
        'max_steps'       => 10,
    ]);

    Spora\Models\TaskHistory::create(['task_id' => $task->id, 'sequence' => 0, 'role' => 'user', 'content' => 'Q1']);
    Spora\Models\TaskHistory::create(['task_id' => $task->id, 'sequence' => 1, 'role' => 'assistant', 'content' => 'A1']);
    Spora\Models\TaskHistory::create([
        'task_id'                   => $task->id,
        'sequence'                  => 2,
        'role'                      => 'summary',
        'content'                   => 'Compacted first two turns.',
        'summarized_sequence_range' => '0-1',
    ]);
    Spora\Models\TaskHistory::create(['task_id' => $task->id, 'sequence' => 3, 'role' => 'user', 'content' => 'Q3']);

    $capturedBody = [];
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedBody): MockResponse {
        $capturedBody = json_decode($options['body'], true);

        return new MockResponse(json_encode([
            'id'      => 'cmp',
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'ok']]],
            'usage'   => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]), ['http_code' => 200]);
    });

    makeOpenAIDriver($client)->complete(new LLMRequest(
        systemPrompt: 'Be concise.',
        messages: (new Spora\Agents\MessageHistoryBuilder())->build($task->id),
        tools: [],
    ));

    expect(array_column($capturedBody['messages'], 'role'))->toBe(['system', 'user', 'user']);
});

// Timeout configuration

test('complete uses the timeout value passed at construction', function (): void {
    $capturedOptions = [];

    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedOptions): MockResponse {
        $capturedOptions = $options;
        return new MockResponse(json_encode([
            'id'      => 'cmp',
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'ok']]],
            'usage'   => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]), ['http_code' => 200]);
    });

    $driver = new OpenAICompatibleDriver(
        apiKey: 'test-key',
        model: 'gpt-4o',
        baseUrl: 'https://api.openai.com/v1',
        httpClient: $client,
        timeout: 120,
    );

    $driver->complete(makeRequest());

    expect((int) $capturedOptions['timeout'])->toBe(120);
});

test('complete falls back to 45 seconds when no timeout is passed', function (): void {
    $capturedOptions = [];

    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedOptions): MockResponse {
        $capturedOptions = $options;
        return new MockResponse(json_encode([
            'id'      => 'cmp',
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'ok']]],
            'usage'   => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]), ['http_code' => 200]);
    });

    $driver = makeOpenAIDriver($client);

    $driver->complete(makeRequest());

    expect((int) $capturedOptions['timeout'])->toBe(300);
});

// Reasoning effort

test('a resolved effort level reaches the wire as reasoning_effort', function (): void {
    $body = captureOpenAIBody('gpt-4o', new LLMRequest(
        systemPrompt: 'You are helpful.',
        messages: [],
        tools: [],
        effort: 'high',
    ));

    expect($body['reasoning_effort'])->toBe('high');
});

test('no effort level means no reasoning_effort on the wire', function (): void {
    $body = captureOpenAIBody('gpt-4o', makeRequest());

    expect($body)->not->toHaveKey('reasoning_effort');
});

// The reasoning-model wire shape

test('a reasoning model is sent max_completion_tokens and no temperature', function (): void {
    $body = captureOpenAIBody('gpt-5.5', makeRequest());

    expect($body)->toHaveKey('max_completion_tokens')
        ->and($body['max_completion_tokens'])->toBe(4096)
        ->and($body)->not->toHaveKey('max_tokens')
        ->and($body)->not->toHaveKey('temperature');
});

test('a non-reasoning model keeps max_tokens and the temperature', function (): void {
    $body = captureOpenAIBody('gpt-4o', makeRequest());

    expect($body)->toHaveKey('max_tokens')
        ->and($body['max_tokens'])->toBe(4096)
        ->and($body['temperature'])->toBe(0.7)
        ->and($body)->not->toHaveKey('max_completion_tokens');
});

test('a reasoning model is sent the developer role instead of the system role', function (): void {
    $body = captureOpenAIBody('gpt-5.5', makeRequest([['role' => 'user', 'content' => 'hi']]));

    expect($body['messages'][0]['role'])->toBe('developer');
});

test('a non-reasoning model keeps the system role', function (): void {
    $body = captureOpenAIBody('gpt-4o', makeRequest([['role' => 'user', 'content' => 'hi']]));

    expect($body['messages'][0]['role'])->toBe('system');
});

// Tools and the none effort

test('tools without a resolved effort send reasoning_effort none on a GPT-5.4 model', function (): void {
    $body = captureOpenAIBody('gpt-5.4', makeToolRequest(openAITestTools()));

    expect($body['reasoning_effort'])->toBe('none');
});

test('an explicit effort level is sent unchanged next to the tools', function (): void {
    $body = captureOpenAIBody('gpt-5.4', makeToolRequest(openAITestTools(), 'medium'));

    expect($body['reasoning_effort'])->toBe('medium');
});

test('the none escape hatch survives a level list that does not name none', function (): void {
    // The escape hatch is what the API requires, not a depth the operator
    // chose. A configuration naming its own levels without `none` would
    // otherwise leave the request with nothing the provider accepts.
    $body = captureOpenAIBody('gpt-5.5', makeToolRequest(openAITestTools()), ['low', 'medium', 'high']);

    expect($body['reasoning_effort'])->toBe('none');
});

test('the capability off sends no reasoning_effort, not even the escape hatch', function (): void {
    // The operator's toggle says the endpoint has no effort parameter at
    // all, so nothing is sent. A parameter the endpoint does not accept is
    // refused by the provider — sending one would break the request rather
    // than save it.
    $body = captureOpenAIBody('gpt-5.5', makeToolRequest(openAITestTools()), [], false);

    expect($body)->not->toHaveKey('reasoning_effort');
});

test('no tools and no effort send no reasoning_effort', function (): void {
    $body = captureOpenAIBody('gpt-5.4', makeRequest());

    expect($body)->not->toHaveKey('reasoning_effort');
});

test('no tools and a resolved effort send that effort', function (): void {
    $body = captureOpenAIBody('gpt-5.4', new LLMRequest(
        systemPrompt: 'You are helpful.',
        messages: [],
        tools: [],
        effort: 'low',
    ));

    expect($body['reasoning_effort'])->toBe('low');
});

test('the none escape hatch is not forced on a model that accepts tools at any effort', function (): void {
    $body = captureOpenAIBody('gpt-5.2', makeToolRequest(openAITestTools()));

    expect($body)->not->toHaveKey('reasoning_effort');
});

// The exact body shape

test('the body of a non-reasoning model carries exactly the documented keys', function (): void {
    $body = captureOpenAIBody('gpt-4o', makeRequest());

    expect(array_keys($body))->toBe(['model', 'messages', 'max_tokens', 'temperature']);
});

test('the body of a reasoning model carries exactly the documented keys', function (): void {
    $body = captureOpenAIBody('gpt-5.5', makeRequest());

    expect(array_keys($body))->toBe(['model', 'messages', 'max_completion_tokens']);
});

test('the body of a reasoning model with tools carries exactly the documented keys', function (): void {
    $body = captureOpenAIBody('gpt-5.5', makeToolRequest(openAITestTools(), 'high'));

    expect(array_keys($body))->toBe(['model', 'messages', 'max_completion_tokens', 'tools', 'tool_choice', 'reasoning_effort']);
});

// Image input

test('the current OpenAI generations accept image input', function (): void {
    foreach (['gpt-4.1', 'gpt-4.1-mini', 'gpt-5.5', 'gpt-5.4-mini', 'gpt-6.1-sol'] as $model) {
        $driver = new OpenAICompatibleDriver(
            apiKey: 'test-key',
            model: $model,
            baseUrl: 'https://api.openai.com/v1',
            httpClient: new MockHttpClient(),
        );

        expect($driver->supportsImageInput())->toBeTrue();
    }
});

// Tool argument parsing

test('complete returns empty arguments instead of throwing on scalar JSON arguments', function (string $raw): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIToolCallArgumentsResponse($raw, $logger);

    expect($response->toolCalls)->toHaveCount(1)
        ->and($response->toolCalls[0]->arguments)->toBe([]);

    $warnings = openAILogRecords($logger, 'warning', 'LLM tool-call arguments were not a JSON object.');
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]['context'])->toHaveKey('wrong-shape')
        ->and($warnings[0]['context'])->not->toHaveKey('error');
})->with(['5', '"str"', 'true', 'false']);

test('complete returns empty arguments plus a warning for a non-string arguments value', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIToolCallArgumentsResponse(5, $logger);

    expect($response->toolCalls[0]->arguments)->toBe([]);

    $warnings = openAILogRecords($logger, 'warning', 'LLM tool-call arguments were not a JSON object.');
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]['context']['type'] ?? null)->toBe('int');
});

test('complete treats an empty arguments string as no arguments with a debug log', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIToolCallArgumentsResponse('', $logger);

    expect($response->toolCalls[0]->arguments)->toBe([]);
    expect(openAILogRecords($logger, 'debug', 'LLM tool-call arguments were empty; treating as no arguments.'))
        ->toHaveCount(1);
    expect(openAILogRecords($logger, 'warning', 'LLM tool-call arguments were not a JSON object.'))
        ->toHaveCount(0);
});

test('complete treats a null arguments string as no arguments with a debug log', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIToolCallArgumentsResponse('null', $logger);

    expect($response->toolCalls[0]->arguments)->toBe([]);
    expect(openAILogRecords($logger, 'debug', 'LLM tool-call arguments were null; treating as no arguments.'))
        ->toHaveCount(1);
});

test('complete treats a null arguments value as no arguments with a debug log and no warning', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIToolCallArgumentsResponse(null, $logger);

    expect($response->toolCalls[0]->arguments)->toBe([]);
    expect(openAILogRecords($logger, 'debug', 'LLM tool-call arguments were null; treating as no arguments.'))
        ->toHaveCount(1);
    expect(openAILogRecords($logger, 'warning', 'LLM tool-call arguments were not a JSON object.'))
        ->toHaveCount(0);
});

test('complete refuses a JSON list as tool arguments', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIToolCallArgumentsResponse('[1,2]', $logger);

    expect($response->toolCalls[0]->arguments)->toBe([]);

    $warnings = openAILogRecords($logger, 'warning', 'LLM tool-call arguments were not a JSON object.');
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]['context']['wrong-shape'] ?? null)->toBe('array');
});

test('complete logs malformed JSON tool arguments with the decode error', function (): void {
    $logger = new DueWorkCapturingLogger();
    $raw = '{"to":"user@example.com"';

    $response = openAIToolCallArgumentsResponse($raw, $logger);

    expect($response->toolCalls[0]->arguments)->toBe([]);

    $warnings = openAILogRecords($logger, 'warning', 'LLM tool-call arguments were not valid JSON.');
    expect($warnings)->toHaveCount(1)
        ->and((string) ($warnings[0]['context']['error'] ?? ''))->toContain('Syntax error')
        ->and($warnings[0]['context']['raw'] ?? null)->toBe($raw);
});

test('complete truncates a long malformed arguments string in the log without splitting a multibyte character', function (): void {
    $logger = new DueWorkCapturingLogger();
    $raw = '{"x":"' . str_repeat('é', 3000);

    $response = openAIToolCallArgumentsResponse($raw, $logger);

    expect($response->toolCalls[0]->arguments)->toBe([]);

    $warnings = openAILogRecords($logger, 'warning', 'LLM tool-call arguments were not valid JSON.');
    expect($warnings)->toHaveCount(1);

    $loggedRaw = (string) ($warnings[0]['context']['raw'] ?? '');
    expect(strlen($loggedRaw))->toBeLessThanOrEqual(512)
        ->and(mb_check_encoding($loggedRaw, 'UTF-8'))->toBeTrue()
        ->and(str_starts_with($loggedRaw, '{"x":"'))->toBeTrue();
});

test('complete returns empty arguments silently for an empty JSON object (guard)', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIToolCallArgumentsResponse('{}', $logger);

    expect($response->toolCalls[0]->arguments)->toBe([]);

    $argumentRecords = array_filter(
        $logger->records,
        static fn(array $record): bool => str_starts_with($record['message'], 'LLM tool-call arguments'),
    );
    expect($argumentRecords)->toBe([]);
});

test('complete accepts an already-decoded associative arguments array (guard)', function (): void {
    $response = openAIToolCallArgumentsResponse(['to' => 'user@example.com']);

    expect($response->toolCalls[0]->arguments)->toBe(['to' => 'user@example.com']);
});

// Array content and structured reasoning

test('complete surfaces inline reasoning from array content parts as a thinking block', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-array',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'    => 'assistant',
                'content' => [
                    ['type' => 'text', 'text' => 'Visible <think>internal plan</think> answer.'],
                ],
            ],
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 8],
    ]);

    expect($response->content)->toBe('Visible answer.')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('internal plan')
        ->and($response->contentBlocks[0]->signature)->toBe('')
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe('Visible answer.');
});

test('complete prepends extracted array reasoning and preserves interleaved part order', function (): void {
    // The image_url part has no ContentBlockParser, so it yields no block
    // (pre-existing parser behaviour); the surviving blocks pin the order.
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-interleaved',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'    => 'assistant',
                'content' => [
                    ['type' => 'text', 'text' => 'Alpha <think>first internal</think> omega'],
                    ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/cat.png']],
                    ['type' => 'thinking', 'thinking' => 'provider thought', 'signature' => 'sig-1'],
                    ['type' => 'tool_use', 'id' => 'call_9', 'name' => 'lookup', 'input' => ['q' => 'x']],
                    ['type' => 'text', 'text' => 'Beta <think>second internal</think> gamma'],
                ],
            ],
        ]],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 12],
    ]);

    expect(array_map(static fn(ContentBlock $block): string => $block->type, $response->contentBlocks))
        ->toBe([
            ContentBlock::TYPE_THINKING,
            ContentBlock::TYPE_TEXT,
            ContentBlock::TYPE_THINKING,
            ContentBlock::TYPE_TOOL_USE,
            ContentBlock::TYPE_TEXT,
        ])
        ->and($response->contentBlocks[0]->text)->toBe("first internal\n\nsecond internal")
        ->and($response->contentBlocks[1]->text)->toBe('Alpha omega')
        ->and($response->contentBlocks[2]->text)->toBe('provider thought')
        ->and($response->contentBlocks[2]->signature)->toBe('sig-1')
        ->and($response->contentBlocks[3]->toolUseId)->toBe('call_9')
        ->and($response->contentBlocks[3]->toolName)->toBe('lookup')
        ->and($response->contentBlocks[3]->toolInput)->toBe(['q' => 'x'])
        ->and($response->contentBlocks[4]->text)->toBe('Beta gamma');
});

test('complete splits a closing reasoning marker out of reasoning_content and keeps the tail as text', function (): void {
    foreach (['', null] as $content) {
        $response = openAIDriverComplete([
            'id'      => 'chatcmpl-tail',
            'choices' => [[
                'finish_reason' => 'stop',
                'message'       => [
                    'role'             => 'assistant',
                    'content'          => $content,
                    'reasoning_content' => '<think>internal plan</think>The visible answer.',
                ],
            ]],
            'usage' => [
                'prompt_tokens' => 10,
                'completion_tokens' => 6,
                'completion_tokens_details' => ['reasoning_tokens' => 6],
            ],
        ]);

        expect($response->content)->toBe('The visible answer.')
            ->and($response->contentBlocks)->toHaveCount(2)
            ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
            ->and($response->contentBlocks[0]->text)->toBe('internal plan')
            ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
            ->and($response->contentBlocks[1]->text)->toBe('The visible answer.');
    }
});

test('complete keeps unclosed-tagged reasoning_content out of visible text', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-unclosed',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => 'Answer.',
                'reasoning_content' => '<think>plan without close',
            ],
        ]],
        'usage' => [
            'prompt_tokens' => 5,
            'completion_tokens' => 3,
        ],
    ]);

    expect($response->content)->toBe('Answer.')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('plan without close')
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe('Answer.');
});

test('complete does not promote unclosed-tagged reasoning when content is empty', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-unclosed-empty',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => '<think>plan without close',
            ],
        ]],
        'usage' => [
            'prompt_tokens' => 5,
            'completion_tokens' => 3,
        ],
    ], $logger);

    expect($response->content)->toBe('')
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('plan without close');
    expect(openAILogRecords($logger, 'warning', 'Promoted orphaned reasoning to visible text because the provider returned empty content.'))
        ->toHaveCount(0);
});

test('complete splits a mismatched reasoning tag in reasoning_content at the closing marker', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-mismatched',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => '<think>a</thought>b',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ]);

    expect($response->content)->toBe('b')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('a')
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe('b');
});

test('complete keeps text before a mismatched reasoning tag in reasoning_content as text', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-mismatched-prefix',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => 'visible prefix <think>plan</thought>answer tail',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ]);

    expect($response->content)->toBe("visible prefix\n\nanswer tail")
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('plan')
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe("visible prefix\n\nanswer tail");
});

test('complete keeps a trailing unclosed region in reasoning_content out of visible text', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-tail-unclosed',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => 'Visible.',
                'reasoning_content' => '<think>a</thought>answer<think>secret',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ]);

    expect($response->content)->toBe("Visible.\n\nanswer")
        ->and($response->content)->not->toContain('secret')
        ->and($response->content)->not->toContain('<think>')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe("a\n\nsecret")
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe("Visible.\n\nanswer");
});

test('complete does not promote a trailing unclosed region when content is empty', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-tail-unclosed-empty',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => '<think>a</thought><think>secret',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ], $logger);

    expect($response->content)->toBe('')
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe("a\n\nsecret");
    expect(openAILogRecords($logger, 'warning', 'Promoted orphaned reasoning to visible text because the provider returned empty content.'))
        ->toHaveCount(0);
});

test('complete keeps a trailing unclosed region after a balanced pair out of visible text', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-balanced-tail-unclosed',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => 'Visible.',
                'reasoning_content' => '<think>a</think>answer<think>secret',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ]);

    expect($response->content)->toBe("Visible.\n\nanswer")
        ->and($response->content)->not->toContain('secret')
        ->and($response->content)->not->toContain('<think>')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe("a\n\nsecret")
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe("Visible.\n\nanswer");
});

test('complete keeps text before a trailing unclosed region after a balanced pair as text', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-balanced-tail-unclosed-empty',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => '<think>a</think>answer<think>secret',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ], $logger);

    expect($response->content)->toBe('answer')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe("a\n\nsecret")
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe('answer');
    expect(openAILogRecords($logger, 'warning', 'Promoted orphaned reasoning to visible text because the provider returned empty content.'))
        ->toHaveCount(0);
});

test('complete does not promote a trailing unclosed region after a balanced pair when content is empty', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-balanced-tail-unclosed-noprefix',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => '<think>a</think><think>secret',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ], $logger);

    expect($response->content)->toBe('')
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe("a\n\nsecret");
    expect(openAILogRecords($logger, 'warning', 'Promoted orphaned reasoning to visible text because the provider returned empty content.'))
        ->toHaveCount(0);
});

test('complete retains a closing-only residual in reasoning_content verbatim', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-closing-only-residual',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => 'Visible.',
                'reasoning_content' => '<mm:think>a</mm:think>visible</mm:think>tail',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ]);

    expect($response->content)->toBe("Visible.\n\nvisible</mm:think>tail")
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('a')
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe("Visible.\n\nvisible</mm:think>tail");
});

test('complete keeps text between mismatched reasoning regions in reasoning_content visible', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-multi-region-mismatched',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => 'Visible.',
                'reasoning_content' => '<think>a</think><thought>b</thinking>Keep this.<thought>c</thinking>Answer.',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ]);

    expect($response->content)->toContain('Keep this.')
        ->and($response->content)->toContain('Answer.')
        ->and($response->content)->toBe("Visible.\n\nKeep this.\n\nAnswer.")
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe("a\n\nb\n\nc")
        ->and($response->contentBlocks[0]->text)->toContain('b')
        ->and($response->contentBlocks[0]->text)->toContain('c')
        ->and($response->contentBlocks[0]->text)->not->toContain('Keep this.')
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe("Visible.\n\nKeep this.\n\nAnswer.");
});

test('complete does not promote reasoning when a trailing reasoning tag is empty and unclosed', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-empty-trailing-opener',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => '<think>a</think><think>',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ], $logger);

    expect($response->content)->toBe('')
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('a');
    expect(openAILogRecords($logger, 'warning', 'Promoted orphaned reasoning to visible text because the provider returned empty content.'))
        ->toHaveCount(0);
});

test('complete retains text before a trailing closing marker in string content', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-double-strip-string',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'    => 'assistant',
                'content' => '<mm:think>a</mm:think>visible</mm:think>tail',
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ]);

    expect($response->content)->toContain('visible')
        ->and($response->content)->toContain('tail')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('a')
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toContain('visible')
        ->and($response->contentBlocks[1]->text)->toContain('tail');
});

test('complete retains text before a trailing closing marker in an array text part', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-double-strip-array',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'    => 'assistant',
                'content' => [
                    ['type' => 'text', 'text' => '<mm:think>a</mm:think>visible</mm:think>tail'],
                ],
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ]);

    expect($response->content)->toContain('visible')
        ->and($response->content)->toContain('tail')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('a')
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toContain('visible')
        ->and($response->contentBlocks[1]->text)->toContain('tail');
});

test('complete emits no content for whitespace-only text on a tool-call turn', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-ws-tools',
        'choices' => [[
            'finish_reason' => 'tool_calls',
            'message'       => [
                'role'    => 'assistant',
                'content' => '   ',
                'tool_calls' => [[
                    'id'       => 'call_1',
                    'type'     => 'function',
                    'function' => ['name' => 'lookup', 'arguments' => '{}'],
                ]],
            ],
        ]],
        'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3],
    ]);

    expect($response->content)->toBeNull()
        ->and($response->toolCalls)->toHaveCount(1)
        ->and($response->contentBlocks)->toBeEmpty();
});

// Orphaned reasoning promotion (TB1)

test('complete promotes reasoning to text when the provider returns empty content', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-tb1',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => 'The whole answer lives here.',
            ],
        ]],
        'usage' => [
            'prompt_tokens' => 10,
            'completion_tokens' => 7,
            'completion_tokens_details' => ['reasoning_tokens' => 7],
        ],
    ], $logger);

    expect($response->content)->toBe('The whole answer lives here.')
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[0]->text)->toBe('The whole answer lives here.');

    $warnings = openAILogRecords($logger, 'warning', 'Promoted orphaned reasoning to visible text because the provider returned empty content.');
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]['context']['model'] ?? null)->toBe('gpt-4o')
        ->and($warnings[0]['context']['completion_tokens'] ?? null)->toBe(7)
        ->and($warnings[0]['context']['reasoning_tokens'] ?? null)->toBe(7);
});

test('complete promotes reasoning when content is null or whitespace only', function (): void {
    foreach ([null, '   '] as $content) {
        $response = openAIDriverComplete([
            'id'      => 'chatcmpl-tb1-empty',
            'choices' => [[
                'finish_reason' => 'stop',
                'message'       => [
                    'role'             => 'assistant',
                    'content'          => $content,
                    'reasoning_content' => 'The only place the answer exists.',
                ],
            ]],
            'usage' => [
                'prompt_tokens' => 10,
                'completion_tokens' => 9,
                'completion_tokens_details' => ['reasoning_tokens' => 9],
            ],
        ]);

        expect($response->content)->toBe('The only place the answer exists.')
            ->and($response->contentBlocks)->toHaveCount(1)
            ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_TEXT);
    }
});

test('complete does not promote reasoning on a truncated turn (guard)', function (): void {
    $logger = new DueWorkCapturingLogger();

    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-length',
        'choices' => [[
            'finish_reason' => 'length',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => 'Only reasoning so far.',
            ],
        ]],
        'usage' => [
            'prompt_tokens' => 10,
            'completion_tokens' => 7,
            'completion_tokens_details' => ['reasoning_tokens' => 7],
        ],
    ], $logger);

    expect($response->content)->toBe('')
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('Only reasoning so far.');
    expect(openAILogRecords($logger, 'warning', 'Promoted orphaned reasoning to visible text because the provider returned empty content.'))
        ->toHaveCount(0);
});

test('complete promotes reasoning when finish_reason is absent', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-no-finish',
        'choices' => [[
            'message' => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => 'Answer hidden in reasoning.',
            ],
        ]],
        'usage' => [
            'prompt_tokens' => 10,
            'completion_tokens' => 4,
            'completion_tokens_details' => ['reasoning_tokens' => 4],
        ],
    ]);

    expect($response->content)->toBe('Answer hidden in reasoning.')
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_TEXT);
});

test('complete keeps reasoning as reasoning on a tool-call turn (guard)', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-tb1-tools',
        'choices' => [[
            'finish_reason' => 'tool_calls',
            'message'       => [
                'role'             => 'assistant',
                'content'          => null,
                'reasoning_content' => 'Plan: query first.',
                'tool_calls'       => [[
                    'id'       => 'call_1',
                    'type'     => 'function',
                    'function' => ['name' => 'lookup', 'arguments' => '{}'],
                ]],
            ],
        ]],
        'usage' => [
            'prompt_tokens' => 10,
            'completion_tokens' => 5,
            'completion_tokens_details' => ['reasoning_tokens' => 5],
        ],
    ]);

    expect($response->content)->toBeNull()
        ->and($response->toolCalls)->toHaveCount(1)
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_THINKING)
        ->and($response->contentBlocks[0]->text)->toBe('Plan: query first.');
});

test('complete merges every thinking block into one promoted text block at the first thinking position', function (): void {
    $response = openAIDriverComplete([
        'id'      => 'chatcmpl-merge',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'    => 'assistant',
                'content' => [
                    ['type' => 'thinking', 'thinking' => 'first thought', 'signature' => ''],
                    ['type' => 'tool_use', 'id' => 'call_9', 'name' => 'lookup', 'input' => ['q' => 'x']],
                    ['type' => 'thinking', 'thinking' => 'second thought', 'signature' => ''],
                ],
            ],
        ]],
        'usage' => [
            'prompt_tokens' => 10,
            'completion_tokens' => 8,
            'completion_tokens_details' => ['reasoning_tokens' => 8],
        ],
    ]);

    expect($response->content)->toBe("first thought\n\nsecond thought")
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[0]->text)->toBe("first thought\n\nsecond thought")
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TOOL_USE)
        ->and($response->contentBlocks[1]->toolName)->toBe('lookup');
});

test('complete does not replay promoted reasoning twice', function (): void {
    $promoted = openAIDriverComplete([
        'id'      => 'chatcmpl-replay-src',
        'choices' => [[
            'finish_reason' => 'stop',
            'message'       => [
                'role'             => 'assistant',
                'content'          => '',
                'reasoning_content' => 'REPLAY-UNIQUE answer text.',
            ],
        ]],
        'usage' => [
            'prompt_tokens' => 10,
            'completion_tokens' => 6,
            'completion_tokens_details' => ['reasoning_tokens' => 6],
        ],
    ]);

    expect($promoted->content)->toBe('REPLAY-UNIQUE answer text.');

    $capturedBody = [];
    $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$capturedBody): MockResponse {
        $capturedBody = json_decode($options['body'], true);

        return new MockResponse(json_encode([
            'id'      => 'cmp-replay',
            'choices' => [['finish_reason' => 'stop', 'message' => ['content' => 'ok']]],
            'usage'   => ['prompt_tokens' => 1, 'completion_tokens' => 1],
        ]), ['http_code' => 200]);
    });

    makeOpenAIDriver($client)->complete(new LLMRequest(
        systemPrompt: 'You are helpful.',
        messages: [[
            'role'    => 'assistant',
            'content' => array_map(
                static fn(ContentBlock $block): array => $block->toArray(),
                $promoted->contentBlocks,
            ),
        ]],
        tools: [],
    ));

    expect(substr_count((string) json_encode($capturedBody['messages'] ?? []), 'REPLAY-UNIQUE answer text.'))->toBe(1);
});
