<?php

declare(strict_types=1);

namespace Spora\Services;

use Closure;
use Spora\Services\Exceptions\AgentAdmissionDeniedException;

/** Optional installation policy for admitting agents to a principal. */
final class AgentAdmissionPolicy
{
    public const CREATE = 'create';
    public const REACTIVATE = 'reactivate';
    public const TRANSFER_IN = 'transfer_in';

    /** @param (Closure(int, string, ?int): ?string)|null $authorize Return a refusal message to deny admission. */
    public function __construct(private readonly ?Closure $authorize = null) {}

    /** @throws AgentAdmissionDeniedException */
    public function authorize(int $principalId, string $operation, ?int $agentId = null): void
    {
        $reason = $this->authorize !== null ? ($this->authorize)($principalId, $operation, $agentId) : null;
        if ($reason !== null && $reason !== '') {
            throw new AgentAdmissionDeniedException($reason);
        }
    }
}
