<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Spora\Agents\Orchestrator;
use Spora\Agents\OrchestratorConfig;
use Spora\Agents\ValueObjects\WorkerRuntimeMode;
use Spora\Console\Commands\TaskRunCommand;
use Spora\Core\Config;
use Spora\Core\Database;
use Spora\Core\SecurityManager;
use Spora\Drivers\DriverFactory;
use Spora\Drivers\LLMDriverInterface;
use Spora\Drivers\ValueObjects\LLMResponse;
use Spora\Drivers\ValueObjects\ToolCall as DriverToolCall;
use Spora\Metering\LlmCallRunner;
use Spora\Metering\NullUsageMeter;
use Spora\Metering\UsageMeterInterface;
use Spora\Models\Agent;
use Spora\Models\AgentTool;
use Spora\Models\LLMDriverConfiguration;
use Spora\Models\Task;
use Spora\Services\AgentServiceInterface;
use Spora\Services\LLMConfigService;
use Spora\Services\MercurePublisherInterface;
use Spora\Services\NotificationService;
use Spora\Services\SubAgentServiceInterface;
use Spora\Services\ToolConfigService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Fixtures\StubOutputTool;

defined('SQLITE_MEMORY') || define('SQLITE_MEMORY', ':memory:');
const PLUGINS_PATH = '/plugins';
const TEST_PASSWORD_RUN = 'Password1!';
const TEST_GLOBAL_CONFIG_NAME = 'Test Global Config';

function makeTextResponseDriver(string $content): LLMDriverInterface
{
    $driver = Mockery::mock(LLMDriverInterface::class);
    $driver->allows('complete')->andReturn(new LLMResponse(
        content: $content,
        toolCalls: [],
        inputTokens: 10,
        outputTokens: 20,
        completionId: 'test-completion',
    ));
    $driver->allows('getProviderName')->andReturn('mock');
    $driver->allows('getModelName')->andReturn('mock-model');

    return $driver;
}

function makeThrowingDriver(Throwable $e): LLMDriverInterface
{
    $driver = Mockery::mock(LLMDriverInterface::class);
    $driver->allows('complete')->andThrow($e);
    $driver->allows('getProviderName')->andReturn('mock');
    $driver->allows('getModelName')->andReturn('mock-model');

    return $driver;
}

function makeTaskRunCommandTester(Database $db): CommandTester
{
    $factory = Mockery::mock(DriverFactory::class);
    $container = Mockery::mock(ContainerInterface::class);
    $registry = new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH));
    $container->allows('get')->with(Config::class)->andReturn(new Config());
    $container->allows('get')->with(Database::class)->andReturn($db);
    $container->allows('get')->with(DriverFactory::class)->andReturn($factory);
    $container->allows('get')->with('tool_instances')->andReturn([]);
    $container->allows('get')->with(Spora\Settings\SettingsRegistry::class)->andReturn($registry);
    $container->allows('get')->with(Spora\Settings\SettingsRepository::class)->andReturn(
        new Spora\Settings\SettingsRepository(
            Mockery::mock(Spora\Core\SecurityManagerInterface::class),
            $registry,
        ),
    );
    $container->allows('get')->with(LLMConfigService::class)->andReturn(
        new LLMConfigService(Mockery::mock(Spora\Core\SecurityManagerInterface::class), []),
    );
    $container->allows('get')->with(LoggerInterface::class)->andReturn(
        Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing(),
    );
    $container->allows('get')->with(NotificationService::class)->andReturn(
        Mockery::mock(NotificationService::class)->shouldIgnoreMissing(),
    );
    $container->allows('get')->with(MercurePublisherInterface::class)->andReturn(
        Mockery::mock(MercurePublisherInterface::class)->shouldIgnoreMissing(),
    );
    $container->allows('get')->with(ToolConfigService::class)->andReturnNull();
    $container->allows('get')->with(AgentServiceInterface::class)->andReturnNull();
    $container->allows('get')->with(SubAgentServiceInterface::class)->andReturn(
        Mockery::mock(SubAgentServiceInterface::class)->shouldIgnoreMissing(),
    );
    $container->allows('get')->with(UsageMeterInterface::class)->andReturn(new NullUsageMeter());
    $container->allows('get')->with(LlmCallRunner::class)->andReturn(
        new LlmCallRunner($factory, new NullUsageMeter()),
    );

    /** @var Mockery\MockInterface&MercurePublisherInterface $mercure */
    $mercure = Mockery::mock(MercurePublisherInterface::class)->shouldIgnoreMissing();
    $command = new TaskRunCommand($db, $container, $mercure, WorkerRuntimeMode::Server);
    $command->setName('task:run');

    return new CommandTester($command);
}

// TaskRunCommand — task claiming

