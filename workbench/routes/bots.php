<?php

use Laravel\Converse\Action;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\Thread;
use Workbench\App\Ai\TelegramDemoAgent;

Converse::bot('support')
    ->connection('slack')
    ->onCommand('/start', function (Command $command, Thread $thread): void {
        $thread->send('Welcome to the Converse demo. Send a message, use /ping, or use /card.');
    }, description: 'Start the bot')
    ->onCommand('/help', function (Command $command, Thread $thread): void {
        $thread->send("Available commands:\n/ping - Check that the bot is online\n/card - Show an interactive card");
    }, description: 'Show available commands')
    ->onCommand('/ping', function (Command $command, Thread $thread) {
        $thread->send('pong');
    }, description: 'Check that the bot is online')
    ->onCommand('/card', function (Command $command, Thread $thread) {
        $thread->send(
            Card::make('Demo Card')
                ->text('A portable card rendered as a Telegram inline keyboard.')
                ->fields(['Package' => 'laravel/converse', 'Driver' => 'telegram'])
                ->actions(
                    Button::make('demo-approve')->label('Approve')->value('42')->primary(),
                    Button::make('demo-deny')->label('Deny')->danger(),
                )
                ->fallback('Demo card'),
        );
    }, description: 'Show an interactive card')
    ->onAction(['demo-approve', 'demo-deny'], function (Action $action, Thread $thread) {
        $thread->send("You pressed [{$action->actionId}] with value [{$action->value}].");
    })
    ->onMention(function (Message $message, Thread $thread): void {
        $thread->subscribe();
        $thread->send("You mentioned me: {$message->text}");
    })
    ->onSubscribedMessage(function (Message $message, Thread $thread): void {
        $thread->send("You said: {$message->text}");
    })
    ->onDirectMessage(function (Message $message, Thread $thread): void {
        $thread->sendToChannel("You said: {$message->text}");
    })
    ->fallback(function (Action|Command|Message|Reaction $event, Thread $thread): void {
        $thread->send('I could not handle that. Try /help.');
    });

// Converse::bot('support')
//     ->connection('slack')
//     ->agent(TelegramDemoAgent::class);
