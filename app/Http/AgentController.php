<?php

declare(strict_types=1);

namespace Spora\Http;

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Auth\AuthService;
use Spora\Drivers\DriverFactory;
use Spora\Http\Exceptions\AgentPatchValidationException;
use Spora\Http\Exceptions\EffortValidationException;
use Spora\Models\Agent;
use Spora\Services\AgentFavoriteServiceInterface;
use Spora\Services\AgentPictures\AgentPictureService;
use Spora\Services\AgentResource;
use Spora\Services\AgentResourceContext;
use Spora\Services\AgentServiceInterface;
use Spora\Services\AgentStepCap;
use Spora\Services\Exceptions\AgentNotFoundException;
use Spora\Services\Exceptions\EditPermissionLostException;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Services\ToolIconResolver;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Agent CRUD endpoints.
 *
 * Tool enablement / status / overrides are handled by AgentToolController
 * and AgentOverrideController respectively. Agent ownership transfer
 * (POST /api/v1/agents/{id}/transfer) is handled by AgentTransferController.
 */
final class AgentController
{
    use JsonControllerHelpers;

    private const MSG_AGENT_NOT_FOUND = 'Agent not found.';

    /**
     * Columns the multi-select picker (ToolSettingField) is allowed to
     * request via `?select=…`. Anything outside this list is silently
     * dropped so we don't widen the API surface when the schema grows.
     */
    private const SELECTABLE_COLUMNS = ['id', 'name'];

    public function __construct(
        private readonly AuthService $authService,
        private readonly AgentServiceInterface $agentService,
        private readonly AgentFavoriteServiceInterface $favoriteService,
        private readonly ?DriverFactory $driverFactory = null,
        private readonly ?ToolIconResolver $toolIconResolver = null,
        private readonly ?AgentPictureService $pictureService = null,
        private readonly ?PrincipalService $principalService = null,
        private readonly ?PrincipalResolver $principalResolver = null,
        private readonly AgentStepCap $stepCap = new AgentStepCap(),
    ) {}

    /**
     * GET /api/v1/agents
     *
     * Optional `?select=id,name` query param projects to a subset of columns
     * (used by the multi-select ToolSetting field to fetch the agent list
     * without serializing the full payload). Columns are allowlisted so
     * clients can't request internal fields like `system_prompt`. Backward-
     * compatible: no `?select` returns the full payload via AgentService.
     */
    public function index(?Request $request = null): JsonResponse
    {
        $userId = $this->authService->currentUserId();

        // `?principal_id=` is repeatable and intersects with the user's
        // visible principals — the caller can never scope to a principal
        // they don't own. Empty list = "no filter, show every visible
        // agent", matching the legacy behaviour.
        $principalFilter = $this->resolvePrincipalFilter($request, $userId);

        $select = $request?->query->get('select');
        if (is_string($select) && $select !== '') {
            $requested = array_values(array_filter(
                array_map('trim', explode(',', $select)),
                static fn(string $c): bool => $c !== '',
            ));
            $columns = array_values(array_intersect($requested, self::SELECTABLE_COLUMNS));
            if ($columns !== []) {
                $principalIds = $this->principalResolver?->visiblePrincipalIds($userId) ?? [];
                // Caller may have no principals — likely a freshly-registered
                // user whose principal hasn't been materialised yet. Materialise
                // the user-principal on the fly so the picker doesn't render
                // empty even though ownership will work going forward.
                if ($principalIds === [] && $this->principalService !== null) {
                    $principalIds = [(int) $this->principalService->ensureUserPrincipal($userId)->id];
                }
                $query = Agent::whereIn('principal_id', $principalIds);
                if ($principalFilter !== null) {
                    $query->whereIn('principal_id', $principalFilter);
                }
                $agents = $query->orderBy('name')->get($columns)->all();
                return new JsonResponse(['data' => ['agents' => $agents]]);
            }
        }

        $agents = $this->agentService->getAgentsForUser($userId, $principalFilter);

        return new JsonResponse(['data' => ['agents' => $agents]]);
    }

