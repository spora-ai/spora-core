<?php

declare(strict_types=1);

use Spora\Models\Agent;
use Spora\Models\AgentTool;
use Spora\Models\AgentToolOperationOverride;
use Spora\Models\AgentToolOverride;

beforeEach(function (): void {
    $this->importer = makeImporter();
    $this->userId = bootAuth(bootAuthLayer(), 'template-importer@example.com');
});

test('retries an import after a deadlock without duplicating warnings', function (): void {
    // The test harness opens a transaction. A deadlock must be retried by
    // the outermost transaction, so exercise the importer at that level.
    $connection = Illuminate\Database\Capsule\Manager::connection();
    $connection->commit();
    TestDatabaseFactory::markWorkerDbDirty();
    $this->importer = makeImporter(new Spora\Services\AgentAdmissionPolicy(static fn(): ?string => null));
    $attempts = 0;
    $previousDispatcher = AgentTool::getEventDispatcher();
    AgentTool::setEventDispatcher(new Illuminate\Events\Dispatcher());
    AgentTool::creating(static function () use (&$attempts): void {
        if (++$attempts === 1) {
            throw new RuntimeException('database is locked');
        }
    });

    try {
        $result = $this->importer->importPayload($this->userId, [
            'id' => 'retry', 'name' => 'Retry', 'version' => '1.0.0',
            'agent' => ['system_prompt' => 'x'],
            'tools' => [
                ['tool_class' => 'MissingTool', 'enabled' => true],
                ['tool_class' => Spora\Tools\TimeTool::class, 'enabled' => true],
            ],
        ]);
    } finally {
        if ($previousDispatcher === null) {
            AgentTool::unsetEventDispatcher();
        } else {
            AgentTool::setEventDispatcher($previousDispatcher);
        }
    }

    expect($attempts)->toBe(2)
        ->and(array_count_values(array_column($result->warnings, 'code'))['TOOL_PLUGIN_MISSING'])->toBe(1)
        ->and(Agent::where('name', 'Retry')->count())->toBe(1);
});

test('applyTemplate("core/core-assistant") creates the Agent and 4 enabled tool rows', function (): void {
    $result = $this->importer->applyTemplate($this->userId, 'core/core-assistant');

    expect($result->agent)->toBeInstanceOf(Agent::class);
    expect((int) $result->agent->user_id)->toBe($this->userId);
    expect($result->agent->name)->toBe('Spora Core Agent');

    $tools = AgentTool::where('agent_id', $result->agent->id)->get()->pluck('tool_class')->all();
    expect($tools)->toContain('Spora\\Tools\\TimeTool');
    expect($tools)->toContain('Spora\\Tools\\CalculatorTool');
    expect(count($tools))->toBe(2);
});

test('applyTemplate("core/core-assistant") persists per-operation auto_approve overrides', function (): void {
    $result = $this->importer->applyTemplate($this->userId, 'core/core-assistant');

    $nowOverride = AgentToolOperationOverride::where('agent_id', $result->agent->id)
        ->where('tool_class', 'Spora\\Tools\\TimeTool')
        ->where('operation', 'now')
        ->first();
    expect($nowOverride)->not->toBeNull();
    expect((int) $nowOverride->default_requires_approval)->toBe(0);
});

test('applyTemplate persists allow_followup from the agent{} block', function (): void {
    $result = $this->importer->applyTemplate($this->userId, 'core/core-assistant');
    expect((bool) $result->agent->allow_followup)->toBeTrue();
});

test('importPayload skips tools whose tool_class is not registered (TOOL_PLUGIN_MISSING warning)', function (): void {
    $raw = [
        'id' => 'mixed', 'name' => 'Mixed', 'version' => '1.0.0',
        'agent' => ['max_steps' => 5, 'system_prompt' => 'x'],
        'tools' => [
            ['tool_class' => 'Spora\\Tools\\TimeTool', 'enabled' => true, 'operations' => []],
            ['tool_class' => 'Spora\\Tools\\NoSuchTool\\Anywhere', 'enabled' => true, 'operations' => []],
        ],
        'required_plugins' => [],
    ];

    $result = $this->importer->importPayload($this->userId, $raw);

    $tools = AgentTool::where('agent_id', $result->agent->id)->get()->pluck('tool_class')->all();
    expect($tools)->toContain('Spora\\Tools\\TimeTool');
    expect($tools)->not->toContain('Spora\\Tools\\NoSuchTool\\Anywhere');

    $codes = array_column($result->warnings, 'code');
    expect($codes)->toContain('TOOL_PLUGIN_MISSING');
});

