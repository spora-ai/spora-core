<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use Psr\Log\LoggerInterface;

/**
 * Best-effort metadata extractor. Pure function over bytes — no DB, no
 * filesystem state — so it's safe to call from any thread / request and
 * trivial to mock in tests.
 *
 * Three public methods map to the three observed media classes:
 *
 *   - `extractImageMeta()` — `getimagesize()` is always available and
 *     handles the common formats (PNG, JPEG, GIF, WebP, BMP). Returns the
 *     sniffed MIME so the service can correct any drift between the caller's
 *     hint and the bytes.
 *   - `extractAudioVideoMeta()` — only runs `ffprobe` when both the binary
 *     is on PATH and the operator has opted in (`ffprobe_enabled = true`).
 *     Without `ffprobe` (or with it disabled), this returns `duration_seconds: null`
 *     and never throws.
 *   - `extract()` — top-level dispatcher that picks the right extractor
 *     based on the sniffed MIME type.
 *
 * `ffprobe` is shell-out hardened: arg-vector invocation via `proc_open`,
 * 5-second timeout, stderr discarded, JSON parsed with errors caught, and
 * ANY failure path returns null metadata + WARNING log instead of throwing.
 */
final class MetadataExtractor
{
    private readonly AudioVideoDurationProbe $durationProbe;

    public function __construct(
        private readonly LoggerInterface $logger,
        bool $ffprobeEnabled = false,
    ) {
        $this->durationProbe = new AudioVideoDurationProbe($logger, $ffprobeEnabled);
    }

    /**
     * Single entry point. Dispatches by MIME primary type; the
     * caller-supplied `mediaType` is used to disambiguate when the sniff
     * came back as a generic parent (`application/octet-stream`).
     *
     * @return ExtractedMetadata
     */
    public function extract(string $bytes, ?string $mime, MediaType $mediaType): ExtractedMetadata
    {
        if ($bytes === '') {
            return new ExtractedMetadata(width: null, height: null, durationSeconds: null, mime: $mime);
        }

        return match (true) {
            $mediaType === MediaType::Image => $this->imageResult($bytes, $mime),
            $mediaType === MediaType::Audio, $mediaType === MediaType::Video => $this->avResult($bytes, $mime, false),
            default => new ExtractedMetadata(width: null, height: null, durationSeconds: null, mime: $mime),
        };
    }

    /**
     * @return array{width: ?int, height: ?int, mime: string}
     */
    public function extractImageMeta(string $bytes, ?string $mime): array
    {
        $result = $this->imageResult($bytes, $mime);
        return [
            'width'  => $result->width,
            'height' => $result->height,
            'mime'   => $result->mime,
        ];
    }

    /**
     * @return array{duration_seconds: ?float, mime: string}
     */
    public function extractAudioVideoMeta(string $bytes, ?string $mime): array
    {
        $result = $this->avResult($bytes, $mime, true);
        return [
            'duration_seconds' => $result->durationSeconds,
            'mime'             => $result->mime,
        ];
    }

    private function imageResult(string $bytes, ?string $mime): ExtractedMetadata
    {
        $decoded = $this->readImageInfo($bytes);
        if ($decoded === null) {
            return new ExtractedMetadata(width: null, height: null, durationSeconds: null, mime: $mime);
        }

        // `[0]` is width, `[1]` is height in every supported format.
        $widthRaw  = $decoded[0] ?? null;
        $heightRaw = $decoded[1] ?? null;
        $width  = is_numeric($widthRaw) ? (int) $widthRaw : null;
        $height = is_numeric($heightRaw) ? (int) $heightRaw : null;

        // `imageinfo['mime']` is the authoritative type for image bytes —
        // prefer it over the caller's hint when both are available, so a
        // JPEG masquerading as `application/octet-stream` gets corrected.
        $rawMime = $decoded['mime'] ?? null;
        $detected = is_string($rawMime) && $rawMime !== '' ? $rawMime : $mime;

        return new ExtractedMetadata(
            width: $width,
            height: $height,
            durationSeconds: null,
            mime: $detected,
        );
    }

    /**
     * Read the result of `getimagesizefromstring()` as an associative
     * array. Returns null when the bytes are not an image PHP recognises
     * or when the round-trip through `json_encode`/`json_decode` fails
     * (some formats omit keys the raw array would have).
     *
     * PHPStan attaches a literal-return shape assertion to
     * `getimagesizefromstring()`. JSON-encoding drops the shape to
     * `array<int, mixed>` so the offset reads below don't trip
     * "isset.offset" / "nullCoalesce.offset" noise for formats that
     * omit some keys.
     *
     * @return array<int|string, mixed>|null
     */
    private function readImageInfo(string $bytes): ?array
    {
        // getimagesizefromstring() raises E_WARNING on bytes that are not a
        // recognised image; this extractor is best-effort and silently
        // falls back to null, so suppress only that one level.
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $raw = getimagesizefromstring($bytes);
        } finally {
            restore_error_handler();
        }
        if (!is_array($raw)) {
            return null;
        }

        $decoded = json_decode((string) json_encode($raw), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function avResult(string $bytes, ?string $mime, bool $preferAudioDuration): ExtractedMetadata
    {
        $duration = $this->durationProbe->extract($bytes, $preferAudioDuration);
        return new ExtractedMetadata(
            width: null,
            height: null,
            durationSeconds: $duration,
            mime: $mime,
        );
    }

}
