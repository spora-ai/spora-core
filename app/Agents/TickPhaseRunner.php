<?php

declare(strict_types=1);

namespace Spora\Agents;

use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Spora\Agents\Exceptions\StaleTurnException;
use Spora\Agents\ValueObjects\HistoryMessageContext;
use Spora\Drivers\DriverFactory;
use Spora\Drivers\ValueObjects\LLMRequest;
use Spora\Drivers\ValueObjects\LLMResponse;
use Spora\Drivers\ValueObjects\ToolCall as DriverToolCall;
use Spora\Metering\Exceptions\UsageLimitExceededException;
use Spora\Metering\LlmCallRunner;
use Spora\Metering\MeteringContextFactory;
use Spora\Metering\NullUsageMeter;
use Spora\Models\Agent;
use Spora\Models\AgentTool;
use Spora\Models\Task;
use Spora\Models\ToolCall as ToolCallModel;
use Spora\Services\MercurePublisherInterface;
use Spora\Services\NotificationService;
use Spora\Services\PrincipalResolver;
use Spora\Services\ScrubDataUrls;
use Spora\Services\SubAgentServiceInterface;
use Spora\Services\Text\Utf8Sanitizer;
use Spora\Services\ToolCallSerializer;
use Throwable;

/**
 * Runs the three tick phases (claim → LLM call → write results) for the
 * orchestrator. Holds the orchestrator by reference to call back into
 * `appendHistory`, `tick`, `buildMessages`, `errorClassifier`,
 * `contextWindowRecovery`, and `retryScheduler` (mirrors
 * {@see ToolCallExecutor}).
 */
final class TickPhaseRunner
{
    /**
     * Every provider call leaves through the runner, so the meter sees each
     * one: the tokens a call costs are only knowable once it is answered.
     */
    public readonly LlmCallRunner $llmCallRunner;

    /**
     * @param list<object> $toolInstances
     */
    public function __construct(
        private readonly Orchestrator $orchestrator,
        private readonly DriverFactory $driverFactory,
        private readonly array $toolInstances,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?NotificationService $notificationService = null,
        private readonly ?MercurePublisherInterface $mercure = null,
        private readonly ?ToolCallSerializer $toolCallSerializer = null,
        private readonly ?SubAgentServiceInterface $subAgent = null,
        private readonly ?PrincipalResolver $principalResolver = null,
        ?LlmCallRunner $llmCallRunner = null,
        private ?ApprovedToolExecutor $approvedToolExecutor = null,
        public readonly LeaseGuard $leaseGuard = new LeaseGuard(),
    ) {
        $this->llmCallRunner = $llmCallRunner ?? new LlmCallRunner(
            $this->driverFactory,
            new NullUsageMeter(),
            new MeteringContextFactory(),
            $this->logger,
        );
    }

    /**
     * Set by Orchestrator::tick from the per-call OrchestratorConfig.
     * When `true`, the post-tool-batch recursive tick in
     * {@see handleToolCalls()} is suppressed — the orchestrator stops
     * after one LLM turn so the SPA sees the intermediate tool-call
     * batch. The browser's tick loop fires the next `/tick` when the
     * row is still QUEUED, picking up from where this tick stopped.
     *
     * Field (not method) so the orchestrator can flip it cheaply on
     * every outer tick call without a setter, and so the recursive
     * `Orchestrator::tick()` inherits it from the outermost call
     * automatically.
     */
    public bool $singleStep = false;

    /**
     * The executor for approved calls. Built here when the container did
     * not supply one, so a hand-built runner still works.
     */
    private function approvedToolExecutor(): ApprovedToolExecutor
    {
        return $this->approvedToolExecutor ??= new ApprovedToolExecutor($this->orchestrator);
    }

