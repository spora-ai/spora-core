<?php

declare(strict_types=1);

namespace Spora\Console\Commands;

use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Container\ContainerInterface;
use Spora\Agents\Orchestrator;
use Spora\Agents\OrchestratorConfig;
use Spora\Agents\OrchestratorInterface;
use Spora\Agents\ValueObjects\WorkerRuntimeMode;
use Spora\Console\Concerns\AppliesSettingsOverlay;
use Spora\Core\Database;
use Spora\Drivers\DriverFactory;
use Spora\Metering\LlmCallRunner;
use Spora\Metering\UsageMeterInterface;
use Spora\Models\Task;
use Spora\Services\LLMConfigService;
use Spora\Services\MercurePublisherInterface;
use Spora\Services\NotificationService;
use Spora\Services\SubAgentServiceInterface;
use Spora\Services\Text\Utf8Sanitizer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Spawned via proc_open() by WorkerRunCommand in --daemon mode.
 * Each invocation is a fresh PHP interpreter — no shared static state.
 *
 * Usage: php bin/spora task:run {taskId}
 *
 * Exit codes:
 *   - 0 (`Command::SUCCESS`)        : task reached `COMPLETED`.
 *   - 1 (`Command::FAILURE`)        : driver / orchestrator exception,
 *                                     task forced to `FAILED`, or the
 *                                     task did not reach `COMPLETED` (e.g.
 *                                     left in `PENDING_APPROVAL`).
 *   - 2 (`TASK_RUN_COMMAND_ABORTED_EXIT`) : task reached `ABORTED`
 *                                     because the user clicked the abort
 *                                     affordance while the worker was
 *                                     mid-tick. Distinct from FAILURE —
 *                                     ABORTED is quiescent (resumable),
 *                                     FAILED is terminal.
 */
final class TaskRunCommand extends Command
{
    use AppliesSettingsOverlay;


    public const TASK_RUN_COMMAND_ABORTED_EXIT = 2;

    public function __construct(
        private readonly Database               $database,
        private readonly ContainerInterface     $container,
        private readonly MercurePublisherInterface $mercure,
        private readonly WorkerRuntimeMode      $workerRuntimeMode,
    ) {
        parent::__construct('task:run');
    }

    protected function configure(): void
    {
        $this->setDescription('Process a single task (spawned by the worker daemon).');
        $this->addArgument('taskId', InputArgument::REQUIRED, 'The ID of the task to process.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // The server-mode daemon spawns task:run via proc_open — in client mode
        // that path is unreachable. Gate here as defense-in-depth for operators
        // who invoke it manually from the CLI.
        if ($this->workerRuntimeMode === WorkerRuntimeMode::Client) {
            $this->writeClientModeError($output);
            return Command::FAILURE;
        }

        return $this->runTask($input, $output);
    }

    private function writeClientModeError(OutputInterface $output): void
    {
        $output->writeln('<error>task:run disabled: Spora is running in client-worker mode.</error>');
        $output->writeln('<comment>Tasks are driven by your browser. Use Retry from the UI instead.</comment>');
    }

    private function runTask(InputInterface $input, OutputInterface $output): int
    {
        $taskId = (int) $input->getArgument('taskId');

        $this->applyRuntimeSettings($this->container, $this->database);

        // Graceful SIGTERM / SIGINT handling — exit cleanly without DB corruption.
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, static fn() => exit(0));
            pcntl_signal(SIGINT, static fn() => exit(0));
        }

        // No separate log file — stdout/stderr go to parent's inherited file descriptors
        // so the process manager (systemd/supervisord) captures all child output centrally.
        $orchestrator = $this->buildOrchestrator();

        // Claim the task (QUEUED → RUNNING) inside a lock-safe transaction.
        $task = Capsule::connection()->transaction(function () use ($taskId): ?Task {
            /** @var Task|null $task */
            $task = Task::where('id', $taskId)
                ->whereIn('status', ['QUEUED', 'RUNNING'])
                ->lockForUpdate()
                ->first();

            if ($task === null) {
                return null;
            }

            if ($task->status === 'QUEUED') {
                $task->status = 'RUNNING';
                $task->save();
            }

            return $task;
        });

        if ($task === null) {
            $output->writeln(sprintf('<error>Task %d not found or already claimed.</error>', $taskId));
            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>Processing task %d...</info>', $taskId));

        // Notification is sent by Orchestrator.tick() — do not duplicate here.
        $claim = $task->matchingExecution();
        try {
            // The loop runs only while the task is RUNNING. A task that
            // pauses for approval (PENDING_APPROVAL) is quiescent —
            // tick() returns without touching it — and the approval path
            // re-queues the task, so the daemon picks it up with a fresh
            // child. Continuing to loop here would spin a core at 100% for
            // as long as the task waits for a human.
            while ($task?->status === 'RUNNING') {
                $orchestrator->tick($task->id);
                $task = (clone $claim)->first();
            }
        } catch (Throwable $e) {
            $claim->where('status', 'RUNNING')->update([
                'status' => 'FAILED',
                'failure_reason' => Utf8Sanitizer::scrubString($e->getMessage()),
            ]);
            // Notification is sent by Orchestrator.tick() catch block — do not duplicate here.
            $output->writeln(sprintf(
                '<error>Task %d failed with: %s</error>',
                $task->id,
                $e->getMessage(),
            ));
            return Command::FAILURE;
        }

        $finalStatus = $task?->status ?? 'ABORTED';
        $output->writeln(sprintf(
            '<info>Task %d finished with status: %s</info>',
            $task->id,
            $finalStatus,
        ));

        return match ($finalStatus) {
            'COMPLETED' => Command::SUCCESS,
            'ABORTED'   => self::TASK_RUN_COMMAND_ABORTED_EXIT,
            default     => Command::FAILURE,
        };
    }

    private function buildOrchestrator(): OrchestratorInterface
    {
        return new Orchestrator(
            $this->container->get(DriverFactory::class),
            new OrchestratorConfig(
                llmConfigService: $this->container->get(LLMConfigService::class),
                toolInstances: $this->container->get('tool_instances'),
                logger: $this->container->get(\Psr\Log\LoggerInterface::class),
                notificationService: $this->container->get(NotificationService::class),
                mercure: $this->mercure,
                toolConfigService: $this->container->get(\Spora\Services\ToolConfigService::class),
                agentService: $this->container->get(\Spora\Services\AgentServiceInterface::class),
                // Wire SubAgentService so the worker-mode batch-boundary hook
                // (executeApprovedPendingToolsForTask → maybeResumeParentFromBatchBoundary)
                // and the per-child hook (completeTaskWithResponse → maybeResumeParentForChild)
                // can wake up a parent in AWAITING_SUB_AGENTS once every spawned
                // sub-agent has reached a terminal state. Without this wiring
                // both hooks short-circuit on the null guard and the parent
                // stays AWAITING_SUB_AGENTS forever.
                subAgent: $this->container->get(SubAgentServiceInterface::class),
                // The worker builds its own Orchestrator, so the metering
                // collaborators come from the container here too — the
                // OrchestratorInterface binding covers the HTTP path only.
                usageMeter: $this->container->get(UsageMeterInterface::class),
                llmCallRunner: $this->container->get(LlmCallRunner::class),
            ),
        );
    }
}
