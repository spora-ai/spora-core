<?php

declare(strict_types=1);

namespace Spora\Metering;

use Closure;
use Psr\Log\LoggerInterface;
use Spora\Drivers\DriverFactory;
use Spora\Drivers\ValueObjects\LLMRequest;
use Spora\Drivers\ValueObjects\LLMResponse;
use Spora\Metering\Exceptions\UsageLimitExceededException;
use Spora\Models\Agent;
use Spora\Models\Task;
use Throwable;

/**
 * The one place a provider is called.
 *
 * Both provider call sites come through here — the agent turn
 * ({@see \Spora\Agents\TickPhaseRunner}) and the conversation compaction
 * ({@see \Spora\Agents\ConversationCompactor}) — because the compaction
 * call discards its {@see \Spora\Drivers\ValueObjects\Usage}: a meter had
 * no other way to see those tokens.
 *
 * The order is the point: the meter is asked **before** the request
 * leaves, and the tokens are recorded **after** it returns. A hard
 * decision stops the request from being sent at all.
 */
final class LlmCallRunner
{
    private readonly MeteringGuard $guard;

    public function __construct(
        private readonly DriverFactory $driverFactory,
        UsageMeterInterface $usageMeter,
        private readonly MeteringContextFactory $contextFactory = new MeteringContextFactory(),
        ?LoggerInterface $logger = null,
    ) {
        $this->guard = new MeteringGuard($usageMeter, $logger);
    }

    /**
     * @param (Closure(): void)|null $beforeDispatch May veto a prepared turn after driver and meter setup.
     * @throws UsageLimitExceededException  The meter returned a hard decision.
     */
    public function complete(Task $task, Agent $agent, LLMRequest $request, ?Closure $beforeDispatch = null): LLMResponse
    {
        // Without a meter the request goes out exactly as it did before,
        // and the driver is not even asked for its provider and model.
        if (!$this->guard->isActive()) {
            $driver = $this->driverFactory->makeFromAgent($agent);
            $beforeDispatch?->__invoke();
            return $driver->complete($request);
        }

        [$driver, $config] = $this->driverFactory->makeFromAgentWithConfig($agent);
        $context = $this->contextFactory->forTask($task);
        $subject = new LlmSubject(
            $driver->getProviderName(),
            $driver->getModelName(),
            $config === null ? null : (int) $config->id,
            $request->contextWindow > 0 ? $request->contextWindow : (int) ($config->context_window ?? 0),
            $request->maxTokens,
        );

        $decision = $this->guard->evaluate($context, $subject);
        if ($decision !== null && $decision->isHard()) {
            throw new UsageLimitExceededException($decision);
        }

        try {
            $beforeDispatch?->__invoke();
            $response = $driver->complete($request);
        } catch (Throwable $e) {
            $this->guard->cancelReservation($context);
            throw $e;
        }

        $this->guard->recordLlmUsage($context, new LlmUsage(
            usage: $response->usage,
            provider: $subject->provider,
            model: $subject->model,
            llmConfigId: $subject->llmConfigId,
        ));

        return $response;
    }
}
