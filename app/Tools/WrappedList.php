<?php

declare(strict_types=1);

namespace Spora\Tools;

/**
 * The provider's list envelope, unwrapped.
 *
 * Some OpenAI-compatible providers serialise an array that sits as an
 * object's value inside a `{"item": …}` envelope instead of as a plain JSON
 * array. MiniMax's tool-call channel does this for every array nested inside
 * a `configure_tools` entry — a model that sends
 * `settings: {allowed_skills: ["a", "b"]}` has it arrive as
 * `settings: {allowed_skills: {item: ["a", "b"]}}` — and cannot produce the
 * flat shape on request, so a retry gets the same envelope.
 *
 * Two shapes arrive: `{item: [...]}` keeps the list inside the envelope,
 * `{item: x}` unwraps a one-element list to the element itself.
 *
 * A value that is not the envelope passes through untouched, so a payload
 * that is legitimately an object survives.
 */
final class WrappedList
{
    /** The key the envelope wraps its payload under. */
    private const ITEM_KEY = 'item';

    /** Envelopes allowed; one more fails the whole value with null. */
    private const MAX_DEPTH = 16;

    /**
     * Is this the envelope?
     *
     * Only the unambiguous shape counts: a non-list array whose sole key is
     * `item`. A multi-key object is a payload, not an envelope.
     */
    public static function isWrapped(mixed $value): bool
    {
        return is_array($value) && array_keys($value) === [self::ITEM_KEY];
    }

    /**
     * The envelope's payload, or the value unchanged.
     *
     * For a slot that expects a map rather than a list — `settings` — the
     * payload is taken as it is.
     */
    public static function unwrap(mixed $value): mixed
    {
        if (!self::isWrapped($value)) {
            return $value;
        }

        return $value[self::ITEM_KEY];
    }

    /**
     * The envelope's payload as a list, unwrapped recursively.
     *
     * Recursion happens only inside envelopes and inside list elements: a
     * provider that nests `{"item": {"item": …}}` (repeatedly, including
     * around individual elements) still yields the flat list. Everything
     * else passes through unchanged — a scalar, a genuine object or a
     * multi-key payload is not an envelope, and every caller refuses a
     * non-list with a message the model can act on; wrapping it here would
     * turn that refusal into a silently accepted one-element list.
     *
     * A payload that is not a list is a one-element list with the element
     * unwrapped too, so it goes back into one. A payload that is a list is
     * returned as it is, empty list included.
     *
     * The depth cap counts every removed envelope, the root one included:
     * exactly {@see MAX_DEPTH} nested envelopes unwrap in either shape —
     * `E16([A, B])` and `[E16(A), B]` both yield `[A, B]` — and one more
     * fails the whole value. A plain nested list is never descended into
     * (its elements are not envelopes), so a 20-deep plain list passes
     * through by identity. An element whose only key happens to be `item`
     * is unwrapped one level deeper than before; for the affected slots a
     * lone `item` key is not a valid element anyway.
     *
     * Depth failure returns null for the whole subtree rather than an
     * empty list for the over-deep part: dropping the elements silently
     * would let a caller accept a truncated list (two of three options)
     * the model never sent. Valid empty envelopes within the cap still
     * yield []. Every caller already refuses a non-list via
     * `!is_array()` / `!array_is_list()`, so the null sentinel is rejected
     * whole — never foreached.
     *
     * The return type stays `mixed` so callers' `!is_array()` guards
     * remain live.
     */
    public static function unwrapToList(mixed $value): mixed
    {
        if (self::isWrapped($value)) {
            // The root envelope counts: starting the payload at depth 1
            // makes a root chain and a list-element chain allow the same
            // total nesting.
            return self::flattenPayload($value[self::ITEM_KEY], 1);
        }
        // A scalar, a genuine object or a multi-key payload is not an envelope and
        // must reach the caller unchanged — every call site refuses a non-list with
        // a message the model can act on, and wrapping it here would turn that
        // refusal into a silently accepted one-element list.
        if (!is_array($value) || !array_is_list($value)) {
            return $value;
        }
        return self::flattenElements($value, 0);
    }

    /**
     * The payload as a flat list, or null when the envelope nesting to
     * reach it exceeds the cap. `$depth` counts the envelopes already
     * removed to reach this payload, so the check fires on the
     * (MAX_DEPTH + 1)-th envelope whatever it wraps — element included,
     * empty list included.
     *
     * @return list<mixed>|null
     */
    private static function flattenPayload(mixed $payload, int $depth): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        if (self::isWrapped($payload)) {
            return self::flattenPayload($payload[self::ITEM_KEY], $depth + 1);
        }
        if (!is_array($payload) || !array_is_list($payload)) {
            return [$payload];
        }
        return self::flattenElements($payload, $depth);
    }

    /**
     * The list with wrapped elements flattened in, or null when any
     * element's nesting exceeds the cap — one over-deep element fails
     * the whole list rather than vanishing from it.
     *
     * @return list<mixed>|null
     */
    private static function flattenElements(array $list, int $depth): ?array
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        $out = [];
        $changed = false;
        foreach ($list as $element) {
            if (!self::isWrapped($element)) {
                $out[] = $element;
                continue;
            }
            $flattened = self::flattenPayload($element[self::ITEM_KEY], $depth + 1);
            if ($flattened === null) {
                return null;
            }
            $changed = true;
            foreach ($flattened as $item) {
                $out[] = $item;
            }
        }
        // A list with no envelopes is returned as it came in, so the common case
        // allocates nothing and keeps its identity.
        return $changed ? $out : $list;
    }
}
