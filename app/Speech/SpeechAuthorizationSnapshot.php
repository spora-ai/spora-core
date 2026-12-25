<?php

declare(strict_types=1);

namespace Spora\Speech;

/** Identity captured when an API key was authorized for one agent. */
final readonly class SpeechAuthorizationSnapshot
{
    public function __construct(
        public int $agentId,
        public int $principalId,
        public int $ownerUserId,
    ) {}
}
