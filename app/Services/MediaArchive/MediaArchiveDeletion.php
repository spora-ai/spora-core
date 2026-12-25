<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use Closure;
use Illuminate\Database\Capsule\Manager as Capsule;
use Throwable;

/** Keeps local payloads recoverable until their database deletion commits. */
final class MediaArchiveDeletion
{
    /**
     * Use an explicit commit so its failure can still trigger rollback callbacks.
     *
     * @template T
     * @param Closure(): T $delete
     * @return T
     */
    public static function transaction(Closure $delete): mixed
    {
        $connection = Capsule::connection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();

        try {
            $result = $delete();
            $connection->commit();
            return $result;
        } catch (Throwable $failure) {
            if ($connection->transactionLevel() > $level) {
                // InnoDB can already have discarded the whole transaction on a deadlock.
                $connection->rollBack($connection->getPdo()->inTransaction() ? $level : 0);
            }
            throw $failure;
        }
    }

    /** Stage a local file on the same filesystem while its row is locked. */
    public static function stage(?string $path): bool
    {
        if ($path === null) {
            return true;
        }
        clearstatcache(true, $path);
        return is_file($path) ? self::stageExisting($path) : self::isMissing($path);
    }

    private static function stageExisting(string $path): bool
    {
        $connection = Capsule::connection();
        // Claim the per-payload directory before moving bytes. A pending
        // move from another process must keep its own callbacks and file.
        $directory = self::stagingDirectory($path);
        if ($connection->transactionLevel() === 0 || !self::quiet(static fn(): bool => mkdir($directory, 0700))) {
            return false;
        }

        $staged = $directory . '/' . basename($path);
        try {
            $connection->afterRollBack(static function () use ($staged, $path): void {
                clearstatcache(true, $path);
                self::finish($staged, static fn(): bool => !file_exists($path) && rename($staged, $path), 'restore');
            });
            $connection->afterCommit(static fn() => self::finish($staged, static fn(): bool => unlink($staged), 'remove'));
        } catch (Throwable $failure) {
            self::quiet(static fn(): bool => rmdir($directory));
            throw $failure;
        }

        return self::quiet(static fn(): bool => rename($path, $staged));
    }

    /** A staged payload may still be restored, so an orphan sweep must skip it. */
    public static function isMissing(string $path): bool
    {
        clearstatcache(true, $path);
        if (is_file($path) || is_dir(self::stagingDirectory($path))) {
            return false;
        }

        // The rollback may have moved the file back and removed its staging
        // directory between the two checks above.
        clearstatcache(true, $path);
        return !is_file($path);
    }

    private static function stagingDirectory(string $path): string
    {
        return dirname($path) . '/.pending-delete-' . hash('sha256', basename($path));
    }

    /** @param Closure(): bool $operation */
    private static function finish(string $staged, Closure $operation, string $action): void
    {
        clearstatcache(true, $staged);
        if (is_file($staged) && !self::quiet($operation)) {
            error_log(sprintf('Media archive could not %s staged payload %s', $action, $staged));
            return;
        }
        self::quiet(static fn(): bool => rmdir(dirname($staged)));
    }

    /** @param Closure(): bool $operation */
    private static function quiet(Closure $operation): bool
    {
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
