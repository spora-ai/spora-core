<?php

declare(strict_types=1);

use Spora\Auth\UserRole;
use Spora\Core\Config;
use Spora\Http\Middleware\ConsoleAccessMiddleware;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

function buildConsoleGateMiddleware(string $mode): ConsoleAccessMiddleware
{
    return new ConsoleAccessMiddleware(
        bootAuthLayer(),
        new Config(['SPORA_CONSOLE_ACCESS' => $mode]),
    );
}

beforeEach(function (): void {
    clearSession();
});

afterEach(function (): void {
    clearSession();
});

describe('ConsoleAccessMiddleware', function (): void {
    it('mode=all lets any signed-in user through, even without any role', function (): void {
        $auth = bootAuthLayer();
        $userId = $auth->register('cg-all@example.com', 'Password1!', 'All');
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => 0]);
        simulateLoggedInSession($userId, 'cg-all@example.com');

        $called = false;
        $response = buildConsoleGateMiddleware('all')->handle(new Request(), function () use (&$called): JsonResponse {
            $called = true;

            return new JsonResponse(['ok' => true]);
        });

        expect($called)->toBeTrue();
        expect($response->getStatusCode())->toBe(Response::HTTP_OK);
    });

    it('mode=admin refuses a CONSOLE holder', function (): void {
        $auth = bootAuthLayer();
        $userId = $auth->register('cg-admin-console@example.com', 'Password1!', 'C');
        $auth->grantRole($userId, UserRole::CONSOLE);
        simulateLoggedInSession($userId, 'cg-admin-console@example.com');

        $response = buildConsoleGateMiddleware('admin')->handle(new Request(), fn(): JsonResponse => new JsonResponse(['ok' => true]));

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
        $body = json_decode($response->getContent(), true);
        expect($body['error']['code'])->toBe('CONSOLE_ACCESS_REQUIRED');
    });

    it('mode=admin lets an ADMIN through', function (): void {
        $auth = bootAuthLayer();
        $userId = $auth->register('cg-admin-admin@example.com', 'Password1!', 'A');
        makeAdmin($auth, $userId);
        simulateLoggedInSession($userId, 'cg-admin-admin@example.com');

        $called = false;
        $response = buildConsoleGateMiddleware('admin')->handle(new Request(), function () use (&$called): JsonResponse {
            $called = true;

            return new JsonResponse(['ok' => true]);
        });

        expect($called)->toBeTrue();
        expect($response->getStatusCode())->toBe(Response::HTTP_OK);
    });

    it('mode=role refuses a user with no role', function (): void {
        $auth = bootAuthLayer();
        $userId = $auth->register('cg-duty-none@example.com', 'Password1!', 'N');
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => 0]);
        simulateLoggedInSession($userId, 'cg-duty-none@example.com');

        $response = buildConsoleGateMiddleware('role')->handle(new Request(), fn(): JsonResponse => new JsonResponse(['ok' => true]));

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
        $body = json_decode($response->getContent(), true);
        expect($body['error']['code'])->toBe('CONSOLE_ACCESS_REQUIRED');
    });

    it('mode=role lets a CONSOLE holder through', function (): void {
        $auth = bootAuthLayer();
        $userId = $auth->register('cg-duty-console@example.com', 'Password1!', 'C');
        $auth->grantRole($userId, UserRole::CONSOLE);
        simulateLoggedInSession($userId, 'cg-duty-console@example.com');

        $called = false;
        $response = buildConsoleGateMiddleware('role')->handle(new Request(), function () use (&$called): JsonResponse {
            $called = true;

            return new JsonResponse(['ok' => true]);
        });

        expect($called)->toBeTrue();
        expect($response->getStatusCode())->toBe(Response::HTTP_OK);
    });

    it('mode=role lets an ADMIN through without the CONSOLE bit', function (): void {
        $auth = bootAuthLayer();
        $userId = $auth->register('cg-duty-admin@example.com', 'Password1!', 'A');
        makeAdmin($auth, $userId);
        Spora\Models\User::where('id', $userId)->update(['roles_mask' => Delight\Auth\Role::ADMIN]);
        simulateLoggedInSession($userId, 'cg-duty-admin@example.com');

        $response = buildConsoleGateMiddleware('role')->handle(new Request(), fn(): JsonResponse => new JsonResponse(['ok' => true]));

        expect($response->getStatusCode())->toBe(Response::HTTP_OK);
    });

    it('mode=role refuses an anonymous caller', function (): void {
        $response = buildConsoleGateMiddleware('role')->handle(new Request(), fn(): JsonResponse => new JsonResponse(['ok' => true]));

        expect($response->getStatusCode())->toBe(Response::HTTP_FORBIDDEN);
        $body = json_decode($response->getContent(), true);
        expect($body['error']['code'])->toBe('CONSOLE_ACCESS_REQUIRED');
    });
});
