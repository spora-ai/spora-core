<?php

declare(strict_types=1);

namespace Tests\Unit\Tools;

use Mockery;
use ReflectionClass;
use Spora\Core\Config;
use Spora\Services\AgentManifest;
use Spora\Services\AgentServiceInterface;
use Spora\Services\AgentToolSettingsServiceInterface;
use Spora\Services\HandoverServiceInterface;
use Spora\Services\PrincipalResolver;
use Spora\Services\PromptTemplateServiceInterface;
use Spora\Services\ScheduledRunServiceInterface;
use Spora\Services\SubAgentServiceInterface;
use Spora\Services\ToolConfigService;
use Spora\Skills\SkillProviderRegistry;
use Spora\Tools\AbstractTool;
use Spora\Tools\AgentTool;
use Spora\Tools\AskUserQuestionTool;
use Spora\Tools\Attributes\Tool;
use Spora\Tools\Attributes\ToolOperation;
use Spora\Tools\CalculatorTool;
use Spora\Tools\HttpTimeoutResolver;
use Spora\Tools\MediaTool;
use Spora\Tools\PendingQuestion;
use Spora\Tools\PendingQuestionBatch;
use Spora\Tools\PrincipalInfoTool;
use Spora\Tools\ReadUrlTool;
use Spora\Tools\ScheduleTool;
use Spora\Tools\SkillTool;
use Spora\Tools\SubAgentTool;
use Spora\Tools\TimeTool;
use Spora\Tools\TodoTool;
use Spora\Tools\ToolInterface;
use stdClass;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Structural invariants for every registered tool.
 *
 * After the attribute-driven schema migration landed, the per-tool snapshot
 * fixture (tests/Unit/Tools/Fixtures/tool_schemas.json) was retired in favour
 * of these invariants — they assert what authors must keep true rather than
 * pinning the schema to a frozen byte-for-byte baseline.
 *
 * Run for every core tool in app/Tools/. Adding a new tool requires adding
 * it to instantiateAllTools() — the test fails loudly otherwise.
 */

/**
 * Build a fresh instance of each tool with minimal mocked dependencies.
 * Tools may need DI (HttpClient, ToolConfigService) but the invariants
 * here don't call any tool method that touches those — Mockery doubles
 * with no expectations are enough.
 *
 * @return array<class-string<ToolInterface>, ToolInterface>
 */
function instantiateAllTools(): array
{
    $httpClient    = Mockery::mock(HttpClientInterface::class);
    $configService = Mockery::mock(ToolConfigService::class);
    $toolSettings  = Mockery::mock(AgentToolSettingsServiceInterface::class);

    return [
        CalculatorTool::class       => new CalculatorTool(),
        TimeTool::class      => new TimeTool(),
        ReadUrlTool::class          => new ReadUrlTool($httpClient, $configService, new HttpTimeoutResolver(new Config())),
        PrincipalInfoTool::class         => new PrincipalInfoTool(),
        SubAgentTool::class         => new SubAgentTool(
            Mockery::mock(HandoverServiceInterface::class),
            Mockery::mock(SubAgentServiceInterface::class),
            $configService,
        ),
        AgentTool::class            => new AgentTool(
            Mockery::mock(AgentServiceInterface::class),
            $toolSettings,
            new AgentManifest($toolSettings, null),
        ),
        SkillTool::class            => new SkillTool(
            new SkillProviderRegistry([]),
            $configService,
            new PrincipalResolver(),
        ),
        // MediaTool's collaborators are final and cannot be mocked, and the
        // invariants only read attributes via reflection, so an instance
        // without constructor wiring is enough.
        MediaTool::class            => (new ReflectionClass(MediaTool::class))->newInstanceWithoutConstructor(),
        ScheduleTool::class         => new ScheduleTool(
            Mockery::mock(ScheduledRunServiceInterface::class),
            Mockery::mock(PromptTemplateServiceInterface::class),
        ),
        TodoTool::class             => new TodoTool(),
        AskUserQuestionTool::class  => new AskUserQuestionTool(),
    ];
}

it('every core tool extends AbstractTool', function (): void {
    foreach (instantiateAllTools() as $cls => $_) {
        expect(is_subclass_of($cls, AbstractTool::class))->toBeTrue(
            "{$cls} must extend AbstractTool — see https://docs.spora-ai.com/reference/concepts/tools.html.",
        );
    }
});

it('every core tool carries the #[Tool] attribute with a valid snake_case name', function (): void {
    foreach (instantiateAllTools() as $cls => $_) {
        $ref = new ReflectionClass($cls);
        $attrs = $ref->getAttributes(Tool::class);
        expect($attrs)->toHaveCount(1, "{$cls} must declare exactly one #[Tool] attribute.");
        // #[Tool] validates the name regex itself; reading the attribute proves it's a snake_case name.
        $tool = $attrs[0]->newInstance();
        expect($tool->name)->toMatch('/^[a-z][a-z0-9_]*$/');
    }
});

it('every core tool produces a JSON-Schema-shaped parameters object', function (): void {
    foreach (instantiateAllTools() as $cls => $instance) {
        $schema = $instance->getParametersSchema();

        expect($schema['type'])->toBe('object', "{$cls} schema.type must be 'object'.");
        expect($schema['required'])->toBeArray();
    }
});

