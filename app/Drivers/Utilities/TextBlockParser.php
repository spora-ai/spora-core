<?php

declare(strict_types=1);

namespace Spora\Drivers\Utilities;

use Spora\Drivers\ValueObjects\ContentBlock;

/**
 * Strips embedded reasoning tags from the text before surfacing it as a
 * `text` content block. Inline reasoning is not emitted here — the
 * OpenAI driver reads the raw content via {@see ThinkingTagExtractor::split()}
 * and surfaces the reasoning as a separate `thinking` block; Anthropic
 * uses provider-signed `thinking` blocks instead.
 *
 * A block carrying `alreadySplit => true` was produced by that split —
 * its text may legitimately retain a stray closing marker the extractor
 * deliberately kept, and a second extraction would discard the text
 * before it as orphan reasoning. Such blocks pass through verbatim.
 */
final class TextBlockParser implements ContentBlockParser
{
    public function parse(array $block): ParsedContentBlock
    {
        $text = ($block['alreadySplit'] ?? false) === true
            ? (string) ($block['text'] ?? '')
            : ThinkingTagExtractor::strip((string) ($block['text'] ?? ''));

        // Tag-free payloads keep their exact bytes (D10), so a
        // whitespace-only payload arrives verbatim; it is not a block.
        $isBlank = trim($text) === '';

        return new ParsedContentBlock(
            textContent: $isBlank ? '' : $text,
            contentBlock: $isBlank ? null : ContentBlock::text($text),
        );
    }
}
