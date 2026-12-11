<?php

declare(strict_types=1);

use Spora\Drivers\Exceptions\LLMProviderException;
use Spora\Drivers\Responses\ResponsesRequestBuilder;
use Spora\Drivers\Responses\ResponsesResponseParser;
use Spora\Drivers\ValueObjects\ContentBlock;
use Spora\Drivers\ValueObjects\LLMRequest;

/**
 * The Responses body is a list of output *items* of different kinds, so
 * each kind is pinned on its own — and the status is read before any of
 * them, because a 200 can carry a response that produced nothing.
 */
function responsesParser(): ResponsesResponseParser
{
    return new ResponsesResponseParser(null);
}

test('a failed status is read before the output and throws', function (): void {
    $parser = responsesParser();

    expect(fn() => $parser->parse([
        'id' => 'resp_failed',
        'status' => 'failed',
        'error' => ['code' => 'server_error', 'message' => 'the model gave up'],
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'ignored']]]],
    ]))->toThrow(LLMProviderException::class, 'the model gave up');
});

test('a queued response throws instead of returning an empty answer', function (): void {
    $parser = responsesParser();

    expect(fn() => $parser->parse([
        'id' => 'resp_queued',
        'status' => 'queued',
        'output' => [],
    ]))->toThrow(LLMProviderException::class);
});

test('the output text is aggregated by hand from the output_text parts', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_text',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [
                    ['type' => 'output_text', 'text' => 'Hello '],
                    ['type' => 'refusal', 'refusal' => 'no'],
                    ['type' => 'output_text', 'text' => 'world.'],
                ],
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->content)->toBe('Hello world.')
        ->and($response->toolCalls)->toBeEmpty()
        ->and($response->completionId)->toBe('resp_text');
});

test('a function_call item becomes a tool call keyed by call_id', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_tool',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'function_call',
                'id' => 'fc_123',
                'call_id' => 'call_abc',
                'name' => 'send_email',
                'arguments' => '{"to":"a@example.com"}',
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->toolCalls)->toHaveCount(1);
    expect($response->toolCalls[0]->providerCallId)->toBe('call_abc');
    expect($response->toolCalls[0]->toolName)->toBe('send_email');
    expect($response->toolCalls[0]->arguments)->toBe(['to' => 'a@example.com']);
});

test('a reasoning item becomes a reasoning block carrying the encrypted content', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_reasoning',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'reasoning',
                'id' => 'rs_123',
                'summary' => [['type' => 'summary_text', 'text' => 'Weighing the options.']],
                'encrypted_content' => 'encrypted-blob',
            ],
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'The answer is 42.']],
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->contentBlocks)->toHaveCount(2);

    $reasoning = $response->contentBlocks[0];
    expect($reasoning->type)->toBe(ContentBlock::TYPE_REASONING);
    expect($reasoning->text)->toBe('Weighing the options.');
    expect($reasoning->data)->toBe('encrypted-blob');
    expect($reasoning->metadata)->toBe([
        'id' => 'rs_123',
        'summary' => [['type' => 'summary_text', 'text' => 'Weighing the options.']],
    ]);

    // The text needs a block of its own: the history replays an
    // assistant row from its content blocks, so a reasoning block alone
    // would replace the answer.
    expect($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT);
    expect($response->contentBlocks[1]->text)->toBe('The answer is 42.');
});

test('the tool name the provider echoes is mapped back to the name Spora knows', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_mapped',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'function_call',
                'call_id' => 'call_abc',
                'name' => 'my-plugin-send_email',
                'arguments' => '{}',
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ], ['my-plugin-send_email' => 'my-plugin:send_email']);

    expect($response->toolCalls[0]->toolName)->toBe('my-plugin:send_email');
});

