<?php

declare(strict_types=1);

namespace Spora\Services;

use Spora\Drivers\ValueObjects\ContentBlock;
use Spora\Drivers\ValueObjects\Usage;
use Spora\Models\TaskHistory;
use Spora\Models\Usage as UsageModel;

/**
 * Pure functions that turn a task's history rows (plus their usage
 * side-table rows) into the wire payload the admin UI consumes.
 *
 * Split out of {@see TaskService} so that the wire-shape lives next to
 * the sanitisation rules it enforces, and so that the orchestration
 * service stays focused on the task lifecycle (start / cancel / retry /
 * approve / reject). Every method here is static and side-effect free
 * (apart from the single `usage`-table read in `loadUsageByHistoryIds`
 * which the orchestrator calls from a `WHERE task_history_id IN (…)`
 * round trip to avoid N+1).
 *
 * The `attachments` field is the wire projection of `task_history.attachments`,
 * the JSON column populated by {@see \Spora\Agents\Orchestrator::appendAttachmentRow()}.
 * Refs only — the frontend resolves them to `MediaAsset` payloads via
 * `POST /api/v1/media/resolve` to avoid inlining ~30 KB of asset metadata
 * per row on every history poll.
 */
final class TaskHistorySerializer
{
    /**
     * Build the per-row history payload and the parallel `usages` array that
     * drives {@see self::aggregateUsage()}. Performs a single
     * `WHERE task_history_id IN (…)` query rather than N+1 lookups.
     *
     * @param iterable<TaskHistory> $historyRows
     * @return array{history: list<array<string, mixed>>, usages: list<array<string, mixed>>}
     */
    public static function buildHistoryPayload(iterable $historyRows): array
    {
        $rows = [];
        $historyIds = [];
        $usages = [];

        foreach ($historyRows as $row) {
            $historyIds[] = $row->id;
        }
        $usageByHistoryId = self::loadUsageByHistoryIds($historyIds);

        foreach ($historyRows as $row) {
            $usage = $usageByHistoryId[$row->id] ?? null;
            if ($usage !== null) {
                $usages[] = $usage->toArray();
            }
            $rows[] = self::buildHistoryMessage($row, $usage);
        }

        return ['history' => $rows, 'usages' => $usages];
    }

    /**
     * @param list<int> $historyIds
     * @return array<int, Usage>
     */
    public static function loadUsageByHistoryIds(array $historyIds): array
    {
        if ($historyIds === []) {
            return [];
        }

        $rows = UsageModel::query()
            ->whereIn('task_history_id', $historyIds)
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $usage = new Usage(
                inputTokens: (int) $row->input_tokens,
                outputTokens: (int) $row->output_tokens,
                reasoningTokens: (int) $row->reasoning_tokens,
                cachedTokens: (int) $row->cached_tokens,
                cacheCreationTokens: (int) $row->cache_creation_tokens,
                cacheReadTokens: (int) $row->cache_read_tokens,
                provider: (string) $row->provider,
                rawUsage: $row->raw_usage,
                driverMetaInfo: $row->driver_meta_info,
            );
            $result[(int) $row->task_history_id] = $usage;
        }

