<?php

declare(strict_types=1);

namespace Laravel\Converse\Routing;

use Illuminate\Contracts\Container\Container;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\ActionCallback;
use Laravel\Converse\AgentBot;
use Laravel\Converse\Ai\AgentRunner;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Contracts\BotEvent;
use Laravel\Converse\Enums\RoutingSlot;
use Laravel\Converse\Jobs\DeliverActionCallback;
use Laravel\Converse\Thread;
use Ramsey\Uuid\Uuid;

class EventRouter
{
    public function __construct(protected Container $container, protected AgentRunner $agents, protected CallbackRegistry $callbacks) {}

    /**
     * @param  Collection<int, Message>  $others
     */
    public function route(Bot $bot, BotEvent $event, Thread $thread, Collection $others = new Collection): void
    {
        $event = $event->withThread($thread);

        if ($event->user()->isSelf()) {
            return;
        }

        new Pipeline($this->container)
            ->send($event)
            ->through($bot->middlewares())
            ->then(fn (BotEvent $event) => $this->dispatch($bot, $event, $thread, $others));
    }

    /**
     * @param  Collection<int, Message>  $others
     */
    protected function dispatch(Bot $bot, BotEvent $event, Thread $thread, Collection $others): void
    {
        if ($event instanceof Action && ($callback = $this->callbacks->resolve($event, $bot->name())) instanceof ActionCallback) {
            $event = $event->withValue($callback->value());
            DeliverActionCallback::dispatch($callback->url(), $event, $this->deliveryId($event));

            return;
        }

        if ($event instanceof Message) {
            $event = $event->withOthers($others);
        }

        if ($bot instanceof AgentBot && $this->resolvesApproval($bot, $event, $thread)) {
            return;
        }

        $handler = $event instanceof Message
            ? $this->matchMessage($bot, $event, $thread)
            : $bot->handlerFor($event::class);

        if ($handler === null && $bot instanceof AgentBot && $this->runsAgent($bot, $event, $thread)) {
            return;
        }

        $handler ??= $bot->handlerFor(RoutingSlot::Event) ?? $bot->handlerFor(RoutingSlot::Fallback);

        if ($handler !== null) {
            $this->invoke($bot, $handler, $event);
        }
    }

    protected function deliveryId(Action $event): string
    {
        return $event->eventId() === null
            ? (string) Str::uuid()
            : Uuid::uuid5(Uuid::NAMESPACE_URL, implode(':', [$event->thread()->encode(), $event->actionId(), $event->eventId()]))->toString();
    }

    /** @param  array{class-string, string}  $handler */
    protected function invoke(Bot $bot, array $handler, BotEvent $event): void
    {
        $this->container->make($handler[0], ['bot' => $bot])->{$handler[1]}($event);
    }

    protected function resolvesApproval(AgentBot $bot, BotEvent $event, Thread $thread): bool
    {
        if ($event instanceof Action && $this->agents->handlesApproval($event)) {
            $this->agents->handleApproval($bot, $event, $thread);

            return true;
        }

        return $event instanceof Message && $this->agents->handleApprovalReply($bot, $event, $thread);
    }

    protected function runsAgent(AgentBot $bot, BotEvent $event, Thread $thread): bool
    {
        if ($event instanceof Action) {
            $this->agents->handleAction($bot, $event, $thread);

            return true;
        }

        if (! $event instanceof Message || ! $this->shouldRunAgent($bot, $event, $thread)) {
            return false;
        }

        $this->agents->handle($bot, $event, $thread);

        return true;
    }

    protected function shouldRunAgent(AgentBot $bot, Message $message, Thread $thread): bool
    {
        if ($message->isScheduled()) {
            return true;
        }

        if ($message->isMention()) {
            if ($bot->subscribesToMentions()) {
                $thread->subscribe();
            }

            return true;
        }

        return $message->isDirectMessage() || $thread->isSubscribed() || $thread->startedByBot();
    }

    /** @return array{class-string, string}|null */
    protected function matchMessage(Bot $bot, Message $message, Thread $thread): ?array
    {
        if ($message->isScheduled()) {
            return null;
        }

        if ($message->isDirectMessage() && ($handler = $bot->handlerFor(RoutingSlot::DirectMessage)) !== null) {
            return $handler;
        }

        if (($handler = $bot->handlerFor(RoutingSlot::SubscribedMessage)) !== null && $thread->isSubscribed()) {
            return $handler;
        }

        if ($message->isMention() && ($handler = $bot->handlerFor(RoutingSlot::Mention)) !== null) {
            return $handler;
        }

        return $bot->handlerFor($message::class);
    }
}
