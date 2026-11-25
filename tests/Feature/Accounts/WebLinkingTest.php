<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Laravel\Converse\Accounts\RequireLinkedAccount;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Tests\Fixtures\DirectMessageHandler;

it('lets signed in web users through without a linked account', function (): void {
    DirectMessageHandler::$callback = fn (Message $message): SentMessage => $message->thread()->send("Re: {$message->text()}");

    Converse::bot('helper', DirectMessageHandler::class)->connection('web')->middleware(RequireLinkedAccount::class);

    $this->actingAs(new GenericUser(['id' => 7]));

    postWebTurn('first', 'helper');

    expect(collect(Converse::chat('helper')->toArray()['messages'])->pluck('content')->all())->toBe(['first', 'Re: first']);
});
