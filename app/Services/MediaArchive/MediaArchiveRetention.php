<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Models\Agent;
use Spora\Models\MediaAsset;

/**
 * Temp-row retention + GC for the Media Archive.
 *
 * Carved out of {@see MediaArchiveService} so the umbrella stays
 * under the SonarCloud S1448 20-method ceiling. The cluster of
 * retention-related methods (ceiling lookup, excess detection,
 * purge, and the public entry point) is internally cohesive and
 * has its own reasons-to-change (retention policy tweaks land here,
 * not in the listing/finding/ingest code), so it gets its own class.
 *
 * Concurrency: `enforceTempRetention` is opportunistic and does not
 * run inside a transaction. Concurrent uploads from the same
 * (user, agent) may briefly compute an `existing` count that dips
 * below `voice_message_retention_count` before settling — acceptable
 * for this control loop; revisit if the upload rate ever exceeds
 * ~10/s per agent.
 *
 * Derivatives are swept too, and through the cascade rather than a raw
 * row delete — see {@see self::purgeTempRows()}.
 */
final class MediaArchiveRetention
{
    /**
     * Enforce the per-(user, agent) temp-row retention ceiling in
     * real-time as part of `POST /api/v1/media`. Called by the upload
     * controller immediately after a temp ingest succeeds.
     *
     * The contract:
     *   - Read `agents.voice_message_retention_count`. If `0`, return
     *     immediately: an agent with `0` opted out of auto-purge, so
     *     temp rows accumulate until the operator runs `media:gc` or
     *     the user hits the `/keep` endpoint.
     *   - Otherwise, count existing temp rows for the (user, agent)
     *     pair excluding the just-uploaded asset, and if the count
     *     exceeds the ceiling, DELETE the oldest rows so the resulting
     *     temp count equals `voice_message_retention_count`.
     *
     * Returns the number of rows deleted so the caller (and tests) can
     * assert the purge happened. Errors are swallowed because purge is
     * opportunistic — a failed DELETE on the cleanup side shouldn't
     * fail the upload the user just made.
     *
     * @param int|null $userId  The uploading user (null = unattributed
     *                          direct call; matches on `user_id IS NULL`).
     * @param int|null $agentId The destination agent (null = chat-attached
     *                          row with no agent; matches on `agent_id IS NULL`).
     * @param string   $newAssetId  Just-uploaded row to exclude from the
     *                              cleanup sweep so the new upload survives
     *                              its own ingest.
     */
    public function enforceTempRetention(?int $userId, ?int $agentId, string $newAssetId): int
    {
        $retention = $this->resolveRetentionCeiling($agentId);
        if ($retention <= 0) {
            return 0;
        }

        $oldestIds = $this->findExcessTempIds($userId, $agentId, $newAssetId, $retention);
        if ($oldestIds === []) {
            return 0;
        }

        return $this->purgeTempRows($oldestIds);
    }

    /**
     * Resolve the (user, agent) retention ceiling. Returns 0 when no
     * policy applies: no agent context, the agent row is missing, or
     * the operator explicitly disabled auto-purge with `0`.
     */
    private function resolveRetentionCeiling(?int $agentId): int
    {
        if ($agentId === null) {
            // No agent context = no retention policy to enforce. The
            // (user-only) temp rows fall outside the (user, agent) purge
            // and are only reaped by `media:gc --temporary`.
            return 0;
        }
        $agent = Agent::query()->find($agentId);
        if ($agent === null) {
            return 0;
        }
        return (int) ($agent->voice_message_retention_count ?? 0);
    }

