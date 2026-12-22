<?php

declare(strict_types=1);

namespace Spora\Metering;

use Spora\Models\Task;

/**
 * Builds a {@see MeteringContext} from a task.
 *
 * A scheduled run carries `data.run_id`. Delegated tasks carry
 * `data.system_origin` so they retain the attribution without being treated
 * as the scheduled task by notification handling. A human follow-up on
 * either kind carries the sender for that turn separately from the starter.
 */
final class MeteringContextFactory
{
    public function forTask(Task $task): MeteringContext
    {
        $scheduled = $task->hasScheduledOrigin();
        $userId = $scheduled ? $task->meteringUserId() : $task->triggerUserId();
        return new MeteringContext(
            taskId: (int) $task->id,
            agentId: (int) $task->agent_id,
            principalId: (int) $task->principal_id,
            triggerUserId: $userId,
            isSystemRun: $scheduled && $userId === null,
        );
    }

    /**
     * Null when the task does not exist — a task deleted mid-tick cannot be
     * metered, and a meter that cannot be asked must not stop the work it
     * was supposed to measure.
     */
    public function forTaskId(int $taskId): ?MeteringContext
    {
        $task = Task::find($taskId);

        return $task === null ? null : $this->forTask($task);
    }

}
