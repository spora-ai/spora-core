<?php

declare(strict_types=1);

use Spora\AgentTemplates\AgentTemplateExporter;
use Spora\AgentTemplates\AgentTemplateImporter;
use Spora\AgentTemplates\AgentTemplateScanner;
use Spora\AgentTemplates\AgentTemplateValidator;
use Spora\Core\Paths;
use Spora\Http\AgentTemplateController;
use Spora\Models\Agent;
use Spora\Plugins\PluginLoader;
use Spora\Services\AgentService;
use Spora\Services\ToolConfigService;

function makeController(): AgentTemplateController
{
    $auth = bootAuthLayer();

    $key      = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $security = new Spora\Core\SecurityManager($key);
    $logger   = new Monolog\Logger('test');
    $toolClasses = [
        Spora\Tools\TimeTool::class,
        Spora\Tools\CalculatorTool::class,
        Spora\Tools\ReadUrlTool::class,
        Spora\Tools\PrincipalInfoTool::class,
        Spora\Tools\SubAgentTool::class,
    ];
    $toolConfig = new ToolConfigService($security, $logger, $toolClasses);
    $plugins = new PluginLoader([]);
    $paths = new Paths(BASE_PATH);
    $scanner = new AgentTemplateScanner(
        roots: $paths->agentTemplateRoots(),
    );
    $validator = new AgentTemplateValidator();
    $importer = new AgentTemplateImporter(
        $toolConfig,
        $plugins,
        $scanner,
        new Spora\AgentTemplates\AgentTemplateToolsApplier($toolConfig),
        new Spora\AgentTemplates\AgentTemplateAgentCreator(),
        new Spora\AgentTemplates\AgentTemplateAgentUpdater(),
        null,
        // The container wires the same service: the template's
        // `agent.default_effort` is checked against the target
        // configuration before it is written.
        makeEffortService(),
    );
    $exporter = new AgentTemplateExporter($plugins, $toolConfig, new Spora\Services\ToolConfigSchemaInspector());
    $agentService = new AgentService();

    return new AgentTemplateController($auth, $scanner, $validator, $importer, $exporter, $agentService);
}

beforeEach(function (): void {
    // Wipe user-owned tables and reset their auto-increment counters
    // before each test. `bootAuth()` below registers
    // `controller-test@example.com` — on SQLite the per-test `:memory:`
    // rebuild gives every test a fresh users table; on MariaDB the
    // per-worker DB persists so the second `register()` call trips the
    // email-unique key with `EmailTakenException`. The `import` test
    // also pins `agent.id == 1`, which needs the agents AUTO_INCREMENT
    // reset.
    Illuminate\Database\Capsule\Manager::table('agents')->delete();
    Illuminate\Database\Capsule\Manager::table('principals')->delete();
    Illuminate\Database\Capsule\Manager::table('users')->delete();
    if (Illuminate\Database\Capsule\Manager::connection()->getDriverName() !== 'sqlite') {
        Illuminate\Database\Capsule\Manager::statement('ALTER TABLE users AUTO_INCREMENT = 1');
        Illuminate\Database\Capsule\Manager::statement('ALTER TABLE principals AUTO_INCREMENT = 1');
        Illuminate\Database\Capsule\Manager::statement('ALTER TABLE agents AUTO_INCREMENT = 1');
    } else {
        Illuminate\Database\Capsule\Manager::statement("DELETE FROM sqlite_sequence WHERE name IN ('users', 'principals', 'agents')");
    }
    $this->userId = bootAuth(bootAuthLayer(), 'controller-test@example.com');
    $this->controller = makeController();
});

test('validatePayload returns 400 on invalid JSON', function (): void {
    $request = Symfony\Component\HttpFoundation\Request::create(
        '/api/v1/agent-templates/validate',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        'not json',
    );
    $response = $this->controller->validatePayload($request);
    expect($response->getStatusCode())->toBe(400);
    expect(json_decode($response->getContent(), true)['error']['code'])->toBe('INVALID_JSON');
});