test('importPayload imports a renamed tool class under its new name', function (): void {
    $raw = [
        'id' => 'renamed', 'name' => 'Renamed', 'version' => '1.0.0',
        'agent' => ['max_steps' => 5, 'system_prompt' => 'x'],
        'tools' => [[
            'tool_class' => 'Spora\\Tools\\UserInfoTool',
            'enabled' => true,
            'operations' => [['name' => 'get_base_data', 'enabled' => true]],
        ]],
        'required_plugins' => [],
    ];

    $result = $this->importer->importPayload($this->userId, $raw);

    $tools = AgentTool::where('agent_id', $result->agent->id)->get();
    expect($tools)->toHaveCount(1);
    expect((string) $tools->first()->tool_class)->toBe('Spora\\Tools\\PrincipalInfoTool');

    $override = AgentToolOperationOverride::where('agent_id', $result->agent->id)
        ->where('tool_class', 'Spora\\Tools\\PrincipalInfoTool')
        ->where('operation', 'get_base_data')
        ->first();
    expect($override)->not->toBeNull();

    expect(array_column($result->warnings, 'code'))->not->toContain('TOOL_PLUGIN_MISSING');
});

test('importPayload emits PLUGIN_MISSING for required_plugins not loaded', function (): void {
    $raw = [
        'id' => 'with-plugin', 'name' => 'With Plugin', 'version' => '1.0.0',
        'agent' => ['max_steps' => 5, 'system_prompt' => 'x'],
        'tools' => [],
        'required_plugins' => ['spora-ai/spora-plugin-does-not-exist'],
    ];

    $result = $this->importer->importPayload($this->userId, $raw);
    $codes = array_column($result->warnings, 'code');
    expect($codes)->toContain('PLUGIN_MISSING');
});

test('importPayload refuses disabled tools (no row inserted)', function (): void {
    $raw = [
        'id' => 'no-row', 'name' => 'No Row', 'version' => '1.0.0',
        'agent' => ['max_steps' => 5, 'system_prompt' => 'x'],
        'tools' => [[
            'tool_class' => 'Spora\\Tools\\TimeTool',
            'enabled' => false,
            'operations' => [],
        ]],
        'required_plugins' => [],
    ];

    $result = $this->importer->importPayload($this->userId, $raw);
    $tools = AgentTool::where('agent_id', $result->agent->id)->get();
    expect(count($tools))->toBe(0);
});

test('applyTemplate throws when the template id is unknown', function (): void {
    expect(fn() => $this->importer->applyTemplate($this->userId, 'does-not-exist'))
        ->toThrow(RuntimeException::class);
});

test('importPayload accepts skills/agent-creation/example.json round-trip with zero errors', function (): void {
    // The example.json fixture is the worked example at the bottom of
    // skills/agent-creation/SKILL.md — it's what the LLM is told to copy
    // when assembling a new agent. The fixture references the Weather
    // plugin's WeatherApiTool which is NOT registered in the test
    // tool_classes list, so it produces a TOOL_PLUGIN_MISSING warning.
    // That is non-blocking (the warning is intentional, not a regression),
    // and required_plugins also produces PLUGIN_MISSING. The validator's
    // hard errors (UNKNOWN_*, *_PATTERN, *_INVALID) must NOT fire — the
    // schema is correct; only the runtime plugin lookup is ambiguous.
    $examplePath = BASE_PATH . '/skills/agent-creation/example.json';
    expect(is_file($examplePath))->toBeTrue();

    $payload = json_decode((string) file_get_contents($examplePath), true, 512, JSON_THROW_ON_ERROR);
    /** @var array<string, mixed> $payload */

    // Pre-flight: the example payload must validate cleanly on its own.
    // If the validator reports errors here, the skill's worked example is
    // already broken — fix it before publishing.
    $validation = (new Spora\AgentTemplates\AgentTemplateValidator())->validate($payload);
    expect($validation->errors())->toBe([]);

    $result = $this->importer->importPayload($this->userId, $payload);

    expect($result->agent)->toBeInstanceOf(Agent::class);
    expect($result->agent->name)->toBe('Weather Agent');

    $warningCodes = array_column($result->warnings, 'code');
    expect($warningCodes)->not->toContain('VERSION_PATTERN')
        ->and($warningCodes)->not->toContain('UNKNOWN_AGENT_KEY')
        ->and($warningCodes)->not->toContain('UNKNOWN_TOP_LEVEL_KEY');

    // The fixture intentionally references a plugin that is not loaded
    // here, so PLUGIN_MISSING and TOOL_PLUGIN_MISSING are the only
    // warnings — both are non-blocking by design.
    expect($warningCodes)->toContain('TOOL_PLUGIN_MISSING')
        ->and($warningCodes)->toContain('PLUGIN_MISSING');
});

