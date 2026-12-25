<?php

declare(strict_types=1);

namespace Tests\Feature\Speech;

use Closure;
use Illuminate\Database\Capsule\Manager as Capsule;
use Mockery;
use RuntimeException;
use Spora\Auth\AuthService;
use Spora\Core\Paths;
use Spora\Core\SecurityManager;
use Spora\Http\SpeechTranscribeController;
use Spora\Metering\LlmUsage;
use Spora\Metering\MeteringContext;
use Spora\Metering\MeteringSubject;
use Spora\Metering\SpeechSubject;
use Spora\Metering\ToolUsage;
use Spora\Metering\UsageDecision;
use Spora\Metering\UsageMeterInterface;
use Spora\Models\GroupMembership;
use Spora\Models\MediaAsset;
use Spora\Models\Principal;
use Spora\Services\AgentPictures\AgentPictureService;
use Spora\Services\AgentPrincipalService;
use Spora\Services\AgentService;
use Spora\Services\AgentServiceInterface;
use Spora\Services\AutoAssetStore;
use Spora\Services\DatabaseAssetStore;
use Spora\Services\GroupService;
use Spora\Services\LocalAssetStore;
use Spora\Services\MediaArchive\MediaArchiveService;
use Spora\Services\MediaArchive\MediaAssetReader;
use Spora\Services\MediaArchive\MediaIngestRequest;
use Spora\Services\MediaArchive\MediaType;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Services\SpeechProviderConfigPersistence;
use Spora\Services\SpeechProviderConfigValidator;
use Spora\Services\ToolConfigNameResolver;
use Spora\Services\ToolConfigService;
use Spora\Services\ToolIconResolver;
use Spora\Speech\OpenAiCompatibleTranscriber;
use Spora\Speech\SpeechToTextRegistry;
use Spora\Speech\SpeechTranscriber;
use stdClass;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\MediaArchiveTestSupport;

/**
 * End-to-end speech transcribe flow — controller + registry + provider
 * + tool settings cascade, all in one Pest suite.
 *
 * Each scenario builds a fresh user, agent, and (where applicable)
 * group + group principal + group config; ingests a real media asset
 * via the production MediaArchiveService stack; mocks the upstream
 * STT HTTP layer with `MockHttpClient` so we exercise the multipart
 * shape without network I/O; and asserts both the wire response and
 * the settings-row writes.
 *
 * Cascade rules pinned by these scenarios:
 *
 *   defaults → global → group[0..N] → user
 *
 * `group[N]` iterates groups by principal id ascending; the user-principal
 * wins on conflict. Per-agent overrides (`agent_tool_overrides`) are
 * deliberately ignored by the speech cascade — creating a new user /
 * group / global provider is enough.
 */
final class FlowStubRecorder
{
    /** @var array<int, array{tool_class: string, agent_id: int, user_id: int}> */
    public array $overridesWritten = [];
}

final class FlowSpeechMeter implements UsageMeterInterface
{
    /** @var list<array{MeteringContext, SpeechSubject}> */
    public array $evaluated = [];
    /** @var list<array{MeteringContext, SpeechSubject}> */
    public array $settled = [];
    public int $cancelled = 0;

    public function __construct(
        public ?UsageDecision $preflight = null,
        public ?UsageDecision $settlement = null,
        public ?Closure $afterPreflight = null,
    ) {}

    public function evaluate(MeteringContext $context, MeteringSubject $subject): ?UsageDecision
    {
        return null;
    }

    public function recordLlmUsage(MeteringContext $context, LlmUsage $usage): void {}

    public function recordToolUsage(MeteringContext $context, ToolUsage $usage): void {}

    public function evaluateSpeech(MeteringContext $context, SpeechSubject $subject): ?UsageDecision
    {
        $this->evaluated[] = [$context, $subject];
        if ($this->afterPreflight !== null) {
            ($this->afterPreflight)($context, $subject);
        }
        return $this->preflight;
    }

    public function settleSpeech(MeteringContext $context, SpeechSubject $subject, Closure $persistTranscript): ?UsageDecision
    {
        $this->settled[] = [$context, $subject];
        if (!$this->settlement?->isHard()) {
            $persistTranscript();
        }
        return $this->settlement;
    }

    public function cancelReservation(MeteringContext $context): void
    {
        $this->cancelled++;
    }
}

final class FlowLlmOnlyMeter implements UsageMeterInterface
{
    public function evaluate(MeteringContext $context, MeteringSubject $subject): ?UsageDecision
    {
        return null;
    }

    public function recordLlmUsage(MeteringContext $context, LlmUsage $usage): void {}

    public function recordToolUsage(MeteringContext $context, ToolUsage $usage): void {}
}

function buildFlowAgentService(): AgentService
{
    $pluginLoader = new \Spora\Plugins\PluginLoader([], null);
    return new AgentService(
        new ToolIconResolver(
            new ToolConfigNameResolver(new \Psr\Log\NullLogger(), []),
            $pluginLoader,
        ),
        new AgentPictureService(),
        new PrincipalResolver(),
        new AgentPrincipalService(new PrincipalService(new PrincipalResolver())),
    );
}

function buildFlowController(
    AuthService $auth,
    PrincipalService $principalService,
    ToolConfigService $toolConfig,
    MockHttpClient $http,
    AgentServiceInterface $agentService,
    MediaArchiveService $mediaArchive,
    MediaAssetReader $reader,
    string $providerClass = OpenAiCompatibleTranscriber::class,
    ?UsageMeterInterface $usageMeter = null,
): SpeechTranscribeController {
    return new SpeechTranscribeController(
        transcriber: new SpeechTranscriber(
            registry: new SpeechToTextRegistry(
                [new OpenAiCompatibleTranscriber($http, $toolConfig)],
                $principalService,
            ),
            mediaReader: $reader,
            mediaArchive: $mediaArchive,
            usageMeter: $usageMeter,
            principalService: $principalService,
            agentService: $agentService,
        ),
        auth: $auth,
        agentService: $agentService,
    );
}

