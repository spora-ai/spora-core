<?php

declare(strict_types=1);

namespace Spora\Speech;

/** Optional, secret-free billing identity supplied by a speech provider. */
interface SpeechMeteringIdentityProviderInterface
{
    /** @return array{provider: string, model: string} */
    public function meteringIdentity(): array;
}
