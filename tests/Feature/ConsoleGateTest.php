<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Auth\AuthService;
use Spora\Auth\UserRole;
use Spora\Core\Config;
use Spora\Core\ConsoleRouteCollector;
use Spora\Core\RouteDefinitions;
use Spora\Http\AgentController;
use Spora\Http\GroupController;
use Spora\Http\Middleware\AdminMiddleware;
use Spora\Http\Middleware\ConsoleAccessMiddleware;
use Spora\Http\UserController;
use Spora\OpenApi\RouteSpecCollector;
use Spora\Plugins\PluginLoader;
use Spora\Services\GroupService;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;

/**
 * @return array{0: AuthService}
 */
function consoleGateAuthService(string $defaultRole = 'console'): array
{
    $pdo = Capsule::connection()->getPdo();
    $delight = new Delight\Auth\Auth($pdo, null, null, false);

    return [new AuthService($delight, '', '/spora', null, $defaultRole)];
}

function consoleGateAdminUserController(string $defaultRole): UserController
{
    [$auth] = consoleGateAuthService($defaultRole);
    $email = 'cg-reg-operator@example.com';
    $id = $auth->register($email, 'Password1!', 'Operator', true);
    $auth->grantRole($id, Delight\Auth\Role::ADMIN);
    simulateLoggedInSession($id, $email);

    return new UserController($auth, makeUserService());
}

/**
 * Collect the gated route table the same way `RouteToOpenApi::build()` does.
 *
 * @return list<array<string, mixed>>
 */
function consoleGateRoutes(?Config $config = null): array
{
    $collector = new RouteSpecCollector();
    RouteDefinitions::register(new ConsoleRouteCollector($collector), $config);

    return $collector->routes();
}

/**
 * @param list<array<string, mixed>> $routes
 * @return list<string>|null
 */
function consoleGateMiddleware(array $routes, string $method, string $path): ?array
{
    foreach ($routes as $row) {
        if ($row['method'] === strtoupper($method) && $row['route'] === $path) {
            return $row['middleware'];
        }
    }

    return null;
}

/**
 * @param list<array<string, mixed>> $routes
 */
function consoleGateGated(array $routes, string $method, string $path): bool
{
    $middleware = consoleGateMiddleware($routes, $method, $path);

    expect($middleware)->not->toBeNull();

    return in_array(ConsoleAccessMiddleware::class, (array) $middleware, true);
}

function consoleGateGroupController(): array
{
    [$auth] = consoleGateAuthService();
    $principalService = new PrincipalService(new PrincipalResolver());
    $groupService = new GroupService($principalService);
    $controller = new GroupController($auth, $groupService, $principalService);

    return [$controller, $auth];
}

function consoleGateAgentController(): array
{
    [$auth] = consoleGateAuthService();
    $agentService = new Tests\Unit\Http\StubAgentService();
    $controller = new AgentController(
        $auth,
        $agentService,
        new Spora\Services\AgentFavoriteService($agentService),
    );

    return [$controller, $auth];
}