function buildFlowControllerWithSpeechPersistence(
    AuthService $auth,
    PrincipalService $principalService,
    ToolConfigService $toolConfig,
    MockHttpClient $http,
    AgentServiceInterface $agentService,
    MediaArchiveService $mediaArchive,
    MediaAssetReader $reader,
    SecurityManager $security,
    ?UsageMeterInterface $usageMeter = null,
): SpeechTranscribeController {
    // Wire the registry with a real SpeechProviderConfigPersistence so
    // tiers 1-4 of the cascade push decoded v2 settings into the
    // provider via bindSettings(). Tests using this helper prove the
    // v2 storage layer (`speech_provider_configurations`) is the
    // single source of truth, with no `tool_user_settings` mirror
    // required.
    $provider = new OpenAiCompatibleTranscriber($http, $toolConfig);
    $persistenceRef = new stdClass();
    $persistenceRef->persistence = null;
    $registry = new SpeechToTextRegistry(
        [$provider],
        $principalService,
        static fn(): ?SpeechProviderConfigPersistence => $persistenceRef->persistence,
    );
    $validator = new SpeechProviderConfigValidator($registry);
    $persistence = new SpeechProviderConfigPersistence(
        $security,
        $validator,
        static fn(): SpeechToTextRegistry => $registry,
    );
    $persistenceRef->persistence = $persistence;

    return new SpeechTranscribeController(
        transcriber: new SpeechTranscriber(
            registry: $registry,
            mediaReader: $reader,
            mediaArchive: $mediaArchive,
            usageMeter: $usageMeter,
            principalService: $principalService,
            agentService: $agentService,
        ),
        auth: $auth,
        agentService: $agentService,
    );
}