test('an inline reasoning tag becomes a reasoning block beside clean text', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_inline',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => '<think>plan the reply</think>The answer is 42.']],
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->content)->toBe('The answer is 42.')
        ->and($response->contentBlocks)->toHaveCount(2);

    // No item id or blob: display-only, never replayed (pinned below).
    expect($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_REASONING)
        ->and($response->contentBlocks[0]->text)->toBe('plan the reply')
        ->and($response->contentBlocks[0]->data)->toBeNull()
        ->and($response->contentBlocks[0]->metadata)->toBeNull()
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe('The answer is 42.');
});

test('an orphan closing reasoning tag splits prefix reasoning from the answer', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_orphan',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => 'Ressourcen noted.</mm:think>Dann halte ich fest: alles klar.']],
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->content)->toBe('Dann halte ich fest: alles klar.')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_REASONING)
        ->and($response->contentBlocks[0]->text)->toBe('Ressourcen noted.')
        ->and($response->contentBlocks[1]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[1]->text)->toBe('Dann halte ich fest: alles klar.');
});

test('the response content carries no reasoning tags', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_content_clean',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => '<mm:think>internal plan</mm:think>Visible answer.']],
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->content)->toBe('Visible answer.')
        ->and($response->contentBlocks[1]->text)->toBe('Visible answer.');
    expect($response->content)->not->toContain('mm:think');
});

test('a clean output_text part passes through byte-identical', function (): void {
    $code = "```php\nif (\$ready) {\n    echo 'hi';\n}\n```";

    $response = responsesParser()->parse([
        'id' => 'resp_clean',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => $code]],
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->content)->toBe($code)
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_TEXT)
        ->and($response->contentBlocks[0]->text)->toBe($code);
});

test('a reasoning tag spanning output_text parts is split on the aggregate', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_span',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [
                    ['type' => 'output_text', 'text' => '<think>rea'],
                    ['type' => 'output_text', 'text' => 'soning</think>answer'],
                ],
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->content)->toBe('answer')
        ->and($response->contentBlocks)->toHaveCount(2)
        ->and($response->contentBlocks[0]->text)->toBe('reasoning')
        ->and($response->contentBlocks[1]->text)->toBe('answer');
});

test('an all-reasoning part emits no text block and empty content', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_all_reasoning',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => '<think>only reasoning</think>']],
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->content)->toBe('')
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_REASONING)
        ->and($response->contentBlocks[0]->text)->toBe('only reasoning');
});

test('an all-reasoning part beside a function_call leaves content null', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_all_reasoning_tool',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => '<think>only reasoning</think>']],
            ],
            [
                'type' => 'function_call',
                'call_id' => 'call_abc',
                'name' => 'send_email',
                'arguments' => '{}',
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    expect($response->content)->toBeNull()
        ->and($response->toolCalls)->toHaveCount(1)
        ->and($response->contentBlocks)->toHaveCount(1)
        ->and($response->contentBlocks[0]->type)->toBe(ContentBlock::TYPE_REASONING);
});

test('a synthetic inline reasoning block is dropped on replay', function (): void {
    $response = responsesParser()->parse([
        'id' => 'resp_replay',
        'status' => 'completed',
        'output' => [
            [
                'type' => 'message',
                'role' => 'assistant',
                'content' => [['type' => 'output_text', 'text' => '<think>plan the reply</think>The answer is 42.']],
            ],
        ],
        'usage' => ['input_tokens' => 3, 'output_tokens' => 4],
    ]);

    $body = (new ResponsesRequestBuilder('sk-test', 'gpt-6-astra', false))->buildBody(new LLMRequest(
        systemPrompt: 'You are helpful.',
        messages: [[
            'role' => 'assistant',
            'content' => array_map(
                static fn(ContentBlock $block): array => $block->toArray(),
                $response->contentBlocks,
            ),
        ]],
        tools: [],
    ));

    expect($body['input'])->toHaveCount(1)
        ->and($body['input'][0])->toBe([
            'type' => 'message',
            'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => 'The answer is 42.']],
        ]);
    expect(json_encode($body['input']))->not->toContain('plan the reply');
});
