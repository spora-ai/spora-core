<?php

declare(strict_types=1);

namespace Spora\Http;

use Delight\Auth\InvalidOneTimePasswordException;
use Delight\Auth\NotLoggedInException;
use Delight\Auth\TooManyRequestsException;
use Delight\Auth\TwoFactorMechanismAlreadyEnabledException;
use Delight\Auth\TwoFactorMechanismNotInitializedException;
use OpenApi\Attributes as OA;
use Spora\Auth\Exceptions\InvalidCredentialsException;
use Spora\Auth\TwoFactorAuth;
use Spora\Services\AuthValidator;
use Spora\Services\AuthWorkflow;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class TwoFactorController
{
    use JsonControllerHelpers;

    public function __construct(
        private readonly TwoFactorAuth $twoFactor,
        private readonly AuthValidator $validator,
        private readonly AuthWorkflow $workflow,
    ) {}

    /** Complete the pending password login with an authenticator or recovery code. */
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['code'],
        properties: [new OA\Property(property: 'code', description: 'Authenticator code or unused recovery code.', type: 'string')],
    ))]
    #[OA\Response(response: 200, description: 'Signed in. Returns the user and a new CSRF token.')]
    #[OA\Response(response: 422, description: 'The code is invalid or the pending login has expired.')]
    #[OA\Response(response: 429, description: 'Too many verification attempts.')]
    public function completeLogin(Request $request): JsonResponse
    {
        return $this->withField($request, 'code', function (string $code): JsonResponse {
            try {
                $this->twoFactor->completeLogin($code);
            } catch (NotLoggedInException) {
                return $this->unprocessable('TWO_FACTOR_CHALLENGE_EXPIRED', 'Sign in again to continue.');
            }

            return $this->workflow->buildLoginResponse();
        });
    }

    /** Read whether authenticator-app verification is enabled for the current account. */
    public function status(): JsonResponse
    {
        return $this->data(['enabled' => $this->twoFactor->isEnabled()]);
    }

    /** Confirm the current password and return the authenticator provisioning URI and key. */
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['password'],
        properties: [new OA\Property(property: 'password', type: 'string', format: 'password')],
    ))]
    public function setup(Request $request): JsonResponse
    {
        return $this->withField($request, 'password', fn(string $password): JsonResponse => $this->data($this->twoFactor->setup($password)));
    }

    /** Activate authenticator-app verification and return the one-time recovery codes. */
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['code'],
        properties: [new OA\Property(property: 'code', description: 'Current authenticator code.', type: 'string')],
    ))]
    public function enable(Request $request): JsonResponse
    {
        return $this->withField($request, 'code', fn(string $code): JsonResponse => $this->data(['recovery_codes' => $this->twoFactor->enable($code)]));
    }

    /** Confirm the current password and turn off authenticator-app verification. */
    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['password'],
        properties: [new OA\Property(property: 'password', type: 'string', format: 'password')],
    ))]
    public function disable(Request $request): JsonResponse
    {
        return $this->withField($request, 'password', function (string $password): JsonResponse {
            $this->twoFactor->disable($password);

            return $this->data(['enabled' => false]);
        });
    }

    /** @param callable(string): JsonResponse $action */
    private function withField(Request $request, string $field, callable $action): JsonResponse
    {
        $unsupported = $this->validator->requireJsonContentType($request);
        $body = $unsupported ?? $this->safeDecodeJson($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $value = $body[$field] ?? null;
        $maxLength = $field === 'password' ? 2048 : 128;
        if (!is_string($value) || trim($value) === '' || strlen($value) > $maxLength) {
            return $this->unprocessable('VALIDATION_ERROR', sprintf('A valid "%s" field is required.', $field));
        }

        return $this->respond($action, $value);
    }

    /** @param callable(string): JsonResponse $action */
    private function respond(callable $action, string $value): JsonResponse
    {
        try {
            $response = $action($value);
        } catch (TooManyRequestsException $e) {
            $response = $this->error('TOO_MANY_REQUESTS', 'Too many attempts. Please try again later.', Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) $e->getCode());
        } catch (InvalidOneTimePasswordException) {
            $response = $this->unprocessable('INVALID_TWO_FACTOR_CODE', 'The authentication code is invalid.');
        } catch (InvalidCredentialsException) {
            $response = $this->unprocessable('INVALID_PASSWORD', 'The current password is incorrect.');
        } catch (TwoFactorMechanismNotInitializedException) {
            $response = $this->unprocessable('TWO_FACTOR_SETUP_EXPIRED', 'Start the two-factor setup again.');
        } catch (TwoFactorMechanismAlreadyEnabledException) {
            $response = $this->error('TWO_FACTOR_ALREADY_ENABLED', 'Two-factor authentication is already enabled.', Response::HTTP_CONFLICT);
        } catch (NotLoggedInException) {
            $response = $this->unauthenticated();
        }

        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** @param array<string, mixed> $data */
    private function data(array $data): JsonResponse
    {
        return new JsonResponse(['data' => $data], headers: ['Cache-Control' => 'no-store']);
    }
}