function buildFlowFixtures(): array
{
    $tmp = sys_get_temp_dir() . '/spora-flow-' . bin2hex(random_bytes(4));
    mkdir($tmp, 0755, recursive: true);
    putenv("SPORA_STORAGE_DIR={$tmp}");
    $_ENV['SPORA_STORAGE_DIR']    = $tmp;
    $_SERVER['SPORA_STORAGE_DIR'] = $tmp;

    $auth = bootAuthLayer();
    $paths = new Paths(BASE_PATH);
    $security = new SecurityManager(str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    $database = new DatabaseAssetStore(50 * 1024 * 1024);
    $local    = new LocalAssetStore($paths, $security, 50 * 1024 * 1024);
    $assetStore = new AutoAssetStore($database, $local, 1_048_576);
    $service = MediaArchiveTestSupport::buildService($assetStore);
    $reader  = new MediaAssetReader($database, $local);

    $toolConfig = new ToolConfigService(
        $security,
        new \Psr\Log\NullLogger(),
        [OpenAiCompatibleTranscriber::class],
    );
    $principalService = new PrincipalService(new PrincipalResolver());
    $agentService = buildFlowAgentService();

    return [
        'auth'             => $auth,
        'paths'            => $paths,
        'security'         => $security,
        'mediaArchive'     => $service,
        'reader'           => $reader,
        'toolConfig'       => $toolConfig,
        'principalService' => $principalService,
        'agentService'     => $agentService,
        'tmp'              => $tmp,
    ];
}

function ingestSpeechAsset(MediaArchiveService $service, int $userId): MediaAsset
{
    // The bytes trigger WebM EBML sniffing, which the sniffer returns as
    // `video/webm`. We let the sniffer do its thing, then flip the row's
    // mime to `audio/webm` so the production OpenAi-compatible provider
    // (which only accepts browser-native *audio* MIMEs) is happy. The
    // intent is to exercise the controller → provider wire path, not the
    // audio-vs-video discrimination in the sniffer.
    $asset = $service->ingest(new MediaIngestRequest(
        bytes: "\x1A\x45\xDF\xA3\x02\x00\x00\x00\x00\x00\x00\x1F",
        mime: 'audio/webm',
        agentId: null,
        userId: $userId,
        pluginSlug: null,
        toolName: null,
        prompt: null,
        filename: 'recording.webm',
        mediaType: MediaType::Audio,
    ));
    Capsule::table('media_assets')
        ->where('id', $asset->id)
        ->update(['mime_type' => 'audio/webm']);
    return MediaAsset::query()->find($asset->id) ?? $asset;
}

function jsonPost(array $body): Request
{
    return Request::create(
        '/api/v1/speech/transcribe',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        json_encode($body),
    );
}

/**
 * Set a tool_user_settings row for the (class, principal_id) pair. The
 * production write path goes through ToolConfigService which enforces
 * the schema whitelist + encryption; for the integration test we just
 * bypass encryption on the few keys the OpenAI-compatible provider
 * actually parses. We use the service so the encryption round-trip
 * matches what production does.
 */
function putProviderSettings(ToolConfigService $toolConfig, int $principalId, array $settings): void
{
    $toolConfig->putPrincipalSettings(OpenAiCompatibleTranscriber::class, $principalId, $settings);
}

function putGlobalProviderSettings(ToolConfigService $toolConfig, array $settings): void
{
    $toolConfig->putGlobalSettings(OpenAiCompatibleTranscriber::class, $settings);
}

function putAgentOverride(ToolConfigService $toolConfig, int $agentId, array $settings): void
{
    $toolConfig->putAgentOverride(OpenAiCompatibleTranscriber::class, $agentId, $settings);
}

function configureFlowGlobalSpeechProvider(array $fx): void
{
    $provider = new OpenAiCompatibleTranscriber(new MockHttpClient(), $fx['toolConfig']);
    $registry = new SpeechToTextRegistry([$provider], $fx['principalService']);
    $persistence = new SpeechProviderConfigPersistence(
        $fx['security'],
        new SpeechProviderConfigValidator($registry),
        static fn(): SpeechToTextRegistry => $registry,
    );
    Capsule::table('speech_provider_configurations')->insert([
        'principal_id' => null,
        'provider_class' => OpenAiCompatibleTranscriber::class,
        'display_name' => 'Flow global speech',
        'settings' => $persistence->encodeSettingsString(OpenAiCompatibleTranscriber::class, [
            'api_key' => 'sk-flow-global',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-transcribe',
        ]),
        'is_default' => true,
        'is_global' => true,
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
}

function configureFlowUserSpeechProvider(array $fx, int $principalId): void
{
    $provider = new OpenAiCompatibleTranscriber(new MockHttpClient(), $fx['toolConfig']);
    $registry = new SpeechToTextRegistry([$provider], $fx['principalService']);
    $persistence = new SpeechProviderConfigPersistence(
        $fx['security'],
        new SpeechProviderConfigValidator($registry),
        static fn(): SpeechToTextRegistry => $registry,
    );
    $configId = (int) Capsule::table('speech_provider_configurations')->insertGetId([
        'principal_id' => $principalId,
        'provider_class' => OpenAiCompatibleTranscriber::class,
        'display_name' => 'Flow user speech',
        'settings' => $persistence->encodeSettingsString(OpenAiCompatibleTranscriber::class, [
            'api_key' => 'sk-flow-user',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-transcribe',
        ]),
        'is_default' => false,
        'is_global' => false,
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    Capsule::table('principal_preferences')->insert([
        'principal_id' => $principalId,
        'preferred_speech_config_id' => $configId,
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
}

test('no-agent metering accepts a user-scoped provider configuration', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-user-config@example.com', 'Password1!');
    $userPrincipalId = (int) $fx['principalService']->ensureUserPrincipal($userId)->id;
    configureFlowUserSpeechProvider($fx, $userPrincipalId);
    $meter = new FlowSpeechMeter();
    $http = new MockHttpClient([new MockResponse(json_encode(['text' => 'Personal transcript'], JSON_THROW_ON_ERROR))]);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($http->getRequestsCount())->toBe(1)
        ->and($meter->evaluated[0][0]->agentId)->toBe(0)
        ->and($meter->evaluated[0][0]->principalId)->toBe($userPrincipalId)
        ->and($meter->evaluated[0][1]->installationPaid)->toBeFalse()
        ->and($meter->settled)->toHaveCount(1);
});

test('no-agent metering attributes group-preference speech to the selected group principal', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-group-preference@example.com', 'Password1!');
    $group = (new GroupService($fx['principalService']))->createGroup($userId, 'Caller group speech preference');
    $groupPrincipalId = (int) Capsule::table('principals')->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)->value('id');
    configureFlowUserSpeechProvider($fx, $groupPrincipalId);
    $http = new MockHttpClient([
        new MockResponse(json_encode(['text' => 'Omitted agent'], JSON_THROW_ON_ERROR)),
        new MockResponse(json_encode(['text' => 'Explicit zero agent'], JSON_THROW_ON_ERROR)),
    ]);
    $meter = new FlowSpeechMeter();
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $omitted = $controller->transcribe(jsonPost(['media_id' => $asset->id]));
    $zero = $controller->transcribe(jsonPost(['media_id' => $asset->id, 'agent_id' => 0]));

    expect($omitted->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($zero->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($meter->evaluated)->toHaveCount(2)
        ->and($meter->evaluated[0][0]->principalId)->toBe($groupPrincipalId)
        ->and($meter->evaluated[1][0]->principalId)->toBe($groupPrincipalId)
        ->and($meter->evaluated[0][1]->installationPaid)->toBeFalse()
        ->and($meter->evaluated[1][1]->installationPaid)->toBeFalse()
        ->and($meter->settled[0][0]->principalId)->toBe($groupPrincipalId)
        ->and($meter->settled[1][0]->principalId)->toBe($groupPrincipalId);
});

test('metered group-preference access is rechecked before dispatch and after provider return', function (): void {
    $fx = buildFlowFixtures();
    $ownerUserId = bootAuth($fx['auth'], 'speech-group-access-owner@example.com', 'Password1!');
    $groupService = new GroupService($fx['principalService']);
    $group = $groupService->createGroup($ownerUserId, 'Speech access-check group');
    $userId = bootAuth($fx['auth'], 'speech-group-access-member@example.com', 'Password1!');
    $groupService->addMember($group->id, $userId, GroupMembership::ROLE_MEMBER, $ownerUserId);
    $groupPrincipalId = (int) Capsule::table('principals')->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)->value('id');
    configureFlowUserSpeechProvider($fx, $groupPrincipalId);
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $preflightMeter = new FlowSpeechMeter(afterPreflight: static function () use ($group, $userId): void {
        Capsule::table('group_memberships')->where('group_id', $group->id)->where('user_id', $userId)->delete();
    });
    $preflightHttp = new MockHttpClient([new MockResponse(json_encode(['text' => 'Must not dispatch'], JSON_THROW_ON_ERROR))]);
    $preflightController = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $preflightHttp,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $preflightMeter,
    );

    $beforeProvider = $preflightController->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($beforeProvider->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE)
        ->and($preflightHttp->getRequestsCount())->toBe(0)
        ->and($preflightMeter->cancelled)->toBe(1)
        ->and($preflightMeter->settled)->toBe([]);

    $groupService->addMember($group->id, $userId, GroupMembership::ROLE_MEMBER, $ownerUserId);
    $providerMeter = new FlowSpeechMeter();
    $providerHttp = new MockHttpClient(static function () use ($group, $userId): MockResponse {
        Capsule::table('group_memberships')->where('group_id', $group->id)->where('user_id', $userId)->delete();
        return new MockResponse(json_encode(['text' => 'Must not settle'], JSON_THROW_ON_ERROR));
    });
    $providerController = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $providerHttp,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $providerMeter,
    );

    $afterProvider = $providerController->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($afterProvider->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE)
        ->and($providerHttp->getRequestsCount())->toBe(1)
        ->and($providerMeter->cancelled)->toBe(1)
        ->and($providerMeter->settled)->toBe([])
        ->and(MediaAsset::query()->find($asset->id)?->transcript)->toBeNull();
});

test('no meter and an LLM-only meter keep the caller-scoped speech path', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'legacy-meter-speech@example.com', 'Password1!');
    $userPrincipalId = (int) $fx['principalService']->ensureUserPrincipal($userId)->id;
    configureFlowUserSpeechProvider($fx, $userPrincipalId);
    $http = new MockHttpClient([
        new MockResponse(json_encode(['text' => 'No meter'], JSON_THROW_ON_ERROR)),
        new MockResponse(json_encode(['text' => 'LLM-only meter'], JSON_THROW_ON_ERROR)),
    ]);
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $withoutMeter = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
    );
    $llmOnly = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        new FlowLlmOnlyMeter(),
    );

    expect($withoutMeter->transcribe(jsonPost(['media_id' => $asset->id]))->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($llmOnly->transcribe(jsonPost(['media_id' => $asset->id]))->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($http->getRequestsCount())->toBe(2);
});

test('metered global transcription settles exact provider identity, user payer, and provider duration', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-global@example.com', 'Password1!');
    $userPrincipalId = (int) $fx['principalService']->ensureUserPrincipal($userId)->id;
    configureFlowGlobalSpeechProvider($fx);
    $http = new MockHttpClient([new MockResponse(json_encode([
        'text' => 'Metered transcript', 'duration' => 37.5,
    ], JSON_THROW_ON_ERROR))]);
    $meter = new FlowSpeechMeter();
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($http->getRequestsCount())->toBe(1)
        ->and($meter->evaluated)->toHaveCount(1)
        ->and($meter->settled)->toHaveCount(1);
    [$admissionContext, $admission] = $meter->evaluated[0];
    [$settledContext, $settled] = $meter->settled[0];
    expect($admissionContext->principalId)->toBe($userPrincipalId)
        ->and($admissionContext->triggerUserId)->toBe($userId)
        ->and($admission->provider)->toBe('openai-compatible:api.openai.com')
        ->and($admission->model)->toBe('gpt-transcribe')
        ->and($admission->installationPaid)->toBeTrue()
        ->and($admission->durationMs)->toBeNull()
        ->and($settled->operationId)->toBe($admission->operationId)
        ->and($settledContext)->toBe($admissionContext)
        ->and($settled->durationMs)->toBe(37500.0)
        ->and($meter->cancelled)->toBe(0)
        ->and(MediaAsset::query()->find($asset->id)?->transcript)->toBe('Metered transcript');
});