test('validatePayload returns errors[] for a payload missing required fields', function (): void {
    $request = jsonRequest('POST', '/api/v1/agent-templates/validate', [
        'name' => 'Missing id and version',
    ]);
    $response = $this->controller->validatePayload($request);
    expect($response->getStatusCode())->toBe(200);
    $data = json_decode($response->getContent(), true)['data'];
    expect($data['valid'])->toBeFalse();
    $codes = array_column($data['errors'], 'code');
    expect($codes)->toContain('ID_REQUIRED');
    expect($codes)->toContain('VERSION_REQUIRED');
});

test('validatePayload returns valid:true and warnings[] for a complete payload', function (): void {
    $request = jsonRequest('POST', '/api/v1/agent-templates/validate', [
        'id' => 'ok', 'name' => 'OK', 'version' => '1.0.0',
        'agent' => ['max_steps' => 5, 'system_prompt' => 'be brief'],
        'tools' => [],
        'required_plugins' => [],
    ]);
    $response = $this->controller->validatePayload($request);
    $data = json_decode($response->getContent(), true)['data'];
    expect($data['valid'])->toBeTrue();
});

test('import returns 201 with an Agent payload + warnings on success', function (): void {
    $request = jsonRequest('POST', '/api/v1/agent-templates/import', [
        'id' => 'simple', 'name' => 'Simple', 'version' => '1.0.0',
        'agent' => ['max_steps' => 5, 'system_prompt' => 'x'],
        'tools' => [[
            'tool_class' => 'Spora\\Tools\\TimeTool',
            'enabled' => true,
            'operations' => [['name' => 'now', 'auto_approve' => true]],
        ]],
        'required_plugins' => [],
    ]);
    $response = $this->controller->import($request);
    expect($response->getStatusCode())->toBe(201);
    $data = json_decode($response->getContent(), true)['data'];
    expect($data['agent']['name'])->toBe('Simple');
    expect($data['agent']['id'])->toBe(1);
    expect($data['agent']['name'])->toBe('Simple');
    expect(count($data['tools_enabled']))->toBe(1);
});

test('import answers 403 for a user without CREATE_AGENT', function (): void {
    Spora\Models\User::where('id', $this->userId)->update(['roles_mask' => Spora\Auth\UserRole::CONSOLE]);
    $request = jsonRequest('POST', '/api/v1/agent-templates/import', [
        'id' => 'simple', 'name' => 'Simple', 'version' => '1.0.0',
        'agent' => ['max_steps' => 5, 'system_prompt' => 'x'],
        'tools' => [],
        'required_plugins' => [],
    ]);
    $response = $this->controller->import($request);
    expect($response->getStatusCode())->toBe(403);
    expect(json_decode($response->getContent(), true)['error']['code'])->toBe('FORBIDDEN');
});

test('import returns 422 VALIDATION_ERROR when validator reports errors', function (): void {
    $request = jsonRequest('POST', '/api/v1/agent-templates/import', [
        'name' => 'no id',
    ]);
    $response = $this->controller->import($request);
    expect($response->getStatusCode())->toBe(422);
    expect(json_decode($response->getContent(), true)['error']['code'])->toBe('VALIDATION_ERROR');
});

