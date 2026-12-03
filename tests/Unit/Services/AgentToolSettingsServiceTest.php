<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Psr\Log\NullLogger;
use Spora\Auth\UserRole;
use Spora\Core\SecurityManager;
use Spora\Services\AgentService;
use Spora\Services\AgentToolSettingsService;
use Spora\Services\Exceptions\EditPermissionLostException;
use Spora\Services\GroupService;
use Spora\Services\LLMConfigService;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Services\ToolConfigService;
use Spora\Tools\CalculatorTool;

defined('AGENT_TEST_PASSWORD') || define('AGENT_TEST_PASSWORD', 'Password1!');

/**
 * Tests for AgentToolSettingsService — extracted from AgentService when
 * the latter was split to satisfy SonarCloud S1448. Mirrors the shape of
 * AgentServiceTest::makeAgentServiceWithUser() so the existing assertions
 * still drive the same ToolConfigService / LLMConfigService wiring.
 *
 * @return array{0: AgentToolSettingsService, 1: int}
 */
function makeToolSettingsServiceWithUser(): array
{
    $key = str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $security = new SecurityManager($key);
    $logger   = new NullLogger();

    $toolConfig = new ToolConfigService($security, $logger, [CalculatorTool::class]);
    $llmConfig  = new LLMConfigService($security, []);

    $service = new AgentToolSettingsService($toolConfig, $llmConfig);

    $auth = bootAuthLayer();
    static $seq = 0;
    $seq++;
    $email = "tool-settings-{$seq}@example.com";
    $userId = bootAuth($auth, $email, AGENT_TEST_PASSWORD);

    return [$service, $userId];
}

/**
 * A real AgentToolSettingsService wired with a PrincipalService, a group
 * agent, and a plain member without group edit rights. The member can see
 * the agent but may not edit it — the shape that exercises the
 * in-transaction edit re-check (assertEditStillAllowed).
 *
 * @return array{0: AgentToolSettingsService, 1: int, 2: int, 3: int}
 */
function makeToolSettingsWithLockedMember(): array
{
    $auth = bootAuthLayer();
    static $seq = 0;
    $seq++;
    $ownerId = bootAuth($auth, "tool-recheck-owner-{$seq}@example.com", AGENT_TEST_PASSWORD);
    $memberId = bootAuth($auth, "tool-recheck-member-{$seq}@example.com", AGENT_TEST_PASSWORD);
    Spora\Models\User::where('id', $memberId)->update(['roles_mask' => UserRole::CONSOLE]);

    $principalResolver = new PrincipalResolver();
    $principalService = new PrincipalService($principalResolver);
    $groupId = (int) (new GroupService($principalService))->createGroup($ownerId, "Recheck Group {$seq}", null)->id;
    $principalId = (int) $principalService->principalForGroup($groupId)->id;
    Capsule::table('group_memberships')->insert(['group_id' => $groupId, 'user_id' => $memberId, 'role' => 'member']);
    $principalService->ensureUserPrincipal($memberId);
    $agentId = (int) Capsule::table('agents')->insertGetId(['name' => 'G', 'principal_id' => $principalId, 'max_steps' => 10]);

    $key = str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $security = new SecurityManager($key);
    $service = new AgentToolSettingsService(
        new ToolConfigService($security, new NullLogger(), [CalculatorTool::class]),
        new LLMConfigService($security, []),
        $principalResolver,
        null,
        null,
        $principalService,
    );

    return [$service, $memberId, $agentId, $groupId];
}

