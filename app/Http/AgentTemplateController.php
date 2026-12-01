<?php

declare(strict_types=1);

namespace Spora\Http;

use JsonException;
use OpenApi\Attributes as OA;
use Spora\AgentTemplates\AgentTemplate;
use Spora\AgentTemplates\AgentTemplateExporter;
use Spora\AgentTemplates\AgentTemplateImporter;
use Spora\AgentTemplates\AgentTemplateScanner;
use Spora\AgentTemplates\AgentTemplateValidator;
use Spora\Auth\AuthService;
use Spora\Http\Exceptions\AgentPatchValidationException;
use Spora\Http\Exceptions\EffortValidationException;
use Spora\Services\AgentServiceInterface;
use Spora\Services\PrincipalService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Agent Template endpoints:
 *
 * - GET   /api/v1/agent-templates             list built-in + plugin templates
 * - GET   /api/v1/agent-templates/{id}        get one template (full payload + warnings)
 * - POST  /api/v1/agent-templates/validate    validate a raw payload without importing
 * - POST  /api/v1/agent-templates/import      create an agent from a payload
 * - GET   /api/v1/agents/{id}/export          export an agent as a template JSON
 *
 * Replaces the previous stub `RecipeController` + `/api/v1/recipes`.
 */
final class AgentTemplateController
{
    use JsonControllerHelpers;

    public function __construct(
        private readonly AuthService $auth,
        private readonly AgentTemplateScanner $scanner,
        private readonly AgentTemplateValidator $validator,
        private readonly AgentTemplateImporter $importer,
        private readonly AgentTemplateExporter $exporter,
        private readonly AgentServiceInterface $agentService,
        private readonly ?PrincipalService $principalService = null,
    ) {}

    /**
     * GET /api/v1/agent-templates
     */
    public function index(): JsonResponse
    {
        $userId = $this->auth->currentUserId();
        if ($userId === null) {
            return $this->unauthenticated();
        }

        $templates = $this->scanner->scan();
        $summaries = array_map(
            static fn(AgentTemplate $t) => self::summarize($t),
            $templates,
        );

        return new JsonResponse(['data' => ['templates' => $summaries]]);
    }

    /**
     * GET /api/v1/agent-templates/{id}
     */
    public function show(Request $request): JsonResponse
    {
        $userId = $this->auth->currentUserId();
        if ($userId === null) {
            return $this->unauthenticated();
        }

        $id = (string) $request->attributes->get('id', '');
        foreach ($this->scanner->scan() as $template) {
            if ($template->id() === $id) {
                return new JsonResponse([
                    'data' => [
                        'template' => $template->raw(),
                        'warnings' => $template->warnings(),
                        'source'   => $template->source(),
                        'filename' => $template->filename(),
                    ],
                ]);
            }
        }

        return $this->notFound('TEMPLATE_NOT_FOUND', "Agent template '{$id}' not found.");
    }

    /**
     * POST /api/v1/agent-templates/validate
     */
    public function validatePayload(Request $request): JsonResponse
    {
        $userId = $this->auth->currentUserId();
        if ($userId === null) {
            return $this->unauthenticated();
        }

        try {
            $body = $this->decodeJson($request);
        } catch (JsonException) {
            return $this->error('INVALID_JSON', 'Request body must be valid JSON.', Response::HTTP_BAD_REQUEST);
        }

        $result = $this->validator->validate($body);
        return new JsonResponse(['data' => $result->toArray()]);
    }

    /**
     * POST /api/v1/agent-templates/import
     *
     * Single-return shape: every branch assigns `$response`, then the
     * function returns it. Keeps S1142 (≤ 3 returns) happy and makes the
     * happy / sad paths scannable in one place.
     */
    public function import(Request $request): JsonResponse
    {
        $response = null;

        $userId = $this->auth->currentUserId();
        $body = $userId !== null ? $this->decodeJsonOrNull($request) : null;
        // Resolve the principal once: the permission check and the write
        // must see the same target, or a concurrent membership change
        // could let the check pass for a group while the write lands on
        // the caller's personal principal.
        $resolvedPrincipalId = $userId !== null && $body !== null
            ? $this->resolvePrincipalIdForImport($userId, $body)
            : null;
        if ($userId === null) {
            $response = $this->unauthenticated();
        } elseif ($body === null) {
            $response = $this->invalidJson();
        } elseif ($this->cannotCreateAgent($userId, $resolvedPrincipalId)) {
            $response = $this->error('FORBIDDEN', 'Creating agents is not allowed.', Response::HTTP_FORBIDDEN);
        } else {
            // `principal_id` is API-level metadata used to attribute
            // the imported agent to a group. It is not part of the
            // template schema, so the validator would (correctly)
            // reject it under UNKNOWN_TOP_LEVEL_KEY. Pull it off
            // before validation so the template body arrives at
            // validator + importer as a clean template payload.
            $templateBody = $body;
            unset($templateBody['principal_id']);

            $validation = $this->validator->validate($templateBody);
            $response = $validation->isValid()
                ? $this->buildImportSuccess($userId, $templateBody, $resolvedPrincipalId)
                : $this->buildImportValidationError($validation);
        }

        return $response;
    }