test('importPayload without a tools block creates the agent row but skips tool activation', function (): void {
    // The LLM-facing create_agent path runs with no nested `tools` block;
    // the agent row should be created cleanly and toolsEnabled should be
    // empty so the LLM can call configure_tools separately to apply the
    // toolset.
    $raw = [
        'id' => 'no-tools', 'name' => 'No Tools', 'version' => '1.0.0',
        'agent' => ['max_steps' => 5, 'system_prompt' => 'x'],
        'required_plugins' => [],
    ];

    $result = $this->importer->importPayload($this->userId, $raw);

    expect($result->agent)->toBeInstanceOf(Agent::class);
    expect($result->agent->name)->toBe('No Tools');
    expect($result->toolsEnabled)->toBe([]);

    $tools = AgentTool::where('agent_id', $result->agent->id)->get();
    expect(count($tools))->toBe(0);
});

test('opt-in export settings round-trip through the importer without secrets', function (): void {
    $security = new Spora\Core\SecurityManager(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $toolConfig = new Spora\Services\ToolConfigService($security, new Monolog\Logger('test'), [Tests\Fixtures\TestTool::class]);
    $plugins = new Spora\Plugins\PluginLoader([]);
    $settingsApplier = new Spora\AgentTemplates\AgentTemplateSettingsApplier($toolConfig, null);
    $importer = new Spora\AgentTemplates\AgentTemplateImporter(
        $toolConfig,
        $plugins,
        new Spora\AgentTemplates\AgentTemplateScanner(
            (new Spora\Core\Paths(BASE_PATH))->agentTemplateRoots(),
        ),
        new Spora\AgentTemplates\AgentTemplateToolsApplier($toolConfig, $settingsApplier),
        new Spora\AgentTemplates\AgentTemplateAgentCreator(),
        new Spora\AgentTemplates\AgentTemplateAgentUpdater(),
    );
    $exporter = new Spora\AgentTemplates\AgentTemplateExporter(
        $plugins,
        $toolConfig,
        new Spora\Services\ToolConfigSchemaInspector(),
    );
    $source = Agent::create(['principal_id' => createUserPrincipalPublic($this->userId), 'name' => 'Settings Source', 'max_steps' => 5, 'is_active' => true]);
    AgentTool::create(['agent_id' => $source->id, 'tool_class' => Tests\Fixtures\TestTool::class, 'tool_name' => 'test']);
    $toolConfig->putAgentOverride(Tests\Fixtures\TestTool::class, (int) $source->id, [
        'api_key' => 'secret',
        'max_results' => '25',
        'allowed_target_agents' => '["1","2"]',
    ]);

    $payload = $exporter->export($source, true)['template']->raw();
    $result = $importer->importPayload($this->userId, $payload);
    $settings = $toolConfig->getRawAgentOverride(Tests\Fixtures\TestTool::class, (int) $result->agent->id);

    expect($settings)->toMatchArray(['max_results' => '25', 'allowed_target_agents' => '["1","2"]'])
        ->and($settings)->not->toHaveKey('api_key')
        ->and($result->toolsEnabled[0]['settings_applied'])->toBe(2);
});

test('missing skill slugs warn and are dropped from imported settings', function (): void {
    $security = new Spora\Core\SecurityManager(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $toolConfig = new Spora\Services\ToolConfigService($security, new Monolog\Logger('test'), [Spora\Tools\SkillTool::class]);
    $settingsApplier = new Spora\AgentTemplates\AgentTemplateSettingsApplier($toolConfig, new Spora\Skills\SkillProviderRegistry([]));
    $importer = new Spora\AgentTemplates\AgentTemplateImporter(
        $toolConfig,
        new Spora\Plugins\PluginLoader([]),
        new Spora\AgentTemplates\AgentTemplateScanner(),
        new Spora\AgentTemplates\AgentTemplateToolsApplier($toolConfig, $settingsApplier),
        new Spora\AgentTemplates\AgentTemplateAgentCreator(),
        new Spora\AgentTemplates\AgentTemplateAgentUpdater(),
    );
    $raw = [
        'id' => 'skills', 'name' => 'Skills', 'version' => '1.0.0',
        'agent' => ['system_prompt' => 'x'],
        'tools' => [[
            'tool_class' => Spora\Tools\SkillTool::class,
            'enabled' => true,
            'operations' => [],
            'settings' => ['allowed_skills' => ['weather']],
        ]],
    ];

    $result = $importer->importPayload($this->userId, $raw);
    $settings = $toolConfig->getRawAgentOverride(Spora\Tools\SkillTool::class, (int) $result->agent->id);
    $warning = collect($result->warnings)->firstWhere('code', 'SKILL_MISSING');

    expect($settings['allowed_skills'])->toBe('[]')
        ->and($warning['path'])->toBe('tools[0].settings.allowed_skills');
});

test('settings are not applied when the tool plugin is missing', function (): void {
    $raw = [
        'id' => 'missing', 'name' => 'Missing', 'version' => '1.0.0',
        'agent' => ['system_prompt' => 'x'],
        'tools' => [[
            'tool_class' => 'Missing\\Plugin\\Tool',
            'enabled' => true,
            'operations' => [],
            'settings' => ['anything' => 'value'],
        ]],
    ];

    $result = $this->importer->importPayload($this->userId, $raw);

    expect(array_column($result->warnings, 'code'))->toContain('TOOL_PLUGIN_MISSING')
        ->and(AgentToolOverride::where('agent_id', $result->agent->id)->count())->toBe(0);
});

test('applyToAgent revokes a tool the template disables', function (): void {
    // The `agent_tools` row is the enablement gate the executor checks
    // before every call, and the operation overrides are the permissions
    // that ride on it. A template that disables the tool has to take both
    // away — reporting a successful update while leaving them behind
    // keeps the tool executable.
    $agent = Agent::create([
        'principal_id' => createUserPrincipalPublic($this->userId),
        'name'         => 'Revoke Target',
        'max_steps'    => 5,
        'is_active'    => true,
    ]);
    AgentTool::create([
        'agent_id'  => $agent->id,
        'tool_class' => 'Spora\\Tools\\TimeTool',
        'tool_name'  => 'time',
    ]);
    AgentToolOperationOverride::create([
        'agent_id'                  => $agent->id,
        'tool_class'                => 'Spora\\Tools\\TimeTool',
        'operation'                 => 'now',
        'enabled'                   => 1,
        'default_requires_approval' => 0,
    ]);

    $template = new Spora\AgentTemplates\AgentTemplate([
        'id' => 'revoke', 'name' => 'Revoke', 'version' => '1.0.0',
        'agent' => ['system_prompt' => 'x'],
        'tools' => [[
            'tool_class' => 'Spora\\Tools\\TimeTool',
            'enabled'    => false,
            'operations' => [],
        ]],
    ], source: 'uploaded');

    $this->importer->applyToAgent((int) $agent->id, $template);

    expect(AgentTool::where('agent_id', $agent->id)
        ->where('tool_class', 'Spora\\Tools\\TimeTool')
        ->count())->toBe(0)
        ->and(AgentToolOperationOverride::where('agent_id', $agent->id)
            ->where('tool_class', 'Spora\\Tools\\TimeTool')
            ->count())->toBe(0);
});

test('applyToAgent leaves a tool the template does not name alone', function (): void {
    $agent = Agent::create([
        'principal_id' => createUserPrincipalPublic($this->userId),
        'name'         => 'Untouched Target',
        'max_steps'    => 5,
        'is_active'    => true,
    ]);
    AgentTool::create([
        'agent_id'  => $agent->id,
        'tool_class' => 'Spora\\Tools\\TimeTool',
        'tool_name'  => 'time',
    ]);

    $template = new Spora\AgentTemplates\AgentTemplate([
        'id' => 'untouched', 'name' => 'Untouched', 'version' => '1.0.0',
        'agent' => ['system_prompt' => 'x'],
        'tools' => [[
            'tool_class' => 'Spora\\Tools\\CalculatorTool',
            'enabled'    => true,
            'operations' => [],
        ]],
    ], source: 'uploaded');

    $this->importer->applyToAgent((int) $agent->id, $template);

    expect(AgentTool::where('agent_id', $agent->id)
        ->where('tool_class', 'Spora\\Tools\\TimeTool')
        ->count())->toBe(1);
});
