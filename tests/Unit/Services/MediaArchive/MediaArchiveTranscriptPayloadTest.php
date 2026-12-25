<?php

declare(strict_types=1);

use Spora\Models\MediaAsset;
use Spora\Models\MediaDerivative;
use Spora\Services\MediaArchive\DerivativePayloadStore;
use Spora\Services\MediaArchive\MediaArchiveException;
use Spora\Speech\TranscriptionResult;

test('strict transcript writes require local bytes while legacy writes keep their old behavior', function (): void {
    $fixture = makeMediaArchiveService();
    $service = $fixture['service'];
    $assetId = testGenerateUuidV4();
    $asset = MediaAsset::create([
        'id' => $assetId,
        'asset_url' => '/api/v1/assets/' . $assetId . '.mp3',
        'storage_mode' => 'local',
        'media_type' => 'audio',
        'mime_type' => 'audio/mpeg',
        'filename' => 'recording.mp3',
        'asset_token' => bin2hex(random_bytes(16)),
        'byte_size' => 12,
    ]);
    $result = new TranscriptionResult('spoken words', 'en', 1.0);
    $payloads = new DerivativePayloadStore(BASE_PATH);
    $path = $payloads->pathFor($asset);
    expect($path)->not->toBeNull();
    mkdir(dirname($path), 0755, true);
    file_put_contents($path, 'audio payload');

    try {
        expect($service->writeTranscript($assetId, $result, requirePayload: true))->toBeTrue()
            ->and(MediaAsset::query()->find($assetId)->transcript)->toBe('spoken words');

        unlink($path);
        clearstatcache(true, $path);
        expect($service->writeTranscript($assetId, new TranscriptionResult('should not persist', null, 1.0), requirePayload: true))->toBeFalse()
            ->and(MediaAsset::query()->find($assetId)->transcript)->toBe('spoken words');

        // Existing callers omit the flag and retain their previous semantics.
        expect($service->writeTranscript($assetId, new TranscriptionResult('legacy write', null, 1.0)))->toBeTrue()
            ->and(MediaAsset::query()->find($assetId)->transcript)->toBe('legacy write')
            ->and($service->writeTranscript(testGenerateUuidV4(), $result, requirePayload: true))->toBeFalse();
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
        $fixture['restore']();
    }
});

test('strict transcript writes for data_url assets do not require a separate local file', function (): void {
    $fixture = makeMediaArchiveService();
    $service = $fixture['service'];
    $assetId = testGenerateUuidV4();
    MediaAsset::create([
        'id' => $assetId,
        'asset_url' => '/api/v1/assets/' . $assetId . '.mp3',
        'storage_mode' => 'data_url',
        'media_type' => 'audio',
        'mime_type' => 'audio/mpeg',
        'filename' => 'recording.mp3',
        'payload' => 'audio payload',
        'byte_size' => 12,
    ]);

    try {
        expect($service->writeTranscript($assetId, new TranscriptionResult('embedded audio', 'en', 1.0), requirePayload: true))->toBeTrue()
            ->and(MediaAsset::query()->find($assetId)->transcript)->toBe('embedded audio');
    } finally {
        $fixture['restore']();
    }
});

test('parent deletion commits successful derivative removals when a sibling unlink fails', function (): void {
    $fixture = makeMediaArchiveService();
    $service = $fixture['service'];
    $payloads = new DerivativePayloadStore(BASE_PATH);

    $makeLocalAsset = static function (string $filename) use ($payloads): MediaAsset {
        $id = testGenerateUuidV4();
        $asset = MediaAsset::create([
            'id' => $id,
            'asset_url' => '/api/v1/assets/' . $id . '.png',
            'storage_mode' => 'local',
            'media_type' => 'image',
            'mime_type' => 'image/png',
            'filename' => $filename,
            'asset_token' => bin2hex(random_bytes(16)),
            'byte_size' => strlen('bytes for ' . $filename),
        ]);
        $path = $payloads->pathFor($asset);
        expect($path)->not->toBeNull();
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        file_put_contents($path, 'bytes for ' . $filename);
        return $asset;
    };

    $parent = $makeLocalAsset('parent.png');
    $alreadyMissing = $makeLocalAsset('missing.png');
    $blocked = $makeLocalAsset('blocked.png');
    foreach ([$alreadyMissing, $blocked] as $index => $derivative) {
        MediaDerivative::create([
            'id' => testGenerateUuidV4(),
            'parent_id' => $parent->id,
            'derivative_id' => $derivative->id,
            'format' => 'format-' . $index,
        ]);
    }

    $missingPath = $payloads->pathFor($alreadyMissing);
    $blockedPath = $payloads->pathFor($blocked);
    expect($missingPath)->not->toBeNull()->and($blockedPath)->not->toBeNull();
    unlink($missingPath);
    $assetsDir = dirname($blockedPath);
    chmod($assetsDir, 0555);
    clearstatcache(true, $assetsDir);

    try {
        if (is_writable($assetsDir)) {
            $this->markTestSkipped('This process can write to a read-only directory, so the unlink failure cannot be exercised here.');
        }

        expect(fn() => $service->delete((string) $parent->id))->toThrow(MediaArchiveException::class);
        expect(MediaAsset::query()->find((string) $alreadyMissing->id))->toBeNull()
            ->and(MediaAsset::query()->find((string) $blocked->id))->not->toBeNull()
            ->and(MediaAsset::query()->find((string) $parent->id))->not->toBeNull()
            ->and(is_file($blockedPath))->toBeTrue();
    } finally {
        chmod($assetsDir, 0755);
        clearstatcache(true, $assetsDir);
        $fixture['restore']();
    }
});