test('import returns 422 when the template names a default the configuration does not offer', function (): void {
    Spora\Models\LLMDriverConfiguration::create([
        'principal_id' => null,
        'name'         => 'Controller Template Config',
        'driver_class' => Spora\Drivers\OpenAICompatibleDriver::class,
        'settings'     => json_encode([
            'api_key'       => 'test',
            'model'         => 'gpt-5.5',
            'base_url'      => 'https://example.invalid',
            'effort_levels' => 'low',
        ]),
        'is_global'  => true,
        'is_default' => true,
    ]);

    $request = jsonRequest('POST', '/api/v1/agent-templates/import', [
        'id' => 'deep', 'name' => 'Deep', 'version' => '1.0.0',
        'agent' => ['system_prompt' => 'x', 'default_effort' => 'high'],
        'tools' => [],
        'required_plugins' => [],
    ]);
    $response = $this->controller->import($request);

    expect($response->getStatusCode())->toBe(422);

    $error = json_decode($response->getContent(), true)['error'];
    expect($error['code'])->toBe('EFFORT_LEVEL_UNSUPPORTED')
        ->and($error['message'])->toContain('Supported levels: low');

    expect(Agent::where('name', 'Deep')->count())->toBe(0);
});

test('import accepts a body with `principal_id` as API metadata, not a template field', function (): void {
    // Without the strip-before-validate fix, the validator would
    // reject the body under UNKNOWN_TOP_LEVEL_KEY 'principal_id'
    // because that key is not in the template ALLOWED_TOP_KEYS list.
    // The controller now pulls principal_id off before validation
    // and forwards the rest as a clean template payload.
    $request = jsonRequest('POST', '/api/v1/agent-templates/import', [
        'id' => 'meta-key', 'name' => 'Meta key', 'version' => '1.0.0',
        'agent' => ['max_steps' => 5, 'system_prompt' => 'meta key test'],
        'tools' => [],
        'required_plugins' => [],
        'principal_id' => null,
    ]);
    $response = $this->controller->import($request);
    expect($response->getStatusCode())->toBe(201);
    $data = json_decode($response->getContent(), true)['data'];
    expect($data['agent']['name'])->toBe('Meta key');
});

test('exportAgent returns 404 for an agent owned by another user', function (): void {
    $request = Symfony\Component\HttpFoundation\Request::create(
        '/api/v1/agents/9999/export',
        'GET',
    );
    $request->attributes->set('id', 9999);
    $response = $this->controller->exportAgent($request);
    expect($response->getStatusCode())->toBe(404);
});

test('exportAgent returns the template payload + inline_warning for an owned agent', function (): void {
    $agent = Agent::create([
        'principal_id' => createUserPrincipalPublic($this->userId),
        'name'      => 'Owned',
        'max_steps' => 5,
        'is_active' => true,
    ]);

    $request = Symfony\Component\HttpFoundation\Request::create(
        "/api/v1/agents/{$agent->id}/export",
        'GET',
    );
    $request->attributes->set('id', $agent->id);
    $response = $this->controller->exportAgent($request);
    expect($response->getStatusCode())->toBe(200);

    $data = json_decode($response->getContent(), true)['data'];
    expect($data['template']['name'])->toBe('Owned');
    expect($data['inline_warning'])->toContain('NOT included');
});

test('index lists the built-in core-assistant template', function (): void {
    $response = $this->controller->index();
    expect($response->getStatusCode())->toBe(200);
    $templates = json_decode($response->getContent(), true)['data']['templates'];
    $ids = array_column($templates, 'id');
    expect($ids)->toContain('core/core-assistant');
});

test('show() returns the full template for a namespaced id', function (): void {
    $request = Symfony\Component\HttpFoundation\Request::create(
        '/api/v1/agent-templates/core/core-assistant',
        'GET',
    );
    $request->attributes->set('id', 'core/core-assistant');
    $response = $this->controller->show($request);
    expect($response->getStatusCode())->toBe(200);
    $data = json_decode($response->getContent(), true)['data'];
    expect($data['template']['id'])->toBe('core/core-assistant');
});

test('show() returns 404 for a missing id', function (): void {
    $request = Symfony\Component\HttpFoundation\Request::create(
        '/api/v1/agent-templates/does-not-exist',
        'GET',
    );
    $request->attributes->set('id', 'does-not-exist');
    $response = $this->controller->show($request);
    expect($response->getStatusCode())->toBe(404);
});
