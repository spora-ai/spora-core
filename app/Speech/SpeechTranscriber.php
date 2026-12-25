<?php

declare(strict_types=1);

namespace Spora\Speech;

use Psr\Log\LoggerInterface;
use Spora\Http\Exceptions\SpeechTranscribeException;
use Spora\Metering\MeteringContext;
use Spora\Metering\MeteringGuard;
use Spora\Metering\NullUsageMeter;
use Spora\Metering\SpeechSubject;
use Spora\Metering\UsageMeterInterface;
use Spora\Models\Agent;
use Spora\Models\MediaAsset;
use Spora\Models\Principal;
use Spora\Services\AgentServiceInterface;
use Spora\Services\MediaArchive\MediaArchiveService;
use Spora\Services\MediaArchive\MediaAssetReader;
use Spora\Services\MediaArchive\MetadataExtractor;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Speech\Exceptions\TranscriptAssetUnavailableException;
use Throwable;

/**
 * The one place a recording becomes text.
 *
 * Two surfaces drive it: the SPA's recorder button
 * ({@see \Spora\Http\SpeechTranscribeController}) and the API-key
 * surfaces ({@see \Spora\Http\AgentApi\AgentApiSpeechController}). They
 * have to agree on which provider a recording goes to — the agent's
 * pinned `speech_driver_config_id` first, then the agent's principal
 * preference, then the global default — because a caller that recorded
 * in the browser and a caller that posted a file to the same agent are
 * asking the same agent the same question.
 *
 * The provider's own settings lookup never sees the agent id. The v2
 * cascade (the resolved configuration row, pushed in by
 * {@see SpeechToTextRegistry::configuredProvider()}) is the source of
 * truth, and threading the agent id would let the v1
 * `agent_tool_overrides` path pick a different API key on a surface the
 * SPA does not use.
 *
 * Failures carry their status and error code on
 * {@see SpeechTranscribeException}, so a controller maps a branch
 * without rebuilding the wire shape.
 */
final class SpeechTranscriber
{
    private readonly MeteringGuard $metering;

    public function __construct(
        private readonly SpeechToTextRegistry $registry,
        private readonly MediaAssetReader $mediaReader,
        private readonly MediaArchiveService $mediaArchive,
        private readonly ?LoggerInterface $logger = null,
        ?UsageMeterInterface $usageMeter = null,
        private readonly ?MetadataExtractor $metadataExtractor = null,
        private readonly ?PrincipalService $principalService = null,
        private readonly ?AgentServiceInterface $agentService = null,
        private readonly ?PrincipalResolver $principalResolver = null,
    ) {
        $this->metering = new MeteringGuard($usageMeter ?? new NullUsageMeter(), $logger);
    }

    public function supportsSpeechMetering(): bool
    {
        return $this->metering->supportsSpeech();
    }

    /**
     * Transcribe an asset the caller owns.
     *
     * @throws SpeechTranscribeException
     */
    public function transcribeOwned(
        string $mediaId,
        ?int $agentId,
        int $userId,
        ?string $language = null,
    ): TranscriptionResult {
        return $this->run($mediaId, $userId, $agentId, $userId, $language);
    }

    /**
     * Transcribe an asset the caller reached by a scope of its own.
     *
     * The API-key surfaces reach an asset through the key's own rules,
     * which are wider than the reader's user-based predicate: an asset
     * a plugin stored for the agent carries no `user_id`, so the reader
     * would refuse an asset the key may read. The caller has already
     * decided the asset is readable — this only skips the reader's
     * narrower check.
     *
     * @throws SpeechTranscribeException
     */
    public function transcribeReachable(
        string $mediaId,
        ?int $agentId,
        int $userId,
        ?string $language = null,
        ?SpeechAuthorizationSnapshot $authorization = null,
    ): TranscriptionResult {
        return $this->run($mediaId, null, $agentId, $userId, $language, $authorization);
    }

    /**
     * The provider is resolved before the asset is read, so a caller with
     * no driver at all is told that rather than being sent after a media
     * id it never had.
     *
     * @param int|null $ownerUserId whose ownership of the asset is
     *        checked; null skips the check, for a caller that authorised
     *        the read by another rule.
     *
     * @throws SpeechTranscribeException
     */
    private function run(
        string $mediaId,
        ?int $ownerUserId,
        ?int $agentId,
        int $userId,
        ?string $language,
        ?SpeechAuthorizationSnapshot $authorization = null,
    ): TranscriptionResult {
        return $this->metering->supportsSpeech()
            ? $this->runMetered($mediaId, $ownerUserId, $agentId, $userId, $language, $authorization)
            : $this->runLegacy($mediaId, $ownerUserId, $agentId ?? 0, $userId, $language);
    }

