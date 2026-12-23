<?php

declare(strict_types=1);

namespace Spora\Http;

use Delight\Auth\TooManyRequestsException;
use InvalidArgumentException;
use OpenApi\Attributes as OA;
use SensitiveParameter;
use Spora\Auth\Exceptions\EmailTakenException;
use Spora\Auth\Exceptions\InvalidInvitationException;
use Spora\Auth\UserInvitations;
use Spora\Services\AuthValidator;
use Spora\Services\DbRateLimiter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class UserInvitationController
{
    use JsonControllerHelpers;

    private const RATE_LIMIT_WINDOW = 60;
    private const RATE_LIMIT_ATTEMPTS = 30;

    public function __construct(
        private readonly UserInvitations $invitations,
        private readonly AuthValidator $validator,
        private readonly DbRateLimiter $rateLimiter,
    ) {}

    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['email'],
        properties: [new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 249)],
    ))]
    #[OA\Response(response: 201, description: 'Returns data.token and data.expires_at. The token can be copied into an invitation URL once. Any previous invitation for the address is replaced.')]
    #[OA\Response(response: 403, description: 'An active administrator session and a valid CSRF token are required.')]
    #[OA\Response(response: 409, description: 'The email address already belongs to an account.')]
    public function issue(Request $request): JsonResponse
    {
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        return $this->issueForEmail($body['email'] ?? null);
    }

    private function issueForEmail(mixed $email): JsonResponse
    {
        if (!is_string($email) || strlen(trim($email)) > 249 || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
            return $this->unprocessable('VALIDATION_ERROR', 'The provided email address is invalid.');
        }

        try {
            $invitation = $this->invitations->issue($email);
        } catch (EmailTakenException) {
            return $this->emailTaken();
        }

        return $invitation === null
            ? $this->forbidden('FORBIDDEN', 'Admin access required.')
            : $this->created($invitation);
    }

    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['token', 'display_name', 'password', 'confirm_password'],
        properties: [
            new OA\Property(property: 'token', type: 'string', pattern: '^[0-9a-f]{64}$'),
            new OA\Property(property: 'display_name', type: 'string', maxLength: 100),
            new OA\Property(property: 'password', type: 'string', format: 'password', minLength: 8, maxLength: 2048),
            new OA\Property(property: 'confirm_password', type: 'string', format: 'password', minLength: 8, maxLength: 2048),
        ],
    ))]
    #[OA\Response(response: 201, description: 'Creates the invited account, consumes the token, and returns data.user. Sign in through the usual login endpoint.')]
    #[OA\Response(response: 422, description: 'The token is invalid or expired, or an account field failed validation.')]
    #[OA\Response(response: 429, description: 'Too many attempts.')]
    public function accept(Request $request): JsonResponse
    {
        $body = $this->jsonBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $validation = $this->validateRegistration($body);
        if ($validation !== null) {
            return $validation;
        }

        return $this->registerInvitedUser($body, $request->getClientIp() ?? 'unknown');
    }

    /** @param array<string, mixed> $body */
    private function validateRegistration(#[SensitiveParameter] array $body): ?JsonResponse
    {
        $token = $body['token'] ?? null;
        $name = $body['display_name'] ?? null;
        $password = $body['password'] ?? null;
        return match (true) {
            !is_string($token) || preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1 => $this->invalidInvitation(),
            !is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 100 => $this->unprocessable('VALIDATION_ERROR', 'The display name must contain 1 to 100 characters.'),
            !is_string($password) || strlen($password) > 2048 || mb_strlen(trim($password)) < 8 => $this->unprocessable('VALIDATION_ERROR', 'The provided password does not meet the minimum requirements.'),
            $password !== ($body['confirm_password'] ?? null) => $this->unprocessable('VALIDATION_ERROR', 'Passwords do not match.'),
            default => null,
        };
    }

    /** @param array<string, mixed> $body */
    private function registerInvitedUser(#[SensitiveParameter] array $body, string $clientIp): JsonResponse
    {
        $bucket = 'invite:accept:' . $clientIp;
        if (!$this->rateLimiter->attempt($bucket, self::RATE_LIMIT_ATTEMPTS, self::RATE_LIMIT_WINDOW)) {
            return $this->rateLimited($this->rateLimiter->retryAfterSeconds($bucket, self::RATE_LIMIT_WINDOW));
        }

        try {
            $response = $this->created(['user' => $this->invitations->accept((string) $body['token'], trim((string) $body['display_name']), (string) $body['password'])]);
        } catch (InvalidInvitationException) {
            $response = $this->invalidInvitation();
        } catch (EmailTakenException) {
            $response = $this->emailTaken();
        } catch (TooManyRequestsException $e) {
            $response = $this->rateLimited($e->getCode());
        } catch (InvalidArgumentException $e) {
            $response = $this->unprocessable('VALIDATION_ERROR', $e->getMessage());
        }

        return $response;
    }

    /** @return array<string, mixed>|JsonResponse */
    private function jsonBody(Request $request): array|JsonResponse
    {
        return $this->validator->requireJsonContentType($request) ?? $this->safeDecodeJson($request);
    }

    private function invalidInvitation(): JsonResponse
    {
        return $this->unprocessable('INVALID_INVITATION', 'This invitation is invalid or has expired.');
    }

    private function emailTaken(): JsonResponse
    {
        return $this->error('EMAIL_TAKEN', 'A user with that email address already exists.', Response::HTTP_CONFLICT);
    }

    private function rateLimited(int $retryAfter): JsonResponse
    {
        $response = $this->error('TOO_MANY_REQUESTS', 'Too many attempts. Please try again later.', Response::HTTP_TOO_MANY_REQUESTS);
        $response->headers->set('Retry-After', (string) max(1, $retryAfter));

        return $response;
    }

    /** @param array<string, mixed> $data */
    private function created(array $data): JsonResponse
    {
        return new JsonResponse(['data' => $data], Response::HTTP_CREATED, ['Cache-Control' => 'no-store']);
    }
}