test('repeated transcriptions of one media asset receive distinct operation IDs', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-repeat@example.com', 'Password1!');
    configureFlowGlobalSpeechProvider($fx);
    $http = new MockHttpClient([
        new MockResponse(json_encode(['text' => 'First transcript'], JSON_THROW_ON_ERROR)),
        new MockResponse(json_encode(['text' => 'Second transcript'], JSON_THROW_ON_ERROR)),
    ]);
    $meter = new FlowSpeechMeter();
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $first = $controller->transcribe(jsonPost(['media_id' => $asset->id]));
    $second = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($first->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($second->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($meter->evaluated)->toHaveCount(2)
        ->and($meter->settled)->toHaveCount(2)
        ->and($meter->settled[0][1]->operationId)->toBe($meter->evaluated[0][1]->operationId)
        ->and($meter->settled[1][1]->operationId)->toBe($meter->evaluated[1][1]->operationId)
        ->and($meter->evaluated[0][1]->operationId)->not->toBe($meter->evaluated[1][1]->operationId);
});

test('metered company-agent transcription charges the agent principal even with a global provider', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-company@example.com', 'Password1!');
    $group = (new GroupService($fx['principalService']))->createGroup($userId, 'Metered speech group');
    $groupPrincipalId = (int) Capsule::table('principals')->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)->value('id');
    $agentId = (int) Capsule::table('agents')->insertGetId([
        'name' => 'Group speech agent', 'principal_id' => $groupPrincipalId,
        'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s'),
    ]);
    configureFlowGlobalSpeechProvider($fx);
    $http = new MockHttpClient([new MockResponse(json_encode([
        'text' => 'Company transcript', 'duration' => 12.25,
    ], JSON_THROW_ON_ERROR))]);
    $meter = new FlowSpeechMeter();
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id, 'agent_id' => $agentId]));

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($meter->evaluated)->toHaveCount(1)
        ->and($meter->evaluated[0][0]->principalId)->toBe($groupPrincipalId)
        ->and($meter->evaluated[0][0]->agentId)->toBe($agentId)
        ->and($meter->evaluated[0][1]->installationPaid)->toBeTrue()
        ->and($meter->settled[0][0]->principalId)->toBe($groupPrincipalId)
        ->and($meter->settled[0][1]->durationMs)->toBe(12250.0);
});

test('omitted session agent stays caller-scoped when readable media links to an authorized agent', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-inferred-agent@example.com', 'Password1!');
    $userPrincipalId = (int) $fx['principalService']->ensureUserPrincipal($userId)->id;
    $group = (new GroupService($fx['principalService']))->createGroup($userId, 'Inferred speech group');
    $groupPrincipalId = (int) Capsule::table('principals')->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)->value('id');
    $agent = $fx['agentService']->createAgent($userId, ['name' => 'Linked speech agent'], $groupPrincipalId);
    configureFlowGlobalSpeechProvider($fx);
    $meter = new FlowSpeechMeter();
    $http = new MockHttpClient([new MockResponse(json_encode(['text' => 'Inferred transcript'], JSON_THROW_ON_ERROR))]);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    Capsule::table('media_assets')->where('id', $asset->id)->update(['agent_id' => $agent->id]);

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($meter->evaluated[0][0]->agentId)->toBe(0)
        ->and($meter->evaluated[0][0]->principalId)->toBe($userPrincipalId)
        ->and($meter->evaluated[0][1]->installationPaid)->toBeTrue();
});

