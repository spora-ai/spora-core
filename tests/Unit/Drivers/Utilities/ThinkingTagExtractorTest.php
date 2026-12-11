<?php

declare(strict_types=1);

use Spora\Drivers\Utilities\ThinkingTagExtractor;
use Tests\Unit\Scheduling\DueWorkCapturingLogger;

/* Unit coverage for ThinkingTagExtractor::split(). The earlier strip()
   API is preserved and exercised indirectly through the parser tests. */

function tte_tag_open(): string
{
    return '<' . 'think' . '>';
}
function tte_tag_close(): string
{
    return '<' . '/' . 'think' . '>';
}
function tte_thinking_open(): string
{
    return '<' . 'thinking' . '>';
}
function tte_thinking_close(): string
{
    return '<' . '/' . 'thinking' . '>';
}
function tte_thought_open(): string
{
    return '<' . 'thought' . '>';
}
function tte_thought_close(): string
{
    return '<' . '/' . 'thought' . '>';
}
function tte_mm_open(): string
{
    return '<' . 'mm:think' . '>';
}
function tte_mm_close(): string
{
    return '<' . '/' . 'mm:think' . '>';
}
function tte_ns_open(string $name): string
{
    return '<' . $name . '>';
}
function tte_ns_close(string $name): string
{
    return '<' . '/' . $name . '>';
}

test('split returns the input unchanged when no reasoning tags are present', function (): void {
    $result = ThinkingTagExtractor::split('Just an answer.');

    expect($result)->toBe(['text' => 'Just an answer.', 'reasoning' => '']);
});

test('split extracts a single inline reasoning block and leaves the rest as text', function (): void {
    $result = ThinkingTagExtractor::split(
        'Visible answer. ' . tte_tag_open() . 'step 1: think.' . tte_tag_close() . ' trailing text.',
    );

    expect($result['text'])->toBe('Visible answer. trailing text.')
        ->and($result['reasoning'])->toBe('step 1: think.');
});

test('split joins multiple reasoning tags with a blank line', function (): void {
    $result = ThinkingTagExtractor::split(
        'prefix ' . tte_tag_open() . 'inner one' . tte_tag_close() . ' suffix ' . tte_tag_open() . 'inner two' . tte_tag_close() . ' end',
    );

    expect($result['text'])->toBe('prefix suffix end')
        ->and($result['reasoning'])->toBe("inner one\n\ninner two");
});

test('split ignores empty reasoning tags', function (): void {
    $result = ThinkingTagExtractor::split(
        'visible ' . tte_tag_open() . '   ' . tte_tag_close() . ' step ' . tte_tag_open() . '' . tte_tag_close() . ' end',
    );

    expect($result['text'])->toBe('visible step end')
        ->and($result['reasoning'])->toBe('');
});

test('split handles the alternative thinking and thought tag forms', function (): void {
    $result = ThinkingTagExtractor::split(
        'visible. ' . tte_thinking_open() . 'inner A.' . tte_thinking_close() . ' gap. ' . tte_thought_open() . 'inner B.' . tte_thought_close() . ' trailing.',
    );

    expect($result['text'])->toBe('visible. gap. trailing.')
        ->and($result['reasoning'])->toBe("inner A.\n\ninner B.");
});

test('split collapses runs of blank lines inside the extracted reasoning', function (): void {
    $result = ThinkingTagExtractor::split(
        'visible ' . tte_tag_open() . "step1\n\n\n\nstep2" . tte_tag_close() . ' end',
    );

    expect($result['text'])->toBe('visible end')
        ->and($result['reasoning'])->toBe("step1\n\nstep2");
});

test('split returns reasoning === "" when only whitespace lives inside the tags', function (): void {
    $result = ThinkingTagExtractor::split(
        'answer ' . tte_tag_open() . "\n\n\t  \n" . tte_tag_close() . ' tail',
    );

    expect($result['text'])->toBe('answer tail')
        ->and($result['reasoning'])->toBe('');
});

test('split preserves the source order of mixed reasoning tag types', function (): void {
    // Regression: a single-pass alternation regex walks the string in
    // source order, so `<thought>A</thought>` followed by `thinkB/think`
    // yields A then B, not B then A. Old per-pattern iteration collected
    // every `think` before any `thought`, inverting the order.
    $result = ThinkingTagExtractor::split(
        'visible ' . tte_thought_open() . 'A.' . tte_thought_close()
        . ' sep ' . tte_tag_open() . 'B.' . tte_tag_close() . ' end',
    );

    expect($result['text'])->toBe('visible sep end')
        ->and($result['reasoning'])->toBe("A.\n\nB.");
});

