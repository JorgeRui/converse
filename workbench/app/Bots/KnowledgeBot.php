<?php

declare(strict_types=1);

namespace Workbench\App\Bots;

use Laravel\Converse\Action;
use Laravel\Converse\Attributes\Debounce;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Contracts\HandlesActions;
use Laravel\Converse\Contracts\HandlesCommands;
use Laravel\Converse\Contracts\HandlesDirectMessages;
use Laravel\Converse\Contracts\HandlesFallback;
use Laravel\Converse\Contracts\HandlesMentions;
use Laravel\Converse\Contracts\HandlesSubscribedMessages;
use Laravel\Converse\Message;

#[Debounce(1500)]
final class SupportBot implements HandlesActions, HandlesCommands, HandlesDirectMessages, HandlesFallback, HandlesMentions, HandlesSubscribedMessages
{
    public function handleCommand(Command $command): void
    {
        match ($command->command) {
            'start' => $command->thread()->send('Welcome to the Converse demo. Send a message, use /ping, or use /card.'),
            'help' => $command->thread()->send("Available commands:\n/ping - Check that the bot is online\n/card - Show an interactive card"),
            'ping' => $command->thread()->send('pong'),
            'card' => $command->thread()->send(
                Card::make('Demo Card')
                    ->text('A portable card rendered for each platform.')
                    ->fields(['Package' => 'laravel/converse', 'Connection' => $command->thread()->connection()])
                    ->actions(
                        Button::make('demo-approve')->label('Approve')->value('42')->primary(),
                        Button::make('demo-deny')->label('Deny')->danger(),
                    )
                    ->fallback('Demo card'),
            ),
            default => null,
        };
    }

    public function handleAction(Action $action): void
    {
        match ($action->actionId) {
            'demo-approve', 'demo-deny' => $action->thread()->send("You pressed [{$action->actionId}] with value [{$action->value}]."),
            default => null,
        };
    }

    public function handleMention(Message $message): void
    {
        $message->thread()->subscribe();
        $message->thread()->send("You mentioned me: {$message->text}");
    }

    public function handleSubscribedMessage(Message $message): void
    {
        $message->thread()->send("You said: {$message->text}");
    }

    public function handleDirectMessage(Message $message): void
    {
        $message->thread()->sendToChannel("You said: {$message->text}");
    }

    public function handleFallback(BotEvent $event): void
    {
        $event->thread()->send('I could not handle that. Try /help.');
    }
}
