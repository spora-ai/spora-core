<?php

declare(strict_types=1);

namespace Spora\Speech;

use Mockery;
use Spora\Services\ToolConfigService;
use Symfony\Component\HttpClient\MockHttpClient;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// Run in a child process so this replacement cannot affect other speech tests.
function file_put_contents(string $path, string $bytes): int|false
{
    global $argv, $stagedPath;
    $stagedPath = $path;

    return match ($argv[1]) {
        'failed' => false,
        'partial' => \file_put_contents($path, substr($bytes, 0, 3)),
    };
}

$http = new MockHttpClient();
$provider = new OpenAiCompatibleTranscriber($http, Mockery::mock(ToolConfigService::class));
$provider->bindSettings(['api_key' => 'sk-test']);

try {
    $provider->transcribe('complete audio payload', 'audio/webm');
} catch (SpeechToTextException $error) {
    echo json_encode([
        'exception' => $error::class,
        'message' => $error->getMessage(),
        'requests' => $http->getRequestsCount(),
        'removed' => isset($stagedPath) && !file_exists($stagedPath),
    ], JSON_THROW_ON_ERROR);
}