test('omitted session agent keeps caller preference when linked agent has no configuration', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-inferred-fallback@example.com', 'Password1!');
    $userPrincipalId = (int) $fx['principalService']->ensureUserPrincipal($userId)->id;
    $group = (new GroupService($fx['principalService']))->createGroup($userId, 'Unconfigured inferred group');
    $groupPrincipalId = (int) Capsule::table('principals')->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)->value('id');
    $agent = $fx['agentService']->createAgent($userId, ['name' => 'No group STT agent'], $groupPrincipalId);
    configureFlowUserSpeechProvider($fx, $userPrincipalId);
    $http = new MockHttpClient([new MockResponse(json_encode(['text' => 'Caller preference'], JSON_THROW_ON_ERROR))]);
    $meter = new FlowSpeechMeter();
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    Capsule::table('media_assets')->where('id', $asset->id)->update(['agent_id' => $agent->id]);

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($http->getRequestsCount())->toBe(1)
        ->and($meter->evaluated[0][0]->agentId)->toBe(0)
        ->and($meter->evaluated[0][0]->principalId)->toBe($userPrincipalId)
        ->and($meter->evaluated[0][1]->installationPaid)->toBeFalse();
});

test('explicit agent_id zero does not infer a linked agent for metering', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-explicit-zero@example.com', 'Password1!');
    $group = (new GroupService($fx['principalService']))->createGroup($userId, 'Explicit-zero group');
    $groupPrincipalId = (int) Capsule::table('principals')->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)->value('id');
    $agent = $fx['agentService']->createAgent($userId, ['name' => 'Linked explicit-zero agent'], $groupPrincipalId);
    configureFlowGlobalSpeechProvider($fx);
    $http = new MockHttpClient([new MockResponse(json_encode(['text' => 'Caller scoped'], JSON_THROW_ON_ERROR))]);
    $meter = new FlowSpeechMeter();
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    Capsule::table('media_assets')->where('id', $asset->id)->update(['agent_id' => $agent->id]);

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id, 'agent_id' => 0]));

    expect($response->getStatusCode())->toBe(Response::HTTP_OK)
        ->and($meter->evaluated[0][0]->agentId)->toBe(0)
        ->and($meter->evaluated[0][0]->principalId)->toBe((int) $fx['principalService']->ensureUserPrincipal($userId)->id);
});

test('metered transcription cancels admission if agent ownership changes before provider dispatch', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-agent-transfer@example.com', 'Password1!');
    $userPrincipalId = (int) $fx['principalService']->ensureUserPrincipal($userId)->id;
    $group = (new GroupService($fx['principalService']))->createGroup($userId, 'Transferred speech group');
    $groupPrincipalId = (int) Capsule::table('principals')->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)->value('id');
    $agent = $fx['agentService']->createAgent($userId, ['name' => 'Transfer speech agent'], $userPrincipalId);
    configureFlowGlobalSpeechProvider($fx);
    $meter = new FlowSpeechMeter(afterPreflight: static function () use ($agent, $groupPrincipalId): void {
        Capsule::table('agents')->where('id', $agent->id)->update(['principal_id' => $groupPrincipalId]);
    });
    $http = new MockHttpClient([new MockResponse('{}')]);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id, 'agent_id' => $agent->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE)
        ->and($http->getRequestsCount())->toBe(0)
        ->and($meter->evaluated[0][0]->principalId)->toBe($userPrincipalId)
        ->and($meter->cancelled)->toBe(1)
        ->and($meter->settled)->toBe([]);
});

test('metered transcription cancels admission if agent ownership changes during provider dispatch', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-agent-provider-transfer@example.com', 'Password1!');
    $userPrincipalId = (int) $fx['principalService']->ensureUserPrincipal($userId)->id;
    $group = (new GroupService($fx['principalService']))->createGroup($userId, 'Provider-time transfer group');
    $groupPrincipalId = (int) Capsule::table('principals')->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)->value('id');
    $agent = $fx['agentService']->createAgent($userId, ['name' => 'Provider-time transfer agent'], $userPrincipalId);
    configureFlowGlobalSpeechProvider($fx);
    $meter = new FlowSpeechMeter();
    $http = new MockHttpClient(static function () use ($agent, $groupPrincipalId): MockResponse {
        Capsule::table('agents')->where('id', $agent->id)->update(['principal_id' => $groupPrincipalId]);
        return new MockResponse(json_encode(['text' => 'Must not persist'], JSON_THROW_ON_ERROR));
    });
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id, 'agent_id' => (int) $agent->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE)
        ->and($http->getRequestsCount())->toBe(1)
        ->and($meter->evaluated[0][0]->principalId)->toBe($userPrincipalId)
        ->and($meter->settled)->toBe([])
        ->and($meter->cancelled)->toBe(1)
        ->and(MediaAsset::query()->find($asset->id)?->transcript)->toBeNull();
});

test('metered transcription cancels admission when post-preflight authorization lookup throws', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-agent-auth-error@example.com', 'Password1!');
    $userPrincipalId = (int) $fx['principalService']->ensureUserPrincipal($userId)->id;
    $agent = $fx['agentService']->createAgent($userId, ['name' => 'Authorization race agent'], $userPrincipalId);
    configureFlowGlobalSpeechProvider($fx);
    $lookups = 0;
    $agentService = Mockery::mock(AgentServiceInterface::class);
    $agentService->shouldReceive('getAgent')->times(4)->andReturnUsing(
        static function () use (&$lookups, $agent): mixed {
            $lookups++;
            if ($lookups === 4) {
                throw new RuntimeException('authorization lookup failed');
            }

            return $agent;
        },
    );
    $meter = new FlowSpeechMeter();
    $http = new MockHttpClient([new MockResponse('{}')]);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $agentService,
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id, 'agent_id' => $agent->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE)
        ->and($http->getRequestsCount())->toBe(0)
        ->and($meter->evaluated)->toHaveCount(1)
        ->and($meter->cancelled)->toBe(1)
        ->and($meter->settled)->toBe([]);
});

