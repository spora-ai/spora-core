<?php

declare(strict_types=1);

namespace Spora\Services\MediaArchive;

use Psr\Log\LoggerInterface;

/** Parses ffprobe format, stream, and packet timing without running a process. */
final class AudioVideoDurationParser
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function probeDuration(?string $stdout, int $exit, int $size, bool $preferAudioDuration): ?float
    {
        $duration = null;
        if ($exit !== 0 || $stdout === null || $stdout === '') {
            $this->logger->warning('MetadataExtractor: ffprobe returned no usable output', [
                'exit' => $exit,
                'size' => $size,
            ]);
        } else {
            $decoded = json_decode($stdout, true);
            if (is_array($decoded)) {
                $duration = $this->formatDuration($decoded);
                if ($preferAudioDuration) {
                    $duration = $this->audioStreamDuration($decoded) ?? $duration;
                }
            } else {
                $this->logger->warning('MetadataExtractor: ffprobe JSON parse failed', ['exit' => $exit]);
            }
        }

        return $preferAudioDuration && !$this->positiveFiniteDuration($duration) ? null : $duration;
    }

    public function packetTimelineDuration(string $packets): ?float
    {
        $first = null;
        $last = null;
        foreach (explode("\n", $packets) as $line) {
            $timeline = $this->packetTimeline($line);
            if ($timeline === null) {
                continue;
            }
            [$start, $end] = $timeline;
            $first = $first === null ? $start : min($first, $start);
            $last = $last === null ? $end : max($last, $end);
        }

        $duration = $first === null || $last === null ? null : $last - $first;
        return $this->positiveFiniteDuration($duration) ? $duration : null;
    }

    private function formatDuration(array $probe): ?float
    {
        return $this->number($probe['format']['duration'] ?? null);
    }

    private function audioStreamDuration(array $probe): ?float
    {
        foreach (($probe['streams'] ?? []) as $stream) {
            if (!is_array($stream) || ($stream['codec_type'] ?? null) !== 'audio') {
                continue;
            }
            $duration = $this->streamDuration($stream);
            if ($duration !== null) {
                return $duration;
            }
        }

        return null;
    }

    private function streamDuration(array $stream): ?float
    {
        $duration = $this->number($stream['duration'] ?? null);
        if ($this->positiveFiniteDuration($duration)) {
            return $duration;
        }

        $ticks = $this->number($stream['duration_ts'] ?? null);
        $timeBase = $stream['time_base'] ?? null;
        if ($ticks === null || !is_string($timeBase)
            || preg_match('/^(\d+)\/(\d+)$/', $timeBase, $parts) !== 1 || (int) $parts[2] <= 0) {
            return null;
        }

        $derived = $ticks * (int) $parts[1] / (int) $parts[2];
        return $this->positiveFiniteDuration($derived) ? $derived : null;
    }

    /** @return array{float, float}|null */
    private function packetTimeline(string $line): ?array
    {
        $fields = explode(',', trim($line));
        if (count($fields) < 3) {
            return null;
        }
        $pts = $this->number($fields[0]);
        $dts = $this->number($fields[1]);
        $duration = $this->number($fields[2]);
        $start = $pts ?? $dts;
        if ($start === null || $duration === null || $duration < 0) {
            return null;
        }

        return [$start, $start + $duration];
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function positiveFiniteDuration(?float $duration): bool
    {
        return $duration !== null && is_finite($duration) && $duration > 0;
    }
}
