<?php

declare(strict_types=1);

namespace Spora\Http;

use Delight\Auth\Auth;
use Delight\Auth\Status;
use Illuminate\Database\Capsule\Manager as Capsule;
use InvalidArgumentException;
use JsonException;
use LogicException;
use OpenApi\Attributes as OA;
use SensitiveParameter;
use Spora\Auth\AuthService;
use Spora\Auth\Exceptions\EmailTakenException;
use Spora\Auth\UserRole;
use Spora\Models\Group;
use Spora\Models\GroupMembership;
use Spora\Models\User;
use Spora\Services\GroupService;
use Spora\Services\UserServiceInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Administrative user management: list, create, update, delete, and role grant/revoke.
 */
final class UserController
{
    use JsonControllerHelpers;

    private const ERR_USER_NOT_FOUND = 'User not found.';

    private const ERR_INVALID_JSON = 'Request body must be valid JSON.';

    public function __construct(
        private readonly AuthService $authService,
        private readonly UserServiceInterface $userService,
        private readonly ?GroupService $groupService = null,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min((int) ($request->query->get('per_page', 20)), 100);
        $page    = max((int) ($request->query->get('page', 1)), 1);

        return new JsonResponse(
            $this->userService->getUsers($page, $perPage),
            Response::HTTP_OK,
        );
    }

