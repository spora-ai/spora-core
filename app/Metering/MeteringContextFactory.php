<?php

declare(strict_types=1);

namespace Spora\Metering;

use Spora\Models\Task;

/**
 * Builds a {@see MeteringContext} from a task.
 *
 * A scheduled run carries `data.run_id`. Delegated tasks carry
 * `data.system_origin` so they retain the attribution without being treated
 * as the scheduled task by notification handling. That is what tells "a person asked for this"
 * apart from "the platform asked for this", and it is what decides whether
 * an individual can be charged alongside the owner.
 */
final class MeteringContextFactory
{
    public function forTask(Task $task): MeteringContext
    {
        return new MeteringContext(
            taskId: (int) $task->id,
            agentId: (int) $task->agent_id,
            principalId: (int) $task->principal_id,
            triggerUserId: $this->isSystemRun($task) || $task->trigger_user_id === null ? null : (int) $task->trigger_user_id,
            isSystemRun: $this->isSystemRun($task),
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

    private function isSystemRun(Task $task): bool
    {
        $data = $task->data;

        return is_array($data) && (isset($data['run_id']) || ($data['system_origin'] ?? false) === true);
    }
}
