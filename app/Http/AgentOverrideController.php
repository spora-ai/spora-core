<?php

declare(strict_types=1);

namespace Spora\Http;

use JsonException;
use Spora\Auth\AuthService;
use Spora\Services\AgentToolSettingsServiceInterface;
use Spora\Services\Exceptions\EditPermissionLostException;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Services\ToolConfigService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Agent-scoped tool and LLM configuration override endpoints.
 *
 * Routes:
 *   GET    /api/v1/agents/{id}/tools/{toolId}/override
 *   PUT    /api/v1/agents/{id}/tools/{toolId}/override
 *   DELETE /api/v1/agents/{id}/tools/{toolId}/override
 *   GET    /api/v1/agents/{id}/tools/{toolId}/operations/{operation}
 *   PATCH  /api/v1/agents/{id}/tools/{toolId}/operations/{operation}
 */
final class AgentOverrideController
{
    use JsonControllerHelpers;
    use AgentControllerToolHelpers;
    private const MSG_EDIT_FORBIDDEN = 'Editing agents is not allowed.';

    private const MSG_AGENT_NOT_FOUND = 'Agent not found.';
    private const MSG_INVALID_JSON = 'Request body must be valid JSON.';

    public function __construct(
        private readonly AuthService $authService,
        private readonly AgentToolSettingsServiceInterface $agentService,
        private readonly ToolConfigService $toolConfigService,
        private readonly ?PrincipalService $principalService = null,
        private readonly ?PrincipalResolver $principalResolver = null,
    ) {}

    /**
     * GET /api/v1/agents/{id}/tools/{toolId}/override
     */
    public function getOverride(Request $request): JsonResponse
    {
        $userId   = $this->authService->currentUserId();
        $agentId  = (int) $request->attributes->get('id', 0);
        $toolId   = (string) $request->attributes->get('toolId', '');
        $rawOnly  = $request->query->get('raw') === 'true';

        $toolClass = $toolId === 'llm_configuration'
            ? 'llm_configuration'
            : $this->toolConfigService->resolveToolClass($toolId);

        if ($toolClass === null) {
            return $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND);
        }

        $settings = $this->agentService->getOverride($agentId, $userId, $toolClass, $rawOnly);

        return new JsonResponse(['data' => ['settings' => $settings]]);
    }

    /**
     * PUT /api/v1/agents/{id}/tools/{toolId}/override
     */
    public function putOverride(Request $request): JsonResponse
    {
        $userId    = $this->authService->currentUserId();
        $agentId   = (int) $request->attributes->get('id', 0);
        $toolClass = $this->resolveToolClassFromRequest($request);

        $earlyExit = $toolClass === null
            ? $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND)
            : $this->requireEditPermission($userId, $agentId, $this->principalService, $this->principalResolver);
        if ($earlyExit !== null) {
            return $earlyExit;
        }

        $masked = null;
        try {
            $masked = $this->putOverrideWithRecheck($request, $agentId, $userId, $toolClass);
        } catch (EditPermissionLostException) {
            $masked = $this->error('FORBIDDEN', self::MSG_EDIT_FORBIDDEN, Response::HTTP_FORBIDDEN);
        }
        if ($masked instanceof JsonResponse) {
            return $masked;
        }

        return new JsonResponse(['data' => ['settings' => $masked]]);
    }

    /**
     * DELETE /api/v1/agents/{id}/tools/{toolId}/override
     */
    public function deleteOverride(Request $request): JsonResponse
    {
        $userId    = $this->authService->currentUserId();
        $agentId   = (int) $request->attributes->get('id', 0);
        $toolClass = $this->resolveToolClassFromRequest($request);

        $earlyExit = $toolClass === null
            ? $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND)
            : $this->requireEditPermission($userId, $agentId, $this->principalService, $this->principalResolver);
        if ($earlyExit !== null) {
            return $earlyExit;
        }

        try {
            $this->agentService->deleteOverride($agentId, $userId, $toolClass);
        } catch (EditPermissionLostException) {
            return $this->error('FORBIDDEN', self::MSG_EDIT_FORBIDDEN, Response::HTTP_FORBIDDEN);
        }

        return new JsonResponse(['data' => ['deleted' => true]]);
    }

    /**
     * GET /api/v1/agents/{id}/tools/{toolId}/operations/{operation}
     */
    public function getOperationOverride(Request $request): JsonResponse
    {
        $userId     = $this->authService->currentUserId();
        $agentId    = (int) $request->attributes->get('id', 0);
        $toolClass  = $this->resolveToolClassFromRequest($request);
        $operation  = (string) $request->attributes->get('operation', '');

        if ($toolClass === null || $operation === '') {
            return $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND);
        }

        $result = $this->agentService->getOperationOverride($agentId, $userId, $toolClass, $operation);

        return new JsonResponse(['data' => $result]);
    }

    /**
     * PATCH /api/v1/agents/{id}/tools/{toolId}/operations/{operation}
     */
    public function patchOperationOverride(Request $request): JsonResponse
    {
        $userId     = $this->authService->currentUserId();
        $agentId    = (int) $request->attributes->get('id', 0);
        $toolClass  = $this->resolveToolClassFromRequest($request);
        $operation  = (string) $request->attributes->get('operation', '');

        $earlyExit = $toolClass === null || $operation === ''
            ? $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND)
            : $this->requireEditPermission($userId, $agentId, $this->principalService, $this->principalResolver);
        if ($earlyExit !== null) {
            return $earlyExit;
        }

        $result = null;
        try {
            $result = $this->patchOperationWithRecheck($request, $agentId, $userId, $toolClass, $operation);
        } catch (EditPermissionLostException) {
            $result = $this->error('FORBIDDEN', self::MSG_EDIT_FORBIDDEN, Response::HTTP_FORBIDDEN);
        }
        if ($result instanceof JsonResponse) {
            return $result;
        }

        return new JsonResponse(['data' => $result]);
    }
    /**
     * Decode, permission-check and write a tool override, keeping the
     * endpoint's own return count under the S1142 ceiling.
     *
     * @return array<string, mixed>|JsonResponse
     */
    private function putOverrideWithRecheck(Request $request, int $agentId, int $userId, string $toolClass): array|JsonResponse
    {
        $decoded = $this->decodeBodyOrPermission($request, $agentId, $userId);
        if ($decoded instanceof JsonResponse) {
            return $decoded;
        }

        $settings = isset($decoded['settings']) && is_array($decoded['settings']) ? $decoded['settings'] : $decoded;

        return $this->agentService->putOverride($agentId, $userId, $toolClass, $settings);
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function patchOperationWithRecheck(Request $request, int $agentId, int $userId, string $toolClass, string $operation): array|JsonResponse
    {
        $body = $this->decodeBodyOrPermission($request, $agentId, $userId);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        return $this->agentService->patchOperationOverride($agentId, $userId, $toolClass, $operation, $body);
    }

    /**
     * Decode and permission-check, collapsing both refusals into one
     * early-exit so each endpoint stays under the 3-return ceiling.
     *
     * @return array<string, mixed>|JsonResponse
     */
    private function decodeBodyOrPermission(Request $request, int $agentId, int $userId): array|JsonResponse
    {
        try {
            $body = $this->decodeJson($request);
        } catch (JsonException) {
            return $this->error('INVALID_JSON', self::MSG_INVALID_JSON, Response::HTTP_BAD_REQUEST);
        }

        $refusal = $this->requireEditPermission($userId, $agentId, $this->principalService, $this->principalResolver);
        if ($refusal !== null) {
            return $refusal;
        }

        return $body;
    }

}