    public function runTick(int $taskId): void
    {
        $task = $this->lockRunningTaskForTick($taskId);
        if ($task === null) {
            return;
        }

        // Worker-mode pickup: run approved tools persisted with `executed_at IS NULL`
        // before the LLM round-trip so the next assistant message sees the results.
        $this->executeApprovedPendingToolsForTask($task);

        // After tool batch write — a slow tool batch must not let the lease
        // expire before the LLM turn starts.
        $this->leaseGuard->extend($taskId);

        // The tool above may have flipped the task out of RUNNING — the
        // `sub_agent` op suspends the parent (`status = AWAITING_SUB_AGENTS`)
        // before the child tick returns, and other ops can mark the task
        // COMPLETED or FAILED inline. The next batch-boundary hook (sync:
        // ApprovedBatchExecutor, worker: the same code path here) or the
        // per-child completion hook will resume the parent on a later tick
        // — this turn must NOT call the LLM, or the parent would advance
        // with a stale context and could complete without the child's
        // result ever landing in history.
        $currentStatus = Task::where('id', $taskId)->value('status');
        if ($currentStatus !== 'RUNNING') {
            return;
        }

        $this->dispatchLlmTurn($task);

        // After LLM response — extend so the next recursive tick (or the
        // post-approval pickup on the next daemon tick) does not race the
        // reaper.
        $this->leaseGuard->extend($taskId);
    }

    /**
     * Prepare the LLM request, dispatch it, and apply the response. Owns
     * the post-LLM abort re-check (a user abort that landed during the
     * provider round-trip) and the surrounding `increment/step_count`
     * bookkeeping — extracted from {@see runTick()} to keep that method
     * at ≤3 `return` statements.
     */
    private function dispatchLlmTurn(Task $task): void
    {
        try {
            $context = $this->prepareTickContext($task);
        } catch (RuntimeException $e) {
            if (!$task->matchingExecution()->where('status', 'RUNNING')->exists()) {
                return;
            }
            $this->orchestrator->errorClassifier->markTaskNoLlmConfiguration($task, $e);
            throw $e;
        }

        $guard = new AgentTurnGuard($task->agent_id);
        try {
            $this->dispatchAndApply($context, $guard);
        } finally {
            $guard->release();
        }
    }

    private function dispatchAndApply(array $context, AgentTurnGuard $guard): void
    {
        $task = $context['task'];
        try {
            $response = $this->dispatchLlmRequest($context, $guard);
        } catch (UsageLimitExceededException $e) {
            if ($task->matchingExecution()->whereIn('status', TaskLifecyclePolicy::IN_PROGRESS_STATUSES)->exists()) {
                $guard->acquire();
                $this->abortForUsageLimit($task, $e);
            }
            return;
        } catch (Throwable $e) {
            if (!$e instanceof StaleTurnException && $task->matchingExecution()->where('status', 'RUNNING')->exists()) {
                $guard->acquire();
                $this->handleTickFailure($task, $context, $e);
            }
            return;
        }

        // Abort-bail after the LLM round-trip: while we were waiting
        // on the provider to respond, the user may have hit the Abort
        // button. The status was RUNNING when we *started* the call,
        // but it is ABORTED now — without this re-check the loop would
        // process the LLM response as if the task were still running
        // and call completeTaskWithResponse, flipping status back to
        // COMPLETED and discarding the abort.
        $currentStatus = $task->matchingExecution()->value('status');
        if ($currentStatus !== 'RUNNING' || !$guard->stillHeld()) {
            $this->logger?->info('Tick bailed — model response no longer belongs to the active turn', [
                'task_id' => $task->id,
                'status'  => $currentStatus,
            ]);
            return;
        }

        try {
            $this->handleTickLlmResponse($context, $response);
        } catch (UsageLimitExceededException $e) {
            $this->abortForUsageLimit($task, $e);
        }
    }

