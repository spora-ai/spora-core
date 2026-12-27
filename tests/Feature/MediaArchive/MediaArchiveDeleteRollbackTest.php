<?php

declare(strict_types=1);

namespace Tests\Feature\MediaArchive;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use RuntimeException;
use Spora\Core\Paths;
use Spora\Core\SecurityManager;
use Spora\Models\MediaAsset;
use Spora\Models\MediaDerivative;
use Spora\Services\AutoAssetStore;
use Spora\Services\DatabaseAssetStore;
use Spora\Services\LocalAssetStore;
use Spora\Services\MediaArchive\DerivativeOutput;
use Spora\Services\MediaArchive\DerivativePayloadStore;
use Spora\Services\MediaArchive\MediaArchiveException;
use Spora\Services\MediaArchive\MediaArchiveService;
use TestDatabaseFactory;
use Tests\Support\MediaArchiveTestSupport;

beforeEach(function (): void {
    $dir = sys_get_temp_dir() . '/spora-delete-rollback-' . bin2hex(random_bytes(5));
    mkdir($dir, 0755, recursive: true);
    putenv("SPORA_STORAGE_DIR={$dir}");
    $_ENV['SPORA_STORAGE_DIR'] = $dir;
    $_SERVER['SPORA_STORAGE_DIR'] = $dir;
    $GLOBALS['mediaDeleteRollbackDir'] = $dir;
});