test('retired media during speech processing fails settlement and never returns a transcript', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-retired-media@example.com', 'Password1!');
    configureFlowGlobalSpeechProvider($fx);
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $meter = new FlowSpeechMeter(afterPreflight: static function () use ($asset): void {
        Capsule::table('media_assets')->where('id', $asset->id)->delete();
    });
    $http = new MockHttpClient([new MockResponse(json_encode(['text' => 'Not retained'], JSON_THROW_ON_ERROR))]);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_INTERNAL_SERVER_ERROR)
        ->and(json_decode((string) $response->getContent(), true)['error']['code'])->toBe('SPEECH_SETTLEMENT_FAILED')
        ->and($http->getRequestsCount())->toBe(1)
        ->and($meter->settled)->toHaveCount(1)
        ->and($meter->cancelled)->toBe(1);
});

test('speech preflight denial happens before the provider and a provider failure cancels its reservation', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-preflight@example.com', 'Password1!');
    configureFlowGlobalSpeechProvider($fx);
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $meter = new FlowSpeechMeter(preflight: new UsageDecision('budget exhausted'));
    $http = new MockHttpClient([new MockResponse('{}')]);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );

    $denied = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($denied->getStatusCode())->toBe(Response::HTTP_TOO_MANY_REQUESTS)
        ->and($http->getRequestsCount())->toBe(0)
        ->and($meter->settled)->toBe([])
        ->and($meter->cancelled)->toBe(0);

    $meter = new FlowSpeechMeter();
    $http = new MockHttpClient([new MockResponse('provider unavailable', ['http_code' => 503])]);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );
    $failed = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($failed->getStatusCode())->toBe(Response::HTTP_BAD_GATEWAY)
        ->and($http->getRequestsCount())->toBe(1)
        ->and($meter->evaluated)->toHaveCount(1)
        ->and($meter->settled)->toBe([])
        ->and($meter->cancelled)->toBe(1)
        ->and(MediaAsset::query()->find($asset->id)?->transcript)->toBeNull();
});

test('speech admission meter outage cancels its hold and fails closed before provider dispatch', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-admission-outage@example.com', 'Password1!');
    configureFlowGlobalSpeechProvider($fx);
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $meter = new FlowSpeechMeter(preflight: new UsageDecision('Usage check unavailable.', scope: 'usage:unavailable'));
    $http = new MockHttpClient([new MockResponse('{}')]);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE)
        ->and(json_decode((string) $response->getContent(), true)['error']['code'])->toBe('SPEECH_ADMISSION_UNAVAILABLE')
        ->and($http->getRequestsCount())->toBe(0)
        ->and($meter->evaluated)->toHaveCount(1)
        ->and($meter->settled)->toBe([])
        ->and($meter->cancelled)->toBe(1);

    $throwingMeter = new FlowSpeechMeter(afterPreflight: static function (): void {
        throw new RuntimeException('meter preflight failed');
    });
    $throwingController = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $throwingMeter,
    );
    $guardFailure = $throwingController->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($guardFailure->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE)
        ->and(json_decode((string) $guardFailure->getContent(), true)['error']['code'])->toBe('SPEECH_ADMISSION_UNAVAILABLE')
        ->and($http->getRequestsCount())->toBe(0)
        ->and($throwingMeter->settled)->toBe([])
        ->and($throwingMeter->cancelled)->toBe(1);
});

test('speech settlement denial never persists a transcript', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'metered-settlement@example.com', 'Password1!');
    configureFlowGlobalSpeechProvider($fx);
    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $meter = new FlowSpeechMeter(settlement: new UsageDecision('settlement denied'));
    $http = new MockHttpClient([new MockResponse(json_encode([
        'text' => 'Must not persist', 'duration' => 9,
    ], JSON_THROW_ON_ERROR))]);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
        $meter,
    );

    $response = $controller->transcribe(jsonPost(['media_id' => $asset->id]));

    expect($response->getStatusCode())->toBe(Response::HTTP_TOO_MANY_REQUESTS)
        ->and($http->getRequestsCount())->toBe(1)
        ->and($meter->settled)->toHaveCount(1)
        ->and($meter->cancelled)->toBe(1)
        ->and(MediaAsset::query()->find($asset->id)?->transcript)->toBeNull();
});

test('no FK config returns 503 SPEECH_PROVIDER_UNAVAILABLE instead of running an empty-key driver', function (): void {
    // Tier 5 returns null; configuredProvider() short-circuits and
    // requireConfiguredProvider() throws providerUnavailable() → 503.
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'flow-1@example.com', 'Password1!');

    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $controller = buildFlowController(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        new MockHttpClient([new MockResponse('{}')]),
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
    );

    $resp = $controller->transcribe(jsonPost(['media_id' => $asset->id]));
    expect($resp->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE);
    expect(json_decode($resp->getContent(), true)['error']['code'])->toBe('SPEECH_PROVIDER_UNAVAILABLE');
});

test('v1 tool_user_settings global: cascade no longer bridges to legacy storage (503)', function (): void {
    // Tier 5 fallback is gone — no `speech_provider_configurations`
    // row → cascade returns null → 503 SPEECH_PROVIDER_UNAVAILABLE.
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'flow-2@example.com', 'Password1!');

    putGlobalProviderSettings($fx['toolConfig'], [
        'api_key'      => 'sk-global',
        'display_name' => 'Global Mistral',
        'base_url'     => 'https://api.mistral.ai/v1',
        'model'        => 'voxtral-mini-latest',
    ]);

    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $controller = buildFlowController(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        new MockHttpClient([new MockResponse(json_encode(['text' => 'global-transcript']))]),
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
    );

    $resp = $controller->transcribe(jsonPost(['media_id' => $asset->id]));
    expect($resp->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE);
    expect(json_decode($resp->getContent(), true)['error']['code'])->toBe('SPEECH_PROVIDER_UNAVAILABLE');
});