function consoleGateToolConfigService(): Spora\Services\ToolConfigService
{
    return new Spora\Services\ToolConfigService(
        new Spora\Core\SecurityManager(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
        new Psr\Log\NullLogger(),
        [Spora\Tools\CalculatorTool::class],
    );
}

function consoleGateDbAgentController(): array
{
    $auth = consoleGateAuthService()[0];
    $service = new Spora\Services\AgentService(
        principalResolver: new PrincipalResolver(),
    );
    $controller = new AgentController(
        $auth,
        $service,
        new Spora\Services\AgentFavoriteService($service),
        principalService: new PrincipalService(new PrincipalResolver()),
        principalResolver: new PrincipalResolver(),
    );

    return [$controller, $auth];
}

function consoleGateFullAgentController(): array
{
    $auth = consoleGateAuthService()[0];
    $agentService = new Tests\Unit\Http\StubAgentService();
    $principalService = new PrincipalService(new PrincipalResolver());
    $controller = new AgentController(
        $auth,
        $agentService,
        new Spora\Services\AgentFavoriteService($agentService),
        principalService: $principalService,
        principalResolver: new PrincipalResolver(),
    );

    return [$controller, $auth];
}

beforeEach(function (): void {
    clearSession();
});

afterEach(function (): void {
    clearSession();
});

describe('registration default role', function (): void {
    it('default=console creates a user holding all three bits', function (): void {
        [$auth] = consoleGateAuthService('console');
        $userId = $auth->register('cg-reg-console@example.com', 'Password1!', 'C');

        $user = Spora\Models\User::find($userId);
        expect((int) $user->roles_mask)->toBe(UserRole::DEFAULT_BUNDLE);
        expect($user->canAccessConsole())->toBeTrue();
        expect($user->canCreateGroup())->toBeTrue();
        expect($user->canCreateAgent())->toBeTrue();
    });

    it('default=none leaves roles_mask at 0', function (): void {
        [$auth] = consoleGateAuthService('none');
        $userId = $auth->register('cg-reg-none@example.com', 'Password1!', 'N');

        $user = Spora\Models\User::find($userId);
        expect((int) $user->roles_mask)->toBe(0);
        expect($user->canAccessConsole())->toBeFalse();
    });

    it('admin-create path (UserController::store) applies the same bundle', function (): void {
        $controller = consoleGateAdminUserController('console');

        $response = $controller->store(jsonRequest('POST', '/api/v1/users', [
            'email' => 'cg-reg-admin@example.com',
            'password' => 'Password1!',
        ]));

        expect($response->getStatusCode())->toBe(201);
        $body = json_decode($response->getContent(), true);
        expect($body['data']['user']['roles'])->toContain('CONSOLE');
        expect($body['data']['user']['roles'])->toContain('CREATE_GROUP');
        expect($body['data']['user']['roles'])->toContain('CREATE_AGENT');
    });

    it('admin-create path with default=none leaves the new user roleless', function (): void {
        $controller = consoleGateAdminUserController('none');

        $response = $controller->store(jsonRequest('POST', '/api/v1/users', [
            'email' => 'cg-reg-admin-none@example.com',
            'password' => 'Password1!',
        ]));

        expect($response->getStatusCode())->toBe(201);
        $body = json_decode($response->getContent(), true);
        expect($body['data']['user']['roles'])->toBe([]);
    });
});

describe('creation permission bits', function (): void {
    it('POST /groups without CREATE_GROUP answers 403 even with the global switch on', function (): void {
        [$controller, $auth] = consoleGateGroupController();
        $userId = $auth->register('cg-ck-group-off@example.com', 'Password1!', 'G');
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => UserRole::CONSOLE]);
        simulateLoggedInSession($userId, 'cg-ck-group-off@example.com');

        $response = $controller->store(jsonRequest('POST', '/api/v1/groups', ['name' => 'X']));

        expect($response->getStatusCode())->toBe(403);
        $body = json_decode($response->getContent(), true);
        expect($body['error']['code'])->toBe('FORBIDDEN');
    });

    it('POST /agents without CREATE_AGENT answers 403 even with the global switch on', function (): void {
        [$controller, $auth] = consoleGateAgentController();
        $userId = $auth->register('cg-ck-agent-off@example.com', 'Password1!', 'A');
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => UserRole::CONSOLE]);
        simulateLoggedInSession($userId, 'cg-ck-agent-off@example.com');

        $response = $controller->store(jsonRequest('POST', '/api/v1/agents', ['name' => 'X']));

        expect($response->getStatusCode())->toBe(403);
        $body = json_decode($response->getContent(), true);
        expect($body['error']['code'])->toBe('FORBIDDEN');
    });

    it('ADMIN passes both creation endpoints with no permission bits', function (): void {
        [$groupController, $auth] = consoleGateGroupController();
        $userId = $auth->register('cg-ck-admin@example.com', 'Password1!', 'A');
        makeAdmin($auth, $userId);
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => Delight\Auth\Role::ADMIN]);
        simulateLoggedInSession($userId, 'cg-ck-admin@example.com');

        // Reuse the same auth service so the session stays valid.
        $agentService = new Tests\Unit\Http\StubAgentService();
        $agentController = new AgentController(
            $auth,
            $agentService,
            new Spora\Services\AgentFavoriteService($agentService),
        );

        // An empty name reaches validation (422), proving the gate passed.
        $groupResponse = $groupController->store(jsonRequest('POST', '/api/v1/groups', ['name' => '']));
        expect($groupResponse->getStatusCode())->toBe(422);

        $agentResponse = $agentController->store(jsonRequest('POST', '/api/v1/agents', []));
        expect($agentResponse->getStatusCode())->toBe(422);
    });

    it('a group member creates a group agent when the group opted in', function (): void {
        $principalService = new PrincipalService(new PrincipalResolver());
        [$controller, $auth] = consoleGateFullAgentController();
        $ownerId = $auth->register('cg-ck-owner@example.com', 'Password1!', 'O');
        $groupService = new GroupService($principalService);
        $groupId = (int) $groupService->createGroup($ownerId, 'Opted in', null)->id;
        Capsule::table('groups')->where('id', $groupId)->update(['allow_member_agent_creation' => 1]);
        $principalId = (int) $principalService->principalForGroup($groupId)->id;

        $userId = $auth->register('cg-ck-member-on@example.com', 'Password1!', 'M');
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => UserRole::CONSOLE]);
        Capsule::table('group_memberships')->insert(['group_id' => $groupId, 'user_id' => $userId, 'role' => 'member']);
        simulateLoggedInSession($userId, 'cg-ck-member-on@example.com');

        // Empty name reaches validation (422), proving the gate passed.
        $response = $controller->store(jsonRequest('POST', '/api/v1/agents', ['principal_id' => $principalId]));

        expect($response->getStatusCode())->toBe(422);
    });

    it('a group member cannot create a group agent when the group has not opted in', function (): void {
        $principalService = new PrincipalService(new PrincipalResolver());
        [$controller, $auth] = consoleGateFullAgentController();
        $ownerId = $auth->register('cg-ck-owner2@example.com', 'Password1!', 'O');
        $groupService = new GroupService($principalService);
        $groupId = (int) $groupService->createGroup($ownerId, 'Locked', null)->id;
        $principalId = (int) $principalService->principalForGroup($groupId)->id;

        $userId = $auth->register('cg-ck-member-off@example.com', 'Password1!', 'M');
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => UserRole::CONSOLE]);
        Capsule::table('group_memberships')->insert(['group_id' => $groupId, 'user_id' => $userId, 'role' => 'member']);
        simulateLoggedInSession($userId, 'cg-ck-member-off@example.com');

        $response = $controller->store(jsonRequest('POST', '/api/v1/agents', ['principal_id' => $principalId]));

        expect($response->getStatusCode())->toBe(403);
    });

    it('a personal-bit holder still creates a personal agent', function (): void {
        [$controller, $auth] = consoleGateAgentController();
        $userId = $auth->register('cg-ck-bit-personal@example.com', 'Password1!', 'B');
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => UserRole::CREATE_AGENT]);
        simulateLoggedInSession($userId, 'cg-ck-bit-personal@example.com');

        // Empty name reaches validation (422), proving the personal gate passed.
        $response = $controller->store(jsonRequest('POST', '/api/v1/agents', []));

        expect($response->getStatusCode())->toBe(422);
    });

    it('a group owner without the personal bit passes the group creation gate', function (): void {
        $principalService = new PrincipalService(new PrincipalResolver());
        [$controller, $auth] = consoleGateFullAgentController();
        $userId = $auth->register('cg-ck-owner-nobit@example.com', 'Password1!', 'O');
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => UserRole::CONSOLE]);
        simulateLoggedInSession($userId, 'cg-ck-owner-nobit@example.com');

        $groupService = new GroupService($principalService);
        $groupId = (int) $groupService->createGroup($userId, 'Owned', null)->id;
        $principalId = (int) $principalService->principalForGroup($groupId)->id;

        // Empty name reaches validation (422), proving the gate passed.
        $response = $controller->store(jsonRequest('POST', '/api/v1/agents', ['principal_id' => $principalId]));

        expect($response->getStatusCode())->toBe(422);
    });

    it('a locked group member cannot enable a tool', function (): void {
        $principalService = new PrincipalService(new PrincipalResolver());
        [$controller, $auth] = consoleGateFullAgentController();
        $ownerId = $auth->register('cg-ck-towner@example.com', 'Password1!', 'O');
        $groupService = new GroupService($principalService);
        $groupId = (int) $groupService->createGroup($ownerId, 'ToolLocked', null)->id;
        $principalId = (int) $principalService->principalForGroup($groupId)->id;
        $memberId = $auth->register('cg-ck-tmember@example.com', 'Password1!', 'M');
        Spora\Models\User::where('id', $memberId)->update(['roles_mask' => UserRole::CONSOLE]);
        Capsule::table('group_memberships')->insert(['group_id' => $groupId, 'user_id' => $memberId, 'role' => 'member']);
        $principalService->ensureUserPrincipal($memberId);
        $agentRow = Capsule::table('agents')->insertGetId(['name' => 'G', 'principal_id' => $principalId, 'max_steps' => 10]);
        simulateLoggedInSession($memberId, 'cg-ck-tmember@example.com');

        $toolController = new Spora\Http\AgentToolController(
            $auth,
            new Tests\Unit\Http\StubAgentToolSettingsService(),
            consoleGateToolConfigService(),
            principalService: $principalService,
            principalResolver: new PrincipalResolver(),
        );
        $request = jsonRequest('POST', '/api/v1/agents/' . $agentRow . '/tools/calculator/enable');
        $request->attributes->set('id', $agentRow);
        $request->attributes->set('toolId', 'calculator');
        $response = $toolController->enableTool($request);

        expect($response->getStatusCode())->toBe(403);
    });

    it('an opted-in member can enable a tool', function (): void {
        $principalService = new PrincipalService(new PrincipalResolver());
        [$controller, $auth] = consoleGateFullAgentController();
        $ownerId = $auth->register('cg-ck-towner2@example.com', 'Password1!', 'O');
        $groupService = new GroupService($principalService);
        $groupId = (int) $groupService->createGroup($ownerId, 'ToolOpen', null)->id;
        Capsule::table('groups')->where('id', $groupId)->update(['allow_member_agent_edit' => 1]);
        $principalId = (int) $principalService->principalForGroup($groupId)->id;
        $memberId = $auth->register('cg-ck-tmember2@example.com', 'Password1!', 'M');
        Spora\Models\User::where('id', $memberId)->update(['roles_mask' => UserRole::CONSOLE]);
        Capsule::table('group_memberships')->insert(['group_id' => $groupId, 'user_id' => $memberId, 'role' => 'member']);
        $principalService->ensureUserPrincipal($memberId);
        $agentRow = Capsule::table('agents')->insertGetId(['name' => 'G', 'principal_id' => $principalId, 'max_steps' => 10]);
        simulateLoggedInSession($memberId, 'cg-ck-tmember2@example.com');

        $toolController = new Spora\Http\AgentToolController(
            $auth,
            new Tests\Unit\Http\StubAgentToolSettingsService(),
            consoleGateToolConfigService(),
            principalService: $principalService,
            principalResolver: new PrincipalResolver(),
        );
        $request = jsonRequest('POST', '/api/v1/agents/' . $agentRow . '/tools/calculator/enable');
        $request->attributes->set('id', $agentRow);
        $request->attributes->set('toolId', 'calculator');
        $response = $toolController->enableTool($request);

        expect($response->getStatusCode())->toBeIn([200, 201]);
    });

    it('a locked group member cannot PATCH a group agent', function (): void {
        $principalService = new PrincipalService(new PrincipalResolver());
        [$controller, $auth] = consoleGateDbAgentController();
        $ownerId = $auth->register('cg-ck-powner@example.com', 'Password1!', 'O');
        $groupService = new GroupService($principalService);
        $groupId = (int) $groupService->createGroup($ownerId, 'EditLocked', null)->id;
        $principalId = (int) $principalService->principalForGroup($groupId)->id;
        $memberId = $auth->register('cg-ck-pmember@example.com', 'Password1!', 'M');
        Spora\Models\User::where('id', $memberId)->update(['roles_mask' => UserRole::CONSOLE]);
        Capsule::table('group_memberships')->insert(['group_id' => $groupId, 'user_id' => $memberId, 'role' => 'member']);
        $principalService->ensureUserPrincipal($memberId);
        $agentRow = Capsule::table('agents')->insertGetId(['name' => 'G', 'principal_id' => $principalId, 'max_steps' => 10]);
        simulateLoggedInSession($memberId, 'cg-ck-pmember@example.com');

        $request = jsonRequest('PATCH', '/api/v1/agents/' . $agentRow, ['name' => 'H']);
        $request->attributes->set('id', $agentRow);
        $response = $controller->update($request);

        expect($response->getStatusCode())->toBe(403);
    });

    it('a locked group member cannot DELETE a group agent', function (): void {
        $principalService = new PrincipalService(new PrincipalResolver());
        [$controller, $auth] = consoleGateDbAgentController();
        $ownerId = $auth->register('cg-ck-downer@example.com', 'Password1!', 'O');
        $groupService = new GroupService($principalService);
        $groupId = (int) $groupService->createGroup($ownerId, 'DeleteLocked', null)->id;
        $principalId = (int) $principalService->principalForGroup($groupId)->id;
        $memberId = $auth->register('cg-ck-dmember@example.com', 'Password1!', 'M');
        Spora\Models\User::where('id', $memberId)->update(['roles_mask' => UserRole::CONSOLE]);
        Capsule::table('group_memberships')->insert(['group_id' => $groupId, 'user_id' => $memberId, 'role' => 'member']);
        $principalService->ensureUserPrincipal($memberId);
        // grant real presence so the row is a genuine group agent
        $agentRow = Capsule::table('agents')->insertGetId(['name' => 'G', 'principal_id' => $principalId, 'max_steps' => 10]);
        simulateLoggedInSession($memberId, 'cg-ck-dmember@example.com');

        $request = jsonRequest('DELETE', '/api/v1/agents/' . $agentRow);
        $request->attributes->set('id', $agentRow);
        $response = $controller->destroy($request);

        expect($response->getStatusCode())->toBe(403);
        expect(Capsule::table('agents')->where('id', $agentRow)->exists())->toBeTrue();
    });

    it('a holder of CREATE_GROUP passes the group creation gate', function (): void {
        [$controller, $auth] = consoleGateGroupController();
        $userId = $auth->register('cg-ck-group-on@example.com', 'Password1!', 'G');
        $auth->grantRole($userId, UserRole::CREATE_GROUP);
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => UserRole::CREATE_GROUP]);
        simulateLoggedInSession($userId, 'cg-ck-group-on@example.com');

        $response = $controller->store(jsonRequest('POST', '/api/v1/groups', ['name' => '']));

        expect($response->getStatusCode())->toBe(422);
    });
});

