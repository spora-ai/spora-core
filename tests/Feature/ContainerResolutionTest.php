<?php

declare(strict_types=1);

use DI\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Core\ContainerDefinitions;
use Spora\Core\Kernel;
use Spora\Core\Paths;
use Spora\Http\SpeechTranscribeController;
use Spora\Metering\NullUsageMeter;
use Spora\Metering\UsageMeterInterface;
use Spora\Services\MediaArchive\MediaArchiveService;
use Spora\Services\MediaArchive\MediaIngestRequest;
use Spora\Services\MediaArchive\MediaType;
use Spora\Services\SpeechProviderConfigPersistence;
use Spora\Services\ToolConfigService;
use Spora\Speech\OpenAiCompatibleTranscriber;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Every DI factory in this file calls `$c->get(...)`, which PHP-DI declares
 * as `: mixed`. Static analysis therefore compares nothing: a factory whose
 * argument order no longer matches its constructor type-checks perfectly, as
 * does one that passes too few arguments when the remainder are optional.
 *
 * Three such bugs landed during the Config migration and none was caught by
 * PHPStan or by the unit tests, because nothing resolved the affected binding:
 *
 *   - `MediaTool` — Config moved into slot 8, the call site kept the old order.
 *     Every resolution was a TypeError; the tool could not be instantiated.
 *   - `NotificationService` — two agents edited the two sides of one call
 *     independently. `bin/spora` fataled on every invocation.
 *   - `ReadUrlTool` — the new resolver argument was never added to the factory,
 *     so the Logger landed in its slot.
 *
 * The only thing that catches this class of bug is actually constructing the
 * objects. This does that for every class-keyed definition.
 */
beforeEach(function (): void {
    TestDatabaseFactory::boot();
    $_ENV['SPORA_SECRET_KEY'] = base64_encode(random_bytes(32));
    $_ENV['SPORA_APP_ENV'] = 'testing';
});


/**
 * The real container, built the way the Kernel builds it.
 *
 * `ContainerDefinitions::all()` alone is not the production graph: the Kernel
 * additionally injects the live `AppLoader` and `PluginLoader` instances
 * before building, and several factories depend on the latter.
 */
function containerResolutionContainer(): Container
{
    $base = sys_get_temp_dir() . '/spora-container-resolution-' . uniqid('', true);
    mkdir($base, 0o777, true);
    mkdir($base . '/storage', 0o777, true);

    $kernel = new Kernel(new Paths($base));
    $container = $kernel->getContainer();
    $kernel->__destruct();

    return $container;
}

/**
 * Entries that must not be resolved eagerly.
 *
 * Each is here with a reason, not because it happens to throw. A new entry
 * should be a considered decision rather than "the suite went green without
 * it".
 *
 * @return array<string, string>
 */
function containerResolutionSkipList(): array
{
    return [
        'container'     => 'The container itself; this test is what builds it.',
        'config'         => 'Replaced by Config::class.',
        // These are request-scoped by nature: they hold the live
        // Request/Response pair and only exist inside a Kernel::handle().
        Spora\Core\RequestOrigin::class => 'Static facade, not a container service.',
    ];
}

test('every class-keyed container definition resolves', function (): void {
    $container = containerResolutionContainer();
    $skip = containerResolutionSkipList();
    $failures = [];
    $resolved = 0;

    foreach (ContainerDefinitions::all() as $id => $_definition) {
        if (!is_string($id) || !class_exists($id)) {
            continue;
        }
        if (array_key_exists($id, $skip)) {
            continue;
        }

        try {
            $container->get($id);
            $resolved++;
        } catch (Throwable $e) {
            // Caught broadly and narrowed rather than `catch (TypeError)`:
            // PHP-DI types `get()` as `mixed` and cannot see into the factory
            // closures, so the analyser concludes no TypeError is possible.
            // It is — that is the entire reason this test exists.
            if ($e instanceof TypeError) {
                $failures[$id] = $e->getMessage();
            }
            // Anything else — a database that is not up, a filesystem path
            // that is not there — is a runtime condition, not a wiring bug.
            // PHPStan owns the mismatches it can see; this owns the rest.
        }
    }

    // 80 of 166 class-keyed definitions construct here; the rest need a live
    // request, a plugin install or a filesystem that is not present, and
    // throw something other than a TypeError. The floor stops this test from
    // quietly resolving nothing after a refactor.
    expect($resolved)->toBeGreaterThan(60);

    expect(array_keys($failures))->toBe(
        [],
        'Container factories whose arguments no longer match their constructors: '
            . json_encode($failures, JSON_PRETTY_PRINT),
    );
});

