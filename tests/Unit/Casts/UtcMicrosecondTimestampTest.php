<?php

declare(strict_types=1);

use Laravel\Converse\Casts\UtcMicrosecondTimestamp;
use Laravel\Converse\Models\Message;

beforeEach(function (): void {
    date_default_timezone_set('America/New_York');
});

afterEach(function (): void {
    date_default_timezone_set('UTC');
});

it('formats the same instant identically whatever timezone it carries', function (): void {
    $utc = new DateTimeImmutable('@1700000000');
    $local = (new DateTimeImmutable)->setTimestamp(1700000000);

    expect(UtcMicrosecondTimestamp::format($local))->toBe(UtcMicrosecondTimestamp::format($utc));
});

it('round trips a timestamp as utc without shifting the instant', function (): void {
    $cast = new UtcMicrosecondTimestamp;
    $stored = $cast->set(new Message, 'external_sent_at', (new DateTimeImmutable)->setTimestamp(1700000000), []);

    expect($stored)->toBe('2023-11-14 22:13:20.000000')
        ->and($cast->get(new Message, 'external_sent_at', $stored, []))
        ->getTimestamp()->toBe(1700000000)
        ->timezoneName->toBe('UTC');
});

it('keeps two instants apart across the dst fall back hour', function (): void {
    $cast = new UtcMicrosecondTimestamp;
    $timestamps = [1699162200, 1699165800];

    $stored = array_map(
        fn (int $timestamp): ?string => $cast->set(new Message, 'external_sent_at', new DateTimeImmutable('@'.$timestamp), []),
        $timestamps,
    );

    expect($stored[0])->not->toBe($stored[1])
        ->and(array_map(fn (?string $value): ?int => $cast->get(new Message, 'external_sent_at', $value, [])?->getTimestamp(), $stored))
        ->toBe($timestamps);
});

it('normalizes a naive timestamp string from the application timezone', function (): void {
    $cast = new UtcMicrosecondTimestamp;
    $stored = $cast->set(new Message, 'external_sent_at', '2026-08-09 10:20:30.123456', []);

    expect($stored)->toBe('2026-08-09 14:20:30.123456')
        ->and($cast->set(new Message, 'external_sent_at', '2026-08-09T10:20:30.123456+02:00', []))
        ->toBe('2026-08-09 08:20:30.123456');
});
