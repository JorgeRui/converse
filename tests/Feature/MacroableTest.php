<?php

declare(strict_types=1);

use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Channel;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Testing\ConverseFake;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\ChannelId;
use Laravel\Converse\ValueObjects\ThreadId;

afterEach(function (): void {
    Thread::flushMacros();
    Channel::flushMacros();
    Card::flushMacros();
    BotRegistrar::flushMacros();
    ConverseFake::flushMacros();
});

it('macros a thread', function (): void {
    $fake = Converse::fake();

    Thread::macro('shout', fn (string $text): mixed => $this->send(mb_strtoupper($text)));

    Converse::threadFor(new ThreadId('slack', 'C1'))->shout('deployed');

    $fake->assertSent('DEPLOYED');
});

it('macros a channel', function (): void {
    $fake = Converse::fake();

    Channel::macro('announce', fn (string $text): mixed => $this->send("[announce] {$text}"));

    Converse::channelFor(new ChannelId('slack', 'C1'))->announce('all systems go');

    $fake->assertSent('[announce] all systems go');
});

it('macros a card instance and a card factory', function (): void {
    Card::macro('branded', fn (): mixed => $this->subtitle('Acme Corp'));
    Card::macro('refund', fn (string $order): Card => Card::make("Refund {$order}")->branded());

    $card = Card::refund('1042');

    expect($card)->toBeInstanceOf(Card::class)
        ->and($card->title)->toBe('Refund 1042')
        ->and($card->subtitle)->toBe('Acme Corp');
});

it('macros the facade root', function (): void {
    BotRegistrar::macro('supports', fn (string $bot, string $connection): bool => in_array(
        $connection,
        $this->bot($bot)->connectionNames(),
        true,
    ));

    Converse::bot('support')->connection('slack');

    expect(Converse::supports('support', 'slack'))->toBeTrue()
        ->and(Converse::supports('support', 'telegram'))->toBeFalse();
});

it('macros a custom assertion onto the fake', function (): void {
    $fake = Converse::fake();

    ConverseFake::macro('assertShouted', function (string $text): void {
        $this->assertSent(mb_strtoupper($text));
    });

    Converse::threadFor(new ThreadId('slack', 'C1'))->send('DEPLOYED');

    $fake->assertShouted('deployed');
});
