<?php

declare(strict_types=1);

use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Converse\Ai\StreamAdapter;

it('passes plain strings and iterables of strings through', function (): void {
    expect(iterator_to_array(StreamAdapter::deltas('hello')))->toBe(['hello'])
        ->and(iterator_to_array(StreamAdapter::deltas(['a', 'b'])))->toBe(['a', 'b']);
});

it('extracts text deltas from a laravel/ai event stream', function (): void {
    $events = [
        new TextDelta('1', 'm1', 'Hel', 1),
        new TextDelta('2', 'm1', 'lo', 2),
    ];

    expect(implode('', iterator_to_array(StreamAdapter::deltas($events))))->toBe('Hello');
});

it('separates multi-step generations with a blank line and skips tool events', function (): void {
    $events = [
        new TextDelta('1', 'm1', 'Checking…', 1),
        new TextDelta('2', 'm2', 'Done.', 3),
    ];

    expect(implode('', iterator_to_array(StreamAdapter::deltas($events))))
        ->toBe("Checking…\n\nDone.");
});

it('yields nothing for non-iterable values', function (): void {
    expect(iterator_to_array(StreamAdapter::deltas(null)))->toBeEmpty();
});
