<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Carbon;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Spora\Models\MediaAsset;
use Spora\Models\MediaDerivative;
use Spora\Services\AssetStore;
use Spora\Services\LocalAssetStore;
use Spora\Services\MediaArchive\Exceptions\DerivativeMimeNotAllowedException;
use Spora\Services\MediaArchive\Exceptions\NoDerivativeProducerException;
use Spora\Services\PrincipalContext;
use Spora\Services\PrincipalService;
use Throwable;

/**
 * Owns the lifecycle of media derivatives.
 *
 * A derivative is a fresh `media_assets` row linked back to its parent
 * through the `media_derivatives` join table. The natural key on the
 * join — `(parent_id, format, producer_plugin, producer_operation)` —
 * makes the operation idempotent: re-rendering the same source with
 * the same producer overwrites the derivative's bytes rather than
 * stacking a new row.
 *
 * `principal_id` inheritance: the derivative inherits the parent's
 * `principal_id` when set; otherwise it pulls from the supplied
 * `PrincipalContext`, otherwise from
 * `PrincipalService::ensureUserPrincipal($userId)`, otherwise stays
 * NULL — matching the precedence chain used by the ingest pipeline so
 * LIST and CREATE agree on a row's "principal".
 *
 * `ensureTextDerivative()` is the automatic counterpart to the
 * operator-driven "Convert to" dropdown: the `md` extraction the LLM
 * reads for a binary document is a derivative, not a column, so ingest
 * and attach both mint one on the way in.
 *
 * Producer resolution: each registered
 * {@see MediaDerivativeProducerInterface} is instantiated through the
 * DI container rather than via `new $class()` — plugin producers
 * routinely take ctor arguments (e.g. `TypstRenderProducer` needs a
 * `TypstWorldFactory`), and only the container knows how to wire
 * them. The previous `new $class()` shape happened to work because
 * the core `ImageDerivativeProducer` has a no-arg ctor; it broke on
 * every plugin producer with dependencies, surfacing as
 * `ArgumentCountError` in `availableOptionsFor()` and
 * `MediaDerivativeController::findProducer()` whenever a `.typ` (or
 * any other plugin-driven) asset was opened.
 */
final class MediaDerivativeService
{
    private const DB_DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * The one derivative format the LLM read path knows how to inline.
     * `AttachmentRowRenderer` and `MediaTool::get_source` both resolve
     * exactly this format, so it is a named contract rather than a
     * string literal repeated at each call site.
     */
    public const MARKDOWN_FORMAT = 'md';

    private readonly DerivativePayloadStore $payloads;