    /**
     * Find the IDs of existing temp rows that exceed the retention
     * ceiling for the (user, agent) pair. Returns an empty array
     * when the new upload fits inside the ceiling without purging.
     *
     * The contract: if `existing >= retention`, the new upload pushed
     * the (user, agent) temp set past the ceiling (existing doesn't
     * count the new row, so `existing == retention` still means the
     * upload of #6 makes the total 6 and one purge is required to
     * bring it back to `retention`). Stop only when
     * `existing < retention` — the new upload fits inside the
     * ceiling without touching the older rows.
     *
     * @return list<string>
     */
    private function findExcessTempIds(?int $userId, int $agentId, string $newAssetId, int $retention): array
    {
        $base = Capsule::table('media_assets')
            ->where('user_id', $userId)
            ->where('agent_id', $agentId)
            ->where('is_temporary', true)
            ->where('id', '!=', $newAssetId);

        $existing = (int) $base->count();
        if ($existing < $retention) {
            return [];
        }

        $excess = $existing - $retention + 1;
        return (clone $base)
            ->orderBy('created_at', 'asc')
            ->limit($excess)
            ->pluck('id')
            ->all();
    }

    /**
     * Delete the swept rows, each through the derivative cascade.
     *
     * `Capsule::table('media_assets')->delete()` is not enough since
     * derivatives inherited `is_temporary`: the sweep reaches parent rows
     * that own an `md` derivative, and a raw row delete drops the
     * `media_derivatives` join via the FK cascade while leaving the
     * derivative's own `media_assets` row behind. That orphan stops
     * matching {@see MediaArchiveService::list()}'s `whereNotIn` filter
     * (the join row that identified it is gone) and resurfaces as a stray
     * top-level library asset, with its bytes still on disk in `local`
     * mode. Since ingest mints the `md` derivative during the same upload
     * `MediaUploadController` then purges, every temp PDF would leave one
     * behind.
     *
     * So this walks the ids and calls the same cascade
     * {@see MediaDerivativeService::deleteWithDerivatives()} uses, which
     * unlinks each derivative's payload before dropping the row — plus the
     * swept row's own payload, which that cascade never touches.
     *
     * @param  list<string> $ids
     * @return int parent rows actually deleted
     */
    private function purgeTempRows(array $ids): int
    {
        $payloads = new DerivativePayloadStore(
            defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 3),
        );

        $deleted = 0;
        foreach ($ids as $id) {
            $wasDeleted = Capsule::connection()->transaction(static function () use ($id, $payloads): bool {
                // SQLite ignores FOR UPDATE, so start a write transaction
                // before reading/unlinking. This serializes the payload
                // lifetime with strict transcript writes in WAL mode too.
                MediaAssetRowLock::acquire((string) $id);
                $asset = MediaAsset::query()->whereKey($id)->lockForUpdate()->first();
                if ($asset === null) {
                    return false;
                }
                // The cascade runs first: it unlinks the payloads of the
                // asset's *derivatives*, and it never touches the asset itself,
                // so the swept row's own bytes need their own unlink below.
                //
                // The order also makes the walk order-independent.
                // `findExcessTempIds()` orders by `created_at`, which
                // `$table->timestamps()` resolves at second precision — a parent
                // and the derivative minted alongside it tie, and which one the
                // engine hands back first is not specified. If the derivative is
                // walked first, its row is gone before the parent's cascade
                // runs, so the cascade finds no row to unlink and its bytes
                // survive the sweep for good.
                //
                // A row whose bytes survived the unlink keeps its row: the
                // bytes are on disk, and a row deleted anyway would leave them
                // with nothing pointing at them and no way to retry. The sweep
                // is opportunistic, so it moves on rather than failing the
                // upload that triggered it.
                //
                // The cascade's own bytes go first for the same reason: a swept
                // row that keeps its row because a derivative's bytes survived
                // keeps its own bytes too, so the row never points at a file
                // that is gone.
                if (!MediaDerivativeService::deleteRowsWithPayloads($asset, $payloads)) {
                    return false;
                }
                if (!$payloads->remove($asset)) {
                    return false;
                }
                $asset->delete();
                return true;
            });
            $deleted += (int) $wasDeleted;
        }

        return $deleted;
    }
}
