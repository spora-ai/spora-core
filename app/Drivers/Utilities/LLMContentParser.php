<?php

declare(strict_types=1);

namespace Spora\Drivers\Utilities;

use Spora\Drivers\ValueObjects\ContentBlock;

final class LLMContentParser
{
    private static ?ContentBlockParserRegistry $registry = null;

    /**
     * Normalise a provider completion payload into the canonical
     * `{contentBlocks, textContent}` shape returned in
     * {@see \Spora\Drivers\ValueObjects\LLMResponse}.
     *
     * Reasoning enters via `contentBlocks[]` entries of
     * `type === ContentBlock::TYPE_THINKING`. Anthropic supplies these
     * with a provider-signed `signature` for byte-identical replay; the
     * OpenAI compatible driver emits unsigned `thinking` blocks sourced
     * from `message.reasoning_content` (o-series, DeepSeek, MiniMax-M3),
     * `message.reasoning`, or inline reasoning tags extracted via
     * {@see ThinkingTagExtractor::split()}. The Anthropic outbound path
     * drops unsigned thinking blocks so a mid-task driver switch
     * cannot break the Anthropic chain-continuity contract. Text blocks
     * a caller has already split carry `alreadySplit => true` and skip
     * the second extraction in {@see TextBlockParser}.
     *
     * @param string|array<int, mixed>|null $rawContent
     * @return array{contentBlocks: list<ContentBlock>, textContent: string}
     */
    public static function parse(string|array|null $rawContent): array
    {
        if (is_string($rawContent)) {
            return self::parseString($rawContent);
        }

        if (!is_array($rawContent)) {
            return self::emptyResult();
        }

        return self::parseStructuredBlocks($rawContent);
    }

    /**
     * @return array{contentBlocks: list<ContentBlock>, textContent: string}
     */
    private static function parseString(string $rawContent): array
    {
        $cleaned = ThinkingTagExtractor::strip($rawContent);

        // Tag-free payloads keep their exact bytes (D10), so a
        // whitespace-only payload arrives verbatim; it is not content.
        $isBlank = trim($cleaned) === '';

        return [
            'contentBlocks' => $isBlank ? [] : [ContentBlock::text($cleaned)],
            'textContent' => $isBlank ? '' : $cleaned,
        ];
    }

    /**
     * Walk the provider's structured content blocks and produce the
     * ordered {@see ContentBlock} list (for replay) plus the concatenated
     * `textContent` (for the legacy `content` field).
     *
     * @param array<int, mixed> $rawContent
     * @return array{contentBlocks: list<ContentBlock>, textContent: string}
     */
    private static function parseStructuredBlocks(array $rawContent): array
    {
        $contentBlocks = [];
        $textContent = '';
        $registry = self::registry();

        foreach ($rawContent as $block) {
            if (!is_array($block)) {
                continue;
            }
            self::appendStructuredBlock($block, $registry, $contentBlocks, $textContent);
        }

        return [
            'contentBlocks' => $contentBlocks,
            'textContent' => $textContent,
        ];
    }

    /**
     * Append a single provider block to the accumulator. `tool_use` blocks
     * are reconstructed from the raw array directly; every other type is
     * routed through the {@see ContentBlockParserRegistry}.
     *
     * @param array<string, mixed> $block
     * @param list<ContentBlock> $contentBlocks
     */
    private static function appendStructuredBlock(
        array $block,
        ContentBlockParserRegistry $registry,
        array &$contentBlocks,
        string &$textContent,
    ): void {
        $type = (string) ($block['type'] ?? '');
        if ($type === ContentBlock::TYPE_TOOL_USE) {
            $input = is_array($block['input'] ?? null) ? $block['input'] : [];
            $contentBlocks[] = ContentBlock::toolUse(
                (string) ($block['id'] ?? ''),
                (string) ($block['name'] ?? ''),
                $input,
            );
            return;
        }

        $parser = $registry->for($type);
        if ($parser === null) {
            return;
        }

        $parsed = $parser->parse($block);
        $textContent .= $parsed->textContent;
        if ($parsed->contentBlock !== null) {
            $contentBlocks[] = $parsed->contentBlock;
        }
    }

    /**
     * @return array{contentBlocks: list<ContentBlock>, textContent: string}
     */
    private static function emptyResult(): array
    {
        return ['contentBlocks' => [], 'textContent' => ''];
    }

    private static function registry(): ContentBlockParserRegistry
    {
        return self::$registry ??= new ContentBlockParserRegistry();
    }
}