    private function runLegacy(string $mediaId, ?int $ownerUserId, int $agentId, int $userId, ?string $language): TranscriptionResult
    {
        $provider = $this->requireConfiguredProvider($userId, $agentId);
        $asset = $this->loadAsset($mediaId, $ownerUserId);
        $result = $this->callProvider($provider, $asset, $language, $userId);
        $this->mediaArchive->writeTranscript($mediaId, $result);

        return $result;
    }

    private function runMetered(
        string $mediaId,
        ?int $ownerUserId,
        ?int $requestedAgentId,
        int $userId,
        ?string $language,
        ?SpeechAuthorizationSnapshot $authorization,
    ): TranscriptionResult {
        $call = $this->prepareMeteredCall($mediaId, $ownerUserId, $requestedAgentId, $userId, $language, $authorization);
        $decision = $this->metering->evaluateSpeech($call['context'], $call['subject']);
        if ($decision?->isHard()) {
            if (in_array($decision->scope, ['speech:admission', 'usage:unavailable'], true)) {
                $this->metering->cancelReservation($call['context']);
                throw SpeechTranscribeException::admissionUnavailable(
                    'Speech usage admission is temporarily unavailable. Please try again shortly.',
                );
            }
            throw SpeechTranscribeException::usageLimit($decision->reason);
        }

        $this->assertAgentStableOrCancelReservation($call, $ownerUserId, $userId, $authorization);
        $result = $this->callMeteredProvider($call, $language, $userId);
        $this->assertAgentStableOrCancelReservation($call, $ownerUserId, $userId, $authorization);
        $this->settleMeteredCall($call, $result, $mediaId, $language);

        return $result;
    }

