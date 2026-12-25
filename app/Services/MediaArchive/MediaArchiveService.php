<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use DateTime;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Spora\Models\Agent;
use Spora\Models\MediaAsset;
use Spora\Models\MediaDerivative;
use Spora\Models\MediaFolder;
use Spora\Models\Principal;
use Spora\Services\MediaArchive\Exceptions\MediaFolderNotFoundException;
use Spora\Services\MediaArchive\Exceptions\MediaFolderUniquenessException;
use Spora\Services\MediaArchive\Exceptions\MediaFolderValidationException;
use Spora\Services\PrincipalContext;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;
use Spora\Speech\TranscriptionResult;

/**
 * Single entry point for listing, finding, deleting, and ingest-facading
 * archived media.
 *
 * Idempotent on `(tool_call_id, source_url)` so a retry of the same tool
 * call returns the same row instead of duplicating. URL fetch failures
 * downgrade to `external` mode (original URL preserved) so the row
 * survives a CDN outage; byte-mode failures are fatal — the operator
 * asked us to keep the bytes.
 *
 * The ingest pipeline lives in {@see MediaArchiveIngestPipeline} so this
 * class stays under the Sonar 20-method threshold. The URL branch lives
 * in {@see MediaArchiveUrlResolver} for the same reason. Temp-row
 * retention / GC lives in {@see MediaArchiveRetention}.
 */
final class MediaArchiveService
{
    /** Prefix used by every persisted `asset_url`. */
    public const OPAQUE_ASSET_URL_PREFIX = '/api/v1/assets/';

    /**
     * Hard ceiling for `storage_mode = data_url` writes — the bytes
     * land in `media_assets.payload` (MEDIUMBLOB on MySQL/MariaDB after
     * migration 0064; SQLite has no intrinsic cap, this 16 MiB applies
     * as a sanity-bound — `data:image/png;base64,…` balloons the chat
     * bubble HTML).
     */
    public const DATA_URL_MAX_BYTES = 16 * 1024 * 1024;

    /**
     * 64 hex chars = 256 bits of entropy — unguessable even for a row
     * referenced by an attacker-known UUID.
     */
    public static function mintPublicAccessToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Returns null for unknown mimes — caller omits the extension
     * entirely rather than fabricating a guess that could mislead browsers.
     */
    public static function extensionForMime(?string $mime): ?string
    {
        if (!is_string($mime) || $mime === '') {
            return null;
        }
        $map = [
            'audio/mpeg'       => 'mp3',
            'audio/mp3'        => 'mp3',
            'audio/wav'        => 'wav',
            'audio/x-wav'      => 'wav',
            'audio/ogg'        => 'ogg',
            'audio/mp4'        => 'm4a',
            'audio/x-m4a'      => 'm4a',
            'audio/flac'       => 'flac',
            'video/mp4'        => 'mp4',
            'video/webm'       => 'webm',
            'video/quicktime'  => 'mov',
            'image/jpeg'       => 'jpg',
            'image/png'        => 'png',
            'image/gif'        => 'gif',
            'image/webp'       => 'webp',
            'image/svg+xml'    => 'svg',
            'application/pdf'  => 'pdf',
            'text/plain'       => 'txt',
            'text/x-typst'     => 'typ',
            // Round-trips the sniffer's Markdown verdict. Without the entry
            // `create_media` cannot append the extension it documents
            // appending, because a hinted `text/markdown` was never a key
            // this map held — so the skill's advice and the code disagreed.
            'text/markdown'    => 'md',
            // HTML, so an operator who permits the script-capable formats
            // gets a `.html` in the upload picker's `accept` attribute.
            // Without it the server accepts the upload and the picker
            // never offers the type.
            'text/html'        => 'html',
            // Word OOXML. In the static map, not only on the byte path, so
            // `sniffFromExtension()` and the URL branch agree with the
            // sniffer. Neither static map entry is load-bearing on its own:
            // the `.docx` asset suffix needs the *sniffed* MIME to be the OOXML
            // type, which is what `MediaMimeRefinerInterface` exists to
            // arrange on hosts whose libmagic reports `application/zip`; and
            // `allowed-types` only offers `.docx` once a converter claims the
            // MIME. Core ships neither, so both effects arrive with a plugin.
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        ];
        return $map[strtolower($mime)] ?? null;
    }

