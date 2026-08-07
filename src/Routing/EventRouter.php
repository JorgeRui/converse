<?php

declare(strict_types=1);

namespace Laravel\Converse\Routing;

use Closure;
use Illuminate\Contracts\Container\Container;
use Laravel\Converse\Action;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\Bot;
use Laravel\Converse\Command;
use Laravel\Converse\Conversation;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;

class EventRouter
{
    public function __construct(protected Container $container, protected AgentRunner $agents) {}

    public function route(Bot $bot, Message|Action|Reaction|Command $event, Conversation $conversation): void
    {
        if ($event instanceof Action && $this->agents->handles($event)) {
            $this->agents->resolveApproval($bot, $event, $conversation);

            return;
        }

        $handler = match (true) {
            $event instanceof Action => $bot->actionHandler($event->actionId),
            $event instanceof Reaction => $bot->reactionHandler($event->emoji),
            $event instanceof Command => $bot->commandHandler($event->command),
            default => $this->matchMessage($bot, $event, $conversation),
        };

        if ($handler === null) {
            if ($event instanceof Message && $event->author->isBot) {
                return;
            }

            if ($event instanceof Message && $this->shouldRunAgent($bot, $event, $conversation)) {
                $this->agents->handle($bot, $event, $conversation);

                return;
            }

            $handler = $bot->fallbackHandler();
        }

        if ($handler === null) {
            return;
        }

        if (is_string($handler)) {
            $handler = $this->container->make($handler);
        }

        $handler($event, $conversation);
    }

    protected function shouldRunAgent(Bot $bot, Message $message, Conversation $conversation): bool
    {
        if ($message->author->isBot || $bot->agentResolver() === null) {
            return false;
        }

        if ($message->isMention) {
            if ($bot->subscribesToMentions()) {
                $conversation->subscribe();
            }

            return true;
        }

        return $message->isDirectMessage || $conversation->isSubscribed();
    }

    protected function matchMessage(Bot $bot, Message $message, Conversation $conversation): Closure|string|null
    {
        if ($message->author->isBot) {
            return null;
        }

        if ($message->isDirectMessage && ($handler = $bot->directMessageHandler()) !== null) {
            return $handler;
        }

        if (($handler = $bot->subscribedMessageHandler()) !== null && $conversation->isSubscribed()) {
            return $handler;
        }

        if ($message->isMention && ($handler = $bot->mentionHandler()) !== null) {
            return $handler;
        }

        foreach ($bot->messageHandlers() as $pattern => $handler) {
            if (preg_match($pattern, $message->text) === 1) {
                return $handler;
            }
        }

        return null;
    }
}