    /**
     * @return array{
     *     agent_id: int,
     *     agent_principal_id: ?int,
     *     provider: SpeechToTextProviderInterface,
     *     asset: array{status: 'data_url'|'local', bytes: string, mime: string},
     *     context: MeteringContext,
     *     subject: SpeechSubject,
     *     duration_ms: ?float
     * }
     */
    private function prepareMeteredCall(
        string $mediaId,
        ?int $ownerUserId,
        ?int $requestedAgentId,
        int $userId,
        ?string $language,
        ?SpeechAuthorizationSnapshot $authorization,
    ): array {
        // Establish that a session caller may read the asset before its
        // linked agent is allowed to influence provider selection.
        $asset = $this->loadAsset($mediaId, $ownerUserId);
        $inferredAgent = $requestedAgentId === null && $ownerUserId !== null;
        $agentId = $requestedAgentId ?? $this->authorizedAssetAgentId($mediaId, $userId);
        $agentId = max(0, $agentId);
        $agentPrincipalId = $this->agentPrincipalId($agentId, $ownerUserId, $userId);
        if ($agentId > 0 && $agentPrincipalId === null) {
            throw SpeechTranscribeException::providerUnavailable('The authorized agent could not be resolved.');
        }

        $provider = $this->registry->configuredProvider($userId, $agentId);
        if ($provider === null && $inferredAgent && $agentId > 0) {
            // An asset link selects agent preferences only when usable. Keep
            // the former caller-scoped fallback for an unconfigured agent.
            $agentId = 0;
            $agentPrincipalId = null;
            $provider = $this->registry->configuredProvider($userId, 0);
        }
        if ($provider === null) {
            throw SpeechTranscribeException::providerUnavailable(
                'No speech-to-text provider is configured. Add an API key in Settings → Tools for OpenAI-compatible STT (Mistral, OpenAI Whisper, Groq, etc.) or install spora-plugin-muse.',
            );
        }
        $this->assertAgentPrincipalStable($agentId, $ownerUserId, $userId, $agentPrincipalId, $authorization);
        $configuredPrincipalId = $this->registry->effectiveConfigurationPrincipalId();
        if ($agentId > 0 && $configuredPrincipalId !== null && $configuredPrincipalId !== $agentPrincipalId) {
            throw SpeechTranscribeException::providerUnavailable('Speech provider ownership changed while resolving its configuration.');
        }

        $context = $this->meteringContext($agentId, $userId, $configuredPrincipalId ?? $agentPrincipalId);
        $identity = $this->registry->meteringIdentity($provider);
        $probe = $this->metadataExtractor?->extractAudioVideoMeta($asset['bytes'], $asset['mime']);
        $durationMs = isset($probe['duration_seconds']) ? $probe['duration_seconds'] * 1000 : null;
        $subject = new SpeechSubject(
            $identity['provider'],
            $identity['model'],
            $mediaId,
            $durationMs,
            $this->registry->effectiveConfigurationIsGlobal(),
            $language,
        );

        return [
            'agent_id' => $agentId,
            'agent_principal_id' => $agentPrincipalId,
            'provider' => $provider,
            'asset' => $asset,
            'context' => $context,
            'subject' => $subject,
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * @param array{
     *     agent_id: int,
     *     agent_principal_id: ?int,
     *     provider: SpeechToTextProviderInterface,
     *     asset: array{status: 'data_url'|'local', bytes: string, mime: string},
     *     context: MeteringContext,
     *     subject: SpeechSubject,
     *     duration_ms: ?float
     * } $call
     */
    private function callMeteredProvider(array $call, ?string $language, int $userId): TranscriptionResult
    {
        try {
            return $this->callProvider($call['provider'], $call['asset'], $language, $userId);
        } catch (Throwable $e) {
            $this->metering->cancelReservation($call['context']);
            throw $e;
        }
    }

    /**
     * @param array{
     *     agent_id: int,
     *     agent_principal_id: ?int,
     *     provider: SpeechToTextProviderInterface,
     *     asset: array{status: 'data_url'|'local', bytes: string, mime: string},
     *     context: MeteringContext,
     *     subject: SpeechSubject,
     *     duration_ms: ?float
     * } $call
     */
    private function settleMeteredCall(array $call, TranscriptionResult $result, string $mediaId, ?string $language): void
    {
        $subject = $call['subject'];
        $settledSubject = new SpeechSubject(
            $subject->provider,
            $subject->model,
            $mediaId,
            $call['duration_ms'] ?? $result->durationMs,
            $subject->installationPaid,
            $language,
            $subject->operationId,
        );
        $decision = $this->metering->settleSpeech(
            $call['context'],
            $settledSubject,
            fn() => $this->persistTranscript($mediaId, $result),
        );
        if ($decision?->scope === 'speech:settlement') {
            $this->metering->cancelReservation($call['context']);
            throw SpeechTranscribeException::settlementFailed(
                'Speech was transcribed, but usage settlement or transcript storage failed. Do not retry this request automatically.',
            );
        }
        if ($decision?->isHard()) {
            $this->metering->cancelReservation($call['context']);
            throw SpeechTranscribeException::usageLimit($decision->reason);
        }
    }

    private function persistTranscript(string $mediaId, TranscriptionResult $result): void
    {
        if (!$this->mediaArchive->writeTranscript($mediaId, $result, requirePayload: true)) {
            throw new TranscriptAssetUnavailableException('The speech transcript asset no longer exists.');
        }
    }

    private function assertAgentPrincipalStable(
        int $agentId,
        ?int $ownerUserId,
        int $userId,
        ?int $expectedPrincipalId,
        ?SpeechAuthorizationSnapshot $authorization = null,
    ): void {
        $currentPrincipalId = $this->agentPrincipalId($agentId, $ownerUserId, $userId);
        $authorizationChanged = $authorization !== null
            && ($authorization->agentId !== $agentId
                || $currentPrincipalId !== $authorization->principalId
                || $this->principalResolver?->ownerUserId($currentPrincipalId) !== $authorization->ownerUserId);
        if ($authorizationChanged || ($agentId > 0 && $currentPrincipalId !== $expectedPrincipalId)) {
            throw SpeechTranscribeException::providerUnavailable('Agent authorization changed during speech transcription.');
        }
    }

    /** @param array{agent_id: int, agent_principal_id: ?int, context: MeteringContext} $call */
    private function assertAgentStableOrCancelReservation(
        array $call,
        ?int $ownerUserId,
        int $userId,
        ?SpeechAuthorizationSnapshot $authorization,
    ): void {
        try {
            $this->assertAgentPrincipalStable($call['agent_id'], $ownerUserId, $userId, $call['agent_principal_id'], $authorization);
        } catch (SpeechTranscribeException $e) {
            $this->metering->cancelReservation($call['context']);
            throw $e;
        } catch (Throwable) {
            $this->metering->cancelReservation($call['context']);
            throw SpeechTranscribeException::providerUnavailable('Agent authorization could not be verified during speech transcription.');
        }
    }

    private function meteringContext(int $agentId, int $userId, ?int $resolvedPrincipalId): MeteringContext
    {
        $principalId = $resolvedPrincipalId
            ?? ($agentId > 0 ? 0 : $this->userPrincipalId($userId));
        return new MeteringContext(
            0,
            $agentId,
            $principalId,
            $userId > 0 ? $userId : null,
            false,
        );
    }

    private function authorizedAssetAgentId(string $mediaId, int $userId): int
    {
        if ($this->agentService === null) {
            return 0;
        }
        $agentId = MediaAsset::query()->whereKey($mediaId)->value('agent_id');
        if (!is_numeric($agentId) || (int) $agentId <= 0) {
            return 0;
        }

        return $this->agentService->getAgent((int) $agentId, $userId) === null ? 0 : (int) $agentId;
    }

    private function agentPrincipalId(int $agentId, ?int $ownerUserId, int $userId): ?int
    {
        if ($agentId <= 0) {
            return null;
        }
        $agent = $ownerUserId !== null && $this->agentService !== null
            ? $this->agentService->getAgent($agentId, $userId)
            : Agent::query()->find($agentId);

        return $agent?->principal_id === null ? null : (int) $agent->principal_id;
    }

    private function userPrincipalId(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        if ($this->principalService !== null) {
            return (int) $this->principalService->ensureUserPrincipal($userId)->id;
        }
        $id = Principal::query()->where('type', Principal::TYPE_USER)->where('user_id', $userId)->value('id');
        return $id === null ? 0 : (int) $id;
    }

    /**
     * @throws SpeechTranscribeException 503 when no provider reports configured.
     */
    private function requireConfiguredProvider(int $userId, int $agentId): SpeechToTextProviderInterface
    {
        $provider = $this->registry->configuredProvider($userId, $agentId);

        if ($provider === null) {
            throw SpeechTranscribeException::providerUnavailable(
                'No speech-to-text provider is configured. Add an API key in Settings → Tools for OpenAI-compatible STT (Mistral, OpenAI Whisper, Groq, etc.) or install spora-plugin-muse.',
            );
        }

        return $provider;
    }

    /**
     * @return array{status: 'data_url', bytes: string, mime: string}
     *         | array{status: 'local', bytes: string, mime: string}
     *
     * @throws SpeechTranscribeException 404 when the reader yields null
     *         (missing / unauthorized / legacy storage mode — no
     *         existence leak between reasons);
     *         422 INVALID_AUDIO when the asset is only an external
     *         `source_url` pointer (the provider needs bytes, not a URL).
     */
    private function loadAsset(string $mediaId, ?int $ownerUserId): array
    {
        $asset = $this->mediaReader->readAsset($mediaId, $ownerUserId);

        if ($asset === null) {
            throw SpeechTranscribeException::mediaNotFound('Media asset not found or not accessible.');
        }

        if ($asset['status'] === 'data_url' || $asset['status'] === 'local') {
            return $asset;
        }

        // The reader's PHPDoc union is exhaustive (data_url | local | external);
        // the only remaining value is `external`, which the provider can't
        // consume (it needs bytes, not a URL).
        throw SpeechTranscribeException::invalidAudio(
            'External media assets cannot be transcribed without first being promoted to local storage.',
        );
    }

    /**
     * @param array{status: 'data_url', bytes: string, mime: string}
     *       | array{status: 'local', bytes: string, mime: string} $asset
     *
     * @throws SpeechTranscribeException 422 / 502 on provider failure.
     */
    private function callProvider(
        SpeechToTextProviderInterface $provider,
        array $asset,
        ?string $language,
        int $userId,
    ): TranscriptionResult {
        try {
            return $provider->transcribe(
                $asset['bytes'],
                $asset['mime'],
                $language,
                0,
                $userId,
            );
        } catch (InvalidAudioException $e) {
            throw SpeechTranscribeException::invalidAudio($e->getMessage());
        } catch (SpeechToTextException $e) {
            $this->logger?->error('STT provider failed', [
                'provider' => $provider->getName(),
                'message'  => $e->getMessage(),
            ]);
            throw SpeechTranscribeException::providerFailed($e->getMessage());
        }
    }
}
