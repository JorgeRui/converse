<?php

declare(strict_types=1);

use Laravel\Converse\Enums\Emoji;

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

it('returns an emoji case unchanged when parsing', function (): void {
    expect(Emoji::parse(Emoji::ThumbsUp))->toBe(Emoji::ThumbsUp);
});

it('parses shortcodes carrying a Slack skin tone modifier', function (string $input, Emoji $expected): void {
    expect(Emoji::parse($input))->toBe($expected);
})->with([
    ['+1::skin-tone-2', Emoji::ThumbsUp],
    ['+1::skin-tone-3', Emoji::ThumbsUp],
    ['+1::skin-tone-4', Emoji::ThumbsUp],
    ['+1::skin-tone-5', Emoji::ThumbsUp],
    ['+1::skin-tone-6', Emoji::ThumbsUp],
    ['thumbsup::skin-tone-4', Emoji::ThumbsUp],
    ['thumbs_up::skin-tone-6', Emoji::ThumbsUp],
    ['-1::skin-tone-2', Emoji::ThumbsDown],
    ['wave::skin-tone-4', Emoji::Wave],
    ['clap::skin-tone-5', Emoji::Clap],
    ['raised_hands::skin-tone-3', Emoji::RaisedHands],
    ['muscle::skin-tone-6', Emoji::Muscle],
    ['ok_hand::skin-tone-2', Emoji::OkHand],
    [':+1::skin-tone-2:', Emoji::ThumbsUp],
    ['+1::skin-tone-2::skin-tone-5', Emoji::ThumbsUp],
]);

it('parses unicode emoji carrying a skin tone modifier', function (string $input, Emoji $expected): void {
    expect(Emoji::parse($input))->toBe($expected);
})->with([
    ['👍🏻', Emoji::ThumbsUp],
    ['👍🏼', Emoji::ThumbsUp],
    ['👍🏽', Emoji::ThumbsUp],
    ['👍🏾', Emoji::ThumbsUp],
    ['👍🏿', Emoji::ThumbsUp],
    ['👎🏽', Emoji::ThumbsDown],
    ['👋🏿', Emoji::Wave],
    ['👏🏾', Emoji::Clap],
    ['🙌🏽', Emoji::RaisedHands],
    ['💪🏻', Emoji::Muscle],
    ['👌🏼', Emoji::OkHand],
]);

it('renders a skin toned emoji through its neutral case', function (string $input): void {
    expect(Emoji::unicode($input))->toBe('👍')
        ->and(Emoji::shortcode($input))->toBe('thumbsup');
})->with([
    '+1::skin-tone-2',
    'thumbsup::skin-tone-6',
    ':+1::skin-tone-3:',
    '👍🏻',
    '👍🏿',
]);

it('leaves the neutral forms alone', function (): void {
    expect(Emoji::parse('+1'))->toBe(Emoji::ThumbsUp)
        ->and(Emoji::parse('thumbsup'))->toBe(Emoji::ThumbsUp)
        ->and(Emoji::parse('thumbs_up'))->toBe(Emoji::ThumbsUp)
        ->and(Emoji::parse('👍'))->toBe(Emoji::ThumbsUp)
        ->and(Emoji::parse('clap'))->toBe(Emoji::Clap)
        ->and(Emoji::unicode('+1'))->toBe('👍')
        ->and(Emoji::shortcode('👍'))->toBe('thumbsup');
});

it('passes a custom emoji through untouched while dropping its skin tone', function (): void {
    expect(Emoji::parse('unicorn_face::skin-tone-2'))->toBeNull()
        ->and(Emoji::unicode('unicorn_face'))->toBe('unicorn_face')
        ->and(Emoji::shortcode('unicorn_face'))->toBe('unicorn_face')
        ->and(Emoji::unicode('unicorn_face::skin-tone-2'))->toBe('unicorn_face');
});