test('split leaves mismatched or unclosed reasoning tags as visible text', function (): void {
    // The backref (\1) enforces matching open/close tags; an unclosed
    // opening tag leaves the raw text untouched, and a mismatched pair
    // (`think.../thought`) does not match either branch.
    $mismatched = ThinkingTagExtractor::split('mismatched ' . tte_tag_open() . 'x' . tte_thought_close() . ' end');
    expect($mismatched['text'])->toBe('mismatched ' . tte_tag_open() . 'x' . tte_thought_close() . ' end')
        ->and($mismatched['reasoning'])->toBe('');

    $unclosed = ThinkingTagExtractor::split('leftover ' . tte_tag_open() . 'never closes');
    expect($unclosed['text'])->toBe('leftover ' . tte_tag_open() . 'never closes')
        ->and($unclosed['reasoning'])->toBe('');
});

test('strip is a thin wrapper that returns just the text side of split()', function (): void {
    expect(ThinkingTagExtractor::strip('visible ' . tte_tag_open() . 'hidden' . tte_tag_close() . ' end'))
        ->toBe('visible end')
        ->and(ThinkingTagExtractor::strip('plain'))
        ->toBe('plain');
});

test('split extracts a balanced namespaced reasoning block', function (): void {
    $result = ThinkingTagExtractor::split(tte_mm_open() . 'reasoning' . tte_mm_close() . 'answer');

    expect($result['text'])->toBe('answer')
        ->and($result['reasoning'])->toBe('reasoning');
});

test('split extracts balanced reasoning across tag spellings', function (string $open, string $close): void {
    $result = ThinkingTagExtractor::split('before ' . $open . 'inner' . $close . ' after');

    expect($result['text'])->toBe('before after')
        ->and($result['reasoning'])->toBe('inner');
})->with([
    'think' => [tte_tag_open(), tte_tag_close()],
    'thinking' => [tte_thinking_open(), tte_thinking_close()],
    'thought' => [tte_thought_open(), tte_thought_close()],
    'mm:think' => [tte_mm_open(), tte_mm_close()],
    'vendor:thinking' => [tte_ns_open('vendor:thinking'), tte_ns_close('vendor:thinking')],
    'x.y:thought' => [tte_ns_open('x.y:thought'), tte_ns_close('x.y:thought')],
]);

test('split treats an orphan closing tag as the end of reasoning when no opening tag exists', function (): void {
    // Real MiniMax shape (task 838): the opening marker is stripped by
    // the API, so everything before the lone close is reasoning.
    $result = ThinkingTagExtractor::split(
        'Die Nutzenden haben Ressourcen und die Anliegen-Chips notiert.' . tte_mm_close()
        . 'Dann halte ich fest: Wir starten mit der Anliegenfindung.',
    );

    expect($result['reasoning'])->toBe('Die Nutzenden haben Ressourcen und die Anliegen-Chips notiert.')
        ->and($result['text'])->toBe('Dann halte ich fest: Wir starten mit der Anliegenfindung.')
        ->and($result['text'])->not->toContain(tte_mm_close())
        ->and($result['reasoning'])->not->toContain(tte_mm_close());
});

test('split returns empty text when an orphan closing tag ends the turn', function (): void {
    $result = ThinkingTagExtractor::split('Der gesamte Turn ist Reasoning' . tte_mm_close() . '   ');

    expect($result['text'])->toBe('')
        ->and($result['reasoning'])->toBe('Der gesamte Turn ist Reasoning');
});

test('split leaves an orphan closing tag alone when an opening tag exists', function (): void {
    // D1 regression guard: the raw input contains an opening tag, so the
    // trailing orphan close must not pull "visible" into reasoning.
    $result = ThinkingTagExtractor::split(
        tte_mm_open() . 'a' . tte_mm_close() . 'visible' . tte_mm_close() . 'tail',
    );

    expect($result['reasoning'])->toBe('a')
        ->and($result['text'])->toBe('visible' . tte_mm_close() . 'tail');
});

test('split handles uppercase namespaced tags', function (): void {
    $result = ThinkingTagExtractor::split(tte_ns_open('MM:THINK') . 'r' . tte_ns_close('MM:THINK') . 'a');

    expect($result['text'])->toBe('a')
        ->and($result['reasoning'])->toBe('r');
});

test('split handles attributes on the opening tag', function (): void {
    $openWithAttrs = '<' . 'mm:think' . ' data-x="1' . '">';
    $result = ThinkingTagExtractor::split($openWithAttrs . 'r' . tte_mm_close() . 'a');

    expect($result['text'])->toBe('a')
        ->and($result['reasoning'])->toBe('r');
});

