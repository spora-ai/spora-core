<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use Illuminate\Database\Capsule\Manager as Capsule;

/** Acquires a row write lock on engines where `FOR UPDATE` is ignored. */
final class MediaAssetRowLock
{
    public static function acquire(string $assetId): void
    {
        if (Capsule::connection()->getDriverName() === 'sqlite') {
            Capsule::table('media_assets')->where('id', $assetId)->update(['id' => Capsule::raw('id')]);
        }
    }
}