    /**
     * The `?principal_id=` filter, narrowed to the principals the caller
     * can see. Null when the request carried no filter; an empty list
     * when every requested principal is out of scope.
     *
     * Symfony's `query->all('principal_id')` throws on a scalar, so
     * the parser reads the whole bag and pulls the slot — one path then
     * yields a scalar or an array.
     *
     * @return list<int>|null
     */
    private function resolvePrincipalFilter(?Request $request, int $userId): ?array
    {
        return AgentFilterParser::parsePrincipalFilter($request, $userId, $this->principalResolver, $this->principalService);
    }

    /**
     * POST /api/v1/agents
     */
    public function store(Request $request): JsonResponse
    {
        $userId = $this->authService->currentUserId();

        if ($userId === null) {
            return $this->error('UNAUTHENTICATED', 'Authentication required.', Response::HTTP_UNAUTHORIZED);
        }

        $bodyOrError = $this->safeDecodeJson($request);
        if ($bodyOrError instanceof JsonResponse) {
            return $bodyOrError;
        }

        return $this->createAgentFromBody((int) $userId, $bodyOrError);
    }

    /**
     * Whether this caller may create an agent owned by the given principal.
     *
     * Personal agents gate on the user's CREATE_AGENT bit (or ADMIN). Group
     * agents gate on membership: owner/admin always, ordinary members only
     * when the group has opted in. Non-members never reach either path.
     */
    private function mayCreateAgent(int $userId, ?\Spora\Models\Principal $principal): bool
    {
        $user = \Spora\Models\User::find($userId);
        if ($user === null || $user->isAdmin()) {
            return $user !== null;
        }

        if ($this->principalService === null) {
            // Legacy test wiring without the service: no group context,
            // so the bit is the only gate that can apply.
            return $user->canCreateAgent();
        }

        return $this->principalService->mayManagePrincipal($userId, $principal, 'create');
    }

    private function createAgentFromBody(int $userId, array $body): JsonResponse
    {
        $principalId = $this->resolvePrincipalIdForCreate($userId, $body);
        $name = trim((string) ($body['name'] ?? ''));

        $validator = new AgentCreationValidator($this->stepCap);
        $data = $validator->buildData($name, $body);
        $createPrincipal = $principalId !== null ? \Spora\Models\Principal::find($principalId) : null;
        $creationRefusal = !$this->mayCreateAgent($userId, $createPrincipal)
            ? $this->error('FORBIDDEN', 'Creating agents is not allowed.', Response::HTTP_FORBIDDEN)
            : null;
        $earlyExit = $creationRefusal ?? $validator->validate($name, $body, $principalId, $data);
        if ($earlyExit !== null) {
            return $earlyExit;
        }

        try {
            $agent = $this->agentService->createAgent($userId, $data, $principalId);

            return new JsonResponse(
                ['data' => ['agent' => AgentResource::toArray($agent, $this->agentResourceContext($agent))]],
                Response::HTTP_CREATED,
            );
        } catch (EffortValidationException $e) {
            return $this->unprocessable($e->errorCode(), $e->getMessage());
        }
    }

    /**
     * Resolve the owning principal for {@see store()}. Accepts an
     * explicit `principal_id` in the body when the caller is admin or
     * owns the target principal; otherwise the caller's user-principal.
     * Returns null when no PrincipalService is wired (legacy test path).
     *
     * @param  array<string, mixed> $body
     */
    private function resolvePrincipalIdForCreate(int $userId, array $body): ?int
    {
        if ($this->principalService === null) {
            return null;
        }

        $requested = $body['principal_id'] ?? null;
        if ($requested === null || (int) $requested <= 0) {
            return (int) $this->principalService->ensureUserPrincipal($userId)->id;
        }

        return $this->authorisePrincipalIdOrFallback($userId, (int) $requested);
    }

    private function authorisePrincipalIdOrFallback(int $userId, int $requested): int
    {
        if ($this->authService->isAdmin()
            || $this->principalService->callerControlsPrincipal($userId, $requested)) {
            return $requested;
        }
        // An ordinary member may address the group principal when the group
        // lets members create agents; the creation gate re-checks the same
        // condition before anything is created.
        $principal = \Spora\Models\Principal::find($requested);
        if ($principal !== null && $principal->type === \Spora\Models\Principal::TYPE_GROUP
            && $this->principalService->memberMayCreateInGroup($userId, $principal)) {
            return $requested;
        }
        return (int) $this->principalService->ensureUserPrincipal($userId)->id;
    }