describe('creation kill-switches', function (): void {
    it('POST /agents requires AdminMiddleware when SPORA_ALLOW_AGENT_CREATION is off', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_CREATION' => false]));

        $middleware = consoleGateMiddleware($routes, 'POST', '/api/v1/agents');
        expect($middleware)->toContain(AdminMiddleware::class);
    });

    it('POST /agents carries no AdminMiddleware when SPORA_ALLOW_AGENT_CREATION is on', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_CREATION' => true]));

        $middleware = consoleGateMiddleware($routes, 'POST', '/api/v1/agents');
        expect($middleware)->not->toContain(AdminMiddleware::class);
    });

    it('POST /api/v1/agent-templates/import requires AdminMiddleware when SPORA_ALLOW_AGENT_CREATION is off', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_CREATION' => false]));

        $middleware = consoleGateMiddleware($routes, 'POST', '/api/v1/agent-templates/import');
        expect($middleware)->toContain(AdminMiddleware::class);
    });

    it('POST /api/v1/agent-templates/import carries no AdminMiddleware when SPORA_ALLOW_AGENT_CREATION is on', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_CREATION' => true]));

        $middleware = consoleGateMiddleware($routes, 'POST', '/api/v1/agent-templates/import');
        expect($middleware)->not->toContain(AdminMiddleware::class);
    });

    it('PATCH /agents/{id} requires AdminMiddleware when SPORA_ALLOW_AGENT_EDIT is off', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_EDIT' => false]));

        $middleware = consoleGateMiddleware($routes, 'PATCH', '/api/v1/agents/{id}');
        expect($middleware)->toContain(AdminMiddleware::class);
    });

    it('PATCH /agents/{id} carries no AdminMiddleware when SPORA_ALLOW_AGENT_EDIT is on', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_EDIT' => true]));

        $middleware = consoleGateMiddleware($routes, 'PATCH', '/api/v1/agents/{id}');
        expect($middleware)->not->toContain(AdminMiddleware::class);
    });

    it('DELETE /agents/{id} requires AdminMiddleware when SPORA_ALLOW_AGENT_DELETION is off', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_DELETION' => false]));

        $middleware = consoleGateMiddleware($routes, 'DELETE', '/api/v1/agents/{id}');
        expect($middleware)->toContain(AdminMiddleware::class);
    });

    it('DELETE /agents/{id} carries no AdminMiddleware when SPORA_ALLOW_AGENT_DELETION is on', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_DELETION' => true]));

        $middleware = consoleGateMiddleware($routes, 'DELETE', '/api/v1/agents/{id}');
        expect($middleware)->not->toContain(AdminMiddleware::class);
    });

    it('tool writes require AdminMiddleware when SPORA_ALLOW_AGENT_EDIT is off', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_EDIT' => false]));

        foreach (['POST', 'DELETE'] as $method) {
            $middleware = consoleGateMiddleware($routes, $method, '/api/v1/agents/{id}/tools/{toolId}/enable');
            expect($middleware)->toContain(AdminMiddleware::class);
        }
        $middleware = consoleGateMiddleware($routes, 'PATCH', '/api/v1/agents/{id}/tools/{toolId}/operations/{operation}');
        expect($middleware)->toContain(AdminMiddleware::class);
    });

    it('tool writes carry no AdminMiddleware when SPORA_ALLOW_AGENT_EDIT is on', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_AGENT_EDIT' => true]));

        foreach (['POST', 'DELETE'] as $method) {
            $middleware = consoleGateMiddleware($routes, $method, '/api/v1/agents/{id}/tools/{toolId}/enable');
            expect($middleware)->not->toContain(AdminMiddleware::class);
        }
        $middleware = consoleGateMiddleware($routes, 'PATCH', '/api/v1/agents/{id}/tools/{toolId}/operations/{operation}');
        expect($middleware)->not->toContain(AdminMiddleware::class);
    });

    it('POST /groups requires AdminMiddleware when SPORA_ALLOW_GROUP_CREATION is off', function (): void {
        $routes = consoleGateRoutes(new Config(['SPORA_ALLOW_GROUP_CREATION' => false]));

        $middleware = consoleGateMiddleware($routes, 'POST', '/api/v1/groups');
        expect($middleware)->toContain(AdminMiddleware::class);
    });
});