test('v1 tool_user_settings user + global: cascade no longer bridges to legacy storage (503)', function (): void {
    // See v1-tool_user_settings-global test above — same cascade-bridge removal.
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'flow-3@example.com', 'Password1!');

    putGlobalProviderSettings($fx['toolConfig'], [
        'api_key'      => 'sk-global',
        'display_name' => 'Global',
        'base_url'     => 'https://api.mistral.ai/v1',
        'model'        => 'voxtral-mini-latest',
    ]);
    $userPrincipalId = $fx['principalService']->ensureUserPrincipal($userId)->id;
    putProviderSettings($fx['toolConfig'], $userPrincipalId, [
        'api_key'      => 'sk-user',
        'display_name' => 'User Personal',
        'base_url'     => 'https://api.openai.com/v1',
        'model'        => 'whisper-1',
    ]);

    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $controller = buildFlowController(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        new MockHttpClient([new MockResponse(json_encode(['text' => 'user-transcript']))]),
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
    );

    $resp = $controller->transcribe(jsonPost(['media_id' => $asset->id]));
    expect($resp->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE);
    expect(json_decode($resp->getContent(), true)['error']['code'])->toBe('SPEECH_PROVIDER_UNAVAILABLE');
});

test('v1 tool_user_settings group + global: cascade no longer bridges to legacy storage (503)', function (): void {
    // Same cascade-bridge removal — operator must re-create in v2.
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'flow-4@example.com', 'Password1!');

    $groupService = new GroupService($fx['principalService']);
    // The creator is auto-added as owner (the next explicit
    // addMember() would throw); we don't need to re-add.
    $group = $groupService->createGroup($userId, 'FlowGrp1');
    $groupPrincipalId = (int) Capsule::table('principals')
        ->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)
        ->value('id');

    putGlobalProviderSettings($fx['toolConfig'], [
        'api_key'      => 'sk-global',
        'display_name' => 'Global',
        'base_url'     => 'https://api.mistral.ai/v1',
        'model'        => 'voxtral-mini-latest',
    ]);
    putProviderSettings($fx['toolConfig'], $groupPrincipalId, [
        'api_key'      => 'sk-group',
        'display_name' => 'Team Voxtral',
        'base_url'     => 'https://api.mistral.ai/v1',
        'model'        => 'voxtral-mini-latest',
    ]);

    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $controller = buildFlowController(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        new MockHttpClient([new MockResponse(json_encode(['text' => 'group-transcript']))]),
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
    );

    $resp = $controller->transcribe(jsonPost(['media_id' => $asset->id]));
    expect($resp->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE);
    expect(json_decode($resp->getContent(), true)['error']['code'])->toBe('SPEECH_PROVIDER_UNAVAILABLE');
});

test('v1 group + user + global: cascade no longer bridges to legacy storage (503)', function (): void {
    // All three legacy settings exist but tier-5 is gone. Legacy rows
    // remain — only the cascade bridge is removed.
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'flow-5@example.com', 'Password1!');

    $groupService = new GroupService($fx['principalService']);
    $group = $groupService->createGroup($userId, 'FlowGrp2');
    $groupPrincipalId = (int) Capsule::table('principals')
        ->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)
        ->value('id');

    putGlobalProviderSettings($fx['toolConfig'], [
        'display_name' => 'Global',
        'base_url'     => 'https://api.mistral.ai/v1',
        'model'        => 'voxtral-mini-latest',
        'api_key'      => 'sk-global',
    ]);
    putProviderSettings($fx['toolConfig'], $groupPrincipalId, [
        'api_key'      => 'sk-group',
        'display_name' => 'Team',
        'base_url'     => 'https://api.mistral.ai/v1',
        'model'        => 'voxtral-mini-latest',
    ]);
    $userPrincipalId = $fx['principalService']->ensureUserPrincipal($userId)->id;
    putProviderSettings($fx['toolConfig'], $userPrincipalId, [
        'api_key'      => 'sk-user',
        // No display_name on the user override → group wins for that key.
        'base_url'     => 'https://api.openai.com/v1',
        'model'        => 'whisper-1',
    ]);

    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);

    $controller = buildFlowController(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        new MockHttpClient([new MockResponse(json_encode(['text' => 'user-over-group']))]),
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
    );

    $resp = $controller->transcribe(jsonPost(['media_id' => $asset->id]));
    expect($resp->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE);
    expect(json_decode($resp->getContent(), true)['error']['code'])->toBe('SPEECH_PROVIDER_UNAVAILABLE');

    // Legacy rows still exist; only the cascade bridge is removed.
    $rowCountForUser = Capsule::table('tool_user_settings')
        ->where('principal_id', $userPrincipalId)
        ->count();
    $rowCountForGroup = Capsule::table('tool_user_settings')
        ->where('principal_id', $groupPrincipalId)
        ->count();
    expect($rowCountForUser)->toBe(1);
    expect($rowCountForGroup)->toBe(1);
});