    /**
     * GET /api/v1/agents/{id}
     */
    public function show(Request $request): JsonResponse
    {
        $userId = $this->authService->currentUserId();
        $agentId = (int) $request->attributes->get('id', 0);

        $agent = $this->agentService->getAgent($agentId, $userId);

        if ($agent === null) {
            return $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND);
        }

        return new JsonResponse(['data' => ['agent' => AgentResource::toArray($agent, $this->agentResourceContext($agent))]]);
    }

    /**
     * PATCH /api/v1/agents/{id}
     */
    public function update(Request $request): JsonResponse
    {
        $userId = $this->authService->currentUserId();
        $agentId = (int) $request->attributes->get('id', 0);

        $bodyOrError = $this->safeDecodeJson($request);
        if ($bodyOrError instanceof JsonResponse) {
            return $bodyOrError;
        }
        $body = $bodyOrError;

        // One variable for the refusal and the patched agent: a second
        // guard would put the endpoint over the S1142 three-return ceiling.
        try {
            $patched = $this->applyAgentPatch($agentId, $userId, $body);
        } catch (EffortValidationException $e) {
            $patched = $this->unprocessable($e->errorCode(), $e->getMessage());
        }

        if ($patched instanceof JsonResponse) {
            return $patched;
        }

        return new JsonResponse(['data' => ['agent' => AgentResource::toArray($patched, $this->agentResourceContext($patched))]]);
    }

    /**
     * Apply the agents-row write plus the optional profile_picture nested
     * object. Returns the updated Agent on success, or a JsonResponse (404
     * or 422) on failure. Extracted from `update()` so the controller stays
     * under the 3-return ceiling (S1142) and 15-cognitive-complexity ceiling
     * (S3776).
     *
     * The `profile_picture` payload is validated *before* the agents-row
     * write so an invalid picture never partially overwrites the name /
     * description / system_prompt. The picture update itself runs after
     * the agents row is written, so a throw there leaves the row already
     * updated.
     */
    private function applyAgentPatch(int $agentId, int $userId, array $body): Agent|JsonResponse
    {
        // `is_favorite` is gone from this allowlist — the column
        // no longer exists on `agents`. The toggle is per-user via
        // `POST /agents/{id}/favorite` / `DELETE /agents/{id}/favorite`.
        $allowed = ['name', 'description', 'system_prompt', 'notes', 'llm_driver_config_id', 'speech_driver_config_id', 'max_steps', 'default_effort', 'allow_followup', 'retry_after_minutes', 'max_retries', 'voice_message_retention_count', 'is_pinned', 'is_archived'];
        $data = array_intersect_key($body, array_flip($allowed));
        $this->coerceBooleanFlags($data);
        $validationError = $this->validateAgentPatch($data);
        $picturePayload = $this->validateProfilePicturePayload($body);

        // Both validators may produce a 422; the agents-row validator
        // runs first so the precedence matches the previous short-
        // circuit order. Consolidated into one guard so this method
        // stays under the S1142 3-return ceiling.
        $visibleAgent = $this->agentService->getAgent($agentId, $userId);
        $referenceError = $visibleAgent === null
            ? null
            : (new AgentCreationValidator($this->stepCap))->validateProviderConfigReferences((int) $visibleAgent->principal_id, $data);
        $editRefusal = $visibleAgent === null || $this->principalService === null
            || $this->principalService->mayManagePrincipal($userId, $visibleAgent->principal, 'edit')
            ? null
            : $this->error('FORBIDDEN', 'Editing agents is not allowed.', Response::HTTP_FORBIDDEN);

        $earlyExit = $validationError
            ?? ($picturePayload instanceof JsonResponse ? $picturePayload : null)
            ?? ($visibleAgent === null ? $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND) : null)
            ?? $editRefusal
            ?? $referenceError;
        if ($earlyExit !== null) {
            return $earlyExit;
        }

        try {
            $agent = $this->patchWithRecheckedEditPermission($agentId, $userId, $data);
        } catch (EditPermissionLostException) {
            return $this->error('FORBIDDEN', 'Editing agents is not allowed.', Response::HTTP_FORBIDDEN);
        }
        if ($agent === null) {
            return $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND);
        }

        $this->applyProfilePictureUpdate($agentId, $picturePayload);

        return $agent;
    }

    /**
     * The write with a re-check of edit rights against the row's current
     * principal, inside the same transaction that holds the row lock.
     * A concurrent transfer that removes edit rights rolls the write
     * back with {@see EditPermissionLostException} instead of
     * committing an edit the caller lost the right to make.
     */
    private function patchWithRecheckedEditPermission(int $agentId, int $userId, array $data): ?Agent
    {
        return Capsule::connection()->transaction(function () use ($agentId, $userId, $data) {
            $row = Capsule::table('agents')->where('id', $agentId)->lockForUpdate()->first();
            // No row (stubbed service in tests): the service owns the
            // visibility answer, so there is nothing to re-check against.
            if ($row !== null) {
                $principal = \Spora\Models\Principal::find((int) $row->principal_id);
                if ($this->principalService !== null
                    && !$this->principalService->mayManagePrincipal($userId, $principal, 'edit')) {
                    throw new EditPermissionLostException();
                }
            }

            return $this->agentService->updateAgent($agentId, $userId, $data);
        });
    }

    /**
     * A provider reference is only usable when the configuration is
     * global or owned by the agent's own principal: a private
     * configuration belongs to the principal that pays for it, and
     * pointing an agent at another principal's would spend their
     * provider account.
     *
     * @param array<string, mixed> $data
     */
    /**
     * Coerce the boolean-flag PATCH fields (is_pinned / is_archived) to
     * real bools. Booleans arrive as either real bools or boolean-strings
     * (the form layer + curl both send 'true'/'false'). FILTER_VALIDATE_BOOLEAN
     * normalises both to a real bool regardless of transport. notes stays a
     * raw string (markdown) — never coerced.
     *
     * @param array<string, mixed> $data
     */
    private function coerceBooleanFlags(array &$data): void
    {
        // `is_favorite` is not a PATCH field — the column was dropped in
        // migration 0079 and the per-user pivot is set via dedicated
        // endpoints (not PATCH).
        foreach (['is_pinned', 'is_archived'] as $boolKey) {
            if (array_key_exists($boolKey, $data)) {
                $data[$boolKey] = filter_var($data[$boolKey], FILTER_VALIDATE_BOOLEAN);
            }
        }
    }

    /**
     * Validate the per-column invariants the DB cannot enforce via a
     * CHECK constraint (Laravel's SQLite grammar does not emit column-
     * level CHECK clauses). The DB-side constraint in migration 0081
     * still backs this up, but a 422 here gives a friendlier error than
     * a SQLSTATE 23000 surfaced by the SQLite driver.
     *
     * @param  array<string, mixed> $data
     * @return JsonResponse|null 422 response on the first failure.
     */
    private function validateAgentPatch(array $data): ?JsonResponse
    {
        try {
            AgentPatchRequestValidator::validate($data, $this->stepCap);
        } catch (AgentPatchValidationException $e) {
            return $this->unprocessable($e->errorCode(), $e->getMessage());
        }

        return null;
    }

    /**
     * Validate the profile_picture nested payload (type + shape + enum
     * values). Returns the validated payload on success, or a 422
     * JsonResponse on the first failure. Empty array means "no
     * picture payload to apply". Delegates to
     * {@see \Spora\Services\ProfilePictures\ProfilePictureService::validatePayload()}
     * so the wire contract lives in one place — the same path runs
     * for {@see GroupController}.
     *
     * @param  array<string, mixed> $body
     * @return array<string, string>|JsonResponse
     */
    private function validateProfilePicturePayload(array $body): array|JsonResponse
    {
        if (!array_key_exists('profile_picture', $body) || $this->pictureService === null) {
            return [];
        }
        $validated = $this->pictureService->validatePayload($body['profile_picture']);
        if ($validated instanceof \Spora\Services\ProfilePictures\ProfilePictureValidationError) {
            return $this->unprocessable($validated->code, $validated->message);
        }
        /** @var array<string, string> $validated */
        return $validated;
    }

    /**
     * Write the profile_picture nested object (archetype / variant_key /
     * palette_key) when the payload is a well-formed object. No-op for
     * missing / null / scalar / list payloads — the validator in
     * {@see applyAgentPatch()} ensures we never reach this helper
     * with anything else. The picture row lives in its own table, so a
     * throw here surfaces a 5xx after the agents row was written.
     *
     * @param array<string, string> $picture
     */
    private function applyProfilePictureUpdate(int $agentId, array $picture): void
    {
        if ($picture === [] || $this->pictureService === null) {
            return;
        }
        $this->pictureService->updateAvatar(
            $agentId,
            isset($picture['archetype']) ? (string) $picture['archetype'] : null,
            isset($picture['variant_key']) ? (string) $picture['variant_key'] : null,
            isset($picture['palette_key']) ? (string) $picture['palette_key'] : null,
        );
    }

    /**
     * DELETE /api/v1/agents/{id}
     */
    public function destroy(Request $request): JsonResponse
    {
        $userId = $this->authService->currentUserId();
        $agentId = (int) $request->attributes->get('id', 0);

        return $this->deleteOrResponse((int) $userId, $agentId);
    }

    private function deleteOrResponse(int $userId, int $agentId): JsonResponse
    {
        $agent = $this->agentService->getAgent($agentId, $userId);
        $forbidden = $agent !== null && $this->principalService !== null
            && !$this->principalService->mayManagePrincipal($userId, $agent->principal, 'delete')
            ? $this->error('FORBIDDEN', 'Deleting agents is not allowed.', Response::HTTP_FORBIDDEN)
            : null;
        // deleteAgent returns false both when another request deleted
        // the agent first (the desired end state still holds) and when
        // a concurrent transfer made it invisible without deleting it
        // (the agent survives). Re-check raw existence so the second
        // case reports 404 instead of a false success.
        $deleted = $agent === null || $forbidden !== null ? false : $this->agentService->deleteAgent($agentId, $userId);
        $survived = $agent !== null && $forbidden === null && !$deleted
            && Capsule::table('agents')->where('id', $agentId)->exists();
        $error = ($agent === null ? $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND) : null)
            ?? $forbidden
            ?? ($survived ? $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND) : null);

        return $error ?? new JsonResponse(['data' => ['deleted' => true]]);
    }

    /**
     * POST /api/v1/agents/{id}/favorite — mark the agent as a favourite
     * for the calling user. Per-user; idempotent.
     */
    public function favorite(Request $request): JsonResponse
    {
        $userId = $this->authService->currentUserId();
        if ($userId === null) {
            return $this->error('UNAUTHORIZED', 'Login required.', Response::HTTP_UNAUTHORIZED);
        }
        $agentId = (int) $request->attributes->get('id', 0);

        try {
            $this->favoriteService->setFavorite($userId, $agentId);
        } catch (AgentNotFoundException) {
            return $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND);
        }

        return new JsonResponse(['data' => ['is_favorite' => true]]);
    }

    /**
     * DELETE /api/v1/agents/{id}/favorite — drop the favourite for the
     * calling user. No-op if no row exists.
     */
    public function unfavorite(Request $request): JsonResponse
    {
        $userId = $this->authService->currentUserId();
        if ($userId === null) {
            return $this->error('UNAUTHORIZED', 'Login required.', Response::HTTP_UNAUTHORIZED);
        }
        $agentId = (int) $request->attributes->get('id', 0);

        try {
            $this->favoriteService->unsetFavorite($userId, $agentId);
        } catch (AgentNotFoundException) {
            return $this->notFound("AGENT_NOT_FOUND", self::MSG_AGENT_NOT_FOUND);
        }

        return new JsonResponse(['data' => ['is_favorite' => false]]);
    }

    private function agentResourceContext(Agent $agent): AgentResourceContext
    {
        // Pre-load the caller's favourited set so the per-viewer
        // `is_favorite` field is correct on every single-agent response
        // (show, store, update, transfer). Without this the field would
        // default to false (the legacy shared column is gone) and the
        // dashboard's post-toggle re-fetch would see the wrong value.
        $favoritedIds = $this->favoriteService->loadFavoritedAgentIdsForViewer(
            (int) $this->authService->currentUserId(),
            [(int) $agent->id],
        );
        $supportsImageInput = false;
        if ($this->driverFactory !== null) {
            try {
                $supportsImageInput = $this->driverFactory->makeFromAgent($agent)->supportsImageInput();
            } catch (Throwable) {
                $supportsImageInput = false;
            }
        }

        return new AgentResourceContext(
            supportsImageInput: $supportsImageInput,
            iconResolver: $this->toolIconResolver,
            pictureService: $this->pictureService,
            favoritedAgentIds: $favoritedIds,
        );
    }
}
