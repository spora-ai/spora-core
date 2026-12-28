<?php

declare(strict_types=1);

namespace Spora\Agents;

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Models\Task;
use Spora\Services\Text\Utf8Sanitizer;

/**
 * SQL-side writer for task status transitions. Lives outside
 * {@see Orchestrator} so the orchestration class stays focused on
 * policy / state-machine concerns and the row-update shapes (continuation
 * fields, aborted_at stamp, status flip) are centralised here in one
 * place. Without this, every new transition would either duplicate the
 * UPDATE block or grow the orchestrator's method count past the
 * reviewer's threshold.
 *
 * Caller contract: methods on this class assume the caller already
 * holds `lockForUpdate()` on the target task row, and is inside the
 * open {@see Capsule::connection()->transaction()} if composition is
 * required. The class performs no transactional bookkeeping of its
 * own.
 */
final class TaskStatusWriter
{
    /**
     * Apply a status flip on $task while persisting the new user_prompt,
     * max_steps, and a step_count reset. Called by every branch of
     * `Orchestrator::continue()` — the RUNNING→ABORTED auto-abort, the
     * ABORTED→RUNNING/QUEUED resume, and the COMPLETED/FAILED→RUNNING/QUEUED
     * follow-ups.
     *
     * Continuing from a previously-failed task clears the retry chain
     * markers (`retry_of_task_id`, `retry_after`) and the failure
     * columns — same contract as {@see Orchestrator::retry()} so a
     * continue-press after a failure doesn't get stranded in
     * QUEUED by the worker's `retry_of_task_id IS NULL` claim
     * predicate. The previous status (`RUNNING`, `ABORTED`,
     * `COMPLETED`, `FAILED`) is otherwise preserved through the
     * transition.
     *
     * @param bool $clearAbortedAt true on ABORTED → RUNNING so the
     *                             column is wiped before the next loop
     * @param string|null $effort The resolved reasoning effort for this
     *                             turn; null sends nothing.
     */
    public function applyContinueTransition(
        Task $task,
        string $newPrompt,
        ?int $additionalSteps,
        string $targetStatus,
        bool $clearAbortedAt,
        ?string $effort,
    ): Task {
        $data = is_array($task->data) ? $task->data : [];

        if ($targetStatus === 'ABORTED') {
            $data['aborted_at'] = gmdate(Orchestrator::DB_TIMESTAMP_FORMAT);
        } elseif ($clearAbortedAt) {
            unset($data['aborted_at']);
        }

        // Cleared on every continue so a later manual abort doesn't inherit
        // the flag and mislabel itself in the chat banner.
        unset($data['max_steps_reached']);

        // A continued task starts a fresh batch. The previous batch's
        // sub-agent bookkeeping — the spawned-child ids, the expected count
        // and the batch-open flag — describes children this turn is not
        // waiting for. A stale expected count is not merely untidy: the
        // resume gate compares it against the spawned-id list, and a count
        // that no longer matches the list can never open, so the task sits
        // in AWAITING_SUB_AGENTS forever.
        unset($data['spawned_sub_task_ids']);
        unset($data['sub_agent_expected_count']);
        unset($data['sub_agent_batch_open']);

        // Drop the auto-retry chain markers and the failure columns —
        // mirrors Orchestrator::retry() so an aborted → continued task
        // is claimable by the main worker loop (`retry_of_task_id IS
        // NULL` predicate) and stops presenting as failed on the
        // dashboard. retry_count is preserved so the throttle still
        // remembers how many attempts have been used.
        // Empty array → JSON null so the column is rewritten (clearing
        // any leftover keys) instead of silently leaving the old payload
        // in place.
        $this->writeTransition($task, $targetStatus, $data, [
            'step_count'       => 0,
            'execution_revision' => $task->execution_revision + 1,
            'lease_owner'       => null,
            'lease_expires_at'  => null,
            'user_prompt'      => Utf8Sanitizer::scrubString($newPrompt),
            'max_steps'        => $additionalSteps !== null ? $additionalSteps : $task->max_steps,
            'retry_of_task_id' => null,
            'retry_after'      => null,
            'error_code'       => null,
            'error_message'    => null,
            'failure_reason'   => null,
            'effort'           => $effort,
        ]);

        return Task::find($task->id);
    }

    /**
     * Stamp `data.aborted_at` + flip status to ABORTED in a single UPDATE
     * so the {@see Orchestrator::abort()} path doesn't duplicate the
     * row-update SQL. Caller is responsible for the lockForUpdate
     * transaction.
     */
    public function abortTransition(Task $task): void
    {
        $data = is_array($task->data) ? $task->data : [];
        $data['aborted_at'] = gmdate(Orchestrator::DB_TIMESTAMP_FORMAT);
        $this->writeTransition($task, 'ABORTED', $data);
    }

    /**
     * System-initiated abort. Writes `data[$reasonKey] = $reasonValue`
     * alongside the ABORTED status flip so the frontend can distinguish
     * operator aborts from automatic ones.
     *
     * @param string $reasonKey e.g. `max_steps_reached`.
     */
    public function autoAbortTransition(Task $task, string $reasonKey, mixed $reasonValue): void
    {
        $data = is_array($task->data) ? $task->data : [];
        $data['aborted_at'] = gmdate(Orchestrator::DB_TIMESTAMP_FORMAT);
        $data[$reasonKey]   = $reasonValue;
        $this->writeTransition($task, 'ABORTED', $data);
    }

    /**
     * Apply a status flip on $task that resolves an AWAITING_INPUT → QUEUED
     * transition after the operator answered a pending question batch.
     * Mirrors {@see applyContinueTransition()} (same single-UPDATE shape)
     * so the resume path doesn't grow parallel SQL.
     *
     * `pending_state` is cleared on the caller side (the controller writes
     * the updated batch list before calling this method); the writer only
     * owns the status flip + data column shape.
     */
    public function applyAnswerTransition(Task $task): Task
    {
        $data = is_array($task->data) ? $task->data : [];
        $this->writeTransition($task, 'QUEUED', $data);

        return Task::find($task->id);
    }

    /**
     * Persist a task's new status + updated-at stamp + data column in one
     * place. Used by both {@see applyContinueTransition()} (which adds
     * prompt / max_steps / step_count on top) and {@see abortTransition()}
     * (status-only flip with aborted_at). Centralising the row layout
     * keeps the SQL UPDATE site small enough that a future column
     * doesn't double-edit half a dozen call sites.
     *
     * The write goes through the query builder, so it bypasses
     * `$fillable`: a column has to be named here to be written at all, and
     * a model-level `update()` on the same row would be silently dropped.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $extraColumns
     */
    private function writeTransition(Task $task, string $targetStatus, array $data, array $extraColumns = []): void
    {
        $row = array_merge(
            [
                'status'     => $targetStatus,
                'data'       => $data === [] ? null : json_encode($data, JSON_THROW_ON_ERROR),
                'updated_at' => gmdate(Orchestrator::DB_TIMESTAMP_FORMAT),
            ],
            $extraColumns,
        );
        Capsule::table('tasks')->where('id', $task->id)->update($row);
    }
}
