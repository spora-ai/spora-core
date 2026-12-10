<?php

declare(strict_types=1);

use Spora\Agents\HistoryRowWriter;
use Spora\Agents\ValueObjects\HistoryMessageContext;
use Spora\Drivers\ValueObjects\ContentBlock;
use Spora\Models\Agent;
use Spora\Models\LLMDriverConfiguration;
use Spora\Models\Task;
use Spora\Models\TaskHistory;
use Spora\Tools\ValueObjects\ToolResult;

/**
 * The tool row is the one the model reads back: the content is scrubbed of
 * data URLs, and the result's attachments travel with the row so the
 * builder can put the assets in front of the model.
 */
describe('HistoryRowWriter::appendToolResult', function (): void {
    /**
     * A task row to write history against.
     */
    function toolResultTask(): Task
    {
        $authService = bootAuthLayer();
        $userId      = $authService->register('toolrow@example.com', 'Password1!', 'ToolRow');

        $config = LLMDriverConfiguration::create([
            'principal_id'    => null,
            'name'            => 'Test Global Config',
            'driver_class'    => Spora\Drivers\OpenAICompatibleDriver::class,
            'settings'        => json_encode(['api_key' => 'test']),
            'is_global'       => true,
            'is_default'      => true,
            'context_window'  => 128000,
            'max_tokens_output' => 4096,
        ]);

        $agent = Agent::create([
            'principal_id'          => createUserPrincipalPublic($userId),
            'name'                  => 'Test Agent',
            'llm_driver_config_id'  => $config->id,
            'max_steps'             => 10,
            'is_active'             => true,
        ]);

        return Task::create([
            'agent_id'        => $agent->id,
            'principal_id'    => (int) $agent->principal_id,
            'trigger_user_id' => $agent->user_id,
            'status'          => 'RUNNING',
            'user_prompt'     => 'tool result test',
            'step_count'      => 0,
            'max_steps'       => 10,
        ]);
    }

    it('writes the result\'s attachments onto the tool row', function (): void {
        $task = toolResultTask();

        HistoryRowWriter::appendToolResult(
            $task->id,
            ToolResult::ok('The image is attached.', null, [['media_id' => 'asset-1', 'kind' => 'image']]),
            'call_1',
            'media',
        );

        $row = TaskHistory::where('task_id', $task->id)->where('role', 'tool')->first();
        expect($row)->not->toBeNull();
        expect($row->content)->toBe('The image is attached.');
        expect($row->tool_call_id)->toBe('call_1');
        expect($row->tool_name)->toBe('media');

        // A fresh query, so Eloquent applies the `array` cast on raw read.
        $refs = array_values((array) $row->attachments);
        expect($refs)->toHaveCount(1)
            ->and($refs[0])->toMatchArray([
                'media_id' => 'asset-1',
                'kind'     => 'image',
            ]);
    })->afterEach(fn() => Spora\Core\Database::resetBootState());

    it('leaves the attachments column null for a result that carries none', function (): void {
        $task = toolResultTask();

        HistoryRowWriter::appendToolResult($task->id, ToolResult::ok('All done.'), 'call_1', 'media');

        $row = TaskHistory::where('task_id', $task->id)->where('role', 'tool')->first();
        expect($row)->not->toBeNull();
        expect($row->attachments)->toBeNull();
    })->afterEach(fn() => Spora\Core\Database::resetBootState());

    it('scrubs the data URLs out of the content', function (): void {
        $task = toolResultTask();

        HistoryRowWriter::appendToolResult(
            $task->id,
            ToolResult::ok('Here it is: data:image/png;base64,QUJD'),
            'call_1',
            'media',
        );

        $row = TaskHistory::where('task_id', $task->id)->where('role', 'tool')->first();
        expect($row)->not->toBeNull();
        expect((string) $row->content)->toBe('Here it is: [data-omitted]');
    })->afterEach(fn() => Spora\Core\Database::resetBootState());
});

describe('HistoryRowWriter::buildRow content blocks', function (): void {
    it('scrubs unsigned block text but preserves opaque fields, media and tool inputs', function (): void {
        $row = HistoryRowWriter::buildRow(
            1,
            'assistant',
            null,
            new HistoryMessageContext(
                contentBlocks: [
                    // Unsigned (signature '') so the display-text scrub still applies.
                    ContentBlock::thinking("Plan \xFF data:image/png;base64,iVBORw0KGgo= Ende", ''),
                    ContentBlock::reasoning("Reason \xFE", 'encrypted-blob', ['id' => 'rs_1']),
                    ContentBlock::imageBase64('image/png', 'QUJD'),
                    ContentBlock::toolUse('call_1', 'read_url', ['url' => 'https://example.test']),
                ],
            ),
        );

        expect($row['content_blocks'])->toHaveCount(4)
            ->and(mb_check_encoding((string) $row['content_blocks'][0]['text'], 'UTF-8'))->toBeTrue()
            ->and($row['content_blocks'][0]['text'])->toContain('[data-omitted]')
            ->and($row['content_blocks'][0]['text'])->not->toContain('data:image/png;base64')
            ->and($row['content_blocks'][0]['signature'])->toBe('')
            ->and(mb_check_encoding((string) $row['content_blocks'][1]['text'], 'UTF-8'))->toBeTrue()
            ->and($row['content_blocks'][1]['data'])->toBe('encrypted-blob')
            ->and($row['content_blocks'][1]['metadata'])->toBe(['id' => 'rs_1'])
            ->and($row['content_blocks'][2]['text'])->toBeNull()
            ->and($row['content_blocks'][2]['base64'])->toBe('QUJD')
            ->and($row['content_blocks'][3]['toolInput'])->toBe(['url' => 'https://example.test'])
            ->and($row['content_blocks'][3]['toolUseId'])->toBe('call_1');
    });

    it('preserves signed thinking text and signature byte-identical', function (): void {
        // Signed text+signature replay byte-identical (ContentBlock
        // contract): even a data URL and invalid UTF-8 must survive
        // untouched, or Anthropic would reject the modified text
        // carrying the original signature.
        $text = "Plan \xFF data:image/png;base64,iVBORw0KGgo= Ende";

        $row = HistoryRowWriter::buildRow(
            1,
            'assistant',
            null,
            new HistoryMessageContext(
                contentBlocks: [
                    ContentBlock::thinking($text, 'sig-1'),
                ],
            ),
        );

        expect($row['content_blocks'])->toHaveCount(1)
            ->and($row['content_blocks'][0]['text'])->toBe($text)
            ->and($row['content_blocks'][0]['signature'])->toBe('sig-1');
    });
});
