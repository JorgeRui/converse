<?php

declare(strict_types=1);

namespace Laravel\Converse\Routing;

use Illuminate\Contracts\Container\Container;
use Laravel\Converse\Action;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\Bot;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Message;
use Laravel\Converse\Thread;

class EventRouter
{
    public function __construct(protected Container $container, protected AgentRunner $agents) {}

    /**
     * @param  array<int, Message>  $skipped
     */
    public function route(Bot $bot, BotEvent $event, Thread $thread, array $skipped = []): void
    {
        $event->withThread($thread);

        if ($event instanceof Message) {
            $event->withSkipped($skipped);
        }

        if ($event instanceof Action && $bot->agentResolver() !== null && $this->agents->handles($event)) {
            $this->agents->resolveApproval($bot, $event, $thread);

            return;
        }

        $handler = $event instanceof Message ? $this->matchMessage($bot, $event, $thread) : null;

        if ($handler === null) {
            if ($event instanceof Message && $event->author->isCurrentBot) {
                return;
            }

            $handler = $bot->handlerFor($event::class);
        }

        if ($handler === null) {
            if ($event instanceof Message && $this->shouldRunAgent($bot, $event, $thread)) {
                $this->agents->handle($bot, $event, $thread);

                return;
            }

            $handler = $bot->handlerFor(Bot::FALLBACK);
        }

        if ($handler === null) {
            return;
        }

        $this->container->make($handler[0], ['bot' => $bot])->{$handler[1]}($event);
    }

    protected function shouldRunAgent(Bot $bot, Message $message, Thread $thread): bool
    {
        if ($message->author->isCurrentBot || $bot->agentResolver() === null) {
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

    /** @return array{class-string, string}|null */
    protected function matchMessage(Bot $bot, Message $message, Thread $thread): ?array
    {
        if ($message->author->isCurrentBot) {
            return null;
        }

        if ($message->isDirectMessage && ($handler = $bot->handlerFor(Bot::DIRECT_MESSAGE)) !== null) {
            return $handler;
        }

        if (($handler = $bot->handlerFor(Bot::SUBSCRIBED_MESSAGE)) !== null && $thread->isSubscribed()) {
            return $handler;
        }

        if ($message->isMention && ($handler = $bot->handlerFor(Bot::MENTION)) !== null) {
            return $handler;
        }

        return null;
    }
}