    private function cannotCreateAgent(int $userId, ?int $resolvedPrincipalId): bool
    {
        $user = \Spora\Models\User::find($userId);
        $principal = $resolvedPrincipalId !== null ? \Spora\Models\Principal::find($resolvedPrincipalId) : null;

        return !($user !== null && ($user->isAdmin()
            || ($principal === null || $principal->type === \Spora\Models\Principal::TYPE_USER
                ? $user->canCreateAgent()
                : $this->principalService !== null
                    && ($this->principalService->callerControlsPrincipal($userId, (int) $principal->id)
                        || $this->principalService->memberMayCreateInGroup($userId, $principal)))));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function buildImportSuccess(int $userId, array $body, ?int $principalId = null): JsonResponse
    {
        try {
            $import = $this->importer->importPayload($userId, $body, $principalId);
        } catch (EffortValidationException | AgentPatchValidationException $e) {
            // A default the target configuration cannot express, and a
            // step cap above the instance's ceiling, are properties of the
            // payload — not server failures.
            return $this->error($e->errorCode(), $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(
            [
                'data' => [
                    'agent'         => $this->serializeAgent($import->agent),
                    'warnings'      => $import->warnings,
                    'tools_enabled' => $import->toolsEnabled,
                ],
            ],
            Response::HTTP_CREATED,
        );
    }

    /**
     * Authorise the `principal_id` field on an import request the same way
     * {@see AgentController::resolvePrincipalIdForCreate()} does for
     * direct agent creation: caller must be admin OR control the named
     * principal. Falls back to the caller's user-principal when the
     * PrincipalService is unwired (legacy test path) or the caller
     * fails the authorisation check.
     *
     * @param  array<string, mixed> $body
     */
    private function resolvePrincipalIdForImport(int $userId, array $body): ?int
    {
        $requested = $body['principal_id'] ?? null;
        if ($requested === null || (int) $requested <= 0) {
            return null;
        }
        $requested = (int) $requested;

        if ($this->principalService === null) {
            return null;
        }

        return $this->authorisePrincipalIdOrFallback($userId, $requested);
    }

    private function authorisePrincipalIdOrFallback(int $userId, int $requested): int
    {
        if ($this->auth->isAdmin()
            || $this->principalService->callerControlsPrincipal($userId, $requested)) {
            return $requested;
        }

        return (int) $this->principalService->ensureUserPrincipal($userId)->id;
    }

    private function buildImportValidationError(\Spora\AgentTemplates\ValidationResult $validation): JsonResponse
    {
        return new JsonResponse(
            [
                'error' => [
                    'code'    => 'VALIDATION_ERROR',
                    'message' => 'Template payload is invalid.',
                    'details' => $validation->toArray(),
                ],
            ],
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }

    /**
     * GET /api/v1/agents/{id}/export
     */
    #[OA\Parameter(
        name: 'include_settings',
        in: 'query',
        required: false,
        description: 'Include non-secret settings from the agent-specific tool override rows.',
        schema: new OA\Schema(type: 'boolean', default: false),
    )]
    public function exportAgent(Request $request): JsonResponse
    {
        $userId = $this->auth->currentUserId();
        if ($userId === null) {
            return $this->unauthenticated();
        }

        $agentId = (int) $request->attributes->get('id', 0);
        $agent = $this->agentService->getAgent($agentId, $userId);
        if ($agent === null) {
            return $this->notFound('AGENT_NOT_FOUND', 'Agent not found.');
        }

        $includeSettings = filter_var(
            $request->query->get('include_settings', false),
            FILTER_VALIDATE_BOOLEAN,
        );
        $exported = $this->exporter->export($agent, $includeSettings);

        $data = [
            'template'       => $exported['template']->raw(),
            'inline_warning' => $exported['inline_warning'],
        ];
        if (isset($exported['inline_info'])) {
            $data['inline_info'] = $exported['inline_info'];
        }

        return new JsonResponse(['data' => $data]);
    }

    private function invalidJson(): JsonResponse
    {
        return $this->error('INVALID_JSON', 'Request body must be valid JSON.', Response::HTTP_BAD_REQUEST);
    }

    /**
     * Decode the request body, returning the assoc array on success or
     * `null` on JSON error.
     *
     * @return array<string, mixed>|null
     */
    private function decodeJsonOrNull(Request $request): ?array
    {
        try {
            return $this->decodeJson($request);
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAgent(\Spora\Models\Agent $agent): array
    {
        return [
            'id'                   => (int) $agent->id,
            'name'                 => $agent->name,
            'description'          => $agent->description,
            'system_prompt'        => $agent->system_prompt,
            'llm_driver_config_id' => $agent->llm_driver_config_id,
            'max_steps'            => (int) $agent->max_steps,
            'is_active'            => (bool) $agent->is_active,
            'allow_followup'       => (bool) $agent->allow_followup,
            'retry_after_minutes'  => (int) ($agent->retry_after_minutes ?? 0),
            'max_retries'          => (int) ($agent->max_retries ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function summarize(AgentTemplate $t): array
    {
        return [
            'id'               => $t->id(),
            'name'             => $t->name(),
            'description'      => $t->description(),
            'version'          => $t->version(),
            'source'           => $t->source(),
            'filename'         => $t->filename(),
            'category'         => $t->metadata()['category'] ?? 'general',
            'icon'             => $t->metadata()['icon'] ?? 'puzzle',
            'tools_count'      => count($t->tools()),
            'required_plugins' => $t->requiredPlugins(),
            'has_warnings'     => $t->hasWarnings(),
        ];
    }
}
