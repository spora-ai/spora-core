<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Models\Agent;
use Spora\Services\ToolConfigSchemaInspector;
use Spora\Tools\SubAgentTool;

const HANDOVER_LLM_TEST_PW = 'Password1!';

it('renders multi-select values as resolved "Name (#id)" strings for the LLM', function (): void {
    $auth = bootAuthLayer();
    $userId = $auth->register('llm-render@example.com', HANDOVER_LLM_TEST_PW, 'LlmRender');

    $agent = Agent::create([
        'principal_id' => $this->createUserPrincipal($userId),
        'name'         => 'Legal Agent',
        'max_steps'    => 5,
        'is_active'    => true,
    ]);

    // Migration 0067 cut agents.user_id but ToolConfigSchemaInspector still
    // queries Agent::where('user_id', …). Bridge the gap so the inspector
    // can resolve the just-created agent's name.
    if (!Capsule::schema()->hasColumn('agents', 'user_id')) {
        Capsule::schema()->table('agents', function ($table): void {
            $table->unsignedBigInteger('user_id')->nullable();
        });
    }
    Capsule::table('agents')->where('id', $agent->id)->update(['user_id' => $userId]);

    $inspector = new ToolConfigSchemaInspector(principalResolver: new Spora\Services\PrincipalResolver());
    $result = $inspector->getLlmToolSettings(
        SubAgentTool::class,
        ['allowed_target_agents' => [$agent->id]],
        $userId,
    );

    expect($result)->toHaveKey('allowed_target_agents');
    expect($result['allowed_target_agents']['value'])->toBe(["Legal Agent (#{$agent->id})"]);
    expect($result['allowed_target_agents']['label'])->toBe('Allowed target agents');
});

it('projects descriptions only for allowed same-scope agents while keeping enum labels unchanged', function (): void {
    $auth = bootAuthLayer();
    $userId = $auth->register('llm-descriptions@example.com', HANDOVER_LLM_TEST_PW, 'LlmDescriptions');
    $groupPrincipal = $this->makeGroupPrincipal($userId, 'llm-description-scope');
    $userPrincipal = $this->createUserPrincipal($userId);

    $allowed = Agent::create([
        'principal_id' => $groupPrincipal,
        'name'         => 'Allowed Agent',
        'description'  => 'Handles permitted work.',
        'max_steps'    => 5,
        'is_active'    => true,
    ]);
    $source = Agent::create([
        'principal_id' => $groupPrincipal,
        'name'         => 'Source',
        'max_steps'    => 5,
        'is_active'    => true,
    ]);
    Agent::create([
        'principal_id' => $groupPrincipal,
        'name'         => 'Unselected Same Scope Agent',
        'description'  => 'DO NOT EXPOSE UNSELECTED METADATA',
        'max_steps'    => 5,
        'is_active'    => true,
    ]);
    $foreign = Agent::create([
        'principal_id' => $userPrincipal,
        'name'         => 'Private Agent',
        'description'  => 'DO NOT EXPOSE THIS DESCRIPTION',
        'max_steps'    => 5,
        'is_active'    => true,
    ]);

    $inspector = new ToolConfigSchemaInspector(principalResolver: new Spora\Services\PrincipalResolver());
    $result = $inspector->getLlmToolSettings(
        SubAgentTool::class,
        ['allowed_target_agents' => [$allowed->id, $foreign->id]],
        $userId,
        agentId: $source->id,
    );

    expect($result['allowed_target_agents'])->toBe([
        'label' => 'Allowed target agents',
        'value' => ["Allowed Agent (#{$allowed->id})", "#{$foreign->id}"],
        'descriptions' => ["Allowed Agent (#{$allowed->id})" => 'Handles permitted work.'],
    ]);
});

it('omits empty descriptions and caps descriptions at 600 Unicode characters', function (): void {
    $auth = bootAuthLayer();
    $userId = $auth->register('llm-description-cap@example.com', HANDOVER_LLM_TEST_PW, 'LlmDescriptionCap');

    $longDescription = str_repeat('é', 601) . 'tail';
    $described = Agent::create([
        'principal_id' => $this->createUserPrincipal($userId),
        'name'         => 'Described Agent',
        'description'  => $longDescription,
        'max_steps'    => 5,
        'is_active'    => true,
    ]);
    $empty = Agent::create([
        'principal_id' => $this->createUserPrincipal($userId),
        'name'         => 'Empty Description',
        'description'  => '  ',
        'max_steps'    => 5,
        'is_active'    => true,
    ]);

    $inspector = new ToolConfigSchemaInspector(principalResolver: new Spora\Services\PrincipalResolver());
    $result = $inspector->getLlmToolSettings(
        SubAgentTool::class,
        ['allowed_target_agents' => [$described->id, $empty->id]],
        $userId,
    );
    $descriptions = $result['allowed_target_agents']['descriptions'];

    expect(mb_strlen($descriptions["Described Agent (#{$described->id})"]))->toBe(600)
        ->and($descriptions)->not->toHaveKey("Empty Description (#{$empty->id})");
});

it('falls back to "#id" when the agent name cannot be resolved', function (): void {
    $auth = bootAuthLayer();
    $userId = $auth->register('llm-unresolved@example.com', HANDOVER_LLM_TEST_PW, 'LlmUnresolved');

    $inspector = new ToolConfigSchemaInspector(principalResolver: new Spora\Services\PrincipalResolver());
    $result = $inspector->getLlmToolSettings(
        SubAgentTool::class,
        ['allowed_target_agents' => [9999]],
        $userId,
    );

    expect($result['allowed_target_agents']['value'])->toBe(['#9999']);
});

it('falls back to "#id" when no userId is supplied (cannot prove ownership)', function (): void {
    $inspector = new ToolConfigSchemaInspector(principalResolver: new Spora\Services\PrincipalResolver());
    // No $userId — without it we can't scope the lookup, so we refuse to
    // resolve names to avoid a cross-tenant leak.
    $result = $inspector->getLlmToolSettings(
        SubAgentTool::class,
        ['allowed_target_agents' => [1, 2]],
    );

    expect($result['allowed_target_agents']['value'])->toBe(['#1', '#2']);
});

it('does NOT resolve agent names that belong to a different user (cross-tenant guard)', function (): void {
    $auth = bootAuthLayer();
    $ownerId   = $auth->register('owner@example.com', HANDOVER_LLM_TEST_PW, 'Owner');
    $strangerId = $auth->register('stranger@example.com', HANDOVER_LLM_TEST_PW, 'Stranger');

    $strangerAgent = Agent::create([
        'principal_id' => createUserPrincipalPublic($strangerId),
        'name'         => 'Stranger Secret Agent',
        'max_steps'    => 5,
        'is_active'    => true,
    ]);

    $inspector = new ToolConfigSchemaInspector(principalResolver: new Spora\Services\PrincipalResolver());
    // The owner is asking for the LLM projection, but the multi-select contains
    // an id belonging to a different user — that name must NOT leak through.
    $result = $inspector->getLlmToolSettings(
        SubAgentTool::class,
        ['allowed_target_agents' => [$strangerAgent->id]],
        $ownerId,
    );

    expect($result['allowed_target_agents']['value'])->toBe(["#{$strangerAgent->id}"]);
});

it('handles an empty multi-select value', function (): void {
    $inspector = new ToolConfigSchemaInspector(principalResolver: new Spora\Services\PrincipalResolver());
    $result = $inspector->getLlmToolSettings(
        SubAgentTool::class,
        ['allowed_target_agents' => []],
    );

    expect($result['allowed_target_agents']['value'])->toBe([]);
});
