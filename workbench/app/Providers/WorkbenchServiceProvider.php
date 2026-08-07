<?php

namespace Workbench\App\Providers;

use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Action;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Conversation;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Message;

class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Set TELEGRAM_BOT_TOKEN in workbench/.env, then run: vendor/bin/testbench converse:poll demo
        Converse::bot('demo')
            ->connection('telegram')
            ->onCommand('/ping', function (Command $command, Conversation $conversation) {
                $conversation->send('pong');
            })
            ->onCommand('/card', function (Command $command, Conversation $conversation) {
                $conversation->send(
                    Card::make('Demo Card')
                        ->text('A portable card rendered as a Telegram inline keyboard.')
                        ->fields(['Package' => 'laravel/converse', 'Driver' => 'telegram'])
                        ->actions(
                            Button::make('demo-approve')->label('Approve')->value('42')->primary(),
                            Button::make('demo-deny')->label('Deny')->danger(),
                        )
                        ->fallback('Demo card'),
                );
            })
            ->onAction(['demo-approve', 'demo-deny'], function (Action $action, Conversation $conversation) {
                $conversation->send("You pressed [{$action->actionId}] with value [{$action->value}].");
            })
            ->onDirectMessage(function (Message $message, Conversation $conversation) {
                $conversation->send("You said: {$message->text}");
            });
    }
}