    /**
     * Worker-mode pickup: runs rows in the post-approval / pre-execution
     * sentinel state (`status='APPROVED' AND executed_at IS NULL`) so the
     * daemon picks up the work that {@see ApprovedBatchExecutor::execute()}
     * deferred from the HTTP path.
     */
    private function executeApprovedPendingToolsForTask(Task $task): void
    {
        $pendingRows = ToolCallModel::where('task_id', $task->id)
            ->where('status', 'APPROVED')
            ->whereNull('executed_at')
            ->orderBy('id')
            ->get();

        if ($pendingRows->isEmpty()) {
            return;
        }

        $operationMap = ToolCallModel::where('task_id', $task->id)
            ->whereIn('status', ['PENDING_APPROVAL', 'AWAITING_FINAL_APPROVAL', 'APPROVED'])
            ->get(['provider_call_id', 'operation'])
            ->mapWithKeys(static function (ToolCallModel $row): array {
                $op = $row->getAttribute('operation');
                return is_string($op) && $op !== ''
                    ? [(string) $row->getAttribute('provider_call_id') => $op]
                    : [];
            })
            ->all();

        foreach ($pendingRows as $row) {
            $providerCallId = (string) $row->getAttribute('provider_call_id');
            $approvedArgs  = is_string($row->getAttribute('approved_arguments'))
                ? json_decode((string) $row->getAttribute('approved_arguments'), true, 512, JSON_THROW_ON_ERROR)
                : (array) $row->getAttribute('approved_arguments');
            $toolName      = (string) $row->getAttribute('tool_name');

            // The row's own operation first. A reused call id makes the map
            // ambiguous — it would name the other call's operation.
            $ownOperation = $row->getAttribute('operation');
            $operationName = is_string($ownOperation) && $ownOperation !== ''
                ? $ownOperation
                : ($operationMap[$providerCallId] ?? null);

            try {
                $this->approvedToolExecutor()->execute($task, $row, $providerCallId, $toolName, $approvedArgs, $operationName);
            } catch (UsageLimitExceededException $e) {
                // This phase runs before the provider call, so an over-limit
                // task fails without spending a token.
                $this->abortForUsageLimit($task, $e);
                return;
            }
        }

        // Worker-mode batch boundary — mirror the sync-mode boundary in
        // ApprovedBatchExecutor so the resume fires once per batch, never per-child.
        $this->maybeResumeParentFromBatchBoundary($task->id);
    }

    /**
     * Worker-mode batch boundary hook. Tolerates missing DI (no SubAgentService
     * wired) by no-op'ing, matching {@see maybeResumeParentForChild()}'s pattern.
     */
    private function maybeResumeParentFromBatchBoundary(int $parentTaskId): void
    {
        if ($this->subAgent === null) {
            return;
        }

        try {
            $this->subAgent->maybeResumeParentForParent($parentTaskId);
        } catch (Throwable $e) {
            $this->logger?->warning('SubAgentService::maybeResumeParentForParent failed at worker batch boundary', [
                'task_id'   => $parentTaskId,
                'exception' => $e->getMessage(),
            ]);
        }
    }


    private function lockRunningTaskForTick(int $taskId): ?Task
    {
        $taskRef = null;

        Capsule::connection()->transaction(function () use ($taskId, &$taskRef): void {
            $task = Task::where('id', $taskId)->lockForUpdate()->firstOrFail();

            if ($task->status !== 'RUNNING') {
                return;
            }

            if ($task->step_count >= $task->max_steps) {
                // The step cap is an automatic pause, not a failure — status
                // mirrors a manual abort so the follow-up flow covers continuation.
                $this->orchestrator->statusWriter->autoAbortTransition($task, 'max_steps_reached', true);
                return;
            }

            $taskRef = $task;
        });

        return $taskRef;
    }