test('split leaves a closing tag with attributes as visible text', function (): void {
    // Pin the asymmetry deliberately: the balanced pattern allows
    // attributes on the opening tag only, and the orphan pattern does
    // not match a close carrying attributes, so nothing is extracted.
    $closeWithAttrs = '<' . '/' . 'mm:think' . ' data-x="1' . '">';
    $raw = 'reasoning text' . $closeWithAttrs . 'answer';

    $result = ThinkingTagExtractor::split($raw);

    expect($result['text'])->toBe($raw)
        ->and($result['reasoning'])->toBe('');
});

test('split pins nested namespaced tags to the first closing tag', function (): void {
    $result = ThinkingTagExtractor::split(
        tte_mm_open() . 'a' . tte_mm_open() . 'b' . tte_mm_close() . 'ctail',
    );

    expect($result['reasoning'])->toBe('a' . tte_mm_open() . 'b')
        ->and($result['text'])->toBe('ctail');
});

test('split leaves a dotted namespaced tag untouched', function (): void {
    // The opening detector fires (name plus \b plus attributes) but the
    // balanced backref cannot match, and the orphan rule stays off
    // because an opening tag exists in the raw input.
    $raw = tte_ns_open('mm:think.foo') . 'x' . tte_ns_close('mm:think.foo') . 'tail';

    $result = ThinkingTagExtractor::split($raw);

    expect($result['text'])->toBe($raw)
        ->and($result['reasoning'])->toBe('');
});

test('split does not re-process a second orphan closing tag', function (): void {
    $result = ThinkingTagExtractor::split(
        'a' . tte_mm_open() . 'b' . tte_mm_close() . 'c' . tte_mm_close() . 'd',
    );

    expect($result['reasoning'])->toBe('b')
        ->and($result['text'])->toBe('ac' . tte_mm_close() . 'd');
});

test('split pins an orphan closing tag inside a fenced code block as reasoning', function (): void {
    // Accepted limitation: with no opening tag anywhere, the fence
    // prefix before the lone close is taken as reasoning.
    $raw = '```' . "\n" . 'code ' . tte_mm_close() . " example\n```\nAnswer";

    $result = ThinkingTagExtractor::split($raw);

    expect($result['reasoning'])->toBe("```\ncode")
        ->and($result['text'])->toBe("example\n```\nAnswer");
});

test('split handles multibyte text around an orphan closing tag', function (): void {
    $result = ThinkingTagExtractor::split('Überlegung' . tte_mm_close() . 'Antwort mit Grüßen 👋');

    expect($result['reasoning'])->toBe('Überlegung')
        ->and($result['text'])->toBe('Antwort mit Grüßen 👋');
});

test('split extracts reasoning around invalid UTF-8 bytes instead of falling back silently', function (): void {
    // Patterns run in byte mode (no /u), so invalid sequences pass
    // through; the PCRE failure fallback would return the raw payload
    // with tags intact and empty reasoning.
    $raw = "Antwort \xFF\xFE " . tte_tag_open() . "reasoning \x80" . tte_tag_close() . " tail \xFF";

    $result = ThinkingTagExtractor::split($raw);

    expect($result['reasoning'])->toBe("reasoning \x80")
        ->and($result['text'])->toBe("Antwort \xFF\xFE tail \xFF")
        ->and($result['text'])->not->toContain(tte_tag_open());
});

test('split returns tag-free input byte-identical without collapsing whitespace', function (): void {
    $raw = "  a    b\n\n\nc  ";

    expect(ThinkingTagExtractor::split($raw))->toBe(['text' => $raw, 'reasoning' => '']);

    $code = "```php\n    indented();\n\n\n    more();\n```";

    expect(ThinkingTagExtractor::split($code)['text'])->toBe($code);
});

test('split returns empty text and reasoning for empty input', function (): void {
    expect(ThinkingTagExtractor::split(''))->toBe(['text' => '', 'reasoning' => '']);
});

test('split handles large repeated-open payloads without taking the PCRE fallback', function (): void {
    $filler = str_repeat('x', 100) . ' ';
    $open = tte_tag_open();

    // No closing tag anywhere: the close gate skips the balanced scan,
    // so completion stays linear and the payload is byte-identical.
    $unclosed = str_repeat($open . $filler, 3000);
    $startedAt = microtime(true);
    $unclosedResult = ThinkingTagExtractor::split($unclosed);
    $elapsed = microtime(true) - $startedAt;

    expect($unclosedResult['text'])->toBe($unclosed)
        ->and($unclosedResult['reasoning'])->toBe('')
        ->and($elapsed)->toBeLessThan(2.0);

    // One closing tag at the end: the giant body is extracted as
    // reasoning. The failure fallback would return the raw payload as
    // text with empty reasoning instead.
    $closed = str_repeat($open . $filler, 3000) . tte_tag_close() . 'tail';
    $closedResult = ThinkingTagExtractor::split($closed);

    expect($closedResult['text'])->toBe('tail')
        ->and($closedResult['reasoning'])->not->toBe('')
        ->and($closedResult['reasoning'])->toContain($open);
});