        return $result;
    }

    /**
     * Build the wire payload for a single history row, including the
     * sanitised content blocks and (when present) a sanitised usage subobject.
     *
     * Reasoning is reachable only via `content_blocks[].type` — `"thinking"`
     * for Anthropic, `"reasoning"` for the OpenAI Responses driver. The
     * legacy flat `reasoning` column was dropped from `task_history` in
     * favour of structured content blocks; clients that need reasoning must
     * filter the blocks list.
     *
     * `summarized_sequence_range` is set on the `summary` rows a compaction
     * writes and names the rows that summary stands in for. The chat UI
     * needs it to tell the compacted rows apart from the ones the model
     * still sees.
     *
     * @return array{
     *     sequence: int,
     *     role: string,
     *     content: string|null,
     *     content_blocks: list<array<string, mixed>>,
     *     attachments: list<array{media_id: string, kind: string}>|null,
     *     has_tool_calls: bool,
     *     tool_call_id: string|null,
     *     tool_name: string|null,
     *     summarized_sequence_range: string|null,
     *     usage?: array<string, mixed>
     * }
     */
    public static function buildHistoryMessage(TaskHistory $history, ?Usage $usage = null): array
    {
        $blocks = is_array($history->content_blocks) ? $history->content_blocks : [];
        $message = [
            'sequence'                  => $history->sequence,
            'role'                      => $history->role,
            'content'                   => $history->content,
            'content_blocks'            => self::sanitizeContentBlocksForApi($blocks),
            'attachments'               => self::sanitizeAttachmentsForApi($history->attachments),
            'has_tool_calls'            => $history->tool_call_payload !== null,
            'tool_call_id'              => $history->tool_call_id,
            'tool_name'                 => $history->tool_name,
            'summarized_sequence_range' => $history->summarized_sequence_range,
        ];

        if ($usage !== null) {
            $message['usage'] = self::sanitizeUsageForApi($usage);
        }

        return $message;
    }

    /**
     * Normalise the JSON-decoded `attachments` column into the strict
     * `{media_id: string, kind: string}` shape the chat UI consumes.
     * Drops unknown keys, rejects entries without `media_id`, and folds
     * any unknown `kind` value into `'text'` so the frontend never has
     * to branch on it.
     *
     * @param mixed $raw Value from the `attachments` JSON cast; null or
     *                   array expected.
     * @return list<array{media_id: string, kind: string}>|null
     */
    public static function sanitizeAttachmentsForApi(mixed $raw): ?array
    {
        if (!is_array($raw) || $raw === []) {
            return null;
        }
        $out = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $id = $entry['media_id'] ?? null;
            if (!is_string($id) || $id === '') {
                continue;
            }
            $kind = ($entry['kind'] ?? null) === 'image' ? 'image' : 'text';
            $out[] = ['media_id' => $id, 'kind' => $kind];
        }

        return $out === [] ? null : $out;
    }

    /**
     * Strips server-side-only fields so the admin UI never sees Anthropic
     * signatures or encrypted redacted-thinking payloads.
     *
     * A reasoning block's `metadata` is stripped at the same boundary:
     * it carries the provider-side item id and the raw summary parts,
     * which are the handle the provider correlates the item by. The
     * frontend renders the block's `text`, so nothing is lost.
     *
     * @param list<mixed> $blocks
     * @return list<array<string, mixed>>
     */
    public static function sanitizeContentBlocksForApi(array $blocks): array
    {
        $sanitized = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            unset($block['signature'], $block['data']);
            if (($block['type'] ?? '') === ContentBlock::TYPE_REASONING) {
                unset($block['metadata']);
            }
            $sanitized[] = $block;
        }

        return $sanitized;
    }

    /**
     * Security boundary for the per-message usage payload sent to the admin
     * UI. Strips `raw_usage` (the verbatim provider usage subobject, kept only
     * for on-disk forensics) and `driver_meta_info` (the catch-all bag that
     * may carry provider-defined fields the operator has no business seeing).
     *
     * The remaining fields are the six typed counters plus the `provider`
     * tag.
     *
     * @return array<string, int|string>
     */
    public static function sanitizeUsageForApi(Usage $usage): array
    {
        $raw = $usage->toArray();
        unset($raw['raw_usage'], $raw['driver_meta_info']);

        return $raw;
    }

    /**
     * Sums the six token counters across the provided usage payloads. Provider
     * tag and forensics bag are intentionally excluded.
     *
     * @param list<array<string, mixed>> $usages
     * @return array<string, int>
     */
    public static function aggregateUsage(array $usages): array
    {
        $totals = [
            'input_tokens' => 0,
            'output_tokens' => 0,
            'reasoning_tokens' => 0,
            'cached_tokens' => 0,
            'cache_creation_tokens' => 0,
            'cache_read_tokens' => 0,
        ];

        foreach ($usages as $usage) {
            foreach ($totals as $key => $_) {
                $totals[$key] += (int) ($usage[$key] ?? 0);
            }
        }

        return $totals;
    }
}
