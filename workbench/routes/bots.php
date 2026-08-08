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

// Converse::bot('demo')
//     ->connection('telegram')
//     ->onCommand('/start', function (Command $command, Thread $thread): void {
//         $thread->post('Welcome to the Converse demo. Send a message, use /ping, or use /card.');
//     })
//     ->onCommand('/help', function (Command $command, Thread $thread): void {
//         $thread->post("Available commands:\n/ping - Check that the bot is online\n/card - Show an interactive card");
//     })
//     ->onCommand('/ping', function (Command $command, Thread $thread) {
//         $thread->post('pong');
//     })
//     ->onCommand('/card', function (Command $command, Thread $thread) {
//         $thread->post(
//             Card::make('Demo Card')
//                 ->text('A portable card rendered as a Telegram inline keyboard.')
//                 ->fields(['Package' => 'laravel/converse', 'Driver' => 'telegram'])
//                 ->actions(
//                     Button::make('demo-approve')->label('Approve')->value('42')->primary(),
//                     Button::make('demo-deny')->label('Deny')->danger(),
//                 )
//                 ->fallback('Demo card'),
//         );
//     })
//     ->onAction(['demo-approve', 'demo-deny'], function (Action $action, Thread $thread) {
//         $thread->post("You pressed [{$action->actionId}] with value [{$action->value}].");
//     })
//     ->onMention(function (Message $message, Thread $thread): void {
//         $thread->typing();
//         $thread->post("You mentioned me: {$message->text}");
//     })
//     ->onDirectMessage(function (Message $message, Thread $thread): void {
//         $thread->typing();
//         $thread->post("You said: {$message->text}");
//     })
//     ->fallback(function (Action|Command|Message|Reaction $event, Thread $thread): void {
//         $thread->post('I could not handle that. Try /help.');
//     });

Converse::bot('ai-demo')
    ->connection('telegram')
    ->agent(TelegramDemoAgent::class);