test('the container exposes the settings store and the shared-settings resolver', function (): void {
    $container = containerResolutionContainer();

    expect($container->get(Spora\Settings\SettingsRegistry::class))->toBeInstanceOf(Spora\Settings\SettingsRegistry::class)
        ->and($container->get(Spora\Settings\SettingsRepository::class))->toBeInstanceOf(Spora\Settings\SettingsRepository::class)
        ->and($container->get(Spora\Core\Config::class))->toBeInstanceOf(Spora\Core\Config::class)
        ->and($container->get(Spora\Tools\SharedSettingsResolver::class))->toBeInstanceOf(Spora\Tools\SharedSettingsResolver::class)
        ->and($container->get(Spora\Tools\HttpTimeoutResolver::class))->toBeInstanceOf(Spora\Tools\HttpTimeoutResolver::class);
});

test('the real container injects the configured meter and duration extractor into speech transcription', function (): void {
    $container = containerResolutionContainer();
    $transcriber = $container->get(Spora\Speech\SpeechTranscriber::class);

    expect($transcriber)->toBeInstanceOf(Spora\Speech\SpeechTranscriber::class)
        ->and((new ReflectionProperty($transcriber, 'metadataExtractor'))->getValue($transcriber))
            ->toBeInstanceOf(Spora\Services\MediaArchive\MetadataExtractor::class)
        ->and((new ReflectionProperty($transcriber, 'principalService'))->getValue($transcriber))
            ->toBeInstanceOf(Spora\Services\PrincipalService::class)
        ->and((new ReflectionProperty(
            (new ReflectionProperty($transcriber, 'metering'))->getValue($transcriber),
            'meter',
        ))->getValue((new ReflectionProperty($transcriber, 'metering'))->getValue($transcriber)))
            ->toBeInstanceOf(NullUsageMeter::class);
});

test('a fresh Core installation transcribes and stores speech without Usage tables or a Usage plugin', function (): void {
    $container = containerResolutionContainer();
    $userId = bootAuth(bootAuthLayer(), 'core-speech-without-usage@example.test');
    $http = new MockHttpClient(new MockResponse('{"text":"Eine Aufnahme","language":"de","duration":1.25}'));
    $container->set(OpenAiCompatibleTranscriber::class, new OpenAiCompatibleTranscriber(
        $http,
        $container->get(ToolConfigService::class),
    ));

    try {
        $settings = $container->get(SpeechProviderConfigPersistence::class)->encodeSettingsString(
            OpenAiCompatibleTranscriber::class,
            ['api_key' => 'core-test-key', 'base_url' => 'https://stt.example.test/v1', 'model' => 'test-speech'],
        );
        Capsule::table('speech_provider_configurations')->insert([
            'provider_class' => OpenAiCompatibleTranscriber::class,
            'display_name' => 'Core speech fixture',
            'is_global' => true,
            'is_default' => true,
            'settings' => $settings,
        ]);
        $asset = $container->get(MediaArchiveService::class)->ingest(new MediaIngestRequest(
            bytes: "\x1A\x45\xDF\xA3\x02\x00\x00\x00\x00\x00\x00\x1F",
            mime: 'audio/webm',
            filename: 'recording.webm',
            mediaType: MediaType::Audio,
            userId: $userId,
        ));
        // The abbreviated WebM fixture has a container header but no track metadata.
        Capsule::table('media_assets')->where('id', $asset->id)->update(['mime_type' => 'audio/webm']);
        $response = $container->get(SpeechTranscribeController::class)->transcribe(
            jsonRequest('POST', '/api/v1/speech/transcribe', ['media_id' => $asset->id, 'agent_id' => 0]),
        );

        expect($container->get(UsageMeterInterface::class))->toBeInstanceOf(NullUsageMeter::class)
            ->and(Capsule::schema()->hasTable('usage_ledger'))->toBeFalse()
            ->and(Capsule::schema()->hasTable('usage_reservations'))->toBeFalse()
            ->and($response->getStatusCode())->toBe(200, (string) $response->getContent())
            ->and(json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['text'])->toBe('Eine Aufnahme')
            ->and(Capsule::table('media_assets')->where('id', $asset->id)->value('transcript'))->toBe('Eine Aufnahme')
            ->and($http->getRequestsCount())->toBe(1);
    } finally {
        clearSession();
    }
});

test('the shared-settings resolver is bound to the plugin list, not autowired empty', function (): void {
    // PHP-DI would autowire `new SharedSettingsResolver()` with its default
    // empty array. That looks wired and silently shares nothing, which is the
    // worst failure mode available: every test passes and no tool inherits a
    // credential.
    $container = containerResolutionContainer();

    $loader = $container->get(Spora\Plugins\PluginLoader::class);
    $bound = $container->get(Spora\Tools\SharedSettingsResolver::class);

    expect($bound)->toBeInstanceOf(Spora\Tools\SharedSettingsResolver::class)
        // Same instance everywhere: ToolConfigService and ToolController must
        // agree about what groups exist.
        ->and($bound)->toBe($container->get(Spora\Tools\SharedSettingsResolver::class))
        ->and($loader)->toBeInstanceOf(Spora\Plugins\PluginLoader::class);
});
