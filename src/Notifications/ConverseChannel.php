<?php

declare(strict_types=1);

namespace Laravel\Converse\Notifications;

use Illuminate\Notifications\Notification;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;
use LogicException;

final class ConverseChannel
{
    public function __construct(protected BotRegistrar $converse) {}

    public function send(object $notifiable, Notification $notification): ?SentMessage
    {
        if (! method_exists($notifiable, 'routeNotificationFor')) {
            return null;
        }

        $route = $notifiable->routeNotificationFor('converse', $notification);

        if ($route === null) {
            return null;
        }

        $thread = match (true) {
            $route instanceof Thread => $route,
            $route instanceof DirectMessageRoute => $this->converse->sendDirectMessage($route->connection, $route->recipient),
            $route instanceof ThreadId => $this->converse->threadFor($route),
            default => throw new LogicException('Converse notification routes must be a Thread, DirectMessageRoute, or ThreadId.'),
        };

        if (! method_exists($notification, 'toConverse')) {
            throw new LogicException('Converse notifications must define a toConverse method.');
        }

        $message = $notification->toConverse($notifiable);

        if ($message instanceof ConverseMessage) {
            return $thread->send($message->content, $message->attachments);
        }

        if (! is_string($message) && ! $message instanceof Card && ! $message instanceof Markdown) {
            throw new LogicException('The toConverse method must return a string, Card, or ConverseMessage.');
        }

        return $thread->send($message);
    }
}