    public function show(int $id): JsonResponse
    {
        $result = $this->userService->getUser($id);

        if ($result === null) {
            return $this->error('NOT_FOUND', self::ERR_USER_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['data' => $result], Response::HTTP_OK);
    }

    #[OA\RequestBody(required: true, content: new OA\JsonContent(
        required: ['email', 'password'],
        properties: [
            new OA\Property(property: 'email', type: 'string', format: 'email'),
            new OA\Property(property: 'password', type: 'string', format: 'password'),
            new OA\Property(property: 'verified', type: 'boolean', description: 'Mark the account verified without sending a verification email. Defaults to false.'),
            new OA\Property(property: 'group_ids', type: 'array', items: new OA\Items(type: 'integer', minimum: 1)),
        ],
    ))]
    public function store(Request $request): JsonResponse
    {
        $result = $this->registerUser($request);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return new JsonResponse(
            ['data' => $this->userService->getUser($result)],
            Response::HTTP_CREATED,
        );
    }

    private function registerUser(Request $request): JsonResponse|int
    {
        $body = $this->decodeCreationBody($request);
        return match (true) {
            $body instanceof JsonResponse => $body,
            $this->missingFields($body, ['email', 'password']) => $this->error('VALIDATION_ERROR', 'The fields "email" and "password" are required.', Response::HTTP_UNPROCESSABLE_ENTITY),
            !$this->validAccountFields($body) => $this->error('VALIDATION_ERROR', 'The provided account fields are invalid.', Response::HTTP_UNPROCESSABLE_ENTITY),
            default => $this->attemptRegister($body),
        };
    }

    /** @return array<string, mixed>|JsonResponse */
    private function decodeCreationBody(Request $request): array|JsonResponse
    {
        try {
            // Preserve JSON objects inside group_ids so numeric object keys cannot
            // be mistaken for an array of IDs.
            $decoded = json_decode($request->getContent() ?: 'null', false, 512, JSON_THROW_ON_ERROR);
            return is_object($decoded) ? (array) $decoded : [];
        } catch (JsonException) {
            return $this->error('INVALID_JSON', self::ERR_INVALID_JSON, Response::HTTP_BAD_REQUEST);
        }
    }

    /** @param array<string, mixed> $body */
    private function validAccountFields(#[SensitiveParameter] array $body): bool
    {
        return is_string($body['email']) && is_string($body['password'])
            && (!array_key_exists('verified', $body) || is_bool($body['verified']))
            && (!array_key_exists('group_ids', $body) || $this->validGroupIds($body['group_ids']));
    }

    private function validGroupIds(mixed $ids): bool
    {
        if (!is_array($ids) || !array_is_list($ids)) {
            return false;
        }

        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $body */
    private function attemptRegister(#[SensitiveParameter] array $body): JsonResponse|int
    {
        $groupIds = array_values(array_unique($body['group_ids'] ?? []));
        try {
            $id = ($body['verified'] ?? false) || $groupIds !== []
                ? $this->registerPrivileged($body, $groupIds)
                : $this->authService->register($body['email'], $body['password'], $body['email']);
            return $id ?? $this->forbidden('FORBIDDEN', 'Admin access required.');
        } catch (EmailTakenException) {
            return $this->error('EMAIL_TAKEN', 'A user with that email address already exists.', Response::HTTP_CONFLICT);
        } catch (InvalidArgumentException $e) {
            return $this->error('VALIDATION_ERROR', $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * @param array<string, mixed> $body
     * @param list<int> $groupIds
     */
    private function registerPrivileged(#[SensitiveParameter] array $body, array $groupIds): ?int
    {
        $callerId = $this->authService->currentUserId();
        if ($callerId === null) {
            return null;
        }

        $deliveries = [];
        $id = Capsule::connection()->transaction(function () use ($body, $groupIds, $callerId, &$deliveries): ?int {
            $caller = User::query()->lockForUpdate()->find($callerId);
            if ($caller === null || !$caller->isAdmin() || (int) $caller->status === Status::SUSPENDED
                || (int) $caller->force_logout !== (int) ($_SESSION[Auth::SESSION_FIELD_FORCE_LOGOUT] ?? 0)) {
                return null;
            }

            $this->lockSelectedGroups($groupIds);
            $id = $this->authService->register(
                $body['email'],
                $body['password'],
                $body['email'],
                $body['verified'] ?? false,
                static function (callable $deliver) use (&$deliveries): void {
                    $deliveries[] = $deliver;
                },
            );
            $this->assignSelectedGroups($groupIds, $id, $callerId);
            return $id;
        });
        foreach ($deliveries as $deliver) {
            $deliver();
        }
        return $id;
    }

    /** @param list<int> $groupIds */
    private function lockSelectedGroups(array $groupIds): void
    {
        if ($groupIds === []) {
            return;
        }

        // Lock in a consistent order before registration can send mail.
        $existing = Group::query()->whereIn('id', $groupIds)->orderBy('id')->lockForUpdate()->pluck('id');
        if ($existing->count() !== count($groupIds)) {
            throw new InvalidArgumentException('One or more selected groups do not exist.');
        }
    }

    /** @param list<int> $groupIds */
    private function assignSelectedGroups(array $groupIds, int $userId, int $callerId): void
    {
        if ($groupIds === []) {
            return;
        }

        $groups = $this->groupService ?? throw new LogicException('Group service is required to assign memberships.');
        foreach ($groupIds as $groupId) {
            $groups->addMember($groupId, $userId, GroupMembership::ROLE_MEMBER, $callerId, true);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $body = $this->decodeBodyOrFail($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        return $this->respondToUpdate($id, $body);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respondToUpdate(int $id, array $body): JsonResponse
    {
        try {
            $result = $this->userService->updateUser($id, $body);
        } catch (EmailTakenException|InvalidArgumentException $e) {
            return $this->emailUpdateError($e);
        }

        if ($result === null) {
            return $this->error('NOT_FOUND', self::ERR_USER_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['data' => $result], Response::HTTP_OK);
    }

    private function emailUpdateError(EmailTakenException|InvalidArgumentException $e): JsonResponse
    {
        return $e instanceof EmailTakenException
            ? $this->error('EMAIL_TAKEN', 'A user with that email address already exists.', Response::HTTP_CONFLICT)
            : $this->error('VALIDATION_ERROR', $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function destroy(int $id): JsonResponse
    {
        $currentUserId = $this->authService->currentUserId();

        if ($currentUserId !== null && (int) $id === $currentUserId) {
            return $this->error('CANNOT_DELETE_SELF', 'You cannot delete your own account.', Response::HTTP_CONFLICT);
        }

        $deleted = $this->userService->deleteUser($id);

        if (!$deleted) {
            return $this->error('NOT_FOUND', self::ERR_USER_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['data' => ['deleted' => true]]);
    }

    public function grantRole(Request $request, int $id): JsonResponse
    {
        $result = $this->grantRoleToUser($request, $id);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return new JsonResponse(['data' => $result], Response::HTTP_OK);
    }

    private function grantRoleToUser(Request $request, int $id): JsonResponse|array
    {
        $body = $this->decodeBodyOrFail($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $roleValidation = $this->validateGrantRolePayload($body);
        if ($roleValidation instanceof JsonResponse) {
            return $roleValidation;
        }

        return $this->applyRoleGrant($id, $body);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function applyRoleGrant(int $id, array $body): JsonResponse|array
    {
        $result = $this->userService->grantRole($id, (string) $body['role']);

        if ($result === null) {
            return $this->error('NOT_FOUND', self::ERR_USER_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function decodeBodyOrFail(Request $request): array|JsonResponse
    {
        try {
            return $this->decodeJson($request);
        } catch (JsonException) {
            return $this->error('INVALID_JSON', self::ERR_INVALID_JSON, Response::HTTP_BAD_REQUEST);
        }
    }

    private function validateGrantRolePayload(array $body): ?JsonResponse
    {
        if (empty($body['role'])) {
            return $this->error('VALIDATION_ERROR', 'The field "role" is required.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (UserRole::bitFor((string) $body['role']) === null) {
            return $this->error('VALIDATION_ERROR', 'Invalid role.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return null;
    }

    public function revokeRole(int $id, string $role): JsonResponse
    {
        $roleName = $role;

        $roleValue = UserRole::bitFor($roleName);

        if ($roleValue === null) {
            return $this->error('VALIDATION_ERROR', 'Invalid role.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = $this->userService->revokeRole($id, $roleName);

        if ($result === null) {
            return $this->error('NOT_FOUND', self::ERR_USER_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['data' => $result], Response::HTTP_OK);
    }

    public function listRoles(int $id): JsonResponse
    {
        $user = User::find($id);

        if ($user === null) {
            return $this->error('NOT_FOUND', self::ERR_USER_NOT_FOUND, Response::HTTP_NOT_FOUND);
        }

        $roles = $this->userService->listRoles($id);

        return new JsonResponse(
            ['data' => ['roles' => $roles]],
            Response::HTTP_OK,
        );
    }

    private function missingFields(array $body, array $fields): bool
    {
        foreach ($fields as $field) {
            if (($body[$field] ?? '') === '') {
                return true;
            }
        }

        return false;
    }
}
