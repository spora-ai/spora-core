<?php

declare(strict_types=1);

use Spora\Speech\SpeechToTextException;
use Symfony\Component\Process\Process;

test('an incomplete audio write aborts transcription and removes the staged file', function (string $mode): void {
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/FailedAudioWrite.php', $mode]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe([
        'exception' => SpeechToTextException::class,
        'message' => 'Failed to stage audio for upload.',
        'requests' => 0,
        'removed' => true,
    ]);
})->with(['failed', 'partial']);
