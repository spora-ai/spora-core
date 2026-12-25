<?php

declare(strict_types=1);

namespace Spora\Http;

use InvalidArgumentException;
use JsonException;
use OpenApi\Attributes as OA;
use Spora\Auth\AuthService;
use Spora\Core\Config;
use Spora\Core\RequestOrigin;
use Spora\Security\CsrfTokenService;
use Spora\Services\AuthValidator;
use Spora\Services\AuthWorkflow;
use Spora\Services\RateLimiter;
use Spora\Services\SystemMailer;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Handles authentication: registration, login, logout, password reset, and email verification.
 *
 * Each public method follows the early-exit-guard + delegation pattern. The public
 * method handles auth checks, JSON decoding, rate-limit guards, and field-level
 * validation, then delegates to {@see AuthWorkflow} which owns the try/catch
 * block mapping delight-im exceptions to JSON responses. This keeps every method
 * to at most three `return` statements to satisfy SonarQube S1142.
 *
 * JSON decoding, field validation, and exception → JsonResponse mapping live in
 * {@see AuthValidator}; the workflow helpers extracted from this class live in
 * {@see AuthWorkflow}. Together they keep the controller under the S1448
 * (≤20 methods) limit.
 */
final class AuthController
{
    use JsonControllerHelpers;

    private const RATE_LIMIT_MAX_ATTEMPTS = 5;
    private const RATE_LIMIT_WINDOW_SECONDS = 60;

    public function __construct(
        private readonly AuthService $authService,
        private readonly CsrfTokenService $csrfService,
        private readonly AuthValidator $validator,
        private readonly AuthWorkflow $workflow,
        private readonly Config $config,
        private readonly ?SystemMailer $systemMailer = null,
    ) {}

    public function register(Request $request): JsonResponse
    {
        $clientIp = $this->getClientIp($request);

        if ($this->isRateLimited($clientIp)) {
            return $this->rateLimitedResponse($clientIp);
        }

        if (!$this->config->getBool('SPORA_ALLOW_REGISTRATION')) {
            return $this->validator->error('REGISTRATION_DISABLED', 'Registration is currently disabled.', Response::HTTP_FORBIDDEN);
        }

        return $this->withRateLimitHeaders(
            $this->workflow->handleRegister($request, $clientIp),
            $clientIp,
        );
    }

    #[OA\Response(response: 200, description: 'Signed in. Returns the user and a CSRF token.')]
    #[OA\Response(response: 202, description: 'Returns data.two_factor_required=true. Keep the session cookie and submit a code to POST /api/v1/auth/login/two-factor within five minutes. Persistent login is unavailable for accounts with two-factor authentication.')]
    public function login(Request $request): JsonResponse
    {
        $clientIp = $this->getClientIp($request);

        if ($this->isRateLimited($clientIp)) {
            return $this->rateLimitedResponse($clientIp);
        }

        $unsupportedMediaType = $this->validator->requireJsonContentType($request);
        if ($unsupportedMediaType instanceof JsonResponse) {
            return $unsupportedMediaType;
        }

        return $this->withRateLimitHeaders(
            $this->workflow->handleLogin($request, $clientIp),
            $clientIp,
        );
    }

    public function logout(): JsonResponse
    {
        $this->csrfService->invalidate();
        $this->authService->logout();

        return new JsonResponse(['data' => ['logged_out' => true]]);
    }

    public function me(): JsonResponse
    {
        $userId = $this->authService->currentUserId();

        if ($userId === null) {
            return $this->validator->unauthenticated();
        }

        return $this->workflow->buildMeResponse($userId);
    }

