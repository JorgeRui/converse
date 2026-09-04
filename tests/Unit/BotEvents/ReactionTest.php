<?php

declare(strict_types=1);

use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\Enums\Emoji;
use Laravel\Converse\Thread;
use Laravel\Converse\User;

function reaction(string $emoji, bool $added = true): Reaction
{
    return new Reaction(
        thread: new Thread('slack', 'C1', 'T1'),
        emoji: $emoji,
        user: new User('U1'),
        messageId: 'M1',
        added: $added,
    );
}

it('matches an emoji case regardless of its skin tone', function (string $emoji): void {
    expect(reaction($emoji)->is(Emoji::ThumbsUp))->toBeTrue()
        ->and(reaction($emoji)->is('+1'))->toBeTrue()
        ->and(reaction($emoji)->is(Emoji::ThumbsDown))->toBeFalse();
})->with([
    '+1',
    '+1::skin-tone-2',
    '+1::skin-tone-3',
    '+1::skin-tone-4',
    '+1::skin-tone-5',
    '+1::skin-tone-6',
    'thumbsup::skin-tone-4',
    '👍',
    '👍🏻',
    '👍🏽',
    '👍🏿',
]);

it('matches skin toned removals too', function (): void {
    $reaction = reaction('+1::skin-tone-2', added: false);

    expect($reaction->isAdded())->toBeFalse()
        ->and($reaction->is(Emoji::ThumbsUp))->toBeTrue();
});

it('keeps the emoji exactly as the platform sent it', function (): void {
    expect(reaction('+1::skin-tone-2')->emoji())->toBe('+1::skin-tone-2')
        ->and(reaction('👍🏿')->emoji())->toBe('👍🏿');
});

it('does not match an unrelated emoji', function (): void {
    expect(reaction('rocket')->is(Emoji::ThumbsUp))->toBeFalse()
        ->and(reaction('unicorn_face')->is('unicorn_face'))->toBeTrue();
});