test('split leaves large mismatched-only payloads byte-identical without rescanning each opener', function (): void {
    // No tag name appears as both opener and closer, so the balanced
    // scan must be skipped: running it would rescan the remaining
    // suffix from every opener (quadratic) before failing at EOF.
    $filler = str_repeat('x', 100) . ' ';
    $raw = str_repeat(tte_mm_open() . $filler, 2000) . str_repeat(tte_ns_close('mm:thought'), 2000);

    $startedAt = microtime(true);
    $result = ThinkingTagExtractor::split($raw);
    $elapsed = microtime(true) - $startedAt;

    expect($result['text'])->toBe($raw)
        ->and($result['reasoning'])->toBe('')
        ->and($elapsed)->toBeLessThan(2.0);
});

test('split extracts a genuine pair among many unmatched tags without rescanning openers', function (): void {
    // A genuine pair must not re-arm the suffix rescan: 1000 unmatched
    // namespaced openers before it and 1000 mismatched closers after
    // it used to cost O(n^2) in the lazy-body scan.
    $filler = str_repeat('x', 100) . ' ';
    $raw = str_repeat(tte_mm_open() . $filler, 1000)
        . tte_tag_open() . 'real' . tte_tag_close()
        . str_repeat(tte_ns_close('mm:thought'), 1000);
    $expectedText = str_repeat(tte_mm_open() . $filler, 1000)
        . str_repeat(tte_ns_close('mm:thought'), 1000);

    $startedAt = microtime(true);
    $result = ThinkingTagExtractor::split($raw);
    $elapsed = microtime(true) - $startedAt;

    expect($result['reasoning'])->toBe('real')
        ->and($result['text'])->toBe($expectedText)
        ->and($elapsed)->toBeLessThan(2.0);
});

test('split bounds openers that share one terminator without rescanning the shared span', function (): void {
    // Every '<mm:think' opener's attribute span ends at the same
    // '>'; restarting the walk at offset+1 after each failed opener
    // used to rescan that shared span every time (quadratic). The
    // opener bytes stay literal text; only the genuine pair splits.
    $raw = str_repeat('<' . 'mm:think', 2000) . '>' . tte_tag_open() . 'real' . tte_tag_close();
    $expectedText = str_repeat('<' . 'mm:think', 2000) . '>';

    $startedAt = microtime(true);
    $result = ThinkingTagExtractor::split($raw);
    $elapsed = microtime(true) - $startedAt;

    expect($result['reasoning'])->toBe('real')
        ->and($result['text'])->toBe($expectedText)
        ->and($elapsed)->toBeLessThan(2.0);
});

test('split leaves differently-namespaced tags untouched', function (): void {
    $raw = tte_ns_open('a:think') . 'x' . tte_ns_close('b:think') . 'tail';

    $result = ThinkingTagExtractor::split($raw);

    expect($result['text'])->toBe($raw)
        ->and($result['reasoning'])->toBe('');
});

test('split logs a warning when PCRE fails and returns the raw payload', function (): void {
    $filler = str_repeat('x', 100) . ' ';
    $closed = str_repeat(tte_tag_open() . $filler, 3000) . tte_tag_close() . 'tail';
    $logger = new DueWorkCapturingLogger();

    // The pairing scan is linear and consumes almost no backtrack
    // budget, so the limit must drop to 1 to force a PCRE error; the
    // fallback contract (raw payload + one warning) is unchanged.
    $previous = ini_set('pcre.backtrack_limit', '1');
    try {
        $result = ThinkingTagExtractor::split($closed, $logger);
    } finally {
        if ($previous !== false) {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    expect($result)->toBe(['text' => $closed, 'reasoning' => ''])
        ->and($logger->records)->toHaveCount(1)
        ->and($logger->records[0]['level'])->toBe('warning')
        ->and($logger->records[0]['message'])->toBe('Thinking tag extraction failed; returning raw payload.')
        ->and($logger->records[0]['context']['length'] ?? null)->toBe(strlen($closed))
        ->and($logger->records[0]['context']['pcre_error'] ?? null)->not->toBe(0);
});