test('v1 user + group + global with agent_id: cascade no longer bridges to legacy storage (503)', function (): void {
    // The agent override row is left in place to prove that the speech
    // cascade no longer consults `agent_tool_overrides` — user preference
    // wins regardless of the request body's `agent_id` (which is only
    // checked for ownership, never threaded into settings lookup).
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'flow-6@example.com', 'Password1!');

    $groupService = new GroupService($fx['principalService']);
    $group = $groupService->createGroup($userId, 'FlowGrp3');
    $groupPrincipalId = (int) Capsule::table('principals')
        ->where('type', Principal::TYPE_GROUP)
        ->where('group_id', $group->id)
        ->value('id');

    $userPrincipalId = $fx['principalService']->ensureUserPrincipal($userId)->id;
    $agentId = (int) Capsule::table('agents')->insertGetId([
        'name'         => 'Voice Bot',
        'principal_id' => $userPrincipalId,
        'created_at'   => date('Y-m-d H:i:s'),
        'updated_at'   => date('Y-m-d H:i:s'),
    ]);

    putGlobalProviderSettings($fx['toolConfig'], [
        'api_key' => 'sk-global', 'display_name' => 'Global',
        'base_url' => 'https://api.mistral.ai/v1', 'model' => 'voxtral-mini-latest',
    ]);
    putProviderSettings($fx['toolConfig'], $groupPrincipalId, [
        'api_key' => 'sk-group', 'display_name' => 'Team',
        'base_url' => 'https://api.mistral.ai/v1', 'model' => 'voxtral-mini-latest',
    ]);
    putProviderSettings($fx['toolConfig'], $userPrincipalId, [
        'api_key' => 'sk-user', 'display_name' => 'Personal',
        'base_url' => 'https://api.openai.com/v1', 'model' => 'whisper-1',
    ]);
    // Stale agent override row — the cascade must ignore it.
    putAgentOverride($fx['toolConfig'], $agentId, [
        'api_key'      => 'sk-agent',
        'display_name' => 'Voice Bot Whisper',
        'base_url'     => 'https://api.openai.com/v1',
        'model'        => 'whisper-1',
    ]);

    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $controller = buildFlowController(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        new MockHttpClient([new MockResponse(json_encode(['text' => 'user-wins']))]),
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
    );

    $resp = $controller->transcribe(jsonPost(['media_id' => $asset->id, 'agent_id' => $agentId]));
    expect($resp->getStatusCode())->toBe(Response::HTTP_SERVICE_UNAVAILABLE);
    expect(json_decode($resp->getContent(), true)['error']['code'])->toBe('SPEECH_PROVIDER_UNAVAILABLE');

    // Sanity: the agent_tool_overrides row is still in the table but the
    // speech cascade bypasses it — orphan rows are intentional and out
    // of scope for the speech retention sweep.
    expect(Capsule::table('agent_tool_overrides')->where('agent_id', $agentId)->count())->toBe(1);
});

test('non-owned agent_id surfaces as 422 VALIDATION_ERROR and never invokes the provider', function (): void {
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'flow-7@example.com', 'Password1!');

    putGlobalProviderSettings($fx['toolConfig'], [
        'api_key' => 'sk-global', 'display_name' => 'G',
        'base_url' => 'https://api.mistral.ai/v1', 'model' => 'voxtral-mini-latest',
    ]);

    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $http = new MockHttpClient();   // no queued responses — failure if invoked
    $controller = buildFlowController(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        $http,
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
    );

    $resp = $controller->transcribe(jsonPost(['media_id' => $asset->id, 'agent_id' => 999_999]));
    expect($resp->getStatusCode())->toBe(Response::HTTP_UNPROCESSABLE_ENTITY);
    expect(json_decode($resp->getContent(), true)['error']['code'])->toBe('VALIDATION_ERROR');
});

test('v2-cascade: only speech_provider_configurations is set — no tool_user_settings mirror', function (): void {
    // Regression guard for the v1/v2 split: an operator who saves the
    // api_key via the new speech-provider-config UI writes only to
    // `speech_provider_configurations` + `principal_preferences`. No
    // row in `tool_user_settings` or `tool_configurations`. The
    // controller must still drive a successful transcribe — the
    // registry now pushes decoded v2 settings into the provider via
    // bindSettings() before transcribe() fires, so the provider sees
    // the api_key even though ToolConfigService::getEffectiveSettings
    // returns an empty array.
    $fx = buildFlowFixtures();
    $userId = bootAuth($fx['auth'], 'flow-v2@example.com', 'Password1!');
    $userPrincipalId = (int) $fx['principalService']->ensureUserPrincipal($userId)->id;

    // Write a v2 user-scope row with an api_key the controller's
    // mock HTTP layer will echo back as the transcript.
    $persistenceRef = new stdClass();
    $persistenceRef->persistence = null;
    $registry = new SpeechToTextRegistry(
        [new OpenAiCompatibleTranscriber(
            new MockHttpClient(),
            $fx['toolConfig'],
        )],
        $fx['principalService'],
        static fn(): ?SpeechProviderConfigPersistence => $persistenceRef->persistence,
    );
    $persistence = new SpeechProviderConfigPersistence(
        $fx['security'],
        new SpeechProviderConfigValidator($registry),
        static fn(): SpeechToTextRegistry => $registry,
        null,
    );
    $persistenceRef->persistence = $persistence;
    $configId = (int) Capsule::table('speech_provider_configurations')->insertGetId([
        'principal_id' => $userPrincipalId,
        'provider_class' => OpenAiCompatibleTranscriber::class,
        'display_name' => 'V2 user-scope',
        'settings' => $persistence->encodeSettingsString(OpenAiCompatibleTranscriber::class, [
            'api_key'  => 'sk-from-v2',
            'base_url' => 'https://api.mistral.ai/v1',
            'model'    => 'voxtral-mini-latest',
        ]),
        'is_default' => false,
        'is_global'  => false,
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);
    Capsule::table('principal_preferences')->insert([
        'principal_id' => $userPrincipalId,
        'preferred_speech_config_id' => $configId,
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
    ]);

    // Sanity: NO mirror in the legacy v1 tables.
    expect(Capsule::table('tool_user_settings')
        ->where('principal_id', $userPrincipalId)
        ->count())->toBe(0);
    expect(Capsule::table('tool_configurations')
        ->where('tool_class', OpenAiCompatibleTranscriber::class)
        ->count())->toBe(0);

    $asset = ingestSpeechAsset($fx['mediaArchive'], $userId);
    $controller = buildFlowControllerWithSpeechPersistence(
        $fx['auth'],
        $fx['principalService'],
        $fx['toolConfig'],
        new MockHttpClient([new MockResponse(json_encode(['text' => 'v2-transcript']))]),
        $fx['agentService'],
        $fx['mediaArchive'],
        $fx['reader'],
        $fx['security'],
    );

    $resp = $controller->transcribe(jsonPost(['media_id' => $asset->id]));
    expect($resp->getStatusCode())->toBe(Response::HTTP_OK);
    expect(json_decode($resp->getContent(), true)['data']['text'])->toBe('v2-transcript');
});
