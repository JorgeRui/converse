<?php

declare(strict_types=1);

namespace Laravel\Converse\Routing;

use Closure;
use Illuminate\Contracts\Container\Container;
use Laravel\Converse\Action;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\Bot;
use Laravel\Converse\Command;
use Laravel\Converse\Concurrency\MessageContext;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Message;
use Laravel\Converse\ModalClosed;
use Laravel\Converse\ModalSubmission;
use Laravel\Converse\Reaction;
use Laravel\Converse\Thread;

class EventRouter
{
    public function __construct(protected Container $container, protected AgentRunner $agents) {}

    public function route(Bot $bot, BotEvent $event, Thread $thread, ?MessageContext $context = null): void
    {
        $event->withThread($thread);

        if ($event instanceof Action && $this->agents->handles($event)) {
            $this->agents->resolveApproval($bot, $event, $thread);

            return;
        }

        $handler = match (true) {
            $event instanceof Action => $bot->actionHandler($event->actionId),
            $event instanceof Reaction => $bot->reactionHandler($event->emoji),
            $event instanceof Command => $bot->commandHandler($event->command),
            $event instanceof ModalSubmission => $bot->modalSubmitHandler($event->modalId),
            $event instanceof ModalClosed => $bot->modalCloseHandler($event->modalId),
            $event instanceof Message => $this->matchMessage($bot, $event, $thread),
            default => null,
        };

        if ($handler === null) {
            if ($event instanceof Message && $event->author->isBot) {
                return;
            }

            $handler = $bot->catchAllHandler($event::class);
        }

        if ($handler === null) {
            if ($event instanceof Message && $this->shouldRunAgent($bot, $event, $thread)) {
                $this->agents->handle($bot, $event, $thread, $context);

                return;
            }

            $handler = $bot->fallbackHandler();
        }

        if ($handler === null) {
            return;
        }

        if (is_array($handler)) {
            $handler = [$this->container->make($handler[0], ['bot' => $bot->forEvent($event)]), $handler[1]];
        } elseif (is_string($handler)) {
            $handler = $this->container->make($handler, ['bot' => $bot->forEvent($event)]);
        }

        $handler($event, $thread, $context);
    }

    protected function shouldRunAgent(Bot $bot, Message $message, Thread $thread): bool
    {
        if ($message->author->isBot || $bot->agentResolver() === null) {
            return false;
        }

        if ($message->isMention) {
            if ($bot->subscribesToMentions()) {
                $thread->subscribe();
            }

            return true;
        }

        return $message->isDirectMessage || $thread->isSubscribed();
    }

    /**
     * @return Closure|string|array<int, string>|null
     */
    protected function matchMessage(Bot $bot, Message $message, Thread $thread): Closure|string|array|null
    {
        if ($message->author->isBot) {
            return null;
        }

        if ($message->isDirectMessage && ($handler = $bot->directMessageHandler()) !== null) {
            return $handler;
        }

        if (($handler = $bot->subscribedMessageHandler()) !== null && $thread->isSubscribed()) {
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
