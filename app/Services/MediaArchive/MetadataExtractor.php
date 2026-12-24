<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use Psr\Log\LoggerInterface;
use Throwable;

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
    /** Return code from {@see drainOnce()} — both pipes hit EOF. */
    private const DRAIN_EOF = 1;

    /** Return code from {@see drainOnce()} — deadline reached or stream_select timed out. */
    private const DRAIN_TIMEOUT = 2;

    /** Return code from {@see drainOnce()} — partial read; loop again. */
    private const DRAIN_PROGRESS = 3;
    private const DRAIN_OUTPUT_LIMIT = 4;

    /**
     * Hard ceiling on how long we wait for ffprobe's stdout/stderr to
     * drain. Anything longer usually means the input is corrupt or ffprobe
     * is stuck on I/O — we'd rather return null duration than hang a
     * request worker.
     */
    private const FFPROBE_TIMEOUT_SECONDS = 5.0;
    private const FFPROBE_OUTPUT_LIMIT_BYTES = 8_388_608;

    /** Path probe cache — kept on the instance to avoid repeated stat()s. */
    private ?bool $ffprobePathChecked = null;
    private ?string $ffprobePath = null;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly bool $ffprobeEnabled = false,
    ) {}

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
        $duration = $this->runFfprobe($bytes, $preferAudioDuration);
        return new ExtractedMetadata(
            width: null,
            height: null,
            durationSeconds: $duration,
            mime: $mime,
        );
    }

    private function runFfprobe(string $bytes, bool $preferAudioDuration): ?float
    {
        $binary = $this->locateFfprobe();
        $tmp = $binary === null ? null : $this->writeTempBytes($bytes);
        if ($binary === null || $tmp === null) {
            return null;
        }
        try {
            $deadline = microtime(true) + self::FFPROBE_TIMEOUT_SECONDS;
            $duration = $this->invokeFfprobe($binary, $tmp, $bytes, $deadline, $preferAudioDuration);
            if ($this->isPositiveFiniteDuration($duration)) {
                return $duration;
            }
            return $preferAudioDuration ? $this->invokePacketTimeline($binary, $tmp, $deadline) : null;
        } catch (Throwable $e) {
            $this->logger->warning('MetadataExtractor: ffprobe threw', [
                'error' => $e->getMessage(),
            ]);
            return null;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Resolve the ffprobe binary to invoke. Returns null when the
     * operator hasn't enabled ffprobe, or when no binary is on PATH.
     */
    private function locateFfprobe(): ?string
    {
        if (!$this->ffprobeEnabled) {
            return null;
        }

        return $this->findFfprobe();
    }

    /**
     * Write the bytes to a temp file rather than `-` pipe so the arg-vector
     * stays free of `pipe:` redirection tokens that some shell interpreters
     * handle differently. Returns the temp file path or null on failure.
     */
    private function writeTempBytes(string $bytes): ?string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'spora-ffprobe-');
        if ($tmp === false) {
            return null;
        }
        if (file_put_contents($tmp, $bytes) === false) {
            @unlink($tmp);
            return null;
        }

        return $tmp;
    }

    /**
     * Spawn ffprobe and decode its JSON output. Returns the duration in
     * seconds, or null on any failure (logged, never thrown).
     */
    private function invokeFfprobe(string $binary, string $tmp, string $bytes, float $deadline, bool $preferAudioDuration): ?float
    {
        $handle = $this->spawnFfprobe($binary, $tmp);
        if ($handle === null) {
            return null;
        }
        $stdout = $this->drainFfprobePipes($handle, $deadline);
        $exit = proc_close($handle['proc']);

        return $this->extractDuration($stdout, $exit, strlen($bytes), $preferAudioDuration);
    }

    /**
     * Parse ffprobe's stdout into a duration, logging and returning
     * null on any failure.
     */
    private function extractDuration(?string $stdout, int $exit, int $size, bool $preferAudioDuration = true): ?float
    {
        if ($exit !== 0 || $stdout === null || $stdout === '') {
            $this->logger->warning('MetadataExtractor: ffprobe returned no usable output', [
                'exit' => $exit,
                'size' => $size,
            ]);
            return null;
        }

        $decoded = json_decode($stdout, true);
        if (!is_array($decoded)) {
            $this->logger->warning('MetadataExtractor: ffprobe JSON parse failed', [
                'exit' => $exit,
            ]);
            return null;
        }

        $formatDuration = $this->parseDuration($decoded['format']['duration'] ?? null);
        if (!$preferAudioDuration) {
            return $this->isPositiveFiniteDuration($formatDuration) ? $formatDuration : null;
        }
        foreach (($decoded['streams'] ?? []) as $stream) {
            if (!is_array($stream) || ($stream['codec_type'] ?? null) !== 'audio') {
                continue;
            }
            $streamDuration = $this->parseDuration($stream['duration'] ?? null);
            if ($this->isPositiveFiniteDuration($streamDuration)) {
                return $streamDuration;
            }
            $ticks = $this->parseDuration($stream['duration_ts'] ?? null);
            $timeBase = $stream['time_base'] ?? null;
            if ($ticks !== null && is_string($timeBase)
                && preg_match('/^(\d+)\/(\d+)$/', $timeBase, $parts) === 1
                && (int) $parts[2] > 0) {
                $derived = $ticks * (int) $parts[1] / (int) $parts[2];
                if ($this->isPositiveFiniteDuration($derived)) {
                    return $derived;
                }
            }
        }
        return $this->isPositiveFiniteDuration($formatDuration) ? $formatDuration : null;
    }

    /** Derive audio duration from the first audio stream's packet timeline. */
    private function invokePacketTimeline(string $binary, string $tmp, float $deadline): ?float
    {
        if (microtime(true) >= $deadline) {
            return null;
        }
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $command = [
            $binary, '-v', 'quiet', '-protocol_whitelist', 'file,pipe',
            '-select_streams', 'a:0', '-show_packets',
            '-show_entries', 'packet=pts_time,dts_time,duration_time',
            '-of', 'csv=p=0', $tmp,
        ];
        $proc = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        fclose($pipes[0]);
        $handle = ['proc' => $proc, 'pipes' => $pipes];
        $stdout = $this->drainFfprobePipes($handle, $deadline);
        $exit = proc_close($proc);
        if ($exit !== 0 || $stdout === null) {
            return null;
        }
        return $this->packetTimelineDuration($stdout);
    }

    private function packetTimelineDuration(string $packets): ?float
    {
        $first = null;
        $last = null;
        foreach (explode("\n", $packets) as $line) {
            $fields = explode(',', trim($line));
            if (count($fields) < 3) {
                continue;
            }
            $pts = $this->parseDuration($fields[0]);
            $dts = $this->parseDuration($fields[1]);
            $packetDuration = $this->parseDuration($fields[2]);
            $start = $pts ?? $dts;
            if ($start === null || $packetDuration === null || $packetDuration < 0) {
                continue;
            }
            $first = $first === null ? $start : min($first, $start);
            $last = $last === null ? $start + $packetDuration : max($last, $start + $packetDuration);
        }
        $duration = $first === null || $last === null ? null : $last - $first;
        return $this->isPositiveFiniteDuration($duration) ? $duration : null;
    }

    private function isPositiveFiniteDuration(?float $duration): bool
    {
        return $duration !== null && is_finite($duration) && $duration > 0;
    }

    /**
     * Open the ffprobe process and return the handle along with its
     * open pipes. The caller is responsible for closing the pipes and
     * the process; this helper only does the `proc_open` dance and the
     * immediate stdin close.
     *
     * @return array{proc: resource, pipes: resource[]}|null
     */
    private function spawnFfprobe(string $binary, string $tmp): ?array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $cmd = [
            $binary,
            '-v', 'quiet',
            '-protocol_whitelist', 'file,pipe',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            $tmp,
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        // Close stdin immediately — ffprobe reads from $tmp directly.
        fclose($pipes[0]);

        return ['proc' => $proc, 'pipes' => $pipes];
    }

    /**
     * Drain stdout/stderr from the open ffprobe pipes with a hard
     * deadline. Returns the accumulated stdout (or null when no pipes
     * were attached or the deadline was hit). Stderr is drained and
     * discarded — the JSON output on stdout is the source of truth.
     *
     * Pipes are switched to non-blocking for the duration of the drain;
     * `stream_select()` is used with a remaining-budget timeout, and the
     * ffprobe process is `proc_terminate()`d if we hit the deadline.
     *
     * @param array{proc: resource, pipes: resource[]} $handle
     */
    private function drainFfprobePipes(array $handle, float $deadline): ?string
    {
        $pipes = $handle['pipes'];
        $stdout = $pipes[1] ?? null;
        $stderr = $pipes[2] ?? null;
        if (!is_resource($stdout) || !is_resource($stderr)) {
            return null;
        }

        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);

        $stdoutBuf = '';
        $terminated = self::DRAIN_PROGRESS;
        try {
            while ($terminated === self::DRAIN_PROGRESS) {
                $terminated = $this->drainOnce($stdout, $stderr, $deadline, $stdoutBuf);
            }
        } finally {
            fclose($stdout);
            fclose($stderr);
        }

        if ($terminated !== self::DRAIN_EOF) {
            proc_terminate($handle['proc']);
            $this->logger->warning('MetadataExtractor: ffprobe analysis was terminated', [
                'reason' => $terminated === self::DRAIN_OUTPUT_LIMIT ? 'output_limit' : 'timeout',
                'timeout_seconds' => self::FFPROBE_TIMEOUT_SECONDS,
                'output_limit_bytes' => self::FFPROBE_OUTPUT_LIMIT_BYTES,
            ]);
            return null;
        }

        return $stdoutBuf;
    }

    /**
     * One pass of the ffprobe drain loop. Returns {@see self::DRAIN_EOF}
     * when both pipes have hit EOF, {@see self::DRAIN_TIMEOUT} when the
     * deadline was reached or `stream_select()` reported a timeout, and
     * {@see self::DRAIN_PROGRESS} otherwise (caller should loop again).
     *
     * Stdout chunks are appended to `$stdoutBuf`; stderr is drained and
     * discarded so its pipe buffer doesn't fill and block ffprobe.
     *
     * @param resource $stdout
     * @param resource $stderr
     */
    private function drainOnce($stdout, $stderr, float $deadline, string &$stdoutBuf): int
    {
        // Single return at the end; status defaults to DRAIN_TIMEOUT
        // and is narrowed when we confirm EOF or a successful read.
        $status = self::DRAIN_TIMEOUT;

        $remaining = $deadline - microtime(true);
        if ($remaining > 0) {
            $read = $this->collectOpenPipes($stdout, $stderr);
            if ($read === []) {
                $status = self::DRAIN_EOF;
            } elseif ($this->selectPipes($read, $remaining)) {
                $this->accumulateChunks($read, $stdout, $stdoutBuf);
                $status = strlen($stdoutBuf) > self::FFPROBE_OUTPUT_LIMIT_BYTES
                    ? self::DRAIN_OUTPUT_LIMIT
                    : self::DRAIN_PROGRESS;
            }
        }

        return $status;
    }

    /**
     * Build the list of pipe handles that haven't hit EOF yet, so the
     * caller only hands live reads to `stream_select()`.
     *
     * @param resource $stdout
     * @param resource $stderr
     *
     * @return list<resource>
     */
    private function collectOpenPipes($stdout, $stderr): array
    {
        $read = [];
        if (!feof($stdout)) {
            $read[] = $stdout;
        }
        if (!feof($stderr)) {
            $read[] = $stderr;
        }

        return $read;
    }

    /**
     * Wait up to `$remaining` seconds for any handle in `$read` to
     * become readable. Returns true if at least one stream is ready,
     * false on timeout or `stream_select()` failure (both treated as
     * "no progress" by the caller).
     *
     * @param list<resource> $read
     */
    private function selectPipes(array &$read, float $remaining): bool
    {
        $write = null;
        $except = null;
        $ready = @stream_select(
            $read,
            $write,
            $except,
            (int) floor($remaining),
            (int) (($remaining - floor($remaining)) * 1_000_000),
        );

        return $ready !== false && $ready !== 0;
    }

    /**
     * Drain the ready pipe handles into `$stdoutBuf`. Stderr is read
     * and discarded so its buffer doesn't fill and block ffprobe.
     *
     * @param list<resource> $read
     * @param resource       $stdout
     */
    private function accumulateChunks(array $read, $stdout, string &$stdoutBuf): void
    {
        foreach ($read as $stream) {
            $chunk = stream_get_contents($stream);
            if ($stream === $stdout && is_string($chunk)) {
                $stdoutBuf .= $chunk;
            }
        }
    }

    /**
     * Coerce ffprobe's `format.duration` value (string for the JSON
     * `format=duration` field, sometimes a number for `format=json`+`json`
     * edge cases) into a float. Returns null for missing / non-numeric
     * inputs.
     */
    private function parseDuration(mixed $raw): ?float
    {
        if (is_numeric($raw)) {
            return (float) $raw;
        }
        if (is_string($raw) && is_numeric($raw)) {
            return (float) $raw;
        }

        return null;
    }

    private function findFfprobe(): ?string
    {
        if ($this->ffprobePathChecked) {
            return $this->ffprobePath;
        }
        $this->ffprobePathChecked = true;

        $candidates = ['ffprobe', '/usr/bin/ffprobe', '/usr/local/bin/ffprobe', '/opt/homebrew/bin/ffprobe'];
        foreach ($candidates as $candidate) {
            $resolved = @shell_exec(sprintf('command -v %s 2>/dev/null', escapeshellarg($candidate)));
            if (is_string($resolved) && trim($resolved) !== '') {
                $path = trim($resolved);
                if (is_executable($path)) {
                    $this->ffprobePath = $path;
                    return $path;
                }
            }
        }
        return null;
    }
}
