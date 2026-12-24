<?php

declare(strict_types=1);

namespace Spora\Metering;

/** Meterable identity and audio size for a speech request. */
final readonly class SpeechSubject implements MeteringSubject
{
    public function __construct(
        public string $provider,
        public string $model,
        public string $mediaId,
        public ?float $durationMs,
        public ?bool $installationPaid,
        public ?string $language = null,
    ) {}

    public function kind(): string
    {
        return 'speech';
    }
}
