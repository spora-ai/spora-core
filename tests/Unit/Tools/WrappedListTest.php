<?php

declare(strict_types=1);

use Spora\Tools\WrappedList;

it('unwrapToList flattens a recursively nested envelope (task-877 payload)', function (): void {
    // Verbatim task-877 shape: three options, each level adding an `item`.
    $payload = ['item' => ['item' => [
        ['label' => 'A'],
        ['item' => [
            ['label' => 'B'],
            ['item' => ['label' => 'C']],
        ]],
    ]]];

    $result = WrappedList::unwrapToList($payload);

    expect($result)->toBe([
        ['label' => 'A'],
        ['label' => 'B'],
        ['label' => 'C'],
    ]);
});

it('unwrapToList passes a scalar through unchanged', function (): void {
    expect(WrappedList::unwrapToList('scalar'))->toBe('scalar')
        ->and(WrappedList::unwrapToList(5))->toBe(5)
        ->and(WrappedList::unwrapToList(null))->toBeNull();
});

it('unwrapToList passes a genuine object through unchanged', function (): void {
    $object = ['question' => 'Q?', 'header' => 'H'];

    expect(WrappedList::unwrapToList($object))->toBe($object);
});

it('unwrapToList passes a multi-key object through unchanged', function (): void {
    $object = ['item' => [['label' => 'A']], 'other' => 1];

    expect(WrappedList::unwrapToList($object))->toBe($object);
});

it('unwrapToList keeps plain lists unchanged, preserving identity', function (): void {
    $list = [['label' => 'A'], ['label' => 'B']];

    expect(WrappedList::unwrapToList($list))->toBe($list);
});

it('unwrapToList unwraps a single envelope and a one-element envelope', function (): void {
    expect(WrappedList::unwrapToList(['item' => [['label' => 'A'], ['label' => 'B']]]))
        ->toBe([['label' => 'A'], ['label' => 'B']])
        ->and(WrappedList::unwrapToList(['item' => ['label' => 'A']]))
        ->toBe([['label' => 'A']]);
});

it('unwrapToList keeps empty shapes empty', function (): void {
    expect(WrappedList::unwrapToList([]))->toBe([])
        ->and(WrappedList::unwrapToList(['item' => []]))->toBe([]);
});

it('unwrapToList wraps a scalar envelope payload as a one-element list', function (): void {
    expect(WrappedList::unwrapToList(['item' => 'scalar']))->toBe(['scalar']);
});

it('unwrapToList flattens uniformly falsy envelope payloads to a one-element list', function (): void {
    expect(WrappedList::unwrapToList(['item' => null]))->toBe([null])
        ->and(WrappedList::unwrapToList(['item' => 0]))->toBe([0])
        ->and(WrappedList::unwrapToList(['item' => false]))->toBe([false])
        ->and(WrappedList::unwrapToList(['item' => '']))->toBe(['']);
});

it('unwrapToList returns [] for an envelope nested past the depth cap', function (): void {
    $payload = ['label' => 'A'];
    for ($i = 0; $i < 20; $i++) {
        $payload = ['item' => $payload];
    }

    expect(WrappedList::unwrapToList($payload))->toBe([]);
});

it('unwrapToList unwraps 10 alternating envelope and list levels (cap counts envelopes only)', function (): void {
    $payload = ['label' => 'A'];
    for ($i = 0; $i < 10; $i++) {
        $payload = ['item' => [$payload]];
    }

    expect(WrappedList::unwrapToList($payload))->toBe([['label' => 'A']]);
});

it('unwrapToList passes a 20-deep plain list through unchanged (cap bites envelopes only)', function (): void {
    $payload = ['leaf'];
    for ($i = 0; $i < 20; $i++) {
        $payload = [$payload];
    }

    expect(WrappedList::unwrapToList($payload))->toBe($payload);
});

it('unwrapToList unwraps an element whose only key is item', function (): void {
    // Accepted risk, pinned deliberately: a lone-`item` element is not a
    // valid element for any affected slot, so it flattens like an envelope.
    $list = [['label' => 'A'], ['item' => ['label' => 'B']]];

    expect(WrappedList::unwrapToList($list))->toBe([
        ['label' => 'A'],
        ['label' => 'B'],
    ]);
});

it('unwrapToList handles a 10000-element list', function (): void {
    $list = array_map(static fn(int $i): array => ['label' => 'L' . $i], range(0, 9999));

    $result = WrappedList::unwrapToList($list);

    expect($result)->toHaveCount(10000)
        ->and($result[0])->toBe(['label' => 'L0'])
        ->and($result[9999])->toBe(['label' => 'L9999']);
});

it('isWrapped rejects a multi-key object', function (): void {
    expect(WrappedList::isWrapped(['item' => [], 'other' => 1]))->toBeFalse()
        ->and(WrappedList::isWrapped(['item' => []]))->toBeTrue()
        ->and(WrappedList::isWrapped('scalar'))->toBeFalse()
        ->and(WrappedList::isWrapped([]))->toBeFalse();
});

it('unwrap keeps its map semantics and does not flatten', function (): void {
    $map = ['a' => 1, 'b' => 2];

    expect(WrappedList::unwrap(['item' => $map]))->toBe($map)
        ->and(WrappedList::unwrap(['item' => ['item' => $map]]))->toBe(['item' => $map])
        ->and(WrappedList::unwrap($map))->toBe($map);
});