    /**
     * Reverse of {@see extensionForMime()}: maps a file extension to its
     * canonical MIME type. Returns null when the extension is not in the
     * static map. Used by `MediaAllowedTypesService` to convert configured
     * image extensions into the MIME list the frontend picker renders.
     */
    public static function mimeForExtension(?string $ext): ?string
    {
        if (!is_string($ext) || $ext === '') {
            return null;
        }
        $reverse = [
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'm4a' => 'audio/mp4',
            'flac' => 'audio/flac',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'pdf'      => 'application/pdf',
            'txt'      => 'text/plain',
            'typ'      => 'text/x-typst',
            'md'       => 'text/markdown',
            'html'     => 'text/html',
            'markdown' => 'text/markdown',
            'docx'     => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];
        return $reverse[strtolower(ltrim($ext, '.'))] ?? null;
    }

    private readonly PrincipalService $principalService;

    private readonly MediaAssetResolver $resolver;

    private readonly PrincipalResolver $principalResolver;

    private readonly DerivativePayloadStore $payloads;

    public function __construct(
        private readonly MediaArchiveIngestPipeline $ingestPipeline,
        private readonly MediaDerivativeService $derivatives,
        ?PrincipalService $principalService = null,
        ?MediaAssetResolver $resolver = null,
        ?PrincipalResolver $principalResolver = null,
        ?DerivativePayloadStore $payloads = null,
    ) {
        $this->principalService = $principalService ?? new PrincipalService(new PrincipalResolver());
        $this->resolver = $resolver ?? new MediaAssetResolver(new PrincipalResolver());
        $this->principalResolver = $principalResolver ?? new PrincipalResolver();
        $this->payloads = $payloads ?? new DerivativePayloadStore(
            defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 3),
        );
    }

    /**
     * Resolve a list of Media Archive UUIDs to their full rows, in input order,
     * silently dropping any IDs the caller cannot access. Existence-hiding —
     * a foreign id surfaces as a missing slot in the response, never as 404
     * or 403, so the chat list cannot probe for archive rows it does not own.
     *
     * Delegates to {@see MediaAssetResolver} so the visibility union
     * (admin bypass + direct upload owner + `PrincipalResolver::isVisibleTo`)
     * lives in one focused class. The visibility contract mirrors
     * {@see \Spora\Http\AssetController::ownsAsset()} so a chat-rendered
     * `asset_url` always resolves when the row is here.
     *
     * @param  list<string> $ids
     * @return list<MediaAsset>
     */
    public function resolveMany(array $ids, int $userId, bool $isAdmin): array
    {
        return $this->resolver->resolveMany($ids, $userId, $isAdmin);
    }

    /**
     * Ingest a single asset. Returns the persisted row (existing row
     * returned unchanged when a row with the same `tool_call_id` and
     * `source_url` already exists).
     *
     * @throws InvalidArgumentException When `hex`/`base64` decoding fails.
     * @throws MediaFolderNotFoundException When the folder is not the principal's.
     * @throws MediaFolderUniquenessException When the folder already holds that filename.
     * @throws MediaFolderValidationException When the asset has no principal to file it in.
     */
    public function ingest(MediaIngestRequest $request): MediaAsset
    {
        return $this->ingestPipeline->ingest($request);
    }

    public function list(ListMediaQuery $query): LengthAwarePaginator
    {
        /** @var Builder<MediaAsset> $builder */
        $builder = MediaAsset::query();

        // Derivatives are full `media_assets` rows (linked to their parent
        // via the `media_derivatives` join table). Without this filter they
        // show up as siblings of the original in the library grid — a
        // thumbnail next to the source it was derived from. The
        // `media_derivatives_derivative_id_idx` index keeps the subquery
        // cheap. Reach a derivative through its parent's detail page →
        // `VersionsStrip` instead.
        $builder->whereNotIn('id', MediaDerivative::query()->select('derivative_id'));

        if ($query->mediaTypes !== null && $query->mediaTypes !== []) {
            $builder->whereIn(
                'media_type',
                array_map(static fn(MediaType $t): string => $t->value, $query->mediaTypes),
            );
        } elseif ($query->mediaType !== null) {
            $builder->where('media_type', $query->mediaType->value);
        }
        if ($query->agentId !== null) {
            $builder->where('agent_id', $query->agentId);
        }
        $this->applyOwnerScope($builder, $query);
        if ($query->pluginSlug !== null) {
            $builder->where('plugin_slug', $query->pluginSlug);
        }
        if ($query->toolName !== null) {
            $builder->where('tool_name', $query->toolName);
        }
        if ($query->uploadSource !== null) {
            // Restricted to the upload-source column on the migration's
            // `media_assets_upload_source_created_at_idx` index — see
            // migration 0056. Filter is a single equality, so the planner
            // uses the leading column of the index.
            $builder->where('upload_source', $query->uploadSource);
        }
        $this->applyFolderScope($builder, $query);
        if ($query->kind !== null) {
            $builder->where('kind', $query->kind);
        }
        if ($query->from !== null) {
            $builder->where('created_at', '>=', Carbon::instance(DateTime::createFromInterface($query->from)));
        }
        if ($query->to !== null) {
            $builder->where('created_at', '<=', Carbon::instance(DateTime::createFromInterface($query->to)));
        }
        if (!$query->includeTemporary) {
            // The composite index on (user_id, agent_id, is_temporary,
            // created_at) covers the typical caller filter: a single user
            // drilling into one agent's permanent history. The planner
            // can use the `is_temporary` column without a full scan even
            // when the leading user/agent predicates aren't present.
            $builder->where('is_temporary', false);
        }
        if ($query->search !== null && trim($query->search) !== '') {
            $term = '%' . trim($query->search) . '%';
            // Escape LIKE wildcards for the UUID match, so a user-typed
            // `%` does not act as a SQL pattern there; the substring
            // match itself stays functional.
            $escaped = addcslashes(trim($query->search), '%_\\');
            $prefixed = '%' . $escaped . '%';
            $builder->where(function (Builder $q) use ($term, $prefixed): void {
                $q->where('prompt', 'like', $term)
                    ->orWhere('filename', 'like', $term)
                    ->orWhere('asset_url', 'like', $term)
                    ->orWhere('source_url', 'like', $term)
                    // Substring UUID match. `id` is a 36-char UUID column;
                    // a full UUID gives an exact match, a prefix/suffix
                    // gives a partial LIKE match. The leading-wildcard
                    // query is fine for a 36-char keyspace and avoids
                    // a separate exact-match fast path.
                    ->orWhere('id', 'like', $prefixed);
            });
        }

        $sort = in_array($query->sort, ListMediaQuery::ALLOWED_SORTS, true)
            ? $query->sort
            : ListMediaQuery::SORT_CREATED_DESC;
        match ($sort) {
            ListMediaQuery::SORT_CREATED_ASC => $builder->orderBy('created_at', 'asc'),
            ListMediaQuery::SORT_SIZE_DESC => $builder->orderBy('byte_size', 'desc'),
            default => $builder->orderBy('created_at', 'desc'),
        };

        return $builder->paginate(
            perPage: $query->perPage(),
            page: $query->page(),
        );
    }

    public function find(string $id): ?MediaAsset
    {
        return MediaAsset::query()->find($id);
    }

    /**
     * Delete the asset, its derivatives and their bytes.
     *
     * The row survives when the bytes do not: a `local` file that the
     * filesystem refuses to unlink stays on disk, and a row deleted
     * anyway leaves those bytes with nothing pointing at them and no way
     * to retry. The operator sees the failure and the asset is still
     * there; a second delete frees it once the filesystem allows it.
     *
     * @throws MediaArchiveException When the bytes could not be freed.
     */
    public function delete(string $id): void
    {
        $freed = MediaArchiveDeletion::transaction(function () use ($id): bool {
            MediaAssetRowLock::acquire($id);
            $asset = MediaAsset::query()->whereKey($id)->lockForUpdate()->first();
            if ($asset === null) {
                return true;
            }
            // Derivatives first — deleting the parent would cascade the join rows
            // away and orphan the derivative assets. See
            // {@see MediaDerivativeService::deleteWithDerivatives()}.
            $derivativesFreed = $this->derivatives->deleteWithDerivatives($asset);

            // The parent's own bytes go last, after the derivatives are gone: a
            // failure on either side keeps the whole asset, so a parent whose
            // own bytes were freed while a derivative's survived is never a row
            // pointing at a file that is no longer there.
            $parentFreed = false;
            if ($derivativesFreed) {
                // A `local` row's file sits on disk with no other row pointing
                // at it once the row goes, so it has to go with the row —
                // otherwise the archive keeps the bytes of an asset the
                // operator deleted, for ever. Staging is a no-op for a
                // `data_url` row (the bytes live in the column the row delete
                // drops) and for an `external` one (no Spora-side file at all).
                $parentFreed = MediaArchiveDeletion::stage($this->payloads->pathFor($asset));
            }

            if (!$derivativesFreed || !$parentFreed) {
                return false;
            }

            $asset->delete();
            return true;
        });
        if (!$freed) {
            throw new MediaArchiveException(sprintf(
                'MediaArchiveService: the bytes of asset %s could not be removed; the row was kept so the delete can be retried.',
                $id,
            ));
        }
    }

    /**
     * True iff the asset belongs to the given principal: the row's own
     * `principal_id`, or — for a legacy row that carries none — an asset
     * attached to an agent of that principal, or a direct upload by the
     * owner of a *personal* principal. Used by `MediaTool::assetInScope()`
     * for the single-asset auth check (get_media / get_public_url /
     * get_embed_code); it answers the same question as the LIST
     * endpoint's `applyPrincipalIdScope()` query — which rows belong to
     * this principal.
     *
     * The row's principal is the decision, not the uploader: a group
     * principal's paying owner is a different identity from the principal,
     * so an uploader match alone would hand the owner's personal assets
     * and the assets of every other group they pay for to the group.
     *
     * Returns `false` when the principal context is unresolvable
     * (cold principal / boot-auth test harness with no PrincipalContext).
     */
    public function isAssetInPrincipalScope(
        MediaAsset $asset,
        ?PrincipalContext $context,
        ?int $legacyUserId,
    ): bool {
        $principalId = $context !== null ? $context->principalId : 0;
        $ownerUserId = $context !== null ? $context->ownerUserId : $legacyUserId;

        if ($principalId <= 0 || $ownerUserId === null) {
            return false;
        }

        $assetPrincipalId = $asset->principal_id === null ? null : (int) $asset->principal_id;
        if ($assetPrincipalId !== null) {
            return $assetPrincipalId === $principalId;
        }

        // A row with no stored principal predates the principal column.
        // The agent linkage still names one, so it decides.
        $throughAgent = $asset->agent_id !== null
            && Agent::query()
                ->where('id', (int) $asset->agent_id)
                ->where('principal_id', $principalId)
                ->exists();

        // Otherwise a direct upload with neither a principal nor an agent
        // is the uploader's own asset, and it belongs to their personal
        // principal — a group they pay for is a different principal. An
        // asset that names an agent is decided by the agent linkage above.
        return $throughAgent
            || (
                $asset->agent_id === null
                && $asset->user_id !== null
                && (int) $asset->user_id === $ownerUserId
                && $this->isPersonalPrincipalOf($principalId, $ownerUserId)
            );
    }

    /**
     * Whether the principal is the user's own personal principal. A group
     * principal is owned by a user too, and that ownership is a billing
     * relationship, not an identity match.
     */
    private function isPersonalPrincipalOf(int $principalId, int $userId): bool
    {
        $principal = Principal::find($principalId);

        return $principal !== null
            && $principal->type === Principal::TYPE_USER
            && (int) $principal->user_id === $userId;
    }

    public function writePayloadToAsset(MediaAsset $asset, string $bytes): void
    {
        $this->ingestPipeline->writePayloadToAsset($asset, $bytes);
    }

    /**
     * Cache a successful speech-to-text transcription on the asset row.
     *
     * Called by {@see \Spora\Http\SpeechTranscribeController} after every
     * successful provider call. Subsequent chat re-renders read the
     * cached value from {@see MediaAsset::$transcript} without re-billing
     * the upstream STT API.
     *
     * Idempotent on re-call (overwrites the previous transcript). The
     * `language` column is written only when the result carries a
     * detected language; null leaves the column unchanged so an
     * auto-detect failure doesn't wipe a previously known language.
     *
     * When `requirePayload` is true, a local asset must still have its
     * payload under the row lock before the transcript can be persisted.
     */
    public function writeTranscript(string $mediaId, TranscriptionResult $result, bool $requirePayload = false): bool
    {
        $updates = array_filter(
            ['transcript_language' => $result->language],
            static fn(?string $language): bool => $language !== null,
        );
        $updates['transcript'] = $result->text;

        if (!$requirePayload) {
            return Capsule::connection()->transaction(static function () use ($mediaId, $updates): bool {
                $asset = Capsule::table('media_assets')->where('id', $mediaId)->lockForUpdate()->first(['id']);
                if ($asset === null) {
                    return false;
                }
                Capsule::table('media_assets')->where('id', $mediaId)->update($updates);

                return true;
            });
        }

        return Capsule::connection()->transaction(function () use ($mediaId, $updates): bool {
            MediaAssetRowLock::acquire($mediaId);
            $asset = MediaAsset::query()
                ->whereKey($mediaId)
                ->lockForUpdate()
                ->first(['id', 'storage_mode', 'asset_token', 'mime_type', 'filename']);
            if ($asset === null) {
                return false;
            }
            if ($asset->storage_mode === 'local') {
                $path = $this->payloads->pathFor($asset);
                if ($path !== null) {
                    clearstatcache(true, $path);
                }
                if ($path === null || !is_file($path)) {
                    return false;
                }
            }
            Capsule::table('media_assets')->where('id', $mediaId)->update($updates);

            return true;
        });
    }

    public function countForAgent(int $agentId): int
    {
        return MediaAsset::query()->where('agent_id', $agentId)->count();
    }

    /**
     * Both are an extra AND on top of the ownership scope, never a
     * replacement for it.
     */
    private function applyFolderScope(Builder $builder, ListMediaQuery $query): void
    {
        if ($query->folderId !== null) {
            $this->applyFolderFilter($builder, $query);
            return;
        }

        if ($query->unfiled) {
            $builder->whereNull('folder_id');
        }
    }

    /**
     * A folder outside the caller's principals yields no rows rather than
     * somebody else's: a probe for a foreign folder id must not be able
     * to confirm that the folder exists.
     */
    private function applyFolderFilter(Builder $builder, ListMediaQuery $query): void
    {
        $folder = MediaFolder::query()->find($query->folderId);
        $principalId = $folder !== null ? (int) $folder->principal_id : null;

        if ($principalId === null || !in_array($principalId, $this->scopePrincipalIds($query), true)) {
            $builder->whereIn('id', []);
            return;
        }

        $builder->where('folder_id', $query->folderId);
    }

    /**
     * @return list<int>
     */
    private function scopePrincipalIds(ListMediaQuery $query): array
    {
        $userId = $query->agentOwnerUserId ?? $query->userId;
        if ($userId === null) {
            // No caller to resolve the visible principals from — the
            // query's own principal list is the scope. The HTTP layer
            // intersects that list with the caller's visible principals
            // before the service sees it.
            return $query->principalIds !== null
                ? array_map('intval', $query->principalIds)
                : [];
        }

        $visible = $this->principalResolver->visiblePrincipalIds($userId);
        if ($query->principalIds !== null && $query->principalIds !== []) {
            $visible = array_intersect($visible, array_map('intval', $query->principalIds));
        }

        return array_values($visible);
    }

    /**
     * Dispatch the ownership filter — three modes in priority order:
     *   1. principalIds (dashboard-style ALL / Mine / Group A / ...):
     *      media attached to agents in any of the listed principals,
     *      plus direct uploads by the caller but only when the caller's
     *      user-principal is included. The controller has already
     *      intersected the list with `visiblePrincipalIds`, so the
     *      service trusts every value.
     *   2. agentOwnerUserId (legacy `?ownership=mine`): uploads by the
     *      caller OR media attached to agents owned by the caller's
     *      user-principal. Kept for back-compat with older plugin
     *      versions that don't send `?principal_id=`.
     *   3. userId (direct callers / tests): plain `WHERE user_id = N`.
     *
     * Extracted from {@see list()} to keep the dispatch under the
     * S3776 cognitive-complexity budget; each branch has its own helper.
     */
    private function applyOwnerScope(Builder $builder, ListMediaQuery $query): void
    {
        if ($query->principalIds !== null && $query->principalIds !== []) {
            $this->applyPrincipalIdScope($builder, $query);
            return;
        }
        if ($query->agentOwnerUserId !== null) {
            $this->applyLegacyOwnershipScope($builder, $query);
            return;
        }
        if ($query->userId !== null) {
            $builder->where('user_id', $query->userId);
        }
    }

    /**
     * Apply the dashboard-style principal scope: media attached to any
     * agent whose principal is in the list. Direct uploads by the caller
     * (rows with `user_id = callerId`) are NOT auto-included here — a
     * direct upload attributed to a group-principal via the plugin upload
     * dialog belongs to that group, not the caller's user-principal. The
     * plugin's `My Media` chip is therefore a strict `principal_id = …`
     * filter, matching the user's mental model of "media of my principal".
     *
     * Extracted from {@see list()} to drop the S3776 cognitive-complexity
     * budget; the controller has already vetted every id against
     * `visiblePrincipalIds()` so the service trusts the list as-is.
     *
     * Post-migration 0075, the bulk of rows hit the indexed
     * `media_assets.principal_id IN (…)` fast path. The `orWhereIn`
     * through `agents` is a back-compat fallback for legacy rows whose
     * `principal_id` stayed NULL (uploaded before 0075 ran) so the
     * same caller still surfaces them under their principal via the
     * `agent_id → agents.principal_id` join.
     */
    private function applyPrincipalIdScope(Builder $builder, ListMediaQuery $query): void
    {
        $principalIds = array_values(array_unique(array_map('intval', $query->principalIds ?? [])));
        $builder->where(function (Builder $q) use ($principalIds): void {
            // Fast path: indexed principal_id column on media_assets.
            $q->whereIn('principal_id', $principalIds);
            // Back-compat: legacy rows where principal_id was left NULL
            // still surface under the same principal via the agent join.
            // The outer `whereNull('media_assets.principal_id')` keeps
            // the planner on the agents subquery (idx_agents_principal_id)
            // and avoids double-counting rows already in the fast path.
            $q->orWhere(function (Builder $sub) use ($principalIds): void {
                $sub->whereNull('media_assets.principal_id')
                    ->whereIn('media_assets.agent_id', Agent::query()
                        ->select('id')
                        ->whereIn('principal_id', $principalIds));
            });
        });
    }

    /**
     * Legacy `?ownership=mine` ownership union: media uploaded by the
     * caller OR media attached to any agent owned by the caller's
     * user-principal. Materialises the user-principal because migration
     * 0067 moved ownership from `agents.user_id` to `agents.principal_id`.
     *
     * Kept for back-compat with older plugin versions that don't send
     * `?principal_id=`. Newer plugin versions always hit
     * {@see applyPrincipalIdScope()}.
     */
    private function applyLegacyOwnershipScope(Builder $builder, ListMediaQuery $query): void
    {
        $userId = (int) $query->agentOwnerUserId;
        $principalId = $this->principalService->ensureUserPrincipal($userId)->id;
        $builder->where(function (Builder $q) use ($userId, $principalId): void {
            $q->where('user_id', $userId)
              ->orWhereIn('agent_id', Agent::query()
                  ->select('id')
                  ->where('principal_id', $principalId));
        });
    }
}
