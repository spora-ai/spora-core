<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Drivers\AnthropicCompatibleDriver;
use Spora\Models\Agent;
use Spora\Models\LLMDriverConfiguration;
use Spora\Models\MediaAsset;
use Spora\Services\MediaArchive\DerivativePayloadStore;
use Spora\Services\MediaArchive\MediaArchiveRetention;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;

test('retention rechecks temporary state after candidate selection', function (): void {
    $userId = bootAuthLayer()->register(
        'retention-race-' . bin2hex(random_bytes(5)) . '@example.com',
        'Password1!',
        'Retain',
    );
    $principalId = (int) (new PrincipalService(new PrincipalResolver()))->ensureUserPrincipal($userId)->id;
    $configuration = LLMDriverConfiguration::create([
        'principal_id' => null,
        'name' => 'Retention race config ' . bin2hex(random_bytes(3)),
        'driver_class' => AnthropicCompatibleDriver::class,
        'settings' => json_encode(['api_key' => 'test']),
        'is_global' => true,
        'is_default' => true,
    ]);
    $agent = Agent::create([
        'principal_id' => $principalId,
        'name' => 'Retention race agent',
        'llm_driver_config_id' => $configuration->id,
        'max_steps' => 10,
        'is_active' => true,
        'voice_message_retention_count' => 1,
    ]);
    $assetId = testGenerateUuidV4();
    MediaAsset::create([
        'id' => $assetId,
        'asset_url' => '/api/v1/assets/' . $assetId . '.wav',
        'storage_mode' => 'data_url',
        'media_type' => 'audio',
        'mime_type' => 'audio/wav',
        'byte_size' => 4,
        'payload' => 'keep',
        'user_id' => $userId,
        'agent_id' => $agent->id,
        'principal_id' => $principalId,
        'is_temporary' => true,
    ]);

    $retention = new MediaArchiveRetention();
    $newAssetId = testGenerateUuidV4();
    $findCandidates = (new ReflectionClass($retention))->getMethod('findExcessTempIds')->getClosure($retention);
    $candidates = $findCandidates($userId, (int) $agent->id, $newAssetId, 1);
    expect($candidates)->toContain($assetId);

    // Simulate /keep after selection and before the row is reloaded under lock.
    Capsule::table('media_assets')->where('id', $assetId)->update(['is_temporary' => false]);
    $purgeSelected = (new ReflectionClass($retention))->getMethod('purgeTempRow')->getClosure();
    $deleted = $purgeSelected($assetId, new DerivativePayloadStore(BASE_PATH));

    expect($deleted)->toBeFalse()
        ->and(MediaAsset::query()->find($assetId))->not->toBeNull()
        ->and((bool) MediaAsset::query()->find($assetId)->is_temporary)->toBeFalse();
});