    /**
     * @return array{
     *   task: Task,
     *   agent: Agent,
     *   enabledClasses: list<string>,
     *   contextWindow: int,
     *   maxTokensOutput: int,
     *   request: LLMRequest
     * }
     */
    private function prepareTickContext(Task $task): array
    {
        $agent = Agent::findOrFail($task->agent_id);
        $enabledClasses = AgentTool::where('agent_id', $agent->id)->pluck('tool_class')->toArray();

        $llmConfig = $this->orchestrator->llmConfigResolver->resolveLlmConfig($agent);

        $resolver = $this->principalResolver ?? new PrincipalResolver();
        $principalContext = $resolver->resolveForToolExecute($agent->id);

        $request = new LLMRequest(
            systemPrompt: $this->resolveSystemPrompt($agent),
            messages: $this->orchestrator->buildMessages($task->id),
            tools: $this->orchestrator->toolDefinitionBuilder->buildToolDefinitions($enabledClasses, $agent->id, $principalContext),
            contextWindow: $llmConfig['context_window'],
            maxTokens: $llmConfig['max_tokens_output'],
            temperature: $llmConfig['temperature'],
            effort: $task->effort,
        );

        return [
            'task'            => $task,
            'agent'           => $agent,
            'enabledClasses'  => $enabledClasses,
            'contextWindow'   => $llmConfig['context_window'],
            'maxTokensOutput' => $llmConfig['max_tokens_output'],
            'request'         => $request,
        ];
    }

    private function resolveSystemPrompt(Agent $agent): string
    {
        return ($agent->system_prompt !== null && $agent->system_prompt !== '')
            ? $agent->system_prompt
            : 'You are a helpful AI assistant.';
    }

    private function dispatchLlmRequest(array $context, AgentTurnGuard $guard): LLMResponse
    {
        $task = $context['task'];
        $active = $task->matchingExecution()->where('status', 'RUNNING');
        if ((clone $active)->increment('step_count') === 0) {
            throw new StaleTurnException();
        }

        // An abort can unblock a transfer while the driver or meter is
        // being prepared. Discard the old request even if the new owner
        // has already restarted the task.
        return $this->llmCallRunner->complete(
            $task,
            $context['agent'],
            $context['request'],
            static function () use ($active, $guard): void {
                // Acquire before rechecking so an abort cannot let a transfer
                // overtake the call between the check and provider dispatch.
                $guard->acquire();
                if (!$active->exists() || !$guard->stillHeld()) {
                    throw new StaleTurnException();
                }
            },
        );
    }

    /**
     * @param array{
     *   task: Task,
     *   agent: Agent
     * } $context
     */
    private function handleTickLlmResponse(array $context, LLMResponse $response): void
    {
        $task  = $context['task'];
        $agent = $context['agent'];

        if ($response->hasToolCalls()) {
            $this->recordAssistantToolCallBatch($task, $response);
            $this->handleToolCalls($task, $agent, $response->toolCalls);
            return;
        }

        $this->completeTaskWithResponse($task, $response);
    }

    private function recordAssistantToolCallBatch(Task $task, LLMResponse $response): void
    {
        // HistoryRowWriter does not scrub `content`, so scrub here — raw
        // would persist invalid UTF-8 and inline data: URLs. Blank
        // normalises to null so tool-only turns stay tool-only.
        $content = $response->content;
        $content = ($content === null || trim($content) === '')
            ? null
            : ScrubDataUrls::scrub(Utf8Sanitizer::scrubString($content));

        $this->orchestrator->appendHistory(
            taskId: $task->id,
            role: 'assistant',
            content: $content,
            context: new HistoryMessageContext(
                toolCallPayload: json_encode(
                    array_map(static fn(DriverToolCall $tc) => [
                        'id' => $tc->providerCallId,
                        'type' => 'function',
                        'function' => [
                            'name' => $tc->toolName,
                            // Normalize empty array [] to {} for strict providers
                            'arguments' => empty($tc->arguments) ? '{}' : json_encode($tc->arguments, JSON_THROW_ON_ERROR),
                        ],
                    ], $response->toolCalls),
                    JSON_THROW_ON_ERROR,
                ),
                inputTokens: $response->usage->inputTokens,
                outputTokens: $response->usage->outputTokens,
                contentBlocks: $response->contentBlocks,
                usage: $response->usage,
            ),
        );
    }

