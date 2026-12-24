<?php

declare(strict_types=1);

namespace Spora\Metering;

use Closure;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The only path the core uses to reach a {@see UsageMeterInterface}.
 *
 * Meter exceptions are logged at ERROR. Agent runs continue when the meter
 * throws and stop when it returns a hard decision. Speech meters opt into
 * stricter checkpoints so a transcript can only be released after settlement.
 */
final class MeteringGuard
{
    public function __construct(
        private readonly UsageMeterInterface $meter,
        private readonly ?LoggerInterface $logger = null,
    ) {}

    /**
     * Whether a meter is installed at all.
     *
     * The core binds {@see NullUsageMeter} when no plugin provides one, and
     * a caller that would have to load a task row to build a
     * {@see MeteringContext} asks this first — so an install without a
     * metering plugin pays no query for the seam.
     */
    public function isActive(): bool
    {
        return !$this->meter instanceof NullUsageMeter;
    }

    /** Speech is opt-in only when a meter supports both charge checkpoints. */
    public function supportsSpeech(): bool
    {
        return is_callable([$this->meter, 'evaluateSpeech']) && is_callable([$this->meter, 'settleSpeech']);
    }

    public function evaluate(MeteringContext $context, MeteringSubject $subject): ?UsageDecision
    {
        try {
            return $this->meter->evaluate($context, $subject);
        } catch (Throwable $e) {
            $this->logFailure('evaluate', $context, $subject->kind(), $e);
            return null;
        }
    }

    /** Optional speech-specific preflight supported by newer meters. */
    public function evaluateSpeech(MeteringContext $context, SpeechSubject $subject): ?UsageDecision
    {
        $method = [$this->meter, 'evaluateSpeech'];
        if (!is_callable($method)) {
            return null;
        }
        try {
            return $method($context, $subject);
        } catch (Throwable $e) {
            $this->logFailure('evaluateSpeech', $context, MeteringSubject::KIND_SPEECH, $e);
            return new UsageDecision('Speech usage check failed.', scope: 'speech:admission');
        }
    }

    /** Let a newer meter atomically settle usage and persist the transcript. */
    public function settleSpeech(MeteringContext $context, SpeechSubject $subject, Closure $persistTranscript): ?UsageDecision
    {
        $method = [$this->meter, 'settleSpeech'];
        if (is_callable($method)) {
            try {
                return $method($context, $subject, $persistTranscript);
            } catch (Throwable $e) {
                $this->logFailure('settleSpeech', $context, MeteringSubject::KIND_SPEECH, $e);
                return new UsageDecision('Speech usage settlement failed.', scope: 'speech:settlement');
            }
        }
        $persistTranscript();
        return null;
    }

    /**
     * A meter may optionally implement cancelReservation(MeteringContext)
     * to release a hold after a provider failure. Older meters need no change.
     */
    public function cancelReservation(MeteringContext $context): void
    {
        $cancel = [$this->meter, 'cancelReservation'];
        if (!is_callable($cancel)) {
            return;
        }

        try {
            $cancel($context);
        } catch (Throwable $e) {
            $this->logFailure('cancelReservation', $context, MeteringSubject::KIND_LLM, $e);
        }
    }

    public function recordLlmUsage(MeteringContext $context, LlmUsage $usage): void
    {
        try {
            $this->meter->recordLlmUsage($context, $usage);
        } catch (Throwable $e) {
            $this->logFailure('recordLlmUsage', $context, MeteringSubject::KIND_LLM, $e);
        }
    }

    public function recordToolUsage(MeteringContext $context, ToolUsage $usage): void
    {
        try {
            $this->meter->recordToolUsage($context, $usage);
        } catch (Throwable $e) {
            $this->logFailure('recordToolUsage', $context, MeteringSubject::KIND_TOOL, $e);
        }
    }

    private function logFailure(string $operation, MeteringContext $context, string $kind, Throwable $e): void
    {
        try {
            $this->logger?->error('Usage meter failed', [
                'operation'       => $operation,
                'kind'            => $kind,
                'task_id'         => $context->taskId,
                'agent_id'        => $context->agentId,
                'principal_id'    => $context->principalId,
                'exception_class' => get_class($e),
                'message'         => $e->getMessage(),
            ]);
        } catch (Throwable) {
            // Logging must not turn a meter failure into a run failure.
        }
    }
}