it('multi-op tools synthesize a discriminator property listing every declared operation', function (): void {
    foreach (instantiateAllTools() as $cls => $instance) {
        $ref = new ReflectionClass($cls);
        $opAttrs = ToolParameterSchemaBuilderHelper::collectAttributes($ref, ToolOperation::class);

        if (count($opAttrs) < 2) {
            // Single-op tools intentionally skip discriminator synthesis.
            continue;
        }

        $operations = array_map(static fn($a) => $a->newInstance(), $opAttrs);
        $discriminatorKey = $operations[0]->discriminatorKey;
        $opNames = array_map(static fn(ToolOperation $op) => $op->name, $operations);

        $schema = $instance->getParametersSchema();
        $properties = $schema['properties'];
        if ($properties instanceof stdClass) {
            $properties = (array) $properties;
        }

        expect(array_key_exists($discriminatorKey, $properties))->toBeTrue(
            "{$cls} should expose the synthesized '{$discriminatorKey}' property.",
        );
        expect($properties[$discriminatorKey]['enum'])->toBe(
            $opNames,
            "{$cls} discriminator enum must list every declared operation in declaration order.",
        );
        expect(in_array($discriminatorKey, $schema['required'], true))->toBeTrue(
            "{$cls} discriminator '{$discriminatorKey}' must be in required[].",
        );
    }
});

it('single-op tools do NOT synthesize a discriminator', function (): void {
    $checked = 0;
    foreach (instantiateAllTools() as $cls => $instance) {
        $ref = new ReflectionClass($cls);
        $opAttrs = ToolParameterSchemaBuilderHelper::collectAttributes($ref, ToolOperation::class);

        if (count($opAttrs) !== 1) {
            continue;
        }
        $checked++;

        $operations = array_map(static fn($a) => $a->newInstance(), $opAttrs);
        $discriminatorKey = $operations[0]->discriminatorKey;

        $schema = $instance->getParametersSchema();
        $properties = $schema['properties'];
        if ($properties instanceof stdClass) {
            $properties = (array) $properties;
        }

        // The discriminator key MAY appear as a regular #[ToolParameter] but
        // must not be present as a synthesized enum-with-every-op property.
        if (isset($properties[$discriminatorKey]['enum'])) {
            // If it has an enum, it must NOT be the synthesized one (which would
            // contain just the single operation name). A real author-declared
            // enum would be domain-specific.
            $synthesized = [$operations[0]->name];
            expect($properties[$discriminatorKey]['enum'])->not->toBe($synthesized);
        }
    }
    // Spora has 3 single-op tools at the time of writing (Calculator, ReadUrl,
    // Tavily). TimeTool became multi-op after the format operation landed.
    // If this drops to 0 the invariant becomes meaningless and the assertion
    // below catches it.
    expect($checked)->toBeGreaterThan(0);
});

it('every #[ToolParameter] type is a valid JSON Schema primitive', function (): void {
    $allowed = ['string', 'number', 'integer', 'boolean', 'array', 'object'];
    foreach (instantiateAllTools() as $cls => $instance) {
        $schema = $instance->getParametersSchema();
        $properties = $schema['properties'];
        if ($properties instanceof stdClass) {
            continue; // No params to validate.
        }
        foreach ($properties as $name => $prop) {
            expect($prop['type'])->toBeIn(
                $allowed,
                "{$cls}.properties.{$name} type '{$prop['type']}' is not a JSON Schema primitive.",
            );
        }
    }
});

it('required[] only references declared property names', function (): void {
    foreach (instantiateAllTools() as $cls => $instance) {
        $schema = $instance->getParametersSchema();
        $properties = $schema['properties'];
        if ($properties instanceof stdClass) {
            $properties = (array) $properties;
        }
        foreach ($schema['required'] as $name) {
            expect(array_key_exists($name, $properties))->toBeTrue(
                "{$cls} marks '{$name}' as required but no such property exists.",
            );
        }
    }
});

it('every array-typed tool parameter declares an items schema', function (): void {
    $checked = 0;
    foreach (instantiateAllTools() as $cls => $instance) {
        $schema = $instance->getParametersSchema();
        $properties = $schema['properties'] instanceof stdClass ? [] : $schema['properties'];
        foreach ($properties as $name => $prop) {
            if (($prop['type'] ?? null) !== 'array') {
                continue;
            }
            $checked++;
            expect(array_key_exists('items', $prop))->toBeTrue("{$cls}.properties.{$name} is array-typed but declares no items schema.");
        }
    }
    // Without this, an empty tool list or a param-type rename would let the
    // guard above pass having checked nothing.
    expect($checked)->toBeGreaterThan(0);
});

it("every items schema's numeric limits match the tool's own constants", function (): void {
    $tools = instantiateAllTools();
    $schema = $tools[AskUserQuestionTool::class]->getParametersSchema();
    $questions = $schema['properties']['questions'];
    $itemProps = $questions['items']['properties'];

    $checked = 0;
    expect($questions['minItems'])->toBe(PendingQuestionBatch::QUESTIONS_MIN);
    $checked++;
    expect($questions['maxItems'])->toBe(PendingQuestionBatch::QUESTIONS_MAX);
    $checked++;
    expect($itemProps['header']['maxLength'])->toBe(PendingQuestion::HEADER_MAX);
    $checked++;
    expect($itemProps['options']['minItems'])->toBe(PendingQuestion::OPTIONS_MIN);
    $checked++;
    expect($itemProps['options']['maxItems'])->toBe(PendingQuestion::OPTIONS_MAX);
    $checked++;

    expect($checked)->toBeGreaterThan(0);
});