    public function __construct(
        private readonly AssetStore $assetStore,
        private readonly PrincipalService $principalService,
        private readonly ContainerInterface $container,
        ?DerivativePayloadStore $payloads = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?MediaActiveTypesPolicy $activeTypes = null,
    ) {
        $this->payloads = $payloads ?? new DerivativePayloadStore(
            defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 3),
        );
    }

    /**
     * Produce a derivative end-to-end: resolve the producer, call
     * `produce()`, persist the bytes + the `media_derivatives` join row
     * with attribution, and return the resulting `MediaAsset`.
     *
     * Single entry point for both {@see MediaDerivativeController} and
     * {@see \Spora\Tools\MediaTool::createDerivative} so producer
     * resolution lives in one place — adding a new producer or a new
     * attribution field is a single-site change.
     *
     * @param  array<string, mixed> $options
     *
     * @throws NoDerivativeProducerException when no registered producer
     *         advertises `$format` for the parent's MIME/extension.
     *         The HTTP controller maps this to 409 Conflict; the LLM
     *         tool maps it to a `ToolResult::fail()` so the assistant
     *         sees a human-readable explanation and can retry.
     * @throws Throwable any error from the producer's `produce()`
     *         propagates verbatim — the HTTP layer maps it to 422,
     *         the tool layer to `ToolResult::fail()`.
     */
    public function createFromRequest(
        MediaAsset $parent,
        string $format,
        array $options = [],
        ?int $userId = null,
        ?PrincipalContext $context = null,
    ): MediaAsset {
        $producer = $this->findProducer($parent, $format);
        if ($producer === null) {
            throw new NoDerivativeProducerException(sprintf(
                'No derivative producer supports format "%s" for asset %s (mime=%s, filename=%s).',
                $format,
                $parent->id,
                (string) ($parent->mime_type ?? ''),
                (string) ($parent->filename ?? ''),
            ));
        }
        $output = $producer->produce($parent, $format, $options);
        return $this->create(
            parent: $parent,
            output: $output,
            format: $format,
            producerPlugin: $producer->pluginSlug(),
            producerOperation: $producer->operationName(),
            userId: $userId,
            context: $context,
        );
    }

    /**
     * Remove every derivative of `$parent` — the derivative row, its
     * join row, and its on-disk payload — before the parent itself goes
     * away.
     *
     * @return bool False when a derivative's payload could not be staged for deletion.
     *              The row of such a derivative stays, so the bytes keep
     *              a row pointing at them and a retry can free them.
     */
    public function deleteWithDerivatives(MediaAsset $parent): bool
    {
        return self::deleteRowsWithPayloads($parent, $this->payloads);
    }

    /**
     * The cascade behind {@see deleteWithDerivatives()}, split out because
     * {@see MediaArchiveRetention::purgeTempRows()} deletes parent rows in
     * bulk and must take the same two things with them.
     *
     * This has to be explicit. `media_derivatives` cascades on *both* foreign
     * keys, so deleting the parent drops the join rows and orphans each
     * derivative's own `media_assets` row. {@see MediaArchiveService::list()}
     * filters derivative rows out via `whereNotIn('id', <derivative ids>)` —
     * once the join row is gone the orphan stops matching that filter and
     * resurfaces as a stray top-level library asset with no route back to its
     * source, and in `local` mode its bytes stay on disk.
     *
     * `static` because the only collaborator the cascade needs is the
     * byte-level {@see DerivativePayloadStore}, which is a path resolver
     * over `BASE_PATH` and not a wired service. Retention is an
     * opportunistic sweep that runs off raw row ids, with no
     * `MediaDerivativeService` in scope and no reason to construct one.
     *
     * @return bool False when a derivative's payload could not be staged for deletion.
     */
    public static function deleteRowsWithPayloads(MediaAsset $parent, DerivativePayloadStore $payloads): bool
    {
        return MediaArchiveDeletion::transaction(static function () use ($parent, $payloads): bool {
            MediaAssetRowLock::acquire((string) $parent->id);
            $derivativeIds = MediaDerivative::query()
                ->where('parent_id', $parent->id)
                ->orderBy('derivative_id')
                ->pluck('derivative_id')
                ->all();

            if ($derivativeIds === []) {
                return true;
            }

            $survivors = [];
            foreach ($derivativeIds as $derivativeId) {
                MediaAssetRowLock::acquire((string) $derivativeId);
                $derivative = MediaAsset::query()->whereKey($derivativeId)->lockForUpdate()->first();
                if ($derivative === null) {
                    continue;
                }
                // Stage before dropping the row, so a failed move keeps
                // the row and a later database rollback restores the file.
                if (!MediaArchiveDeletion::stage($payloads->pathFor($derivative))) {
                    $survivors[] = $derivative->id;
                    continue;
                }
                $derivative->delete();
            }

            // Explicit, not left to the FK cascade: a cascade that silently does
            // not fire (SQLite without `PRAGMA foreign_keys=ON`, a partially
            // applied migration) is exactly what leaves the orphan row behind.
            //
            // A survivor's join row stays with it: the row is what tells
            // {@see MediaArchiveService::list()} that this asset is a
            // derivative, and a derivative whose join row is gone resurfaces
            // as a stray top-level library asset.
            $joins = MediaDerivative::query()->where('parent_id', $parent->id);
            if ($survivors !== []) {
                $joins->whereNotIn('derivative_id', $survivors);
            }
            $joins->delete();

            return $survivors === [];
        });
    }

    /**
     * Reverse lookup: given a derivative `media_assets` id, return the
     * parent asset id (or null when the asset isn't a derivative of
     * anything in the Spora archive). Mirrors the join shape used by
     * {@see create()}'s natural key — a derivative row has exactly one
     * parent row, when one exists.
     */
    public function parentOf(string $derivativeId): ?string
    {
        $parentId = MediaDerivative::query()
            ->where('derivative_id', $derivativeId)
            ->value('parent_id');
        return $parentId !== null ? (string) $parentId : null;
    }

    /**
     * The `md` derivative of `$parent`, if one exists. Read-only — the
     * counterpart of {@see ensureTextDerivative()}, for callers that
     * must not mint one (the LLM's read path; see
     * {@see \Spora\Agents\AttachmentRowRenderer}).
     */
    public function findTextDerivative(MediaAsset $parent): ?MediaAsset
    {
        $derivativeId = MediaDerivative::query()
            ->where('parent_id', $parent->id)
            ->where('format', self::MARKDOWN_FORMAT)
            ->orderBy('created_at', 'asc')
            ->value('derivative_id');

        if ($derivativeId === null) {
            return null;
        }
        return MediaAsset::query()->find((string) $derivativeId);
    }

    /**
     * Get-or-create the `md` derivative of `$parent`, the single shared
     * entry point for every automatic extraction: the ingest pipeline,
     * the attach-time seam in the task controllers, and (indirectly)
     * `get_source`.
     *
     * Best-effort by construction. Returns null — never throws — when
     * no registered producer accepts the parent (the common case: a
     * `text/*` source is its own text and needs no derivative) or when
     * the producer throws, so a corrupt PDF degrades to "the LLM gets a
     * `get_source` pointer" instead of failing the upload.
     *
     * Idempotent: a second call for the same parent returns the row the
     * first one created instead of re-running the producer, so re-ingest
     * and a blind retry are both safe.
     */
    public function ensureTextDerivative(MediaAsset $parent): ?MediaAsset
    {
        $derivative = $this->findTextDerivative($parent) ?? $this->mintTextDerivative($parent);
        if ($derivative === null) {
            return null;
        }

        // A producer that returns nothing (a scanned PDF with no text
        // layer) has nothing to store. Persisting an empty row would mean
        // every reader — the message builder, `get_source` — has to
        // special-case a derivative that carries no content, so decline
        // and let the caller fall through to its `get_source` pointer.
        if (trim($this->payloads->read($derivative)) !== '') {
            return $derivative;
        }

        $this->discardEmptyDerivative($derivative);

        return null;
    }

    /**
     * Drop the one derivative that turned out to carry no bytes. Scoped to
     * that row deliberately: the parent may already have a thumbnail or a
     * render from another producer, and a failed text extraction is no
     * reason to take those with it.
     *
     * A file the filesystem refuses to stage keeps its row and join row, so
     * the bytes keep an owner instead of becoming an orphan on disk. The
     * join row matters as much: without it the derivative resurfaces as a
     * stray top-level library asset.
     */
    private function discardEmptyDerivative(MediaAsset $derivative): void
    {
        MediaArchiveDeletion::transaction(function () use ($derivative): void {
            $id = (string) $derivative->id;
            MediaAssetRowLock::acquire($id);
            $locked = MediaAsset::query()->whereKey($id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }

            $path = $this->payloads->pathFor($locked);
            if (($path !== null && MediaArchiveDeletion::hasPendingStage($path))
                || trim($this->payloads->read($locked)) !== ''
                || !MediaArchiveDeletion::stage($path)
            ) {
                return;
            }

            MediaDerivative::query()
                ->where('derivative_id', $locked->id)
                ->delete();
            $locked->delete();
        }, reportCleanupFailure: false);
    }

    /**
     * Run the markdown producer for `$parent`, tolerating failure. Returns
     * null when no producer claims the source or the producer threw, so a
     * corrupt or unsupported document never fails the caller's upload.
     */
    private function mintTextDerivative(MediaAsset $parent): ?MediaAsset
    {
        if ($this->findProducer($parent, self::MARKDOWN_FORMAT) === null) {
            return null;
        }

        try {
            return $this->createFromRequest(parent: $parent, format: self::MARKDOWN_FORMAT);
        } catch (Throwable $e) {
            $this->logger?->warning('MediaDerivativeService: text derivative failed', [
                'asset_id' => $parent->id,
                'mime'     => $parent->mime_type,
                'error'    => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Walk {@see MediaDerivativeProducerDiscovery::all()} and return the
     * first producer that accepts `$parent`'s MIME/extension and emits
     * `$format`. Mirrors the controller's `findProducer()` but lives
     * on the service so the controller and the tool both call the
     * same code path.
     */
    private function findProducer(MediaAsset $parent, string $format): ?MediaDerivativeProducerInterface
    {
        $format = strtolower($format);
        $mime   = strtolower((string) ($parent->mime_type ?? ''));
        $ext    = strtolower(pathinfo((string) ($parent->filename ?? ''), PATHINFO_EXTENSION));

        foreach (MediaDerivativeProducerDiscovery::all() as $class) {
            /** @var MediaDerivativeProducerInterface $producer */
            $producer = $this->container->get($class);
            $sources = array_map('strtolower', $producer->supportedSourceFormats());
            $outputs = array_map('strtolower', $producer->supportedDerivativeFormats());

            $sourceMatches = $mime !== '' && in_array($mime, $sources, true);
            if (!$sourceMatches && $ext !== '') {
                $sourceMatches = in_array($ext, $sources, true);
            }

            if (in_array($format, $outputs, true) && $sourceMatches) {
                return $producer;
            }
        }
        return null;
    }

    /**
     * Create or refresh a derivative. The bytes on the new `media_assets`
     * row are written via {@see AssetStore} (local-mode or data-url mode,
     * same as a regular upload).
     *
     * @throws DerivativeMimeNotAllowedException When the producer emitted a
     *         script-capable type the operator has not permitted.
     */
    public function create(
        MediaAsset $parent,
        DerivativeOutput $output,
        string $format,
        string $producerPlugin,
        string $producerOperation,
        ?int $userId = null,
        ?PrincipalContext $context = null,
    ): MediaAsset {
        // The gate is before the branch, because both arms write:
        // `createNew()` mints the row and `refresh()` rewrites the bytes
        // *and* the mime on an existing one. A gate inside only
        // `createNew()` would leave the re-render path able to set a
        // script-capable mime on a row the operator never permitted.
        //
        // The check is narrow — only the script-capable types are gated —
        // because the producers are first-party or operator-installed code
        // whose other output types (a PDF derivative, a PNG thumbnail) the
        // archive has always accepted. The upload gate refuses these
        // formats already; this is the same rule applied to the path that
        // never consulted it.
        $mime = $output->mime;
        if (
            MediaScriptableTypes::isScriptable($mime)
            && !($this->activeTypes?->permitsCreationOf($mime) ?? false)
        ) {
            throw new DerivativeMimeNotAllowedException(sprintf(
                'The producer emitted "%s", which the operator has not permitted. '
                    . 'Enable "Allow HTML and SVG" in the media settings to allow it.',
                $mime,
            ));
        }

        $existing = $this->findExisting($parent, $format, $producerPlugin, $producerOperation);
        if ($existing !== null) {
            return $this->refresh($existing, $output);
        }
        return $this->createNew($parent, $output, $format, $producerPlugin, $producerOperation, $userId, $context);
    }

    /**
     * @return list<array{derivative: MediaAsset, format: string, producer_plugin: ?string, producer_operation: ?string, created_at: ?string}>
     */
    public function listFor(string $parentId): array
    {
        $rows = MediaDerivative::query()
            ->where('parent_id', $parentId)
            ->with('derivative')
            ->orderBy('created_at', 'asc')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $derivative = $row->derivative;
            if ($derivative === null) {
                continue;
            }
            $out[] = [
                'derivative'         => $derivative,
                'format'             => $row->format,
                'producer_plugin'    => $row->producer_plugin,
                'producer_operation' => $row->producer_operation,
                'created_at'         => $row->created_at?->format(self::DB_DATETIME_FORMAT),
            ];
        }
        return $out;
    }

    /**
     * Every source format the registered producers accept, lowercased and
     * MIMEs only. Backs {@see \Spora\Services\MediaArchive\MediaAllowedTypesService}'s
     * upload allowlist: a binary document is uploadable because some
     * producer can extract its text, so the producer registry is the
     * allowlist surface.
     *
     * Two exclusions, for different reasons. Entries without a `/` are bare
     * extensions (`md`, `typ`) that `supportedSourceFormats()` also returns;
     * leaking them is invisible in the upload UI, which drops unresolvable
     * types, and would surface only in the LLM-facing "Allowed: %s" string
     * as a bogus format name. `image/*` would route around the operator's
     * image policy — core's {@see ImageDerivativeProducer} sources are
     * `image/png` and friends, so unioning them in would make every image
     * type uploadable on every agent and defeat the `supportsImageInput()`
     * gate. `allowed_image_types` is the deliberate surface for images;
     * this one is for documents something can read.
     *
     * @return list<string>
     */
    public function producerSourceMimeTypes(): array
    {
        $mimes = [];
        foreach (MediaDerivativeProducerDiscovery::all() as $class) {
            /** @var MediaDerivativeProducerInterface $producer */
            $producer = $this->container->get($class);
            foreach ($producer->supportedSourceFormats() as $format) {
                $format = strtolower(trim($format));
                if (str_contains($format, '/') && !str_starts_with($format, 'image/')) {
                    $mimes[$format] = true;
                }
            }
        }
        return array_keys($mimes);
    }

    /**
     * Walk {@see MediaDerivativeProducerDiscovery::all()} and ask each
     * producer which derivative formats it can emit, marked with
     * `available` based on whether the producer's
     * `supportedSourceFormats()` contains the parent's MIME or
     * extension. Returns multiple candidates for UI dropdowns, one entry
     * per format across all producers.
     *
     * @return list<array{format: string, label: string, available: bool}>
     */
    public function availableOptionsFor(MediaAsset $parent): array
    {
        $mime = strtolower((string) $parent->mime_type);
        $ext  = strtolower(pathinfo((string) $parent->filename, PATHINFO_EXTENSION));
        $byFormat = [];
        foreach (MediaDerivativeProducerDiscovery::all() as $class) {
            /** @var MediaDerivativeProducerInterface $producer */
            $producer = $this->container->get($class);
            $sources = array_map('strtolower', $producer->supportedSourceFormats());
            $outputs = array_map('strtolower', $producer->supportedDerivativeFormats());
            $sourceMatches = $mime !== ''
                ? in_array($mime, $sources, true)
                : false;
            if (!$sourceMatches && $ext !== '') {
                $sourceMatches = in_array($ext, $sources, true);
            }
            foreach ($outputs as $format) {
                $key = $format;
                if (!isset($byFormat[$key])) {
                    $byFormat[$key] = [
                        'format'    => $format,
                        // Resolved per-producer below; the slug fallback
                        // keeps unknown formats presentable so producers
                        // shipped without an ImageDerivativeFormat-style
                        // catalogue still get a sensible label.
                        'label'     => ImageDerivativeFormat::labelFor($format),
                        'available' => false,
                    ];
                }
                if ($sourceMatches) {
                    $byFormat[$key]['available'] = true;
                }
            }
        }
        return array_values($byFormat);
    }

    private function findExisting(MediaAsset $parent, string $format, string $plugin, string $operation): ?MediaAsset
    {
        $derivativeId = MediaDerivative::query()
            ->where('parent_id', $parent->id)
            ->where('format', $format)
            ->where('producer_plugin', $plugin)
            ->where('producer_operation', $operation)
            ->value('derivative_id');

        return $derivativeId !== null ? MediaAsset::query()->find((string) $derivativeId) : null;
    }

    /**
     * Mint the row and write the bytes.
     *
     * The script-capable gate runs in {@see self::create()}, which is the
     * only caller — a second caller would have to gate for itself.
     */
    private function createNew(
        MediaAsset $parent,
        DerivativeOutput $output,
        string $format,
        string $producerPlugin,
        string $producerOperation,
        ?int $userId,
        ?PrincipalContext $context,
    ): MediaAsset {
        $reference = $this->assetStore->store($output->bytes, $output->mime, $this->filenameFor($parent, $format));

        $now = Carbon::now();
        $principalId = $parent->principal_id;
        if ($principalId === null && $context !== null && $context->principalId > 0) {
            $principalId = $context->principalId;
        }
        if ($principalId === null && $userId !== null) {
            // Stale or test-fixture user_ids won't have a `users` row.
            // `ensureUserPrincipal()` throws on missing users; swallow
            // and leave the derivative principal-less so the LIST
            // endpoint's back-compat agent-join still surfaces it.
            try {
                $principalId = $this->principalService->ensureUserPrincipal($userId)->id;
            } catch (\Spora\Services\Exceptions\PrincipalMaterialisationException) {
                $principalId = null;
            }
        }

        $derivative = new MediaAsset();
        $derivative->id = self::generateUuid();
        $derivative->principal_id = $principalId !== null ? (int) $principalId : null;
        $derivative->agent_id = $parent->agent_id !== null ? (int) $parent->agent_id : null;
        $derivative->user_id = $userId ?? ($parent->user_id !== null ? (int) $parent->user_id : null);
        // A derivative is a child row in every sense the archive's access
        // and lifecycle queries care about, so ownership and the temp flag are
        // inherited and everything else is not:
        //
        //   user_id / agent_id — `AssetController::ownsDirectly()` and
        //     `MediaTool::assetInScope()` (scope=agent) are hard gates; a NULL
        //     on either makes the row unreadable by the very agent that caused
        //     it to exist.
        //   is_temporary — `MediaArchiveRetention::findExcessTempIds()` filters
        //     `user_id + agent_id + is_temporary` together, so a derivative
        //     missing any one of the three is immune to the sweep.
        //   task_id / tool_call_id — NOT inherited. The derivative outlives the
        //     turn, and a `tool_call_id` would collide with the ingest dedup
        //     key `(tool_call_id, source_url)`.
        //   tags / prompt — describe the source, not a render of it.
        //   public_access_token — must never be inherited: it would mint a
        //     second unauthenticated read path for a row nobody chose to
        //     share.
        $derivative->is_temporary = (bool) $parent->is_temporary;
        $derivative->plugin_slug = $producerPlugin;
        $derivative->tool_name = $producerOperation;
        $derivative->mime_type = $output->mime;
        $derivative->media_type = MediaType::fromMime($output->mime)->value;
        $derivative->byte_size = strlen($output->bytes);
        $derivative->width = $output->width;
        $derivative->height = $output->height;
        $derivative->duration_seconds = $output->durationSeconds;
        $derivative->storage_mode = $reference->mode;
        $derivative->asset_token = $reference->token ?? bin2hex(random_bytes(16));
        $derivative->upload_source = 'tool';
        $ext = MediaArchiveService::extensionForMime($output->mime);
        $derivative->asset_url = MediaArchiveService::OPAQUE_ASSET_URL_PREFIX . $derivative->id . ($ext !== null ? '.' . $ext : '');
        $derivative->filename = $this->filenameFor($parent, $format);
        $derivative->created_at = $now;
        $derivative->updated_at = $now;

        try {
            Capsule::connection()->transaction(function () use ($derivative, $output, $reference, $parent, $format, $producerPlugin, $producerOperation): void {
                $derivative->save();
                if ($reference->mode === 'data_url') {
                    $derivative->payload = $output->bytes;
                    $derivative->save();
                }
                (new MediaDerivative([
                    'id'                 => self::generateUuid(),
                    'parent_id'          => $parent->id,
                    'derivative_id'      => $derivative->id,
                    'format'             => $format,
                    'producer_plugin'    => $producerPlugin,
                    'producer_operation' => $producerOperation,
                    'created_at'         => date(self::DB_DATETIME_FORMAT),
                    'updated_at'         => date(self::DB_DATETIME_FORMAT),
                ]))->save();
            });
        } catch (Throwable $e) {
            $this->logger?->error('MediaDerivativeService: failed to insert derivative', [
                'parent_id' => $parent->id,
                'format'    => $format,
                'error'     => $e->getMessage(),
            ]);
            throw $e;
        }

        return $derivative;
    }

    /**
     * Re-render in place on the existing derivative row.
     *
     * The bytes are rewritten, not just the metadata: `create_derivative`
     * documents idempotency on the natural key `(parent_id, format,
     * producer_plugin, producer_operation)`, so this is the path a re-render
     * takes — and for an `md` derivative, stale bytes are silent text
     * divergence. The LLM read paths (chat attachment, `get_source`) resolve
     * this same row, so a producer that fixes a bad extraction must be able
     * to land it.
     *
     * A re-render must not leave the previous file behind. Two things keep
     * it in place: the `asset_token` never changes, and the row's `filename`
     * — which {@see LocalAssetStore::storedExtension()} prefers over the MIME
     * — is left alone here precisely so a changed `mime_type` cannot resolve
     * a different on-disk suffix mid-refresh. Asserted by the local-mode
     * round-trip in `MediaDerivativeLocalStorageTest`.
     */
    private function refresh(MediaAsset $existing, DerivativeOutput $output): MediaAsset
    {
        return Capsule::connection()->transaction(function () use ($existing, $output): MediaAsset {
            $id = (string) $existing->id;
            MediaAssetRowLock::acquire($id);
            $locked = MediaAsset::query()->whereKey($id)->lockForUpdate()->first();
            if ($locked === null) {
                throw new MediaArchiveException('Cannot refresh a derivative that no longer exists.');
            }

            if ($locked->storage_mode === 'local') {
                $path = $this->payloads->pathFor($locked);
                if ($path !== null && MediaArchiveDeletion::hasPendingStage($path)) {
                    throw new MediaArchiveException('Cannot refresh a derivative while its payload is staged for deletion.');
                }
            }

            $locked->mime_type = $output->mime;
            $locked->media_type = MediaType::fromMime($output->mime)->value;
            $locked->byte_size = strlen($output->bytes);
            $locked->width = $output->width;
            $locked->height = $output->height;
            $locked->duration_seconds = $output->durationSeconds;
            $locked->updated_at = Carbon::now();
            $this->rewriteStoredBytes($locked, $output->bytes);
            $locked->save();

            return $locked;
        });
    }

    /**
     * Overwrite the derivative's stored payload in place — the BLOB
     * column in `data_url` mode, the on-disk file in `local` mode. The
     * `asset_token` is deliberately left alone: a fresh token would
     * orphan the previous file on every re-render.
     */
    private function rewriteStoredBytes(MediaAsset $existing, string $bytes): void
    {
        if ($existing->storage_mode === 'data_url') {
            $existing->payload = $bytes;
            return;
        }
        if ($existing->storage_mode !== 'local') {
            return;
        }
        $this->payloads->rewrite($existing, $bytes);
    }

    /**
     * The display filename for a derivative: the parent's basename plus the
     * derivative format, e.g. `holiday.thumbnail-256`.
     *
     * The `.` + `$format` suffix is load-bearing beyond display. It becomes
     * the derivative row's `filename`, which is the input
     * {@see LocalAssetStore::storedExtension()} prefers over the MIME — so it
     * is what decides the on-disk suffix the `local` reader then looks for.
     * Dropping it (or renaming the format) silently changes where the bytes
     * are written.
     */
    private function filenameFor(MediaAsset $parent, string $format): string
    {
        $base = $parent->filename !== null && $parent->filename !== ''
            ? pathinfo($parent->filename, PATHINFO_FILENAME)
            : $parent->id;
        return $base . '.' . $format;
    }

    /**
     * Generate a UUIDv4 string without the `ramsey/uuid` dependency —
     * mirrors {@see MediaArchiveIngestPipeline::generateUuid()} so
     * derivative ids and ingest ids share the same canonical format.
     */
    private static function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
