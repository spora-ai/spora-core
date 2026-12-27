<?php

declare(strict_types=1);

namespace Spora\Http;

use JsonException;
use RuntimeException;
use Spora\Auth\AuthService;
use Spora\Drivers\DriverFactory;
use Spora\Models\Agent;
use Spora\Services\AgentFavoriteServiceInterface;
use Spora\Services\AgentPictures\AgentPictureService;
use Spora\Services\AgentPrincipalServiceInterface;
use Spora\Services\AgentResource;
use Spora\Services\AgentResourceContext;
use Spora\Services\Exceptions\AgentAdmissionDeniedException;
use Spora\Services\Exceptions\AgentBusyException;
use Spora\Services\Exceptions\UnauthorizedTransferException;
use Spora\Services\ToolIconResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Agent ownership-transfer endpoint.
 *
 * Routes:
 *   POST /api/v1/agents/{id}/transfer
 *
 * Split out of {@see AgentController} so the umbrella stays under
 * SonarCloud's 20-method-per-class ceiling (S1448). The transfer flow
 * is a self-contained vertical: it reads `principal_id` from the
 * body, gates on caller authorisation, and re-keys the agent's
 * `principal_id` via {@see AgentPrincipalService::transferAgent()}.
 *
 * Authorisation is enforced inside the service: the caller must control
 * both source and target principal (admin/owner of source, admin/owner
 * of the target, or owner of the target when the target is the
 * caller's user-principal). Admins skip the source side of the gate.
 */
final class AgentTransferController
{
    use JsonControllerHelpers;

    public function __construct(
        private readonly AuthService $authService,
        private readonly AgentPrincipalServiceInterface $principalService,
        private readonly AgentFavoriteServiceInterface $favoriteService,
        private readonly ?DriverFactory $driverFactory = null,
        private readonly ?ToolIconResolver $toolIconResolver = null,
        private readonly ?AgentPictureService $pictureService = null,
    ) {}

    /**
     * POST /api/v1/agents/{id}/transfer
     *
     * Body: { "principal_id": int }
     *
     * A running task blocks an ownership change (409) until its turn ends.
     */
    public function transferPrincipal(Request $request): JsonResponse
    {
        // {id} comes through the route as a request attribute. Reading
        // here (instead of declaring `int $agentId` on the signature)
        // matches AgentToolController / AgentOverrideController /
        // AgentPictureController — and avoids the Router's name-based
        // binding tripping when the parameter name and route variable
        // don't match.
        $agentId = (int) $request->attributes->get('id', 0);

        $setup = $this->resolveTransferSetup($request);
        if ($setup instanceof JsonResponse) {
            return $setup;
        }
        [$targetPrincipalId, $callerUserId] = $setup;

        $transferResult = $this->runTransfer($agentId, $targetPrincipalId, $callerUserId);
        if ($transferResult instanceof JsonResponse) {
            return $transferResult;
        }
        $agent = $transferResult;

        return new JsonResponse([
            'data' => [
                'agent' => AgentResource::toArray($agent, new AgentResourceContext(
                    supportsImageInput: $this->resolveSupportsImageInput($agent),
                    iconResolver: $this->toolIconResolver,
                    pictureService: $this->pictureService,
                    favoritedAgentIds: $this->favoriteService->loadFavoritedAgentIdsForViewer(
                        (int) $this->authService->currentUserId(),
                        [(int) $agent->id],
                    ),
                )),
            ],
        ]);
    }

    /**
     * @return array{0: int, 1: int}|JsonResponse
     */
    private function resolveTransferSetup(Request $request): array|JsonResponse
    {
        $body = $this->decodeTransferBody($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $targetPrincipalId = $this->parseTargetPrincipalId($body);
        if ($targetPrincipalId instanceof JsonResponse) {
            return $targetPrincipalId;
        }

        return $this->resolveTransferSetupWithTarget($targetPrincipalId);
    }

    /**
     * @return array{0: int, 1: int}|JsonResponse
     */
    private function resolveTransferSetupWithTarget(int $targetPrincipalId): array|JsonResponse
    {
        $callerUserId = $this->authService->currentUserId();
        if ($callerUserId === null) {
            return $this->unauthenticated();
        }
        return [$targetPrincipalId, $callerUserId];
    }

    /**
     * @param  array<string, mixed> $body
     * @return int|JsonResponse
     */
    private function parseTargetPrincipalId(array $body): int|JsonResponse
    {
        $targetPrincipalId = (int) ($body['principal_id'] ?? 0);
        if ($targetPrincipalId <= 0) {
            return $this->error('VALIDATION_ERROR', 'principal_id is required.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        return $targetPrincipalId;
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function decodeTransferBody(Request $request): array|JsonResponse
    {
        try {
            return $this->decodeJson($request);
        } catch (JsonException) {
            return $this->error('INVALID_JSON', 'Request body must be valid JSON.', Response::HTTP_BAD_REQUEST);
        }
    }

    /**
     * @return Agent|JsonResponse
     */
    private function runTransfer(int $agentId, int $targetPrincipalId, int $callerUserId): Agent|JsonResponse
    {
        try {
            $result = $this->principalService->transferAgent($agentId, $targetPrincipalId, $callerUserId);
        } catch (AgentBusyException $e) {
            $result = $this->error('AGENT_BUSY', $e->getMessage(), Response::HTTP_CONFLICT);
        } catch (UnauthorizedTransferException $e) {
            $result = $this->forbidden('FORBIDDEN', $e->getMessage());
        } catch (AgentAdmissionDeniedException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            $result = $this->notFound('NOT_FOUND', $e->getMessage());
        }

        return $result;
    }

    private function resolveSupportsImageInput(Agent $agent): bool
    {
        if ($this->driverFactory === null) {
            return false;
        }
        try {
            $driver = $this->driverFactory->makeFromAgent($agent);
        } catch (Throwable) {
            return false;
        }
        return $driver->supportsImageInput();
    }
}