describe('TaskRunCommand — task claiming', function (): void {
    beforeEach(function (): void {
        $this->authService = bootAuthLayer();
        $this->userId = $this->authService->register('taskrun@example.com', TEST_PASSWORD_RUN, 'Taskrun');
        simulateLoggedInSession($this->userId, 'taskrun@example.com');

        $this->container = Mockery::mock(ContainerInterface::class);
        $this->container->allows('get')->with(Config::class)->andReturn(new Config([
            'SPORA_DB_DRIVER'   => 'sqlite',
            'SPORA_DB_PATH'     => SQLITE_MEMORY,
            'SPORA_LLM_TIMEOUT' => 300,
        ]));
        /** @var Mockery\MockInterface&MercurePublisherInterface $mockMercure */
        $mockMercure = Mockery::mock(MercurePublisherInterface::class)->shouldIgnoreMissing();
        $mockMercure->allows('publish')->andReturn(true);
        $mockMercure->allows('publishToUser')->andReturn(true);
        $this->container->allows('get')->with(NotificationService::class)->andReturn(
            Mockery::mock(NotificationService::class),
        );
        $this->container->allows('get')->with(LoggerInterface::class)->andReturn(
            Mockery::mock(LoggerInterface::class),
        );

        // Create a global LLM config for tests (tests mock the DriverFactory, so credentials don't matter)
        $this->llmConfig = LLMDriverConfiguration::create([
            'principal_id' => null,
            'name'          => TEST_GLOBAL_CONFIG_NAME,
            'driver_class'  => Spora\Drivers\OpenAICompatibleDriver::class,
            'settings'      => json_encode(['api_key' => 'test']),
            'is_global'     => true,
            'is_default'    => true,
            'context_window' => 128000,
            'max_tokens_output' => 4096,
        ]);
    });

    it('transitions a QUEUED task to RUNNING when claimed', function (): void {
        $agent = Agent::create([
            'principal_id' => createUserPrincipalPublic($this->userId),
            'name'      => 'TestAgent',
            'max_steps' => 10,
            'is_active' => true,
        ]);

        $task = Task::create([
            'agent_id'    => $agent->id,
            'principal_id' => createUserPrincipalPublic($this->userId),
            'trigger_user_id' => $this->userId,
            'status'      => 'QUEUED',
            'user_prompt' => 'Hello',
            'max_steps'   => 10,
            'step_count'  => 0,
        ]);

        $db = new Database(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
            new Spora\Plugins\PluginLoader([BASE_PATH . PLUGINS_PATH]),
        );
        $db->bootDatabaseConnectionOnly();

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with(Config::class)->andReturn(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
        );
        $container->allows('get')->with(Database::class)->andReturn($db);
        $container->allows('get')->with(NotificationService::class)->andReturn(
            Mockery::mock(NotificationService::class),
        );
        $container->allows('get')->with(MercurePublisherInterface::class)->andReturn(
            Mockery::mock(MercurePublisherInterface::class),
        );

        // Use a null driver — we only care about the claim, not the LLM call.
        $nullDriver = Mockery::mock(LLMDriverInterface::class);
        $nullDriver->allows('complete')->andReturn(new LLMResponse(
            content: null,
            toolCalls: [],
            inputTokens: 0,
            outputTokens: 0,
            completionId: 'null',
        ));
        $nullDriver->allows('getProviderName')->andReturn('mock');
        $nullDriver->allows('getModelName')->andReturn('mock-model');

        $nullFactory = Mockery::mock(DriverFactory::class);
        $nullFactory->allows('makeFromAgent')->andReturn($nullDriver);
        $container->allows('get')->with(DriverFactory::class)->andReturn($nullFactory);
        $container->allows('get')->with('tool_instances')->andReturn([]);
        // AppliesSettingsOverlay resolves these three; the mock container is
        // strict, so without them the command fails on an unexpected `get`.
        $container->allows('get')->with(Config::class)->andReturn(new Config());
        $container->allows('get')->with(Spora\Settings\SettingsRegistry::class)
            ->andReturn(new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)));
        $container->allows('get')->with(Spora\Settings\SettingsRepository::class)
            ->andReturn(new Spora\Settings\SettingsRepository(
                Mockery::mock(Spora\Core\SecurityManagerInterface::class),
                new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)),
            ));


        // Simulate what execute() does at the task claim step.
        $taskId = $task->id;
        $claimedTask = Capsule::connection()->transaction(function () use ($taskId): ?Task {
            /** @var Task|null $t */
            $t = Task::where('id', $taskId)
                ->where('status', 'QUEUED')
                ->lockForUpdate()
                ->first();

            if ($t === null) {
                return null;
            }

            $t->status = 'RUNNING';
            $t->save();

            return $t;
        });

        expect($claimedTask)->not->toBeNull()
            ->and($claimedTask->status)->toBe('RUNNING');
    });

    it('executes and requests LLMConfigService from the container', function (): void {
        $agent = Agent::create([
            'principal_id' => createUserPrincipalPublic($this->userId),
            'name'      => 'TestAgentTester',
            'max_steps' => 10,
            'is_active' => true,
        ]);

        $task = Task::create([
            'agent_id'    => $agent->id,
            'principal_id' => createUserPrincipalPublic($this->userId),
            'trigger_user_id' => $this->userId,
            'status'      => 'QUEUED',
            'user_prompt' => 'Hello',
            'max_steps'   => 10,
            'step_count'  => 0,
        ]);

        $db = new Database(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
            new Spora\Plugins\PluginLoader([BASE_PATH . PLUGINS_PATH]),
        );
        $db->bootDatabaseConnectionOnly();

        $textDriver = makeTextResponseDriver('Done');
        $factory = Mockery::mock(DriverFactory::class);
        $factory->allows('makeFromAgent')->andReturn($textDriver);

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with(Config::class)->andReturn(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
        );
        $container->allows('get')->with(Database::class)->andReturn($db);
        $container->allows('get')->with(DriverFactory::class)->andReturn($factory);
        $container->allows('get')->with('tool_instances')->andReturn([]);
        // AppliesSettingsOverlay resolves these three; the mock container is
        // strict, so without them the command fails on an unexpected `get`.
        $container->allows('get')->with(Config::class)->andReturn(new Config());
        $container->allows('get')->with(Spora\Settings\SettingsRegistry::class)
            ->andReturn(new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)));
        $container->allows('get')->with(Spora\Settings\SettingsRepository::class)
            ->andReturn(new Spora\Settings\SettingsRepository(
                Mockery::mock(Spora\Core\SecurityManagerInterface::class),
                new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)),
            ));

        $notificationMock = Mockery::mock(NotificationService::class);
        $notificationMock->allows('notifyTaskCompleted')->andReturnNull();
        $container->allows('get')->with(NotificationService::class)->andReturn($notificationMock);

        $mockSecurity = Mockery::mock(Spora\Core\SecurityManagerInterface::class);
        $realConfigService = new LLMConfigService($mockSecurity, []);
        $container->shouldReceive('get')->with(LLMConfigService::class)->once()->andReturn($realConfigService);
        $container->allows('get')->with(ToolConfigService::class)->andReturn(Mockery::mock(ToolConfigService::class));
        $container->allows('get')->with(MercurePublisherInterface::class)->andReturn(Mockery::mock(MercurePublisherInterface::class));
        $container->allows('get')->with(LoggerInterface::class)->andReturnUsing(static function (): LoggerInterface {
            $logger = Mockery::mock(LoggerInterface::class);
            $logger->shouldIgnoreMissing();
            return $logger;
        });
        $container->allows('get')->with(AgentServiceInterface::class)->andReturnNull();
        $container->allows('get')->with(SubAgentServiceInterface::class)->andReturn(Mockery::mock(SubAgentServiceInterface::class));
        // The worker builds its own Orchestrator and asks the container for
        // the metering collaborators; the mock container is strict.
        $container->allows('get')->with(UsageMeterInterface::class)->andReturn(new NullUsageMeter());
        $container->allows('get')->with(LlmCallRunner::class)
            ->andReturn(new LlmCallRunner($factory, new NullUsageMeter()));

        /** @var Mockery\MockInterface&MercurePublisherInterface $mercure */
        $mercure = Mockery::mock(MercurePublisherInterface::class)->shouldIgnoreMissing();
        $mercure->allows('publishUpdate')->andReturnNull();

        $command = new TaskRunCommand($db, $container, $mercure, WorkerRuntimeMode::Server);
        $command->setName('task:run');
        $tester = new CommandTester($command);

        $tester->execute(['taskId' => $task->id]);

        if ($tester->getStatusCode() !== 0) {
            throw new RuntimeException($tester->getDisplay());
        } expect($tester->getStatusCode())->toBe(0);

        $task->refresh();
        expect($task->status)->toBe('COMPLETED');
    });

    it('requests SubAgentServiceInterface from the container so the worker-mode resume hook fires', function (): void {
        // Regression: TaskRunCommand::buildOrchestrator() used to construct
        // the per-task Orchestrator without injecting SubAgentService, so
        // TickPhaseRunner::maybeResumeParentForChild short-circuited on
        // `$this->subAgent === null` and a sub-agent child completing in
        // worker mode (worker:run) never woke up its AWAITING_SUB_AGENTS
        // parent.
        $agent = Agent::create([
            'principal_id' => createUserPrincipalPublic($this->userId),
            'name'      => 'TestAgentSubAgent',
            'max_steps' => 10,
            'is_active' => true,
        ]);

        $task = Task::create([
            'agent_id'    => $agent->id,
            'principal_id' => createUserPrincipalPublic($this->userId),
            'trigger_user_id' => $this->userId,
            'status'      => 'QUEUED',
            'user_prompt' => 'Hello',
            'max_steps'   => 10,
            'step_count'  => 0,
        ]);

        $db = new Database(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
            new Spora\Plugins\PluginLoader([BASE_PATH . PLUGINS_PATH]),
        );
        $db->bootDatabaseConnectionOnly();

        $textDriver = makeTextResponseDriver('Done');
        $factory = Mockery::mock(DriverFactory::class);
        $factory->allows('makeFromAgent')->andReturn($textDriver);

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with(Config::class)->andReturn(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
        );
        $container->allows('get')->with(Database::class)->andReturn($db);
        $container->allows('get')->with(DriverFactory::class)->andReturn($factory);
        $container->allows('get')->with('tool_instances')->andReturn([]);
        // AppliesSettingsOverlay resolves these three; the mock container is
        // strict, so without them the command fails on an unexpected `get`.
        $container->allows('get')->with(Config::class)->andReturn(new Config());
        $container->allows('get')->with(Spora\Settings\SettingsRegistry::class)
            ->andReturn(new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)));
        $container->allows('get')->with(Spora\Settings\SettingsRepository::class)
            ->andReturn(new Spora\Settings\SettingsRepository(
                Mockery::mock(Spora\Core\SecurityManagerInterface::class),
                new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)),
            ));

        $notificationMock = Mockery::mock(NotificationService::class);
        $notificationMock->allows('notifyTaskCompleted')->andReturnNull();
        $container->allows('get')->with(NotificationService::class)->andReturn($notificationMock);

        $mockSecurity = Mockery::mock(Spora\Core\SecurityManagerInterface::class);
        $realConfigService = new LLMConfigService($mockSecurity, []);
        $container->allows('get')->with(LLMConfigService::class)->andReturn($realConfigService);
        $container->allows('get')->with(ToolConfigService::class)->andReturn(Mockery::mock(ToolConfigService::class));
        $container->allows('get')->with(MercurePublisherInterface::class)->andReturn(Mockery::mock(MercurePublisherInterface::class));
        $container->allows('get')->with(LoggerInterface::class)->andReturnUsing(static function (): LoggerInterface {
            $logger = Mockery::mock(LoggerInterface::class);
            $logger->shouldIgnoreMissing();
            return $logger;
        });
        $container->allows('get')->with(AgentServiceInterface::class)->andReturnNull();

        // The test asserts buildOrchestrator actually requests SubAgentService
        // — the fix is precisely this container call. `once()` makes the
        // mock fail if TaskRunCommand stops asking for it.
        $mockSubAgent = Mockery::mock(SubAgentServiceInterface::class);
        $container->shouldReceive('get')->with(SubAgentServiceInterface::class)->once()->andReturn($mockSubAgent);

        $container->allows('get')->with(UsageMeterInterface::class)->andReturn(new NullUsageMeter());
        $container->allows('get')->with(LlmCallRunner::class)
            ->andReturn(new LlmCallRunner($factory, new NullUsageMeter()));

        /** @var Mockery\MockInterface&MercurePublisherInterface $mercure */
        $mercure = Mockery::mock(MercurePublisherInterface::class)->shouldIgnoreMissing();
        $mercure->allows('publishUpdate')->andReturnNull();

        $command = new TaskRunCommand($db, $container, $mercure, WorkerRuntimeMode::Server);
        $command->setName('task:run');
        $tester = new CommandTester($command);

        $tester->execute(['taskId' => $task->id]);

        if ($tester->getStatusCode() !== 0) {
            throw new RuntimeException($tester->getDisplay());
        }
        expect($tester->getStatusCode())->toBe(0);
    });

    it('returns null when the task is not QUEUED', function (): void {
        $agent = Agent::create([
            'principal_id' => createUserPrincipalPublic($this->userId),
            'name'      => 'TestAgent2',
            'max_steps' => 10,
            'is_active' => true,
        ]);

        $task = Task::create([
            'agent_id'    => $agent->id,
            'principal_id' => createUserPrincipalPublic($this->userId),
            'trigger_user_id' => $this->userId,
            'status'      => 'RUNNING',
            'user_prompt' => 'Already running',
            'max_steps'   => 10,
            'step_count'  => 0,
        ]);

        $db = new Database(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
            new Spora\Plugins\PluginLoader([BASE_PATH . PLUGINS_PATH]),
        );
        $db->bootDatabaseConnectionOnly();

        $nullDriver = Mockery::mock(LLMDriverInterface::class);
        $nullDriver->allows('complete')->andReturn(new LLMResponse(
            content: null,
            toolCalls: [],
            inputTokens: 0,
            outputTokens: 0,
            completionId: 'null',
        ));
        $nullDriver->allows('getProviderName')->andReturn('mock');
        $nullDriver->allows('getModelName')->andReturn('mock-model');

        $nullFactory = Mockery::mock(DriverFactory::class);
        $nullFactory->allows('makeFromAgent')->andReturn($nullDriver);

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with(Config::class)->andReturn(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
        );
        $container->allows('get')->with(Database::class)->andReturn($db);
        $container->allows('get')->with(DriverFactory::class)->andReturn($nullFactory);
        $container->allows('get')->with('tool_instances')->andReturn([]);
        // AppliesSettingsOverlay resolves these three; the mock container is
        // strict, so without them the command fails on an unexpected `get`.
        $container->allows('get')->with(Config::class)->andReturn(new Config());
        $container->allows('get')->with(Spora\Settings\SettingsRegistry::class)
            ->andReturn(new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)));
        $container->allows('get')->with(Spora\Settings\SettingsRepository::class)
            ->andReturn(new Spora\Settings\SettingsRepository(
                Mockery::mock(Spora\Core\SecurityManagerInterface::class),
                new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)),
            ));

        $container->allows('get')->with(NotificationService::class)->andReturn(
            Mockery::mock(NotificationService::class),
        );
        $container->allows('get')->with(MercurePublisherInterface::class)->andReturn(
            Mockery::mock(MercurePublisherInterface::class),
        );

        $taskId = $task->id;
        $claimedTask = Capsule::connection()->transaction(function () use ($taskId): ?Task {
            /** @var Task|null $t */
            $t = Task::where('id', $taskId)
                ->where('status', 'QUEUED')
                ->lockForUpdate()
                ->first();

            if ($t === null) {
                return null;
            }

            $t->status = 'RUNNING';
            $t->save();

            return $t;
        });

        expect($claimedTask)->toBeNull();
    });
});