describe('console gate canary', function (): void {
    it('exempts the public and bearer surfaces by path', function (): void {
        $routes = consoleGateRoutes(new Config([
            'SPORA_GROUP_API' => true,
            'SPORA_GLOBAL_API' => true,
            'SPORA_AGENT_API' => true,
            'SPORA_WORKER_RUNTIME_MODE' => 'server',
        ]));

        $exempt = [
            ['GET', '/api/health'],
            ['GET', '/api/v1/config'],
            ['POST', '/api/v1/auth/login'],
            ['POST', '/api/v1/auth/register'],
            ['GET', '/api/v1/assets/{filename}'],
            ['GET', '/api/v1/public/media/{id}'],
            ['GET', '/api/v1/group-api/group'],
            ['GET', '/api/v1/global-api/groups'],
            ['GET', '/api/v1/agent-api/chats'],
        ];

        foreach ($exempt as [$method, $path]) {
            expect(consoleGateGated($routes, $method, $path))->toBeFalse("{$method} {$path} must be exempt");
        }
    });

    it('gates the consoles routes that merely share a bearer prefix', function (): void {
        $routes = consoleGateRoutes(new Config([
            'SPORA_GROUP_API' => true,
            'SPORA_GLOBAL_API' => true,
            'SPORA_AGENT_API' => true,
            'SPORA_WORKER_RUNTIME_MODE' => 'server',
        ]));

        expect(consoleGateGated($routes, 'GET', '/api/v1/global-api-keys'))->toBeTrue();
        expect(consoleGateGated($routes, 'GET', '/api/v1/groups/{groupId}/api-keys'))->toBeTrue();
        expect(consoleGateGated($routes, 'GET', '/api/v1/agents'))->toBeTrue();
        expect(consoleGateGated($routes, 'GET', '/api/v1/users'))->toBeTrue();
    });

    it('matches exempt prefixes on segment boundaries, not string prefixes', function (): void {
        $inner = new RouteSpecCollector();
        $gated = new ConsoleRouteCollector($inner);
        $handler = [Spora\Http\HealthController::class, 'check'];

        $gated->addRoute('GET', '/api/v1/global-api/groups', $handler, []);
        $gated->addRoute('GET', '/api/v1/global-api-keys', $handler, []);
        $gated->addRoute('GET', '/api/v1/auth', $handler, []);
        $gated->addRoute('GET', '/api/v1/authology', $handler, []);
        $gated->addRoute('GET', '/api/v1/portal/me', $handler, []);

        $byPath = [];
        foreach ($inner->routes() as $row) {
            $byPath[$row['route']] = in_array(ConsoleAccessMiddleware::class, $row['middleware'], true);
        }

        expect($byPath['/api/v1/global-api/groups'])->toBeFalse();
        expect($byPath['/api/v1/global-api-keys'])->toBeTrue();
        expect($byPath['/api/v1/auth'])->toBeFalse();
        expect($byPath['/api/v1/authology'])->toBeTrue();
        expect($byPath['/api/v1/portal/me'])->toBeFalse();
    });

    it('covers plugin-registered routes through the decorator', function (): void {
        $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
        $loader = new PluginLoader(['/tmp/spora_no_plugins_' . uniqid()], null, $dispatcher);
        $loader->boot();

        $dispatcher->addListener(
            Spora\Events\RoutesRegisteringEvent::class,
            static function (Spora\Events\RoutesRegisteringEvent $event): void {
                $event->routes()->addRoute('GET', '/api/v1/plugin-thing', [Spora\Http\HealthController::class, 'check'], []);
            },
        );

        $inner = new RouteSpecCollector();
        $loader->registerRoutes(new ConsoleRouteCollector($inner));

        $routes = $inner->routes();
        expect($routes)->toHaveCount(1);
        expect($routes[0]['middleware'])->toContain(ConsoleAccessMiddleware::class);
    });
});

describe('no-user routes stay ungated', function (): void {
    it('login, register, me, logout and password carry no console gate', function (): void {
        $routes = consoleGateRoutes();

        $ungated = [
            ['POST', '/api/v1/auth/login'],
            ['POST', '/api/v1/auth/register'],
            ['GET', '/api/v1/auth/me'],
            ['POST', '/api/v1/auth/logout'],
            ['PATCH', '/api/v1/auth/password'],
            ['GET', '/api/v1/config'],
        ];

        foreach ($ungated as [$method, $path]) {
            expect(consoleGateGated($routes, $method, $path))->toBeFalse("{$method} {$path} must stay ungated");
        }
    });
});