    public function password(Request $request): JsonResponse
    {
        $userId = $this->authService->currentUserId();
        if ($userId === null) {
            return $this->validator->unauthenticated();
        }

        $body = $this->decodeJsonOrFail($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        return $this->performPasswordChange($body);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function performPasswordChange(array $body): JsonResponse
    {
        if ($this->validator->missingFields($body, ['current_password', 'new_password'])) {
            return $this->validator->error('VALIDATION_ERROR', 'The fields "current_password" and "new_password" are required.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->workflow->performPasswordChange($body);
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function decodeJsonOrFail(Request $request): array|JsonResponse
    {
        try {
            return $this->decodeJson($request);
        } catch (JsonException) {
            return $this->validator->invalidJson();
        }
    }

    public function account(Request $request): JsonResponse
    {
        $userId = $this->authService->currentUserId();
        if ($userId === null) {
            return $this->validator->unauthenticated();
        }

        return $this->workflow->updateAccountAndRespond($userId, $request);
    }

    public function verify(Request $request, string $selector): JsonResponse
    {
        $token = $request->query->get('token', '');

        if ($selector === '' || $token === '') {
            return $this->validator->error('VALIDATION_ERROR', 'The selector and token are required.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->workflow->performEmailVerification($selector, $token);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $clientIp = $this->getClientIp($request);

        if ($this->isRateLimited($clientIp)) {
            return $this->rateLimitedResponse($clientIp);
        }

        $baseUrl = RequestOrigin::configured($this->config);
        if ($baseUrl === null) {
            return $this->validator->error(
                'PASSWORD_RECOVERY_UNAVAILABLE',
                'Password recovery needs the application URL to be configured. Set SPORA_APP_URL and try again.',
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        return $this->workflow->handleForgotPassword($request, $clientIp, $baseUrl);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $body = $this->validator->decodeBodyOrFail($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        if ($this->validator->missingFields($body, ['selector', 'token', 'password'])) {
            return $this->validator->error('VALIDATION_ERROR', 'The fields "selector", "token", and "password" are required.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->workflow->performPasswordReset($body);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $clientIp = $this->getClientIp($request);

        if ($this->isRateLimited($clientIp)) {
            return $this->rateLimitedResponse($clientIp);
        }

        return $this->workflow->handleResendVerification($request, $clientIp);
    }

    public function requestEmailChange(Request $request): JsonResponse
    {
        $userId = $this->authService->currentUserId();
        if ($userId === null) {
            return $this->validator->unauthenticated();
        }

        if ($this->systemMailer !== null) {
            // Probe before delight-im inserts the confirmation row; otherwise a
            // bad mail config locks the user behind a 24h throttle.
            try {
                $this->systemMailer->assertCanBuildMailer();
            } catch (TransportExceptionInterface|InvalidArgumentException $e) {
                return $this->validator->error('EMAIL_SEND_FAILED', 'Could not prepare the confirmation email: ' . $e->getMessage(), Response::HTTP_BAD_GATEWAY);
            }
        }

        return $this->workflow->handleEmailChangeRequest($request);
    }

    public function confirmEmailChange(Request $request): JsonResponse
    {
        $body = $this->validator->decodeBodyOrFail($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        if ($this->validator->missingFields($body, ['selector', 'token'])) {
            return $this->validator->error('VALIDATION_ERROR', 'The selector and token are required.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->workflow->performEmailChangeConfirmation($body);
    }

    // HTTP-layer helpers — kept here because they own request-header and
    // client-IP concerns that don't belong in the workflow or validator.
    private function getClientIp(Request $request): string
    {
        $serverVar = $request->server->get('HTTP_X_FORWARDED_FOR');
        if ($serverVar !== null) {
            $parts = explode(',', $serverVar, 2);

            return trim($parts[0]);
        }

        return $request->server->get('REMOTE_ADDR', '0.0.0.0');
    }

    private function isRateLimited(string $clientIp): bool
    {
        return RateLimiter::attempt($clientIp, self::RATE_LIMIT_MAX_ATTEMPTS, self::RATE_LIMIT_WINDOW_SECONDS);
    }

    private function rateLimitedResponse(string $clientIp): JsonResponse
    {
        $retryAfter = RateLimiter::retryAfter($clientIp, self::RATE_LIMIT_WINDOW_SECONDS);

        $response = new JsonResponse(
            ['error' => ['code' => 'TOO_MANY_REQUESTS', 'message' => 'Too many requests. Please try again later.']],
            Response::HTTP_TOO_MANY_REQUESTS,
        );
        $response->headers->set('Retry-After', (string) $retryAfter);
        $response->headers->set('X-RateLimit-Limit', (string) self::RATE_LIMIT_MAX_ATTEMPTS);
        $response->headers->set('X-RateLimit-Remaining', '0');

        return $response;
    }

    private function withRateLimitHeaders(JsonResponse $response, string $clientIp): JsonResponse
    {
        $response->headers->set('X-RateLimit-Limit', (string) self::RATE_LIMIT_MAX_ATTEMPTS);
        $response->headers->set('X-RateLimit-Remaining', (string) RateLimiter::remaining(
            $clientIp,
            self::RATE_LIMIT_MAX_ATTEMPTS,
            self::RATE_LIMIT_WINDOW_SECONDS,
        ));

        return $response;
    }
}
