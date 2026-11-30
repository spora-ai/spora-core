<?php

declare(strict_types=1);

namespace Spora\Http;

use Spora\Http\Exceptions\AgentPatchValidationException;
use Spora\Models\LLMDriverConfiguration;
use Spora\Models\SpeechProviderConfiguration;
use Spora\Services\AgentStepCap;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validation surface for agent creation (`POST /api/v1/agents`).
 *
 * Extracted from {@see AgentController} so the controller stays under the
 * 20-method ceiling (S1448). The data mapping and the provider-config
 * checks need no controller state beyond {@see AgentStepCap}.
 */
final class AgentCreationValidator
{
    use JsonControllerHelpers;

    public function __construct(
        private readonly AgentStepCap $stepCap,
    ) {}

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function buildData(string $name, array $body): array
    {
        return [
            'name'          => $name,
            'description'   => trim((string) ($body['description'] ?? '')) ?: null,
            'system_prompt' => trim((string) ($body['system_prompt'] ?? '')) ?: null,
            // `notes` accepted on POST so an operator can seed runbook text
            // on first-create, not just PATCH-edit. Mirrors the PATCH path.
            'notes'         => isset($body['notes']) && is_string($body['notes']) && $body['notes'] !== ''
                ? $body['notes']
                : null,
            'llm_driver_config_id' => isset($body['llm_driver_config_id']) ? (int) $body['llm_driver_config_id'] : null,
            // The agent's own default, like the patch path. A level the
            // configuration does not offer is refused below, so the row
            // never carries a default the run would ignore.
            'default_effort'   => $body['default_effort'] ?? null,
            // Per-agent STT override (tier 1 of the cascade). FK to
            // speech_provider_configurations.id; SET NULL on delete so
            // a deleted config silently falls back to the cascade. The
            // operator's intent on POST is the same as on PATCH — accept
            // an explicit id or omit for "use cascade default".
            'speech_driver_config_id' => isset($body['speech_driver_config_id']) ? (int) $body['speech_driver_config_id'] : null,
            // The cap a new agent carries. It is bounded by the ceiling,
            // so a limit the operator set below the default cannot leave
            // an agent with a cap it may not have.
            'max_steps'     => (int) ($body['max_steps'] ?? $this->stepCap->defaultCap()),
            'allow_followup' => array_key_exists('allow_followup', $body) ? (bool) $body['allow_followup'] : true,
            // Mirror the schema default when the body omits the field
            // so a freshly-created agent exposes `voice_message_retention_count: 5`
            // immediately rather than waiting for a PATCH.
            'voice_message_retention_count' => (int) ($body['voice_message_retention_count'] ?? 5),
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $data
     */
    public function validate(string $name, array $body, ?int $principalId, array $data): ?JsonResponse
    {
        $capRefusal = null;
        if (array_key_exists('max_steps', $body)) {
            try {
                AgentPatchRequestValidator::validate(['max_steps' => $body['max_steps']], $this->stepCap);
            } catch (AgentPatchValidationException $e) {
                $capRefusal = $this->unprocessable($e->errorCode(), $e->getMessage());
            }
        }

        return ($name === ''
                ? $this->error('VALIDATION_ERROR', 'name is required.', Response::HTTP_UNPROCESSABLE_ENTITY)
                : null)
            ?? $capRefusal
            ?? $this->validateProviderConfigReferences($principalId, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function validateProviderConfigReferences(?int $principalId, array $data): ?JsonResponse
    {
        $llmConfigId = $data['llm_driver_config_id'] ?? null;
        $speechConfigId = $data['speech_driver_config_id'] ?? null;

        $llmConfig = $llmConfigId === null ? null : LLMDriverConfiguration::find((int) $llmConfigId);
        $speechConfig = $speechConfigId === null ? null : SpeechProviderConfiguration::find((int) $speechConfigId);

        $llmIneligible = $principalId !== null && $llmConfigId !== null
            && ($llmConfig === null || (!$llmConfig->is_global && (int) $llmConfig->principal_id !== $principalId));
        $speechIneligible = $principalId !== null && $speechConfigId !== null
            && ($speechConfig === null || (!$speechConfig->is_global && (int) $speechConfig->principal_id !== $principalId));

        if (!$llmIneligible && !$speechIneligible) {
            return null;
        }

        return $this->unprocessable(
            'VALIDATION_ERROR',
            'Configuration not found or does not belong to the requested principal.',
        );
    }
}
