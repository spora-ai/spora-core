<?php

declare(strict_types=1);

namespace Spora\Drivers\ValueObjects;

final readonly class LLMRequest
{
    /**
     * @param list<array{
     *     role: string,
     *     content: string|list<ContentBlock>|list<array<string, mixed>>|null,
     *     tool_calls?: array,
     *     tool_call_id?: string,
     *     name?: string
     * }> $messages
     * @param list<array{type: "function", function: array{name: string, description: string, parameters: array}}> $tools
     */
    public function __construct(
        /** System prompt derived from the active Recipe. */
        public string $systemPrompt,

        /**
         * Full conversation history. Each message's `content` is either
         * a plain string (the historical contract), a list of
         * {@see ContentBlock} for multi-modal messages (text + image),
         * or the serialized block arrays stored history replays
         * (MessageHistoryBuilder). Drivers translate block lists to
         * their provider's wire shape
         * (OpenAI `image_url`, Anthropic `image` + `source`).
         */
        public array $messages,

        /**
         * Tool definitions in OpenAI function-calling format.
         * @var list<array{type: "function", function: array{name: string, description: string, parameters: array}}>
         */
        public array $tools,

        /** Context window size (total tokens model can handle). Used for message truncation. 0 = no limit. */
        public int $contextWindow = 0,
        public int   $maxTokens   = 4096,
        public float $temperature = 0.7,

        /**
         * The canonical reasoning-effort level ({@see \Spora\Drivers\EffortLevel}),
         * never the provider's own spelling. `null` means the model
         * default: the driver sends no effort parameter at all.
         */
        public ?string $effort = null,
    ) {}
}
