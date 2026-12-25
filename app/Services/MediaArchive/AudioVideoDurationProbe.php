<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use Psr\Log\LoggerInterface;
use Throwable;

/** Runs a bounded local ffprobe and resolves a media duration. */
final class AudioVideoDurationProbe
{
    private const DRAIN_EOF = 1;
    private const DRAIN_TIMEOUT = 2;
    private const DRAIN_PROGRESS = 3;
    private const DRAIN_OUTPUT_LIMIT = 4;
    private const FFPROBE_TIMEOUT_SECONDS = 5.0;
    private const FFPROBE_OUTPUT_LIMIT_BYTES = 8_388_608;
    private const STDERR_CHUNK_BYTES = 8_192;
    private const PROCESS_KILL_GRACE_SECONDS = 0.1;

    private ?bool $ffprobePathChecked = null;
    private ?string $ffprobePath = null;
    private readonly AudioVideoDurationParser $parser;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly bool $enabled,
    ) {
        $this->parser = new AudioVideoDurationParser($logger);
    }

    public function extract(string $bytes, bool $preferAudioDuration): ?float
    {
        $binary = $this->locateFfprobe();
        $tmp = $binary === null ? null : $this->writeTempBytes($bytes);
        if ($binary === null || $tmp === null) {
            return null;
        }

        $duration = null;
        try {
            $deadline = microtime(true) + self::FFPROBE_TIMEOUT_SECONDS;
            $duration = $this->invokeFfprobe($binary, $tmp, $bytes, $deadline, $preferAudioDuration);
            if ($duration === null && $preferAudioDuration) {
                $duration = $this->invokePacketTimeline($binary, $tmp, $deadline);
            }
        } catch (Throwable $e) {
            $this->logger->warning('MetadataExtractor: ffprobe threw', ['error' => $e->getMessage()]);
        } finally {
            @unlink($tmp);
        }

        return $duration;
    }

    private function locateFfprobe(): ?string
    {
        if (!$this->enabled) {
            return null;
        }
        if ($this->ffprobePathChecked) {
            return $this->ffprobePath;
        }

        $this->ffprobePathChecked = true;
        foreach (['ffprobe', '/usr/bin/ffprobe', '/usr/local/bin/ffprobe', '/opt/homebrew/bin/ffprobe'] as $candidate) {
            $resolved = @shell_exec(sprintf('command -v %s 2>/dev/null', escapeshellarg($candidate)));
            if (is_string($resolved) && trim($resolved) !== '' && is_executable(trim($resolved))) {
                $this->ffprobePath = trim($resolved);
                break;
            }
        }

        return $this->ffprobePath;
    }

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

    private function invokeFfprobe(string $binary, string $tmp, string $bytes, float $deadline, bool $preferAudioDuration): ?float
    {
        $handle = $this->spawnFfprobe($binary, $tmp);
        $duration = null;
        if ($handle !== null) {
            $stdout = $this->drainFfprobePipes($handle, $deadline);
            $exit = $this->waitForProcess($handle['proc'], $deadline);
            // A signaled process has no numeric exit code. Treat it as an
            // unusable probe result so audio callers can still use the packet
            // timeline fallback while the shared deadline remains.
            if ($exit !== null) {
                $duration = $this->parser->probeDuration($stdout, $exit, strlen($bytes), $preferAudioDuration);
            }
        }

        return $duration;
    }

    /** @return array{proc: resource, pipes: resource[]}|null */
    private function spawnFfprobe(string $binary, string $tmp): ?array
    {
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $command = [
            $binary, '-v', 'quiet', '-protocol_whitelist', 'file,pipe',
            '-print_format', 'json', '-show_format', '-show_streams', $tmp,
        ];
        $proc = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        fclose($pipes[0]);

        return ['proc' => $proc, 'pipes' => $pipes];
    }

    /** @param array{proc: resource, pipes: resource[]} $handle */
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
        $stdoutBuffer = '';
        $status = self::DRAIN_PROGRESS;
        try {
            while ($status === self::DRAIN_PROGRESS) {
                $status = $this->drainOnce($stdout, $stderr, $deadline, $stdoutBuffer);
            }
        } finally {
            fclose($stdout);
            fclose($stderr);
        }

        if ($status !== self::DRAIN_EOF) {
            proc_terminate($handle['proc']);
            $this->logger->warning('MetadataExtractor: ffprobe analysis was terminated', [
                'reason' => $status === self::DRAIN_OUTPUT_LIMIT ? 'output_limit' : 'timeout',
                'timeout_seconds' => self::FFPROBE_TIMEOUT_SECONDS,
                'output_limit_bytes' => self::FFPROBE_OUTPUT_LIMIT_BYTES,
            ]);
            return null;
        }

        return $stdoutBuffer;
    }

    /** Wait only until the shared analysis deadline, then force-stop the owned child. */
    private function waitForProcess($proc, float $deadline): ?int
    {
        $exitCode = null;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $exitCode = $status['exitcode'];
                proc_close($proc);
                return $exitCode >= 0 ? $exitCode : null;
            }
            usleep(1_000);
        }

        proc_terminate($proc, 9);
        $killDeadline = microtime(true) + self::PROCESS_KILL_GRACE_SECONDS;
        while (microtime(true) < $killDeadline) {
            if (!proc_get_status($proc)['running']) {
                proc_close($proc);
                return null;
            }
            usleep(1_000);
        }

        // Avoid proc_close while PHP still reports the child as running: it can block.
        return null;
    }

    /** @param resource $stdout @param resource $stderr */
    private function drainOnce($stdout, $stderr, float $deadline, string &$stdoutBuffer): int
    {
        $status = self::DRAIN_TIMEOUT;
        $remaining = $deadline - microtime(true);
        if ($remaining > 0) {
            $read = $this->collectOpenPipes($stdout, $stderr);
            if ($read === []) {
                $status = self::DRAIN_EOF;
            } elseif ($this->selectPipes($read, $remaining)) {
                $this->accumulateChunks($read, $stdout, $stdoutBuffer);
                $status = strlen($stdoutBuffer) > self::FFPROBE_OUTPUT_LIMIT_BYTES
                    ? self::DRAIN_OUTPUT_LIMIT
                    : self::DRAIN_PROGRESS;
            }
        }

        return $status;
    }

    /** @param resource $stdout @param resource $stderr @return list<resource> */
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

    /** @param list<resource> $read */
    private function selectPipes(array &$read, float $remaining): bool
    {
        $write = null;
        $except = null;
        $wholeSeconds = (int) floor($remaining);
        $ready = @stream_select($read, $write, $except, $wholeSeconds, (int) (($remaining - $wholeSeconds) * 1_000_000));

        return $ready !== false && $ready !== 0;
    }

    /** @param list<resource> $read @param resource $stdout */
    private function accumulateChunks(array $read, $stdout, string &$stdoutBuffer): void
    {
        foreach ($read as $stream) {
            $length = $stream === $stdout
                ? max(1, self::FFPROBE_OUTPUT_LIMIT_BYTES - strlen($stdoutBuffer) + 1)
                : self::STDERR_CHUNK_BYTES;
            $chunk = stream_get_contents($stream, $length);
            if ($stream === $stdout && is_string($chunk)) {
                $stdoutBuffer .= $chunk;
            }
        }
    }

    private function invokePacketTimeline(string $binary, string $tmp, float $deadline): ?float
    {
        $duration = null;
        if (microtime(true) < $deadline) {
            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $command = [
                $binary, '-v', 'quiet', '-protocol_whitelist', 'file,pipe',
                '-select_streams', 'a:0', '-show_packets',
                '-show_entries', 'packet=pts_time,dts_time,duration_time', '-of', 'csv=p=0', $tmp,
            ];
            $proc = @proc_open($command, $descriptors, $pipes);
            if (is_resource($proc)) {
                fclose($pipes[0]);
                $stdout = $this->drainFfprobePipes(['proc' => $proc, 'pipes' => $pipes], $deadline);
                $exit = $this->waitForProcess($proc, $deadline);
                if ($exit === 0 && $stdout !== null) {
                    $duration = $this->parser->packetTimelineDuration($stdout);
                }
            }
        }

        return $duration;
    }

}
