<?php

declare(strict_types=1);

namespace Spora\Drivers\Utilities;

use Psr\Log\LoggerInterface;

/**
 * Splits embedded inline reasoning tags out of a free-form text string.
 *
 * Matches `<think>` / `<thinking>` / `<thought>` and vendor-namespaced
 * forms (`<mm:think>`), with optional whitespace inside the tag names.
 * When no opening tag exists anywhere, an orphan closing tag marks the
 * end of reasoning instead: MiniMax strips the opening marker its chat
 * template injects, so a lone `</mm:think>` is the normal shape.
 *
 * The historical {@see self::strip()} returns text only — useful for
 * the Anthropic path that sources reasoning from provider-signed
 * `thinking` blocks. The OpenAI compatible driver uses
 * {@see self::split()} so unsigned inline reasoning can reach the UI.
 */
final class ThinkingTagExtractor
{
    /**
     * Strip embedded reasoning tags and return the leftover text only.
     */
    public static function strip(string $rawContent, ?LoggerInterface $logger = null): string
    {
        return self::split($rawContent, $logger)['text'];
    }

    /**
     * Split a raw text payload into its displayable text and any inline
     * reasoning extracted from the tags. Multiple matches are
     * concatenated with a blank line in source order. Reasoning
     * whitespace is always collapsed; text whitespace is collapsed
     * only when a tag was removed, so tag-free payloads keep the
     * provider's exact bytes (indentation in fenced code included).
     *
     * Known residual: reasoning and answer concatenated with no tag
     * at all (task 838 seq 38) cannot be split from the payload; that
     * needs a provider-side fix, not a heuristic here.
     *
     * @return array{text: string, reasoning: string}
     */
    public static function split(string $rawContent, ?LoggerInterface $logger = null): array
    {
        $reasoningParts = [];
        $tagFound = false;
        $cleaned = $rawContent;

        // A balanced match needs a known closing tag somewhere; without
        // one the lazy body rescans to EOF at every '<'. This simple
        // pattern is linear, so the gate keeps tag-free payloads O(n).
        $hasClosingTag = preg_match(self::orphanClosePattern(), $rawContent);
        if ($hasClosingTag === false || preg_last_error() !== 0) {
            return self::failureFallback($rawContent, $logger);
        }

        if ($hasClosingTag === 1) {
            // The closers present must share a name with an opener:
            // otherwise the backreference fails only at EOF after
            // rescanning the suffix from every opener (quadratic on
            // mismatched payloads). Two name scans stay linear and
            // mismatched-only input falls through untouched below.
            $openingMatches = [];
            $openingCount = preg_match_all(self::openingTagPattern(), $rawContent, $openingMatches);
            if ($openingCount === false || preg_last_error() !== 0) {
                return self::failureFallback($rawContent, $logger);
            }
            $closingMatches = [];
            $closingCount = preg_match_all(self::orphanClosePattern(), $rawContent, $closingMatches);
            if ($closingCount === false || preg_last_error() !== 0) {
                return self::failureFallback($rawContent, $logger);
            }

            $closingNameSet = [];
            foreach (($closingMatches[1] ?? []) as $closingName) {
                $closingNameSet[strtolower((string) $closingName)] = true;
            }
            $hasBalancedPair = false;
            foreach (($openingMatches[1] ?? []) as $openingName) {
                if (isset($closingNameSet[strtolower((string) $openingName)])) {
                    $hasBalancedPair = true;
                    break;
                }
            }

            if ($hasBalancedPair) {
                $callbackResult = preg_replace_callback(
                    self::pattern(),
                    static function (array $match) use (&$reasoningParts, &$tagFound): string {
                        $tagFound = true;
                        $reasoningParts[] = (string) ($match[2] ?? '');
                        return '';
                    },
                    $rawContent,
                );
                if ($callbackResult === null || preg_last_error() !== 0) {
                    return self::failureFallback($rawContent, $logger);
                }
                $cleaned = $callbackResult;
            }
        }

        if (!$tagFound) {
            // The opening-tag detector runs on the RAW input, not $cleaned:
            // after a balanced pair is removed its opening tag is gone, so
            // checking $cleaned would move visible text after a second,
            // trailing close into reasoning. The raw check also preserves
            // the mismatched-tag case, where an opening exists but no pair
            // matched.
            $hasOpeningTag = preg_match(self::openingTagPattern(), $rawContent);
            if ($hasOpeningTag === false || preg_last_error() !== 0) {
                return self::failureFallback($rawContent, $logger);
            }
            if ($hasOpeningTag === 0 && $hasClosingTag === 1) {
                $orphanMatch = [];
                $orphan = preg_match(self::orphanClosePattern(), $cleaned, $orphanMatch, PREG_OFFSET_CAPTURE);
                if ($orphan === false || preg_last_error() !== 0) {
                    return self::failureFallback($rawContent, $logger);
                }
                if ($orphan === 1) {
                    $tagText = (string) $orphanMatch[0][0];
                    $tagOffset = (int) $orphanMatch[0][1];
                    $reasoningParts[] = (string) substr($cleaned, 0, $tagOffset);
                    $cleaned = (string) substr($cleaned, $tagOffset + strlen($tagText));
                    $tagFound = true;
                }
            }
        }

        $reasoning = implode("\n\n", array_values(array_filter(
            array_map(
                static fn(string $part): string => self::collapseWhitespace(trim($part)),
                $reasoningParts,
            ),
            static fn(string $part): bool => $part !== '',
        )));

        return [
            'text' => $tagFound ? self::collapseWhitespace(trim($cleaned)) : $cleaned,
            'reasoning' => $reasoning,
        ];
    }

    /**
     * A PCRE failure surfaces the raw payload instead of dropping the
     * turn. Tags may leak on this path; visible text does not vanish.
     * Callers that have a logger pass it so the exhaustion is visible
     * in production logs instead of silent.
     *
     * @return array{text: string, reasoning: string}
     */
    private static function failureFallback(string $rawContent, ?LoggerInterface $logger = null): array
    {
        $logger?->warning('Thinking tag extraction failed; returning raw payload.', [
            'length' => strlen($rawContent),
            'pcre_error' => preg_last_error(),
        ]);

        return ['text' => $rawContent, 'reasoning' => ''];
    }

    private static function collapseWhitespace(string $value): string
    {
        $spaced = preg_replace('/[ \t]+/', ' ', $value);
        if ($spaced === null || preg_last_error() !== 0) {
            return trim($value);
        }
        $collapsed = preg_replace('/\n{3,}/', "\n\n", $spaced);
        if ($collapsed === null || preg_last_error() !== 0) {
            return trim($spaced);
        }
        return trim($collapsed);
    }

    /**
     * Single alternation regex walks the string in source order so mixed
     * tag types preserve their original sequencing. The optional vendor
     * namespace sits in a non-capturing prefix, keeping group 1 the full
     * tag name and group 2 the body. `\1` backref enforces matching
     * open/close tags so mismatched pairs cannot match.
     */
    private static function pattern(): string
    {
        return '/<\s*((?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought))\b[^>]*>(.*?)<\/\s*\1\s*>/is';
    }

    /** Any opening tag of a known reasoning name, namespaces included; group 1 is the full name. */
    private static function openingTagPattern(): string
    {
        return '/<\s*((?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought))\b[^>]*>/i';
    }

    /** A closing tag of a known reasoning name, namespaces included; group 1 is the full name. */
    private static function orphanClosePattern(): string
    {
        return '/<\s*\/\s*((?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought))\s*>/i';
    }
}
