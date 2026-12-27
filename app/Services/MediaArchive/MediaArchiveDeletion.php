<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use Closure;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Throwable;
use WeakMap;

/** Keeps local payloads recoverable until their database deletion commits. */
final class MediaArchiveDeletion
{
    /** @var WeakMap<Connection, self>|null */
    private static ?WeakMap $active = null;

    private bool $cleanupFailed = false;

    /**
     * Use an explicit commit so its failure can still trigger rollback callbacks.
     * Best-effort cleanup can log a failed unlink after commit and keep the committed result.
     *
     * @template T
     * @param Closure(): T $delete
     * @return T
     */
    public static function transaction(Closure $delete, bool $reportCleanupFailure = true): mixed
    {
        $connection = Capsule::connection();
        $level = $connection->transactionLevel();
        $active = self::$active ??= new WeakMap();
        $ownsOperation = !isset($active[$connection]);
        $operation = $active[$connection] ??= new self();

        try {
            $connection->beginTransaction();
            $result = $delete();
            $connection->commit();
            if ($ownsOperation && $reportCleanupFailure && $operation->cleanupFailed) {
                throw new MediaArchiveException('The media records were deleted. Some staged files still need cleanup.');
            }
            return $result;
        } catch (Throwable $failure) {
            if ($connection->transactionLevel() > $level) {
                // InnoDB can already have discarded the whole transaction on a deadlock.
                $connection->rollBack($connection->getPdo()->inTransaction() ? $level : 0);
            }
            throw $failure;
        } finally {
            if ($ownsOperation) {
                unset($active[$connection]);
            }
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
        $operation = self::$active[$connection] ?? null;
        try {
            $connection->afterRollBack(static function () use ($staged, $path): void {
                clearstatcache(true, $path);
                self::finish($staged, static fn(): bool => !file_exists($path) && rename($staged, $path), 'restore');
            });
            $connection->afterCommit(static function () use ($staged, $operation): void {
                if (!self::finish($staged, static fn(): bool => unlink($staged), 'remove') && $operation !== null) {
                    $operation->cleanupFailed = true;
                }
            });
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
        if (is_file($path) || self::hasPendingStage($path)) {
            return false;
        }

        // The rollback may have moved the file back and removed its staging
        // directory between the two checks above.
        clearstatcache(true, $path);
        return !is_file($path);
    }

    public static function hasPendingStage(string $path): bool
    {
        $directory = self::stagingDirectory($path);
        clearstatcache(true, $directory);
        return is_dir($directory);
    }

    /** Remove a payload whose token is no longer referenced by the database. */
    public static function discardUnreferencedPayload(string $path): void
    {
        // A refresh followed by deletion can roll back both operations. If
        // the delete has not restored the new version yet, discard its backup
        // so that callback cannot bring an unreferenced file back.
        if (self::hasPendingStage($path)) {
            $staged = self::stagingDirectory($path) . '/' . basename($path);
            self::finish($staged, static fn(): bool => unlink($staged), 'remove');
        }

        clearstatcache(true, $path);
        if (is_file($path) && !self::quiet(static fn(): bool => unlink($path))) {
            error_log(sprintf('Media archive could not remove unreferenced payload %s', $path));
        }
    }

    private static function stagingDirectory(string $path): string
    {
        return dirname($path) . '/.pending-delete-' . hash('sha256', basename($path));
    }

    /** @param Closure(): bool $operation */
    private static function finish(string $staged, Closure $operation, string $action): bool
    {
        clearstatcache(true, $staged);
        if (is_file($staged) && !self::quiet($operation)) {
            error_log(sprintf('Media archive could not %s staged payload %s', $action, $staged));
            return false;
        }
        self::quiet(static fn(): bool => rmdir(dirname($staged)));
        return true;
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
