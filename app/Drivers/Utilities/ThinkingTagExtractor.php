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
            // otherwise no pair can match and the payload falls through
            // untouched below. Two name scans stay linear.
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
                // Pairing walk that mirrors the former lazy-body scan
                // without its rescans: closers are indexed once by
                // name, then openers are visited left-to-right and
                // each takes the first same-name closer at or after
                // its body start. An opener with no such closer stays
                // literal and the search resumes just past it, so
                // unmatched openers cost O(1) instead of rescanning
                // the suffix to EOF (quadratic whenever a genuine
                // pair sits among unmatched tags of other names).
                $closerMatches = [];
                $closerCount = preg_match_all(
                    self::balancedClosePattern(),
                    $rawContent,
                    $closerMatches,
                    PREG_OFFSET_CAPTURE,
                );
                if ($closerCount === false || preg_last_error() !== 0) {
                    return self::failureFallback($rawContent, $logger);
                }
                $closersByName = [];
                foreach (($closerMatches[0] ?? []) as $closerIndex => $closerFull) {
                    $closerName = strtolower((string) ($closerMatches[1][$closerIndex][0] ?? ''));
                    $closerStart = (int) $closerFull[1];
                    $closerEnd = $closerStart + strlen((string) $closerFull[0]);
                    $closersByName[$closerName][] = [$closerStart, $closerEnd];
                }

                // Every opener's attribute span ends at the first
                // '>' at or after its name. Indexing those offsets
                // once keeps a run of openers sharing one terminator
                // (`<mm:think<mm:think>`) from rescanning the same
                // span at every failed opener.
                $gtMatches = [];
                $gtCount = preg_match_all('/>/', $rawContent, $gtMatches, PREG_OFFSET_CAPTURE);
                if ($gtCount === false || preg_last_error() !== 0) {
                    return self::failureFallback($rawContent, $logger);
                }
                $gtOffsets = [];
                foreach ($gtMatches[0] as $gtMatch) {
                    $gtOffsets[] = (int) $gtMatch[1];
                }

                $closerCursor = array_fill_keys(array_keys($closersByName), 0);
                $segments = [];
                $lastPos = 0;
                $searchFrom = 0;
                while (true) {
                    $openerMatch = [];
                    $openerFound = preg_match(
                        self::openingNamePattern(),
                        $rawContent,
                        $openerMatch,
                        PREG_OFFSET_CAPTURE,
                        $searchFrom,
                    );
                    if ($openerFound === false || preg_last_error() !== 0) {
                        return self::failureFallback($rawContent, $logger);
                    }
                    if ($openerFound === 0) {
                        break;
                    }
                    $openerStart = (int) ($openerMatch[0][1] ?? 0);
                    $nameEnd = $openerStart + strlen((string) ($openerMatch[0][0] ?? ''));
                    $name = strtolower((string) ($openerMatch[1][0] ?? ''));
                    $gtIndex = self::firstOffsetAtOrAfter($gtOffsets, $nameEnd);
                    if ($gtIndex === null) {
                        $searchFrom = $openerStart + 1;
                        continue;
                    }
                    $openerEnd = $gtOffsets[$gtIndex] + 1;
                    $closerList = $closersByName[$name] ?? [];
                    $cursor = $closerCursor[$name] ?? 0;
                    while ($cursor < count($closerList) && $closerList[$cursor][0] < $openerEnd) {
                        $cursor++;
                    }
                    if ($cursor >= count($closerList)) {
                        $closerCursor[$name] = $cursor;
                        $searchFrom = $openerStart + 1;
                        continue;
                    }
                    [$closerStart, $closerEnd] = $closerList[$cursor];
                    $closerCursor[$name] = $cursor + 1;
                    $tagFound = true;
                    $reasoningParts[] = (string) substr($rawContent, $openerEnd, $closerStart - $openerEnd);
                    $segments[] = (string) substr($rawContent, $lastPos, $openerStart - $lastPos);
                    $lastPos = $closerEnd;
                    $searchFrom = $closerEnd;
                }
                $segments[] = (string) substr($rawContent, $lastPos);
                $cleaned = implode('', $segments);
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
     * A closing tag that can pair with an opener; group 1 is the full
     * name. Mirrors the former balanced pattern's closing side: no
     * whitespace between `<` and `/`, and no attributes. Narrower than
     * {@see self::orphanClosePattern()} on the leading whitespace only.
     */
    private static function balancedClosePattern(): string
    {
        return '/<\/\s*((?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought))\s*>/i';
    }

    /** Any opening tag of a known reasoning name, namespaces included; group 1 is the full name. */
    private static function openingTagPattern(): string
    {
        return '/<\s*((?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought))\b[^>]*>/i';
    }

    /**
     * Opening-tag name without the attribute span; group 1 is the full
     * name and the match ends where the name ends. The walk resolves
     * the terminator from the precomputed '>' index, so this pattern
     * never scans [^>]* to the shared terminator.
     */
    private static function openingNamePattern(): string
    {
        return '/<\s*((?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought))\b/i';
    }

    /** Index of the first offset at or after $min in a sorted offset list, or null when none exists. */
    private static function firstOffsetAtOrAfter(array $offsets, int $min): ?int
    {
        $count = count($offsets);
        $lo = 0;
        $hi = $count;
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($offsets[$mid] < $min) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo < $count ? $lo : null;
    }

    /** A closing tag of a known reasoning name, namespaces included; group 1 is the full name. */
    private static function orphanClosePattern(): string
    {
        return '/<\s*\/\s*((?:[A-Za-z0-9_.-]+:)?(?:think|thinking|thought))\s*>/i';
    }
}
