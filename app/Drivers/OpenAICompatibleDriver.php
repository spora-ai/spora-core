<?php

declare(strict_types=1);

namespace Spora\Drivers;

use Psr\Log\LoggerInterface;
use Spora\Drivers\Exceptions\LLMProviderException;
use Spora\Drivers\Exceptions\LLMRateLimitException;
use Spora\Drivers\Exceptions\LLMRetryableException;
use Spora\Drivers\OpenAI\ChatCompletionsContent;
use Spora\Drivers\OpenAI\ChatCompletionsReasoning;
use Spora\Drivers\Utilities\LLMContentParser;
use Spora\Drivers\Utilities\ThinkingTagExtractor;
use Spora\Drivers\ValueObjects\ContentBlock;
use Spora\Drivers\ValueObjects\LLMRequest;
use Spora\Drivers\ValueObjects\LLMResponse;
use Spora\Drivers\ValueObjects\ToolCall;
use Spora\Drivers\ValueObjects\Usage;
use Spora\Tools\Attributes\ToolSetting;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[ToolSetting(key: 'api_key', label: 'API Key', type: 'password', description: 'API key for the OpenAI-compatible endpoint. Leave empty for local models.', required: false, )]
#[ToolSetting(key: 'base_url', label: 'Base URL', type: 'text', description: 'Base URL of the API endpoint (e.g. https://api.openai.com/v1).', required: false, default: 'https://api.openai.com/v1')]
#[ToolSetting(key: 'model', label: 'Model', type: 'text', description: 'Model identifier (e.g. gpt-4o, gpt-4-turbo, o1-preview).', required: false, default: 'gpt-4o')]
#[ToolSetting(key: 'temperature', label: 'Temperature', type: 'text', description: 'Sampling temperature (0.0–2.0). Lower is more deterministic.', required: false, default: '0.7', validation: '/^[0-2](\.[0-9]+)?$/')]
#[ToolSetting(key: 'effort', label: 'Effort', type: 'text', default: '', description: "Default reasoning effort. Empty = the model default. On GPT-5.4 and later, Chat Completions only accepts 'None' when the agent uses tools — use the OpenAI Responses driver for reasoning with tools. A level this endpoint does not offer is refused.")]
#[ToolSetting(key: 'effort_levels', label: 'Effort levels', type: 'text', default: '', description: 'Comma-separated list of the reasoning-effort levels this endpoint accepts, e.g. low, medium, high. Empty = the driver\'s own set. A level the endpoint does not take is refused.')]
#[ToolSetting(key: 'supports_effort', label: 'Supports reasoning effort', type: 'toggle', default: true, defaultAppliesWhenAbsent: true, description: 'Turn this off for an endpoint with no reasoning-effort parameter at all — the agent then has no effort picker and any effort sent is refused.')]
#[ToolSetting(key: 'timeout', label: 'Timeout (seconds)', type: 'text', description: 'HTTP timeout per request. Increase for slow models (e.g. local Ollama).', required: false, default: '300')]
final class OpenAICompatibleDriver extends AbstractCompatibleDriver implements DriverOptionsAwareInterface
{
    private const PROVIDER_KEY = 'openai_compatible';

    private readonly ChatCompletionsReasoning $reasoning;

    public function __construct(
        string              $apiKey,
        string              $model,
        string              $baseUrl,
        HttpClientInterface $httpClient,
        ?LoggerInterface    $logger = null,
        ?int                $timeout = null,
        ?OpenAIDriverOptions $options = null,
    ) {
        parent::__construct(
            $apiKey,
            $model,
            $baseUrl,
            $httpClient,
            $logger,
            $timeout,
            $options?->supportsImageInput,
            $options !== null ? $options->configuredEffortLevels : [],
            $options?->supportsEffort,
            maxEncodedImageBytes: RequestLimits::OPENAI_MAX_IMAGE_BYTES,
            maxRequestBytes: RequestLimits::OPENAI_MAX_REQUEST_BYTES,
            maxImagesPerRequest: RequestLimits::OPENAI_MAX_IMAGES,
        );

        $this->reasoning = new ChatCompletionsReasoning($model);
    }

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $settings
     */
    public static function makeFromSettings(array $args, array $settings): LLMDriverInterface
    {
        /** @var HttpClientInterface $httpClient */
        $httpClient = $args['httpClient'];

        $logger = $args['logger'] ?? null;
        $supportsImageInput = $args['supportsImageInput'] ?? null;
        $effortLevels = $args['effortLevels'] ?? [];

        return new self(
            apiKey: (string) ($args['apiKey'] ?? ''),
            model: (string) ($args['model'] ?? ''),
            baseUrl: (string) ($args['baseUrl'] ?? ''),
            httpClient: $httpClient,
            logger: $logger instanceof LoggerInterface ? $logger : null,
            timeout: isset($args['timeout']) ? (int) $args['timeout'] : null,
            options: new OpenAIDriverOptions(
                supportsImageInput: is_bool($supportsImageInput) ? $supportsImageInput : null,
                configuredEffortLevels: is_array($effortLevels) ? array_values($effortLevels) : [],
                supportsEffort: isset($args['supportsEffort']) && is_bool($args['supportsEffort'])
                    ? $args['supportsEffort']
                    : null,
            ),
        );
    }