    private function completeTaskWithResponse(Task $task, LLMResponse $response): void
    {
        $this->orchestrator->appendHistory(
            taskId: $task->id,
            role: 'assistant',
            content: $response->content,
            context: new HistoryMessageContext(
                inputTokens: $response->usage->inputTokens,
                outputTokens: $response->usage->outputTokens,
                contentBlocks: $response->contentBlocks,
                usage: $response->usage,
            ),
        );

        $task->status         = 'COMPLETED';
        $task->final_response = Utf8Sanitizer::scrubString($response->content);
        $task->save();

        if (!isset($task->data['run_id'])) {
            $this->notificationService?->notifyTaskCompleted($task);
        }

        // If this task was a child of a parent waiting for sub-agents,
        // check whether the parent is ready to resume now that every
        // sibling has also terminated.
        $this->maybeResumeParentForChild($task->id);
    }

    /**
     * @param array{
     *   task: Task,
     *   agent: Agent
     * } $context
     */
    private function handleTickFailure(Task $task, array $context, Throwable $e): void
    {
        $active = $task->matchingExecution()->where('status', 'RUNNING');
        if (!(clone $active)->exists()) {
            return;
        }

        $taskId = $task->id;
        $this->logger?->error('tick() failed', [
            'task_id'         => $taskId,
            'exception_class' => get_class($e),
            'message'         => $e->getMessage(),
        ]);

        if ($this->orchestrator->errorClassifier->isContextWindowError($e)) {
            try {
                $this->orchestrator->contextWindowRecovery->tryCompactionAndRetry($task, $context['agent'], $e);
            } catch (UsageLimitExceededException $limit) {
                // Compaction must not retry a request the budget refused.
                $this->abortForUsageLimit($task, $limit);
            }
            return;
        }

        $errorCode = $this->orchestrator->errorClassifier->classifyError($e);
        $friendlyMsg = $this->orchestrator->errorClassifier->friendlyMessageForError($e, $errorCode);

        try {
            $updated = $active->update([
                'status'         => 'FAILED',
                'failure_reason' => Utf8Sanitizer::scrubString($e->getMessage()),
                'error_code'     => $errorCode,
                'error_message'  => Utf8Sanitizer::scrubString($friendlyMsg),
            ]);

            if ($updated > 0) {
                $failedTask = $task->matchingExecution()->where('status', 'FAILED')->first();
                if ($failedTask !== null) {
                    $this->notifyFailedAndScheduleRetry($failedTask, $errorCode);
                    // A terminal child lets the parent finish waiting, unless a retry is armed.
                    $this->maybeResumeParentForChild($taskId);
                }
            }
        } catch (Throwable) {
            // Ignore failure — DB itself may be unavailable.
        }

        throw $e;
    }

    /**
     * Fail the task because a hard usage decision stopped the run.
     *
     * The write is a compare-and-set on the statuses a run is still in:
     * another path may have ended the task already, and the loser of that
     * race must not overwrite the outcome. A parent waiting for its
     * sub-agents is in that set — quiescent, but its children are running
     * and the run is not over, so the limit has to reach it there too. No
     * retry is scheduled: a limit is terminal, and `USAGE_LIMIT_REACHED` is
     * not retryable.
     */
    private function abortForUsageLimit(Task $task, UsageLimitExceededException $e): void
    {
        $reason = $e->decision()->reason;

        $updated = $task->matchingExecution()
            ->whereIn('status', TaskLifecyclePolicy::IN_PROGRESS_STATUSES)
            ->update([
                'status'         => 'FAILED',
                'failure_reason' => Utf8Sanitizer::scrubString($reason),
                'error_code'     => 'USAGE_LIMIT_REACHED',
                'error_message'  => Utf8Sanitizer::scrubString($reason),
            ]);

        if ($updated === 0) {
            return;
        }

        $failedTask = $task->matchingExecution()->where('status', 'FAILED')->first();
        if ($failedTask === null) {
            return;
        }

        $this->closePendingApprovals($task->id, $reason);

        try {
            $this->notificationService?->notifyTaskFailed($failedTask);
        } catch (Throwable $notificationError) {
            $this->logger?->warning('Notification failed', [
                'task_id'   => $failedTask->id,
                'exception' => $notificationError->getMessage(),
            ]);
        }

        // A child task that failed still counts as "terminal" for the
        // parent's wait — the parent will resume with the failure message
        // as the tool result. Without this the parent stays
        // AWAITING_SUB_AGENTS after its last child is gone.
        $this->maybeResumeParentForChild($task->id);
    }

