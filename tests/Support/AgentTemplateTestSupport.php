<?php

declare(strict_types=1);

/*
 * Lives in tests/Support (loaded once from tests/Pest.php) so individual
 * test files don't have to require one another — that pattern re-registers
 * the imported tests in the same Pest context and leaks shared state
 * (env mutations, Monolog buffers) across the suite.
 */

use Spora\AgentTemplates\AgentTemplateAgentCreator;
use Spora\AgentTemplates\AgentTemplateAgentUpdater;
use Spora\AgentTemplates\AgentTemplateImporter;
use Spora\AgentTemplates\AgentTemplateScanner;
use Spora\AgentTemplates\AgentTemplateSettingsApplier;
use Spora\AgentTemplates\AgentTemplateToolsApplier;
use Spora\Core\Paths;
use Spora\Plugins\PluginLoader;
use Spora\Services\ToolConfigService;

/**
 * Fixture plugin's tools() returns [Tests\Fixtures\TestTool].
 */
function makeToolsPluginLoader(): PluginLoader
{
    $loader = new PluginLoader([BASE_PATH . '/tests/Fixtures/plugins_with_tools'], null);
    $loader->boot();
    return $loader;
}

/**
 * Wires the importer with the same tool_classes set ContainerDefinitions
 * registers so the importer's plugin-missing detection sees the core tools.
 */
function makeImporter(?Spora\Services\AgentAdmissionPolicy $admission = null): AgentTemplateImporter
{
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
    $settingsApplier = new AgentTemplateSettingsApplier($toolConfig, null);
    $toolsApplier = new AgentTemplateToolsApplier($toolConfig, $settingsApplier);
    $agentCreator = new AgentTemplateAgentCreator(admission: $admission ?? new Spora\Services\AgentAdmissionPolicy());

    return new AgentTemplateImporter(
        $toolConfig,
        $plugins,
        new AgentTemplateScanner($paths->agentTemplateRoots()),
        $toolsApplier,
        $agentCreator,
        new AgentTemplateAgentUpdater(),
        null,
        // The container wires the same service: the template's
        // `agent.default_effort` is checked against the target
        // configuration before it is written.
        makeEffortService(),
    );
}