    public function getProviderName(): string
    {
        return static::getName();
    }

    /**
     * The vision-capable OpenAI families, asked of the one place a model
     * name is interpreted.
     */
    protected function modelBasedSupportsImageInput(): bool
    {
        return ModelFamily::openAISupportsImageInput($this->model);
    }

    /**
     * Chat Completions spells every level the way the canonical scale
     * does, so the mapping is the identity — but it is written out so
     * that a level this driver cannot express is visibly absent.
     *
     * @return array<string, string>
     */
    protected function defaultEffortLevels(): array
    {
        return [
            EffortLevel::None->value    => EffortLevel::None->value,
            EffortLevel::Minimal->value => EffortLevel::Minimal->value,
            EffortLevel::Low->value     => EffortLevel::Low->value,
            EffortLevel::Medium->value  => EffortLevel::Medium->value,
            EffortLevel::High->value    => EffortLevel::High->value,
            EffortLevel::XHigh->value   => EffortLevel::XHigh->value,
            EffortLevel::Max->value     => EffortLevel::Max->value,
        ];
    }

    public function complete(LLMRequest $request): LLMResponse
    {
        $messages = $this->buildMessages($request);
        $body = $this->buildRequestBody($request, $messages);
        $url = rtrim($this->baseUrl, '/') . '/chat/completions';
        $this->logger?->debug('LLM Request (OpenAI)', ['url' => $url, 'payload' => $body]);

        $response = $this->httpClient->request('POST', $url, [
            'headers' => $this->buildHeaders(),
            'json' => $body,
            'timeout' => $this->timeout ?? 300,
        ]);

        $this->throwIfError($response);
        /** @var array<string, mixed> $data */
        $data = $response->toArray();
        $this->logger?->debug('LLM Response (OpenAI)', ['status' => $response->getStatusCode(), 'data' => $data]);
        return $this->parseResponse($data);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildMessages(LLMRequest $request): array
    {
        return array_merge(
            [['role' => $this->reasoning->systemRole(), 'content' => $request->systemPrompt]],
            array_map(
                static function (array $msg): array {
                    $content = $msg['content'] ?? null;
                    if ($content === null || is_string($content)) {
                        return $msg;
                    }
                    $msg['content'] = ChatCompletionsContent::normalize($content);
                    return $msg;
                },
                $request->messages,
            ),
        );
    }

    /**
     * @param list<array<string, mixed>> $messages
     * @return array<string, mixed>
     */
    private function buildRequestBody(LLMRequest $request, array $messages): array
    {
        $body = array_merge(
            [
                'model'    => $this->model,
                'messages' => $messages,
            ],
            $this->reasoning->tokenParameters($request),
        );

        if ($request->tools !== []) {
            $body['tools'] = $request->tools;
            $body['tool_choice'] = 'auto';
        }

        $effort = $this->effortSupported()
            ? $this->reasoning->effort($request, $this->effortLevels())
            : null;
        if ($effort !== null) {
            $body['reasoning_effort'] = $effort;
        }

        return $body;
    }

    /**
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($this->apiKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->apiKey;
        }
        return $headers;
    }

    /**
     * @param \Symfony\Contracts\HttpClient\ResponseInterface $response
     */
    private function throwIfError($response): void
    {
        $statusCode = $response->getStatusCode();
        if ($statusCode === 429) {
            throw new LLMRateLimitException('OpenAI rate limit exceeded (HTTP 429).');
        }
        if ($statusCode >= 500) {
            $body = $response->getContent(throw: false);
            throw new LLMRetryableException("OpenAI API error {$statusCode}: {$body}");
        }
        if ($statusCode >= 400) {
            $body = $response->getContent(throw: false);
            throw new LLMProviderException("OpenAI API error {$statusCode}: {$body}");
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function parseResponse(array $data): LLMResponse
    {
        $choice = $data['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $resolved = $this->resolveMessageBlocks($message);
        $parsedContent = LLMContentParser::parse($resolved['blocks']);

        $finishReason = is_string($choice['finish_reason'] ?? null) ? $choice['finish_reason'] : null;
        if ($finishReason === 'tool_calls') {
            return $this->buildToolCallsResponse($data, $message, $parsedContent);
        }

        $usage = $this->buildUsage(is_array($data['usage'] ?? null) ? $data['usage'] : null);
        $parsedContent = $this->promoteOrphanedReasoning($parsedContent, $finishReason, $usage, $resolved['promotable']);
        return $this->buildTextResponse($data, $parsedContent, $usage);
    }

    /**
     * Convert an OpenAI assistant message into the ordered list of
     * provider blocks the {@see LLMContentParser} dispatcher can
     * normalise. Reasoning is sourced from `message.reasoning_content`
     * (OpenAI o-series, DeepSeek, MiniMax-M3) → `message.reasoning` →
     * inline reasoning tags inside `message.content`; both can be
     * present and are concatenated with a blank line.
     *
     * The emitted `ContentBlock::thinking` carries an empty `signature`
     * — OpenAI-compatible hosts don't sign chain-of-thought. The
     * Anthropic outbound path drops unsigned thinking blocks instead
     * of forwarding them, so a mid-task driver switch cannot break
     * Anthropic chain continuity.
     *
     * Text the split produced is flagged `alreadySplit` so the parser
     * does not extract it a second time. `promotable` is false when the
     * structured field held incomplete tagged reasoning, which must
     * stay reasoning even on an empty-content turn.
     *
     * @param  array<string, mixed> $message
     * @return array{blocks: list<array<string, mixed>>, promotable: bool}
     */
    private function resolveMessageBlocks(array $message): array
    {
        $structured = $this->extractStructuredReasoning($message);

        $rawContent = $message['content'] ?? null;
        $cleanedText = '';
        $inlineReasoning = '';
        $arrayReasoningParts = [];
        $arrayBlocks = [];
        if (is_string($rawContent)) {
            $split = ThinkingTagExtractor::split($rawContent, $this->logger);
            $cleanedText = $split['text'];
            $inlineReasoning = $split['reasoning'];
        } elseif (is_array($rawContent)) {
            // Text parts are split here so inline reasoning surfaces as a
            // thinking block instead of being stripped and discarded by
            // TextBlockParser; non-text parts pass through untouched.
            foreach ($rawContent as $part) {
                if (!is_array($part)) {
                    continue;
                }
                if (($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null)) {
                    $split = ThinkingTagExtractor::split($part['text'], $this->logger);
                    if ($split['reasoning'] !== '') {
                        $arrayReasoningParts[] = $split['reasoning'];
                    }
                    $part['text'] = $split['text'];
                    $part['alreadySplit'] = true;
                }
                $arrayBlocks[] = $part;
            }
        }

        // The text side of the structured field (the tail after a closing
        // reasoning marker inside reasoning_content) is answer text — keep
        // it visible rather than discarding it inside the thinking block.
        if ($structured['text'] !== '') {
            $cleanedText = $cleanedText === ''
                ? $structured['text']
                : $cleanedText . "\n\n" . $structured['text'];
        }

        $reasoningParts = array_filter(
            [$structured['reasoning'], $inlineReasoning, ...$arrayReasoningParts],
            static fn(string $part): bool => $part !== '',
        );
        $totalReasoning = implode("\n\n", $reasoningParts);

        $blocks = [];
        if ($totalReasoning !== '') {
            $blocks[] = ['type' => 'thinking', 'thinking' => $totalReasoning, 'signature' => ''];
        }
        if ($cleanedText !== '') {
            $blocks[] = ['type' => 'text', 'text' => $cleanedText, 'alreadySplit' => true];
        }
        foreach ($arrayBlocks as $part) {
            $blocks[] = $part;
        }

        return ['blocks' => $blocks, 'promotable' => $structured['promotable']];
    }

    /**
     * First non-empty `reasoning_content` / `reasoning` value on the
     * message (structured field wins), split so a closing reasoning
     * marker left inside the field keeps its tail as text. Empty string
     * is treated as "absent" so a `reasoning_content: ""` payload
     * doesn't surface an empty reasoning block.
     *
     * @param  array<string, mixed> $message
     * @return array{text: string, reasoning: string, promotable: bool}
     */
    private function extractStructuredReasoning(array $message): array
    {
        foreach (['reasoning_content', 'reasoning'] as $key) {
            $value = $message[$key] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $trimmed = trim($value);
            if ($trimmed === '') {
                continue;
            }
            $split = ThinkingTagExtractor::split($trimmed, $this->logger);
            // split() reports no reasoning both for untagged text (whose
            // whole value is reasoning) and for tagged shapes whose tail
            // is answer text. An unclosed/mismatched tag leaves the marker
            // in the split text; the fallback below splits it explicitly.
            if ($split['reasoning'] === '' && $this->containsReasoningTag($split['text'])) {
                return $this->splitUnclosedOrMismatchedReasoning($split['text']);
            }
            if ($split['reasoning'] === '' && !$this->containsReasoningTag($trimmed)) {
                return ['text' => '', 'reasoning' => $trimmed, 'promotable' => true];
            }
            // A balanced pair upstream leaves any trailing unclosed
            // opening in the split text. Segment from that opening so
            // its region merges into reasoning instead of leaking as
            // visible text; closing-only residual stays verbatim.
            $openPattern = '/<\s*(?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought)\b[^>]*>/i';
            if (preg_match($openPattern, $split['text'], $openMatch, PREG_OFFSET_CAPTURE) === 1) {
                $openOffset = (int) $openMatch[0][1];
                $prefix = trim(substr($split['text'], 0, $openOffset));
                $residual = $this->splitUnclosedOrMismatchedReasoning(substr($split['text'], $openOffset));

                return [
                    'text' => implode("\n\n", array_filter(
                        [$prefix, $residual['text']],
                        static fn(string $part): bool => $part !== '',
                    )),
                    'reasoning' => implode("\n\n", array_filter(
                        [$split['reasoning'], $residual['reasoning']],
                        static fn(string $part): bool => $part !== '',
                    )),
                    'promotable' => $residual['promotable'],
                ];
            }
            return ['text' => $split['text'], 'reasoning' => $split['reasoning'], 'promotable' => true];
        }
        return ['text' => '', 'reasoning' => '', 'promotable' => true];
    }

    private function containsReasoningTag(string $value): bool
    {
        return preg_match('/<\s*\/?\s*(?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought)\b[^>]*>/i', $value) === 1;
    }

    /**
     * Fallback for an unclosed or mismatched tag pair that
     * {@see ThinkingTagExtractor::split()} left in the text. Text before
     * the first marker stays text, mirroring split(). With a closing
     * marker present the tail after the last close is text too — a
     * mismatched close still ends the tagged region; without one the
     * remainder is reasoning with markers stripped. A further opening
     * marker in the tail starts a trailing unclosed region: text before
     * it stays text, the rest is reasoning.
     *
     * An unclosed region makes the result non-promotable — the provider
     * marked the text as reasoning by leaving its tag open.
     *
     * @return array{text: string, reasoning: string, promotable: bool}
     */
    private function splitUnclosedOrMismatchedReasoning(string $value): array
    {
        $markerPattern = '/<\s*\/?\s*(?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought)\b[^>]*>/i';
        $closePattern = '/<\s*\/\s*(?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought)\s*>/i';
        $openPattern = '/<\s*(?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought)\b[^>]*>/i';

        if (preg_match($markerPattern, $value, $first, PREG_OFFSET_CAPTURE) !== 1) {
            return ['text' => '', 'reasoning' => trim($value), 'promotable' => true];
        }

        $firstOffset = (int) $first[0][1];
        $prefix = trim(substr($value, 0, $firstOffset));
        $remainder = substr($value, $firstOffset);

        $closeCount = preg_match_all($closePattern, $remainder, $closes, PREG_OFFSET_CAPTURE);
        if ($closeCount === false || $closeCount === 0) {
            $reasoning = trim($this->stripReasoningMarkers($remainder));

            return [
                'text' => $prefix,
                'reasoning' => $reasoning,
                'promotable' => $reasoning === '',
            ];
        }

        $closeTag = (string) $closes[0][$closeCount - 1][0];
        $closeOffset = (int) $closes[0][$closeCount - 1][1];
        $tail = trim(substr($remainder, $closeOffset + strlen($closeTag)));
        $headReasoning = trim($this->stripReasoningMarkers(substr($remainder, 0, $closeOffset)));

        $textParts = [$prefix];
        $reasoningParts = [$headReasoning];
        $incomplete = false;
        if (preg_match($openPattern, $tail, $openMatch, PREG_OFFSET_CAPTURE) === 1) {
            $openOffset = (int) $openMatch[0][1];
            $beforeOpen = trim(substr($tail, 0, $openOffset));
            if ($beforeOpen !== '') {
                $textParts[] = $beforeOpen;
            }
            $trailingReasoning = trim($this->stripReasoningMarkers(substr($tail, $openOffset)));
            if ($trailingReasoning !== '') {
                $reasoningParts[] = $trailingReasoning;
            }
            $incomplete = true;
        } elseif ($tail !== '') {
            $textParts[] = $tail;
        }

        $reasoning = implode("\n\n", array_filter(
            $reasoningParts,
            static fn(string $part): bool => $part !== '',
        ));

        return [
            'text' => implode("\n\n", array_filter(
                $textParts,
                static fn(string $part): bool => $part !== '',
            )),
            'reasoning' => $reasoning,
            'promotable' => !$incomplete || $reasoning === '',
        ];
    }

    private function stripReasoningMarkers(string $value): string
    {
        return preg_replace('/<\s*\/?\s*(?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought)\b[^>]*>/i', '', $value) ?? $value;
    }

    /**
     * MiniMax can return the whole turn in `reasoning_content` with an
     * empty `content` when its reasoning split misfires; the answer then
     * exists only inside thinking blocks and the chat renders nothing.
     * Nothing in the payload distinguishes that from a turn where the
     * model genuinely said nothing, so the reasoning is promoted and the
     * ambiguity logged. Text path only: never on tool-call or truncated
     * (`length`) turns. Thinking blocks are dropped on promotion because
     * the outbound Chat Completions shape flattens them to text parts,
     * which would replay the promoted text twice. Incomplete tagged
     * reasoning (`$promotable === false`) is never promoted: the open
     * tag marks it as reasoning the provider did not finish.
     *
     * @param  array{contentBlocks: list<ContentBlock>, textContent: string} $parsedContent
     * @return array{contentBlocks: list<ContentBlock>, textContent: string}
     */
    private function promoteOrphanedReasoning(array $parsedContent, ?string $finishReason, Usage $usage, bool $promotable): array
    {
        if ($finishReason === 'tool_calls' || trim($parsedContent['textContent']) !== '') {
            return $parsedContent;
        }

        $thinkingTexts = [];
        foreach ($parsedContent['contentBlocks'] as $block) {
            if ($block->type === ContentBlock::TYPE_THINKING && trim((string) $block->text) !== '') {
                $thinkingTexts[] = (string) $block->text;
            }
        }
        if ($thinkingTexts === []) {
            return $parsedContent;
        }

        if (!$promotable) {
            $this->logger?->debug('Not promoting incomplete tagged reasoning on an empty-content turn.', [
                'model' => $this->model,
            ]);
            return $parsedContent;
        }

        if ($finishReason === 'length') {
            $this->logger?->debug('Not promoting orphaned reasoning on a truncated turn.', [
                'model' => $this->model,
            ]);
            return $parsedContent;
        }

        $promoted = implode("\n\n", $thinkingTexts);

        $blocks = [];
        $inserted = false;
        foreach ($parsedContent['contentBlocks'] as $block) {
            if ($block->type === ContentBlock::TYPE_THINKING) {
                if (!$inserted) {
                    $blocks[] = ContentBlock::text($promoted);
                    $inserted = true;
                }
                continue;
            }
            // Whitespace-only text counted as empty at the gate; keeping
            // it would replay a blank part beside the promoted text.
            if ($block->type === ContentBlock::TYPE_TEXT && trim((string) $block->text) === '') {
                continue;
            }
            $blocks[] = $block;
        }

        $parsedContent['contentBlocks'] = $blocks;
        $parsedContent['textContent'] = trim($parsedContent['textContent']) === ''
            ? $promoted
            : $parsedContent['textContent'] . "\n\n" . $promoted;

        $this->logger?->warning('Promoted orphaned reasoning to visible text because the provider returned empty content.', [
            'model'              => $this->model,
            'completion_tokens'  => $usage->outputTokens,
            'reasoning_tokens'   => $usage->reasoningTokens,
        ]);

        return $parsedContent;
    }

    /**
     * @param array<string, mixed> $data
     * @param array{contentBlocks: list<ContentBlock>, textContent: string} $parsedContent
     */
    private function buildTextResponse(array $data, array $parsedContent, Usage $usage): LLMResponse
    {
        return new LLMResponse(
            content: $parsedContent['textContent'],
            toolCalls: [],
            inputTokens: $usage->inputTokens,
            outputTokens: $usage->outputTokens,
            completionId: (string) ($data['id'] ?? ''),
            contentBlocks: $parsedContent['contentBlocks'],
            usage: $usage,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $message
     * @param array{contentBlocks: list<ContentBlock>, textContent: string} $parsedContent
     */
    private function buildToolCallsResponse(array $data, array $message, array $parsedContent): LLMResponse
    {
        $toolCalls = [];
        foreach (($message['tool_calls'] ?? []) as $toolCall) {
            $function = is_array($toolCall['function'] ?? null) ? $toolCall['function'] : [];
            $toolCalls[] = new ToolCall(
                providerCallId: (string) ($toolCall['id'] ?? ''),
                toolName: (string) ($function['name'] ?? ''),
                // array_key_exists lets an explicit null reach the parser's
                // debug path; ?? '{}' would swallow it as a missing key.
                arguments: $this->parseToolArguments(
                    array_key_exists('arguments', $function) ? $function['arguments'] : '{}',
                ),
            );
        }
        $usage = $this->buildUsage(is_array($data['usage'] ?? null) ? $data['usage'] : null);

        return new LLMResponse(
            content: trim($parsedContent['textContent']) !== '' ? $parsedContent['textContent'] : null,
            toolCalls: $toolCalls,
            inputTokens: $usage->inputTokens,
            outputTokens: $usage->outputTokens,
            completionId: (string) ($data['id'] ?? ''),
            contentBlocks: $parsedContent['contentBlocks'],
            usage: $usage,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function parseToolArguments(mixed $rawArguments): array
    {
        if (!is_string($rawArguments)) {
            if ($rawArguments === null) {
                $this->logger?->debug('LLM tool-call arguments were null; treating as no arguments.');
                return [];
            }
            if ($rawArguments === []) {
                return [];
            }
            if (is_array($rawArguments) && !array_is_list($rawArguments)) {
                return $rawArguments;
            }
            // A scalar or list would otherwise be cast into a bogus
            // argument map ((array) 5 === [0 => 5]) and reach the tool
            // as nonsense instead of this diagnosable empty call.
            $this->logger?->warning('LLM tool-call arguments were not a JSON object.', [
                'type' => get_debug_type($rawArguments),
            ]);
            return [];
        }

        if (trim($rawArguments) === '') {
            $this->logger?->debug('LLM tool-call arguments were empty; treating as no arguments.');
            return [];
        }

        $decoded = json_decode($rawArguments, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            // Truncated or malformed JSON otherwise reaches the tool as a
            // silent [] and surfaces only as "required argument missing".
            $this->logger?->warning('LLM tool-call arguments were not valid JSON.', [
                'error' => json_last_error_msg(),
                'raw'   => mb_strcut($rawArguments, 0, 512),
            ]);
            return [];
        }

        if ($decoded === null) {
            $this->logger?->debug('LLM tool-call arguments were null; treating as no arguments.');
            return [];
        }

        if ($decoded === []) {
            return [];
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            // Tool arguments are argument maps; a scalar or JSON list is a
            // shape no tool can consume (and previously raised TypeError).
            $this->logger?->warning('LLM tool-call arguments were not a JSON object.', [
                'wrong-shape' => get_debug_type($decoded),
                'raw'         => mb_strcut($rawArguments, 0, 512),
            ]);
            return [];
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed>|null $usage
     */
    private function buildUsage(?array $usage): Usage
    {
        return Usage::fromProviderUsage($usage, 'openai');
    }

    public static function getName(): string
    {
        return self::PROVIDER_KEY;
    }

    public static function getDisplayName(): string
    {
        return 'OpenAI Compatible';
    }
}