afterEach(function (): void {
    $dir = $GLOBALS['mediaDeleteRollbackDir'] ?? null;
    if (is_string($dir)) {
        foreach (glob($dir . '/assets/.pending-delete-*') ?: [] as $stagedDir) {
            foreach (glob($stagedDir . '/*') ?: [] as $path) {
                @unlink($path);
            }
            @rmdir($stagedDir);
        }
        foreach (glob($dir . '/assets/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($dir . '/assets');
        @rmdir($dir);
        unset($GLOBALS['mediaDeleteRollbackDir']);
    }
    putenv('SPORA_STORAGE_DIR');
    unset($_ENV['SPORA_STORAGE_DIR'], $_SERVER['SPORA_STORAGE_DIR']);
});

function rollbackFixtureStore(): AutoAssetStore
{
    return new AutoAssetStore(
        new DatabaseAssetStore(50 * 1024 * 1024),
        new LocalAssetStore(
            new Paths(BASE_PATH),
            new SecurityManager(str_repeat("\0", SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
            50 * 1024 * 1024,
        ),
        1,
    );
}

function rollbackFixtureAsset(AutoAssetStore $store, string $id, string $filename, string $bytes): MediaAsset
{
    $ref = $store->store($bytes, mime: 'image/png', filename: $filename);
    expect($ref->mode)->toBe('local');

    return MediaAsset::create([
        'id' => $id,
        'asset_url' => '/api/v1/assets/' . $id . '.png',
        'storage_mode' => 'local',
        'media_type' => 'image',
        'mime_type' => 'image/png',
        'byte_size' => strlen($bytes),
        'asset_token' => $ref->token,
        'filename' => $filename,
    ]);
}

/** @return array{service: MediaArchiveService, parent: MediaAsset, first: MediaAsset, second: MediaAsset, firstPath: string, secondPath: string} */
function rollbackFixtureGraph(): array
{
    $store = rollbackFixtureStore();
    $service = MediaArchiveTestSupport::buildService($store);
    $parent = rollbackFixtureAsset($store, testGenerateUuidV4(), 'parent.png', 'parent bytes');
    $first = rollbackFixtureAsset($store, '00000000-0000-4000-8000-000000000001', 'first.png', 'first derivative exact bytes');
    $second = rollbackFixtureAsset($store, '00000000-0000-4000-8000-000000000002', 'second.png', 'second derivative exact bytes');

    foreach ([$first, $second] as $derivative) {
        MediaDerivative::create([
            'id' => testGenerateUuidV4(),
            'parent_id' => $parent->id,
            'derivative_id' => $derivative->id,
            'format' => 'fixture-' . substr((string) $derivative->id, -1),
        ]);
    }

    $payloads = new DerivativePayloadStore(BASE_PATH);
    return [
        'service' => $service,
        'parent' => $parent,
        'first' => $first,
        'second' => $second,
        'firstPath' => (string) $payloads->pathFor($first),
        'secondPath' => (string) $payloads->pathFor($second),
    ];
}

test('a later derivative delete failure restores earlier unlinked rows and exact bytes', function (): void {
    if (Capsule::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('This deterministic trigger fixture is SQLite-specific.');
    }

    $fixture = rollbackFixtureGraph();
    $service = $fixture['service'];
    $parent = $fixture['parent'];
    $first = $fixture['first'];
    $second = $fixture['second'];
    $firstPath = $fixture['firstPath'];
    $secondPath = $fixture['secondPath'];
    expect(file_get_contents($firstPath))->toBe('first derivative exact bytes')
        ->and(file_get_contents($secondPath))->toBe('second derivative exact bytes');

    $trigger = 'fail_media_asset_delete_' . bin2hex(random_bytes(5));
    Capsule::statement(
        "CREATE TRIGGER {$trigger} BEFORE DELETE ON media_assets "
        . "WHEN OLD.id = '{$second->id}' BEGIN SELECT RAISE(ABORT, 'fixture delete failure'); END",
    );

    try {
        expect(fn() => $service->delete((string) $parent->id))->toThrow(QueryException::class, 'fixture delete failure');

        expect(MediaAsset::query()->find((string) $parent->id))->not->toBeNull()
            ->and(MediaAsset::query()->find((string) $first->id))->not->toBeNull()
            ->and(MediaAsset::query()->find((string) $second->id))->not->toBeNull()
            ->and(file_get_contents($firstPath))->toBe('first derivative exact bytes')
            ->and(file_get_contents($secondPath))->toBe('second derivative exact bytes');
    } finally {
        Capsule::statement("DROP TRIGGER IF EXISTS {$trigger}");
    }
});

test('rolling back a refresh and delete together discards the replacement payload', function (): void {
    $store = rollbackFixtureStore();
    $archive = MediaArchiveTestSupport::buildService($store);
    $derivatives = MediaArchiveTestSupport::buildDerivativeService($store);
    $payloads = new DerivativePayloadStore(BASE_PATH);
    $parent = rollbackFixtureAsset($store, testGenerateUuidV4(), 'parent.png', 'parent bytes');
    $original = $derivatives->create($parent, new DerivativeOutput('original bytes', 'image/png'), 'preview', 'fixture', 'render');

    expect(fn() => Capsule::connection()->transaction(function () use ($archive, $derivatives, $parent, $payloads, $original): void {
        $refreshed = $derivatives->create($parent, new DerivativeOutput('new bytes', 'image/png'), 'preview', 'fixture', 'render');
        expect($payloads->read($original))->toBe('original bytes')
            ->and($payloads->read($refreshed))->toBe('new bytes');

        $archive->delete($parent->id);
        expect(MediaAsset::query()->find($refreshed->id))->toBeNull();
        throw new RuntimeException('Roll back the refresh and delete.');
    }))->toThrow(RuntimeException::class, 'Roll back the refresh and delete.');

    $restored = MediaAsset::query()->findOrFail($original->id);
    $storage = $GLOBALS['mediaDeleteRollbackDir'] . '/assets';
    expect($restored->asset_token)->toBe($original->asset_token)
        ->and($payloads->read($restored))->toBe('original bytes')
        ->and(glob($storage . '/*'))->toHaveCount(2)
        ->and(glob($storage . '/.pending-delete-*'))->toBe([]);
});

test('a refresh keeps the original row and bytes when the asset directory is read-only', function (): void {
    $store = rollbackFixtureStore();
    $derivatives = MediaArchiveTestSupport::buildDerivativeService($store);
    $payloads = new DerivativePayloadStore(BASE_PATH);
    $parent = rollbackFixtureAsset($store, testGenerateUuidV4(), 'parent.png', 'parent bytes');
    $original = $derivatives->create($parent, new DerivativeOutput('original bytes', 'image/png'), 'preview', 'fixture', 'render');
    $originalRow = MediaAsset::query()->findOrFail($original->id)->getRawOriginal();
    $storage = $GLOBALS['mediaDeleteRollbackDir'] . '/assets';

    chmod($storage, 0500);
    clearstatcache(true, $storage);
    try {
        if (is_writable($storage)) {
            $this->markTestSkipped('This process can write to a read-only directory.');
        }

        expect(fn() => $derivatives->create($parent, new DerivativeOutput('new bytes', 'image/png'), 'preview', 'fixture', 'render'))
            ->toThrow(MediaArchiveException::class, 'Could not write the replacement derivative payload.');

        $retained = MediaAsset::query()->findOrFail($original->id);
        expect($retained->getRawOriginal())->toBe($originalRow)
            ->and($payloads->read($retained))->toBe('original bytes')
            ->and(glob($storage . '/*'))->toHaveCount(2);
    } finally {
        chmod($storage, 0700);
    }
});

test('a refresh keeps its committed replacement when the old file cannot be unlinked', function (): void {
    $dir = $GLOBALS['mediaDeleteRollbackDir'];
    $probe = $dir . '/permission-probe';
    mkdir($probe, 0500);
    $canWrite = is_writable($probe);
    rmdir($probe);
    if ($canWrite) {
        $this->markTestSkipped('This process can remove files in a read-only directory.');
    }

    $store = rollbackFixtureStore();
    $derivatives = MediaArchiveTestSupport::buildDerivativeService($store);
    $payloads = new DerivativePayloadStore(BASE_PATH);
    $parent = rollbackFixtureAsset($store, testGenerateUuidV4(), 'parent.png', 'parent bytes');
    $original = $derivatives->create($parent, new DerivativeOutput('original bytes', 'image/png'), 'preview', 'fixture', 'render');
    $storage = $dir . '/assets';

    $connection = Capsule::connection();
    $connection->commit();
    TestDatabaseFactory::markWorkerDbDirty();
    $dispatcher = new Dispatcher();
    $previousDispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher($dispatcher);
    $dispatcher->listen(TransactionCommitting::class, static function () use ($storage): void {
        chmod($storage, 0500);
    });

    try {
        $refreshed = $derivatives->create($parent, new DerivativeOutput('new bytes', 'image/png'), 'preview', 'fixture', 'render');
        $committed = MediaAsset::query()->findOrFail($original->id);

        expect($committed->asset_token)->toBe($refreshed->asset_token)
            ->and($committed->asset_token)->not->toBe($original->asset_token)
            ->and($payloads->read($committed))->toBe('new bytes')
            ->and($payloads->read($original))->toBe('original bytes');
    } finally {
        chmod($storage, 0700);
        if ($previousDispatcher === null) {
            $connection->unsetEventDispatcher();
        } else {
            $connection->setEventDispatcher($previousDispatcher);
        }
        $connection->beginTransaction();
    }
});

test('a committed delete removes staged payload copies', function (): void {
    $fixture = rollbackFixtureGraph();
    $fixture['service']->delete((string) $fixture['parent']->id);
    $connection = Capsule::connection();
    $connection->commit();
    // The feature suite owns an outer transaction per test. Reopen it after
    // committing this fixture so the global afterEach can still roll back.
    $connection->beginTransaction();
    $stagingDirectories = glob(($GLOBALS['mediaDeleteRollbackDir'] ?? '') . '/assets/.pending-delete-*');

    expect(MediaAsset::query()->find((string) $fixture['parent']->id))->toBeNull()
        ->and(MediaAsset::query()->find((string) $fixture['first']->id))->toBeNull()
        ->and(MediaAsset::query()->find((string) $fixture['second']->id))->toBeNull()
        ->and(is_file($fixture['firstPath']))->toBeFalse()
        ->and(is_file($fixture['secondPath']))->toBeFalse()
        ->and($stagingDirectories)->toBe([]);
});

test('a failed post-commit unlink reports the pending payload without stopping sibling cleanup', function (): void {
    $probe = $GLOBALS['mediaDeleteRollbackDir'] . '/permission-probe';
    mkdir($probe, 0500);
    $canWrite = is_writable($probe);
    rmdir($probe);
    if ($canWrite) {
        $this->markTestSkipped('This process can remove files in a read-only directory.');
    }

    $fixture = rollbackFixtureGraph();
    $connection = Capsule::connection();
    $connection->commit();
    TestDatabaseFactory::markWorkerDbDirty();
    $dispatcher = new Dispatcher();
    $previousDispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher($dispatcher);
    $stagedFile = null;
    $dispatcher->listen(TransactionCommitting::class, static function () use ($fixture, &$stagedFile): void {
        $matches = glob(dirname($fixture['firstPath']) . '/.pending-delete-*/' . basename($fixture['firstPath']));
        $stagedFile = $matches[0] ?? null;
        if ($stagedFile !== null) {
            chmod(dirname($stagedFile), 0500);
        }
    });

    try {
        expect(fn() => $fixture['service']->delete((string) $fixture['parent']->id))
            ->toThrow(MediaArchiveException::class, 'The media records were deleted. Some staged files still need cleanup.');
        expect($stagedFile)->not->toBeNull()
            ->and(file_get_contents($stagedFile))->toBe('first derivative exact bytes')
            ->and(MediaAsset::query()->find((string) $fixture['parent']->id))->toBeNull()
            ->and(MediaAsset::query()->find((string) $fixture['first']->id))->toBeNull()
            ->and(MediaAsset::query()->find((string) $fixture['second']->id))->toBeNull()
            ->and(glob(dirname($fixture['secondPath']) . '/.pending-delete-*/' . basename($fixture['secondPath'])))->toBe([]);
    } finally {
        if ($stagedFile !== null) {
            chmod(dirname($stagedFile), 0700);
        }
        if ($previousDispatcher === null) {
            $connection->unsetEventDispatcher();
        } else {
            $connection->setEventDispatcher($previousDispatcher);
        }
        $connection->beginTransaction();
    }
});

test('an enclosing transaction rollback restores payloads after a successful delete savepoint', function (): void {
    $fixture = rollbackFixtureGraph();
    $connection = Capsule::connection();
    $connection->beginTransaction();

    try {
        $fixture['service']->delete((string) $fixture['parent']->id);
        expect(MediaAsset::query()->find((string) $fixture['parent']->id))->toBeNull()
            ->and(MediaAsset::query()->find((string) $fixture['first']->id))->toBeNull()
            ->and(MediaAsset::query()->find((string) $fixture['second']->id))->toBeNull()
            ->and(is_file($fixture['firstPath']))->toBeFalse()
            ->and(is_file($fixture['secondPath']))->toBeFalse();
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    expect(MediaAsset::query()->find((string) $fixture['parent']->id))->not->toBeNull()
        ->and(MediaAsset::query()->find((string) $fixture['first']->id))->not->toBeNull()
        ->and(MediaAsset::query()->find((string) $fixture['second']->id))->not->toBeNull()
        ->and(file_get_contents($fixture['firstPath']))->toBe('first derivative exact bytes')
        ->and(file_get_contents($fixture['secondPath']))->toBe('second derivative exact bytes');
});