// TaskRunCommand — task processing via Orchestrator

describe('TaskRunCommand — orchestrator integration', function (): void {
    beforeEach(function (): void {
        $this->authService = bootAuthLayer();
        $this->userId = $this->authService->register('taskrun3@example.com', TEST_PASSWORD_RUN, 'Taskrun3');
        simulateLoggedInSession($this->userId, 'taskrun3@example.com');

        // Create a global LLM config for tests (tests mock the DriverFactory, so credentials don't matter)
        $this->llmConfig = LLMDriverConfiguration::create([
            'principal_id' => null,
            'name'          => TEST_GLOBAL_CONFIG_NAME,
            'driver_class'  => Spora\Drivers\OpenAICompatibleDriver::class,
            'settings'      => json_encode(['api_key' => 'test']),
            'is_global'     => true,
            'is_default'    => true,
            'context_window' => 128000,
            'max_tokens_output' => 4096,
        ]);
    });

    it('completes a task when the LLM returns a text response', function (): void {
        $agent = Agent::create([
            'principal_id' => createUserPrincipalPublic($this->userId),
            'name'                 => 'TestAgent3',
            'llm_driver_config_id' => $this->llmConfig->id,
            'max_steps'            => 10,
            'is_active'           => true,
        ]);

        $task = Task::create([
            'agent_id'    => $agent->id,
            'principal_id' => createUserPrincipalPublic($this->userId),
            'trigger_user_id' => $this->userId,
            'status'      => 'RUNNING',
            'user_prompt' => 'Hello',
            'max_steps'   => 10,
            'step_count'  => 0,
        ]);

        $db = new Database(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
            new Spora\Plugins\PluginLoader([BASE_PATH . PLUGINS_PATH]),
        );
        $db->bootDatabaseConnectionOnly();

        $textDriver = Mockery::mock(LLMDriverInterface::class);
        $textDriver->allows('complete')->andReturn(new LLMResponse(
            content: 'Hello! How can I help?',
            toolCalls: [],
            inputTokens: 10,
            outputTokens: 20,
            completionId: 'test-completion',
        ));
        $textDriver->allows('getProviderName')->andReturn('mock');
        $textDriver->allows('getModelName')->andReturn('mock-model');

        $factory = Mockery::mock(DriverFactory::class);
        $factory->allows('makeFromAgent')->andReturn($textDriver);

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with(Config::class)->andReturn(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
        );
        $container->allows('get')->with(Database::class)->andReturn($db);
        $container->allows('get')->with(DriverFactory::class)->andReturn($factory);
        $container->allows('get')->with('tool_instances')->andReturn([]);
        // AppliesSettingsOverlay resolves these three; the mock container is
        // strict, so without them the command fails on an unexpected `get`.
        $container->allows('get')->with(Config::class)->andReturn(new Config());
        $container->allows('get')->with(Spora\Settings\SettingsRegistry::class)
            ->andReturn(new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)));
        $container->allows('get')->with(Spora\Settings\SettingsRepository::class)
            ->andReturn(new Spora\Settings\SettingsRepository(
                Mockery::mock(Spora\Core\SecurityManagerInterface::class),
                new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)),
            ));

        $container->allows('get')->with(NotificationService::class)->andReturn(
            Mockery::mock(NotificationService::class),
        );

        $orchestrator = new Orchestrator(
            $factory,
            new OrchestratorConfig(),
        );

        $orchestrator->tick($task->id);
        $task->refresh();

        expect($task->status)->toBe('COMPLETED')
            ->and($task->final_response)->toBe('Hello! How can I help?');
    });

    it('marks a task FAILED when the LLM throws', function (): void {
        // Create a global LLM config in the same DB the agent will use
        $llmConfig = LLMDriverConfiguration::create([
            'principal_id' => null,
            'name'          => TEST_GLOBAL_CONFIG_NAME,
            'driver_class'  => Spora\Drivers\OpenAICompatibleDriver::class,
            'settings'      => json_encode(['api_key' => 'test']),
            'is_global'     => true,
            'is_default'    => true,
            'context_window' => 128000,
            'max_tokens_output' => 4096,
        ]);

        $agent = Agent::create([
            'principal_id' => createUserPrincipalPublic($this->userId),
            'name'                 => 'TestAgent4',
            'llm_driver_config_id' => $llmConfig->id,
            'max_steps'            => 10,
            'is_active'            => true,
        ]);

        $task = Task::create([
            'agent_id'    => $agent->id,
            'principal_id' => createUserPrincipalPublic($this->userId),
            'trigger_user_id' => $this->userId,
            'status'      => 'RUNNING',
            'user_prompt' => 'Fail me',
            'max_steps'   => 10,
            'step_count'  => 0,
        ]);

        $db = new Database(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
            new Spora\Plugins\PluginLoader([BASE_PATH . PLUGINS_PATH]),
        );
        $db->bootDatabaseConnectionOnly();

        $throwingDriver = Mockery::mock(LLMDriverInterface::class);
        $throwingDriver->allows('complete')
            ->andThrow(new RuntimeException('Intentional LLM failure'));
        $throwingDriver->allows('getProviderName')->andReturn('mock');
        $throwingDriver->allows('getModelName')->andReturn('mock-model');

        $factory = Mockery::mock(DriverFactory::class);
        $factory->allows('makeFromAgent')->andReturn($throwingDriver);

        $orchestrator = new Orchestrator(
            $factory,
            new OrchestratorConfig(),
        );

        try {
            $orchestrator->tick($task->id);
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toBe('Intentional LLM failure');
        }

        $task->refresh();
        expect($task->status)->toBe('FAILED');
    });

    it('only acts on the claim the worker started with', function (bool $newClaimArrived, bool $throws = true): void {
        $agent = Agent::create([
            'principal_id' => createUserPrincipalPublic($this->userId),
            'name' => $newClaimArrived ? 'TaskRunStaleClaimAgent' : 'TaskRunCurrentClaimAgent',
            'max_steps' => 10,
            'is_active' => true,
        ]);
        $task = Task::create([
            'agent_id' => $agent->id,
            'principal_id' => createUserPrincipalPublic($this->userId),
            'trigger_user_id' => $this->userId,
            'status' => 'QUEUED',
            'user_prompt' => $newClaimArrived ? 'Preserve the new claim' : 'Fail the current claim',
            'max_steps' => $throws ? 10 : 0,
            'step_count' => 0,
        ]);
        $db = new Database(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
            new Spora\Plugins\PluginLoader([BASE_PATH . PLUGINS_PATH]),
        );
        $db->bootDatabaseConnectionOnly();

        $injected = false;
        $replacementRevision = (int) $task->execution_revision + 1;
        Capsule::connection()->beforeExecuting(function (string $query) use (&$injected, $newClaimArrived, $replacementRevision, $throws, $task): void {
            $sql = strtolower(str_replace(['"', '`'], '', $query));

            if (!$newClaimArrived) {
                if (!$injected
                    && str_contains($sql, 'from tasks where id = ?')
                    && str_contains($sql, 'limit 1')
                    && !str_contains($sql, 'status in')) {
                    $injected = true;
                    throw new RuntimeException('worker tick failed');
                }
                return;
            }

            $matches = $throws
                ? str_contains($sql, 'from tool_calls where task_id = ?')
                : str_contains($sql, 'from tasks where') && str_contains($sql, 'execution_revision');
            if ($injected || !$matches) {
                return;
            }

            $injected = true;
            Task::whereKey($task->id)->update([
                'status' => 'RUNNING',
                'execution_revision' => $replacementRevision,
                'lease_owner' => 'new-worker-claim',
                'failure_reason' => 'leave the new claim alone',
            ]);
            if ($throws) {
                throw new RuntimeException('stale worker tick failed');
            }
        });

        $tester = makeTaskRunCommandTester($db);
        $tester->execute(['taskId' => $task->id]);

        $task->refresh();
        expect($injected)->toBeTrue()
            ->and($tester->getStatusCode())->toBe($throws ? Command::FAILURE : TaskRunCommand::TASK_RUN_COMMAND_ABORTED_EXIT);

        if ($newClaimArrived) {
            expect($task->status)->toBe('RUNNING')
                ->and($task->execution_revision)->toBe($replacementRevision)
                ->and($task->lease_owner)->toBe('new-worker-claim')
                ->and($task->failure_reason)->toBe('leave the new claim alone');
        } else {
            expect($task->status)->toBe('FAILED')
                ->and($task->failure_reason)->toBe('worker tick failed');
        }
    })->with([
        'matching running claim' => [false],
        'exception after a newer claim arrives' => [true],
        'tick returns after a newer claim arrives' => [true, false],
    ]);

    it('stops ticking when the task pauses for approval instead of spinning on it', function (): void {
        // A task paused for approval is quiescent: tick() returns without
        // changing anything. The worker must stop there — the approval
        // path re-queues the task and the daemon picks it up with a fresh
        // child. Looping over a paused task burns a core at 100% for as
        // long as the task waits for a human.
        $agent = Agent::create([
            'principal_id' => createUserPrincipalPublic($this->userId),
            'name'                 => 'ApprovalAgent',
            'llm_driver_config_id' => $this->llmConfig->id,
            'max_steps'            => 10,
            'is_active'           => true,
        ]);

        $task = Task::create([
            'agent_id'    => $agent->id,
            'principal_id' => createUserPrincipalPublic($this->userId),
            'trigger_user_id' => $this->userId,
            'status'      => 'QUEUED',
            'user_prompt' => 'Needs approval',
            'max_steps'   => 10,
            'step_count'  => 0,
        ]);

        // The agent must have the tool enabled, or the LLM's call names a
        // tool the agent does not have.
        AgentTool::insert([
            'agent_id'   => $agent->id,
            'tool_class' => StubOutputTool::class,
            'tool_name'  => 'stub_output',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $db = new Database(
            new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY]),
            new Spora\Plugins\PluginLoader([BASE_PATH . PLUGINS_PATH]),
        );
        $db->bootDatabaseConnectionOnly();

        // The tool's only operation requires approval by default, so the
        // first tick pauses the task instead of executing it.
        $driver = Mockery::mock(LLMDriverInterface::class);
        $driver->allows('complete')->andReturn(new LLMResponse(
            content: null,
            toolCalls: [new DriverToolCall('call_out', 'stub_output', ['key' => 'val'])],
            inputTokens: 10,
            outputTokens: 5,
            completionId: 'cmp_1',
        ));
        $driver->allows('getProviderName')->andReturn('mock');
        $driver->allows('getModelName')->andReturn('mock-model');

        $factory = Mockery::mock(DriverFactory::class);
        $factory->allows('makeFromAgent')->andReturn($driver);

        $container = Mockery::mock(ContainerInterface::class);
        $container->allows('get')->with(Config::class)->andReturn(new Config());
        $container->allows('get')->with(Database::class)->andReturn($db);
        $container->allows('get')->with(DriverFactory::class)->andReturn($factory);
        $container->allows('get')->with('tool_instances')->andReturn([new StubOutputTool()]);
        $container->allows('get')->with(Spora\Settings\SettingsRegistry::class)
            ->andReturn(new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)));
        $container->allows('get')->with(Spora\Settings\SettingsRepository::class)
            ->andReturn(new Spora\Settings\SettingsRepository(
                Mockery::mock(Spora\Core\SecurityManagerInterface::class),
                new Spora\Settings\SettingsRegistry(new Spora\Core\Paths(BASE_PATH)),
            ));
        $container->allows('get')->with(NotificationService::class)
            ->andReturn(Mockery::mock(NotificationService::class)->shouldIgnoreMissing());
        $container->allows('get')->with(ToolConfigService::class)->andReturnNull();
        $container->allows('get')->with(LLMConfigService::class)->andReturn(
            new LLMConfigService(Mockery::mock(Spora\Core\SecurityManagerInterface::class), []),
        );
        $container->allows('get')->with(MercurePublisherInterface::class)
            ->andReturn(Mockery::mock(MercurePublisherInterface::class)->shouldIgnoreMissing());
        $container->allows('get')->with(LoggerInterface::class)
            ->andReturn(Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing());
        $container->allows('get')->with(AgentServiceInterface::class)->andReturnNull();
        $container->allows('get')->with(SubAgentServiceInterface::class)
            ->andReturn(Mockery::mock(SubAgentServiceInterface::class)->shouldIgnoreMissing());

        $container->allows('get')->with(UsageMeterInterface::class)->andReturn(new NullUsageMeter());
        $container->allows('get')->with(LlmCallRunner::class)
            ->andReturn(new LlmCallRunner($factory, new NullUsageMeter()));

        $mercure = Mockery::mock(MercurePublisherInterface::class);
        $mercure->allows('publishForPrincipal')->andReturn(true);
        $mercure->allows('publishToUser')->andReturn(true);

        $command = new TaskRunCommand($db, $container, $mercure, WorkerRuntimeMode::Server);
        $command->setName('task:run');
        $tester = new CommandTester($command);

        // A loop that never ends would hang the suite instead of failing
        // it, so the query count is capped: exceeding the cap means the
        // worker kept ticking after the task went quiescent.
        $budget = 400;
        $guard  = new class {
            public int $queries = 0;
            public bool $live = true;
        };
        Capsule::connection()->beforeExecuting(function () use ($guard, $budget): void {
            if (!$guard->live) {
                return;
            }
            $guard->queries++;
            if ($guard->queries > $budget) {
                throw new RuntimeException('The worker kept ticking after the task paused for approval.');
            }
        });

        $tester->execute(['taskId' => $task->id]);
        $guard->live = false;

        expect($guard->queries)->toBeLessThan($budget);

        $task->refresh();
        expect($task->status)->toBe('PENDING_APPROVAL')
            ->and($tester->getStatusCode())->toBe(Command::FAILURE);
    });
});

