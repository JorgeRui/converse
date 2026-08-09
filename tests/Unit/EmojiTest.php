<?php

declare(strict_types=1);

use Laravel\Converse\Emoji;

it('parses unicode, shortcodes, and aliases', function (string $input, ?Emoji $expected): void {
    expect(Emoji::parse($input))->toBe($expected);
})->with([
    ['👍', Emoji::ThumbsUp],
    [':thumbsup:', Emoji::ThumbsUp],
    ['+1', Emoji::ThumbsUp],
    ['thumbs_up', Emoji::ThumbsUp],
    ['❤️', Emoji::Heart],
    ['white_check_mark', Emoji::Check],
    ['check', Emoji::Check],
    ['unicorn_face', null],
]);

it('renders per platform', function (): void {
    expect(Emoji::unicode(Emoji::Party))->toBe('🎉')
        ->and(Emoji::unicode('tada'))->toBe('🎉')
        ->and(Emoji::shortcode(Emoji::Party))->toBe('tada')
        ->and(Emoji::shortcode('🎉'))->toBe('tada');
});

it('passes custom emoji through untouched', function (): void {
    expect(Emoji::unicode('unicorn_face'))->toBe('unicorn_face')
        ->and(Emoji::shortcode(':unicorn_face:'))->toBe('unicorn_face');
});

it('renders registered custom emoji per platform', function (): void {
    Emoji::register(['unicorn' => ['slack' => 'unicorn_face', 'unicode' => '🦄']]);

    expect(Emoji::shortcode('unicorn'))->toBe('unicorn_face')
        ->and(Emoji::unicode('unicorn'))->toBe('🦄')
        ->and(Emoji::shortcode('🦄'))->toBe('unicorn_face')
        ->and(Emoji::unicode(':unicorn_face:'))->toBe('🦄');
});

it('falls back to the registered name when a format is missing', function (): void {
    Emoji::register(['company_logo' => ['slack' => 'company']]);

    expect(Emoji::shortcode('company_logo'))->toBe('company')
        ->and(Emoji::unicode('company'))->toBe('company_logo');
});