describe('AgentToolSettingsService::enableTool / disableTool', function (): void {

    it('enables a tool on an agent', function (): void {
        [$toolSettings, $userId] = makeToolSettingsServiceWithUser();
        // Use a real AgentService for the createAgent path so we don't
        // duplicate the lifecycle / flags code that moved out.
        $llmConfig = new LLMConfigService(
            new SecurityManager(str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
            [],
        );
        $agentService = new AgentService();
        $agent = $agentService->createAgent($userId, ['name' => 'Tooled']);

        $result = $toolSettings->enableTool($agent->id, $userId, CalculatorTool::class);
        expect($result['tool']['tool_class'])->toBe(CalculatorTool::class);
        expect($result['tool']['tool_name'])->toBe('calculator');
        expect($result)->not->toHaveKey('is_idempotent');
    });

    it('is idempotent when called twice', function (): void {
        [$toolSettings, $userId] = makeToolSettingsServiceWithUser();
        $llmConfig = new LLMConfigService(
            new SecurityManager(str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
            [],
        );
        $agentService = new AgentService();
        $agent = $agentService->createAgent($userId, ['name' => 'Tooled']);

        $first  = $toolSettings->enableTool($agent->id, $userId, CalculatorTool::class);
        $second = $toolSettings->enableTool($agent->id, $userId, CalculatorTool::class);

        expect($second)->toHaveKey('is_idempotent');
        expect($second['is_idempotent'])->toBeTrue();
        expect($first['tool']['tool_class'])->toBe($second['tool']['tool_class']);
    });

    it('returns error when agent does not exist', function (): void {
        [$toolSettings, $userId] = makeToolSettingsServiceWithUser();
        $result = $toolSettings->enableTool(9999, $userId, CalculatorTool::class);
        expect($result)->toBe(['error' => 'NOT_FOUND']);
    });

    it('disables a tool', function (): void {
        [$toolSettings, $userId] = makeToolSettingsServiceWithUser();
        $llmConfig = new LLMConfigService(
            new SecurityManager(str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
            [],
        );
        $agentService = new AgentService();
        $agent = $agentService->createAgent($userId, ['name' => 'Tooled']);
        $toolSettings->enableTool($agent->id, $userId, CalculatorTool::class);

        $toolSettings->disableTool($agent->id, $userId, CalculatorTool::class);

        $status = $toolSettings->getToolStatus($agent->id, $userId, CalculatorTool::class);
        expect($status['is_enabled'])->toBeFalse();
    });
});

describe('AgentToolSettingsService::getToolStatus / getAllToolsStatus', function (): void {

    it('returns null for a non-existent agent', function (): void {
        [$toolSettings, $userId] = makeToolSettingsServiceWithUser();
        expect($toolSettings->getToolStatus(9999, $userId, CalculatorTool::class))->toBeNull();
        expect($toolSettings->getAllToolsStatus(9999, $userId))->toBeNull();
    });

    it('reports is_enabled=false for a tool that has not been enabled', function (): void {
        [$toolSettings, $userId] = makeToolSettingsServiceWithUser();
        $llmConfig = new LLMConfigService(
            new SecurityManager(str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
            [],
        );
        $agentService = new AgentService();
        $agent = $agentService->createAgent($userId, ['name' => 'NoTools']);

        $status = $toolSettings->getToolStatus($agent->id, $userId, CalculatorTool::class);
        expect($status['is_enabled'])->toBeFalse();
        expect($status['tool_class'])->toBe(CalculatorTool::class);
    });

    it('lists all registered tools in getAllToolsStatus', function (): void {
        [$toolSettings, $userId] = makeToolSettingsServiceWithUser();
        $llmConfig = new LLMConfigService(
            new SecurityManager(str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
            [],
        );
        $agentService = new AgentService();
        $agent = $agentService->createAgent($userId, ['name' => 'HasTools']);

        $all = $toolSettings->getAllToolsStatus($agent->id, $userId);
        expect($all)->toBeArray();
        expect($all)->toHaveCount(1);
        expect($all[0]['tool_class'])->toBe(CalculatorTool::class);
    });
});

describe('AgentToolSettingsService edit recheck', function (): void {
    it('enableTool throws when edit was lost and writes nothing', function (): void {
        [$service, $memberId, $agentId] = makeToolSettingsWithLockedMember();

        expect(fn() => $service->enableTool($agentId, $memberId, CalculatorTool::class))
            ->toThrow(EditPermissionLostException::class);
        expect(Capsule::table('agent_tools')->where('agent_id', $agentId)->exists())->toBeFalse();
    });

    it('disableTool throws when edit was lost', function (): void {
        [$service, $memberId, $agentId] = makeToolSettingsWithLockedMember();

        expect(fn() => $service->disableTool($agentId, $memberId, CalculatorTool::class))
            ->toThrow(EditPermissionLostException::class);
    });

    it('putOverride throws when edit was lost and writes nothing', function (): void {
        [$service, $memberId, $agentId] = makeToolSettingsWithLockedMember();

        expect(fn() => $service->putOverride($agentId, $memberId, CalculatorTool::class, ['key' => 'v']))
            ->toThrow(EditPermissionLostException::class);
        expect(Capsule::table('agent_tool_overrides')->where('agent_id', $agentId)->exists())->toBeFalse();
    });

    it('deleteOverride throws when edit was lost', function (): void {
        [$service, $memberId, $agentId] = makeToolSettingsWithLockedMember();

        expect(fn() => $service->deleteOverride($agentId, $memberId, CalculatorTool::class))
            ->toThrow(EditPermissionLostException::class);
    });

    it('patchOperationOverride throws when edit was lost and writes nothing', function (): void {
        [$service, $memberId, $agentId] = makeToolSettingsWithLockedMember();

        expect(fn() => $service->patchOperationOverride($agentId, $memberId, CalculatorTool::class, 'evaluate', ['requires_approval' => true]))
            ->toThrow(EditPermissionLostException::class);
        expect(Capsule::table('agent_tool_operation_overrides')->where('agent_id', $agentId)->exists())->toBeFalse();
    });

    it('a member with group edit enabled can enable a tool', function (): void {
        [$service, $memberId, $agentId, $groupId] = makeToolSettingsWithLockedMember();
        Capsule::table('groups')->where('id', $groupId)->update(['allow_member_agent_edit' => 1]);

        $result = $service->enableTool($agentId, $memberId, CalculatorTool::class);

        expect($result['tool']['tool_class'])->toBe(CalculatorTool::class);
        expect(Capsule::table('agent_tools')->where('agent_id', $agentId)->exists())->toBeTrue();
    });
});