    /**
     * Close the task's still-pending approval rows.
     *
     * The task is terminal, so nothing will ever pick these up again — left
     * PENDING_APPROVAL they would show the operator a batch that can never
     * be answered. The write names the rows, not the provider call id: a
     * later proposal may reuse the id.
     */
    private function closePendingApprovals(int $taskId, string $reason): void
    {
        ToolCallModel::where('task_id', $taskId)
            ->where('status', 'PENDING_APPROVAL')
            ->update([
                'status'        => 'REJECTED',
                'rejected_at'   => date(Orchestrator::DB_TIMESTAMP_FORMAT),
                'rejected_by'   => null,
                'reject_reason' => $reason,
            ]);
    }

    private function notifyFailedAndScheduleRetry(Task $failedTask, string $errorCode): void
    {
        // The retry is armed BEFORE the failure is announced. The announce
        // is I/O — a notification row per user and a Mercure publish, which
        // waits out the publisher's timeout when the hub is wedged — and
        // every microsecond between the failed state and the arming is a
        // window in which a sibling's completion hook can read this child
        // as settled (terminal, no retry pending) and resume the parent
        // on a failure that is about to be retried.
        //
        // The scheduler swallows its own failures and logs them — a retry
        // that could not be armed must not fail the tick that reported
        // the failure. Arming first means the "Retry scheduled"
        // notification reaches the operator before the "Task failed" one.
        $this->orchestrator->retryScheduler->scheduleAutoRetry($failedTask, $errorCode);

        try {
            $this->notificationService?->notifyTaskFailed($failedTask);
        } catch (Throwable $e) {
            $this->logger?->warning('Notification failed', [
                'task_id'   => $failedTask->id,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    private function handleToolCalls(Task $task, Agent $agent, array $toolCalls): void
    {
        $handler = $this->makeBatchHandler();
        [$pendingApproval, $pendingInput] = $handler->dispatchToolCalls($task, $agent, $toolCalls);

        if ($pendingApproval === [] && $pendingInput === []) {
            $handler->completeTickAfterTools($task);
            return;
        }

        $handler->parkTaskForPending($task, $agent, $pendingApproval, $pendingInput);
    }

    private function makeBatchHandler(): ToolCallBatchHandler
    {
        $handler = new ToolCallBatchHandler(
            orchestrator: $this->orchestrator,
            logger: $this->logger,
            notificationService: $this->notificationService,
            mercure: $this->mercure,
            toolCallSerializer: $this->toolCallSerializer,
            toolInstances: $this->toolInstances,
            leaseGuard: $this->leaseGuard,
            subAgent: $this->subAgent,
        );
        $handler->singleStep = $this->singleStep;
        return $handler;
    }

    /**
     * Wrap the SubAgentService hook so existing call sites stay one-line.
     * Skips silently when DI wasn't wired (e.g. lightweight test harnesses
     * that don't construct SubAgentService).
     */
    private function maybeResumeParentForChild(int $childTaskId): void
    {
        if ($this->subAgent === null) {
            return;
        }

        try {
            $this->subAgent->maybeResumeParent($childTaskId);
        } catch (Throwable $e) {
            $this->logger?->warning('SubAgentService::maybeResumeParent failed', [
                'task_id'   => $childTaskId,
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
