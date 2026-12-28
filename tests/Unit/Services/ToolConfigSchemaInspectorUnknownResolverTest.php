<?php

declare(strict_types=1);

use Spora\Services\ToolConfigSchemaInspector;
use Spora\Tools\Attributes\ToolSetting;

#[ToolSetting(key: 'unknown_ids', label: 'Unknown IDs', type: 'multi-select', exposeToLlm: true, resolveAs: 'retired-resolver')]
#[ToolSetting(key: 'raw_values', label: 'Raw values', type: 'multi-select', exposeToLlm: true, resolveAs: 'raw')]
#[ToolSetting(key: 'note', label: 'Note', type: 'text', exposeToLlm: true)]
final class UnknownResolverProjectionTool {}

it('projects unknown multi-select resolvers as agent ID labels while preserving other field types', function (): void {
    $inspector = new ToolConfigSchemaInspector(principalResolver: new Spora\Services\PrincipalResolver());

    $result = $inspector->getLlmToolSettings(UnknownResolverProjectionTool::class, [
        'unknown_ids' => [7, 12],
        'raw_values' => ['x', 9],
        'note' => 'keep this scalar',
    ]);

    expect($result['unknown_ids']['value'])->toBe(['#7', '#12'])
        ->and($result['raw_values']['value'])->toBe(['x', 9])
        ->and($result['note']['value'])->toBe('keep this scalar');
});
