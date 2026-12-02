<?php

declare(strict_types=1);

namespace Spora\Http;

use Spora\Services\ToolConfigService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tool-resolver helpers for AgentToolController and AgentOverrideController.
 * Consumers must expose a `toolConfigService` property of type ToolConfigService.
 */
trait AgentControllerToolHelpers
{
    private function resolveToolClassFromRequest(Request $request): ?string
    {
        $toolId = (string) $request->attributes->get('toolId', '');

        if ($toolId === '') {
            return null;
        }

        /** @var ToolConfigService $toolConfig */
        $toolConfig = $this->toolConfigService;

        return $toolConfig->resolveToolClass($toolId);
    }

    /**
     * Gate for agent-tool writes (enable/disable, overrides, operation
     * patches). Returns null when the caller may edit the agent, else the
     * refusal: 404 for invisible agents (no existence leak), 403 for
     * callers who may view but not edit. Without the two optional
     * collaborators (legacy test wiring) visibility and the edit gate
     * cannot be checked, so the legacy visibility-only behaviour holds.
     */
    private function requireEditPermission(int $userId, int $agentId): ?JsonResponse
    {
        /** @var \Spora\Services\PrincipalService|null $principalService */
        $principalService = $this->principalService ?? null;
        /** @var \Spora\Services\PrincipalResolver|null $principalResolver */
        $principalResolver = $this->principalResolver ?? null;

        if ($principalService === null || $principalResolver === null) {
            return null;
        }

        $agent = \Spora\Models\Agent::find($agentId);
        $visible = $agent !== null
            && in_array((int) $agent->principal_id, $principalResolver->visiblePrincipalIds($userId), true);

        if (!$visible) {
            return $this->notFound('AGENT_NOT_FOUND', 'Agent not found.');
        }

        return $principalService->mayManagePrincipal($userId, $agent->principal, 'edit')
            ? null
            : $this->error('FORBIDDEN', 'Editing agents is not allowed.', Response::HTTP_FORBIDDEN);
    }
}