// TaskRunCommand — abort handling (TASK_RUN_COMMAND_ABORTED_EXIT = 2)

describe('TaskRunCommand — abort handling', function (): void {

    it('TASK_RUN_COMMAND_ABORTED_EXIT equals 2 (distinct from FAILURE)', function (): void {
        // The ABORTED exit code is a contract — workers, process managers, and
        // deployment scripts distinguish it from both success and failure. A
        // regression here is a major operator-visible break.
        expect(TaskRunCommand::TASK_RUN_COMMAND_ABORTED_EXIT)->toBe(2);
        expect(Command::FAILURE)->toBe(1);
        expect(Command::SUCCESS)->toBe(0);
    });
});

// TaskRunCommand — tool config injection

describe('TaskRunCommand — tool config injection', function (): void {
    beforeEach(function (): void {
        $this->authService = bootAuthLayer();
        $this->userId = $this->authService->register('toolconfig@example.com', TEST_PASSWORD_RUN, 'ToolConfig');

        $this->llmConfig = LLMDriverConfiguration::create([
            'principal_id' => null,
            'name'          => TEST_GLOBAL_CONFIG_NAME,
            'driver_class'  => Spora\Drivers\OpenAICompatibleDriver::class,
            'settings'      => json_encode(['api_key' => 'test']),
            'is_global'     => true,
            'is_default'    => true,
            'context_window' => 128000,
            'max_tokens_output' => 4096,
        ]);

        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $this->security = new SecurityManager($key);
        $this->toolConfigService = new ToolConfigService(
            $this->security,
            new Monolog\Logger('test'),
            [Tests\Fixtures\TestTool::class],
        );

        // Set up LLMConfigService (required by LlmConfigResolver::getTemperatureFromSettings)
        $this->llmConfigService = new LLMConfigService(
            $this->security,
            [
                Spora\Drivers\OpenAICompatibleDriver::class,
                Spora\Drivers\AnthropicCompatibleDriver::class,
            ],
        );

        $this->agent = Agent::create([
            'principal_id' => createUserPrincipalPublic($this->userId),
            'name'                 => 'ToolConfigAgent',
            'llm_driver_config_id' => $this->llmConfig->id,
            'max_steps'            => 10,
            'is_active'            => true,
        ]);

        AgentTool::create([
            'agent_id'   => $this->agent->id,
            'tool_class' => Tests\Fixtures\TestTool::class,
            'tool_name'  => 'test_tool',
        ]);
    });

    it('buildToolDefinitions includes exposeToLlm settings in tool description when configured', function (): void {
        // Store expose_to_llm settings via ToolConfigService
        $this->toolConfigService->putAgentOverride(Tests\Fixtures\TestTool::class, $this->agent->id, [
            'allowed_target_agents'       => ['agent-1', 'agent-2'],
        ]);

        $emailTool = new Tests\Fixtures\TestTool();
        $capturingDriver = Mockery::mock(LLMDriverInterface::class);
        $capturingDriver->allows('complete')->andReturn(new LLMResponse(
            content: 'Done.',
            toolCalls: [],
            inputTokens: 10,
            outputTokens: 5,
            completionId: 'test',
        ));
        $capturingDriver->allows('getProviderName')->andReturn('mock');
        $capturingDriver->allows('getModelName')->andReturn('mock-model');

        $capturingFactory = Mockery::mock(DriverFactory::class);
        $capturingFactory->allows('makeFromAgent')->andReturn($capturingDriver);

        $mockNotification = Mockery::mock(NotificationService::class);
        $mockNotification->allows('notifyTaskCompleted')->andReturnNull();
        $mockNotification->allows('notifyTaskFailed')->andReturnNull();

        $orchestrator = new Orchestrator(
            $capturingFactory,
            new OrchestratorConfig(
                toolInstances: [$emailTool],
                notificationService: $mockNotification,
                mercure: Mockery::mock(MercurePublisherInterface::class),
                toolConfigService: $this->toolConfigService,
                llmConfigService: $this->llmConfigService,
            ),
        );

        $task = Task::create([
            'agent_id'    => $this->agent->id,
            'principal_id' => createUserPrincipalPublic($this->userId),
            'trigger_user_id' => $this->userId,
            'status'      => 'RUNNING',
            'user_prompt' => 'What can you do?',
            'max_steps'   => 10,
            'step_count'  => 0,
        ]);

        $orchestrator->tick($task->id);

        $reflection = new ReflectionClass($orchestrator);
        $method = $reflection->getMethod('buildToolDefinitions');
        $defs = $method->invoke($orchestrator, [Tests\Fixtures\TestTool::class], $this->agent->id, new Spora\Services\PrincipalContext($this->agent->principal_id, 'user', $this->userId, $this->userId));

        $emailDef = collect($defs)->firstWhere('function.name', 'test_tool');
        expect($emailDef)->not->toBeNull();
        expect($emailDef['function']['description'])->toContain('[Effective Configuration]');
        // The multi-select exposes agent IDs to LLM only when they resolve
        // to known agent names. With 'agent-1' / 'agent-2' as fake IDs the
        // formatter returns (not configured) — which is correct (the LLM
        // can't see user-controlled IDs from another tenant).
        expect($emailDef['function']['description'])->toContain('Allowed target agents: (not configured)');
    })->afterEach(fn() => Database::resetBootState());

    it('buildToolDefinitions shows (not configured) for unset exposeToLlm settings', function (): void {
        $emailTool = new Tests\Fixtures\TestTool();
        $capturingDriver = Mockery::mock(LLMDriverInterface::class);
        $capturingDriver->allows('complete')->andReturn(new LLMResponse(
            content: 'Done.',
            toolCalls: [],
            inputTokens: 10,
            outputTokens: 5,
            completionId: 'test',
        ));
        $capturingDriver->allows('getProviderName')->andReturn('mock');
        $capturingDriver->allows('getModelName')->andReturn('mock-model');

        $capturingFactory = Mockery::mock(DriverFactory::class);
        $capturingFactory->allows('makeFromAgent')->andReturn($capturingDriver);

        $mockNotification = Mockery::mock(NotificationService::class);
        $mockNotification->allows('notifyTaskCompleted')->andReturnNull();
        $mockNotification->allows('notifyTaskFailed')->andReturnNull();

        $orchestrator = new Orchestrator(
            $capturingFactory,
            new OrchestratorConfig(
                toolInstances: [$emailTool],
                notificationService: $mockNotification,
                mercure: Mockery::mock(MercurePublisherInterface::class),
                toolConfigService: $this->toolConfigService,
                llmConfigService: $this->llmConfigService,
            ),
        );

        $reflection = new ReflectionClass($orchestrator);
        $method = $reflection->getMethod('buildToolDefinitions');
        $defs = $method->invoke($orchestrator, [Tests\Fixtures\TestTool::class], $this->agent->id, new Spora\Services\PrincipalContext($this->agent->principal_id, 'user', $this->userId, $this->userId));

        $emailDef = collect($defs)->firstWhere('function.name', 'test_tool');
        expect($emailDef)->not->toBeNull();
        expect($emailDef['function']['description'])->toContain('[Effective Configuration]');
        expect($emailDef['function']['description'])->toContain('Allowed target agents: (not configured)');
        expect($emailDef['function']['description'])->toContain('Allowed target agents: (not configured)');
    })->afterEach(fn() => Database::resetBootState());
});

// TaskRunCommand — client-mode guard

describe('TaskRunCommand — client-mode guard', function (): void {

    it('exits with error in client mode', function (): void {
        // The server-mode daemon spawns task:run via proc_open; in client mode
        // that path is unreachable. Defense-in-depth: even an operator who
        // shells in and runs the command by hand must see a clear refusal.
        // Database is final, but the runtime-mode gate runs BEFORE the DB
        // is touched, so we pass a real Database instance and never boot it.
        $container = Mockery::mock(ContainerInterface::class);
        /** @var Mockery\MockInterface&MercurePublisherInterface $mercure */
        $mercure = Mockery::mock(MercurePublisherInterface::class)->shouldIgnoreMissing();

        $command = new TaskRunCommand(
            new Database(new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => SQLITE_MEMORY])),
            $container,
            $mercure,
            WorkerRuntimeMode::Client,
        );
        $command->setName('task:run');

        $tester = new CommandTester($command);
        $tester->execute(['taskId' => 1]);

        expect($tester->getStatusCode())->toBe(Command::FAILURE)
            ->and($tester->getDisplay())->toContain('client-worker mode');
    });
});
