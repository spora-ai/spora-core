<?php

declare(strict_types=1);

namespace Spora\Http\Middleware;

use Closure;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Spora\Auth\AuthService;
use Spora\Core\Config;
use Spora\Models\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ConsoleAccessMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly AuthService $authService,
        private readonly Config $config,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $mode = $this->config->getString('SPORA_CONSOLE_ACCESS', 'role') ?? 'role';

        if ($mode === 'all') {
            return $next($request);
        }

        $userId = $this->authService->currentUserId();
        $user = $userId !== null ? User::find($userId) : null;

        $allowed = $mode === 'admin'
            ? $user !== null && $user->isAdmin()
            : $user !== null && $user->canAccessConsole();

        if (!$allowed) {
            $this->logger->info('Console access denied', [
                'user_id' => $userId,
                'mode' => $mode,
                'path' => $request->getPathInfo(),
            ]);

            return new JsonResponse(
                ['error' => ['code' => 'CONSOLE_ACCESS_REQUIRED', 'message' => 'Console access required.']],
                Response::HTTP_FORBIDDEN,
            );
        }

        return $next($request);
    }
}
