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
use RuntimeException;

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

        if ($event instanceof Action && $this->agents->handles($event)) {
            $this->agents->resolveApproval($bot, $event, $thread);

            return;
        }

        $handler = $event instanceof Message ? $this->matchMessage($bot, $event, $thread) : null;

        if ($handler === null) {
            if ($event instanceof Message && $event->author->isBot) {
                return;
            }

            $handler = $bot->catchAllHandler($event::class);
        }

        if ($handler === null) {
            if ($event instanceof Message && $this->shouldRunAgent($bot, $event, $thread)) {
                $this->agents->handle($bot, $event, $thread, $skipped);

                return;
            }

            $handler = $bot->fallbackHandler();
        }

        if ($handler === null) {
            return;
        }

        $handler = [$this->container->make($handler[0], ['bot' => $bot]), $handler[1]];

        if (! is_callable($handler)) {
            throw new RuntimeException('The bot event handler is not callable.');
        }

        $handler($event);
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

    /** @return array{class-string, string}|null */
    protected function matchMessage(Bot $bot, Message $message, Thread $thread): ?array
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

        return null;
    }
}
