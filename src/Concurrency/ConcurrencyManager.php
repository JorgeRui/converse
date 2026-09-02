<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Illuminate\Contracts\Bus\Dispatcher;
use Laravel\Converse\Bot;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotEvents\MessageDeleted;
use Laravel\Converse\BotEvents\MessageUpdated;
use Laravel\Converse\BotEvents\Reaction;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Exceptions\SteeredException;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\ThreadId;
use Throwable;

class ConcurrencyManager
{
    public const int SETTLE_SECONDS = 1;

    public const int SETTLE_LIMIT = 10;

    protected const string FAILURE_MESSAGE = 'Something went wrong while handling that message.';

    public function __construct(
        protected BotRegistrar $registrar,
        protected ThreadCoordinator $coordinator,
        protected ConversationStore $conversations,
        protected EventRouter $router,
        protected Dispatcher $bus,
    ) {}

    public function dispatch(Bot $bot, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        if (! $event instanceof Message) {
            $this->process($bot, $event);

            return;
        }

        $this->enqueue($bot, $event);
    }

    public function enqueue(Bot $bot, Message $message): void
    {
        if ($message->user->isSelf) {
            return;
        }

        $scheduled = $this->coordinator->withConcurrencyLock($bot->name, $message->threadId, function () use ($bot, $message): bool {
            $appended = $this->conversations->appendUserMessage($bot->name, $message);

            if ($appended) {
                $this->coordinator->markArrival($bot->name, $message->threadId);
            }

            if ($this->coordinator->scheduled($bot->name, $message->threadId)) {
                if ($appended && $bot->isAgentBot() && ! $message->isScheduled) {
                    $this->coordinator->markSteered($bot->name, $message->threadId);
                }

                return false;
            }

            if (! $appended && ! $this->conversations->hasPendingMessages($bot->name, $message->threadId)) {
                return false;
            }

            $this->coordinator->markScheduled($bot->name, $message->threadId, $bot->debounceSeconds());

            return true;
        });

        if ($scheduled !== true) {
            return;
        }

        $job = new ProcessPendingMessages($bot->name, $message->threadId);
        $debounce = $bot->debounceSeconds();

        if ($debounce > 0) {
            $job->delay($debounce);
        }

        $this->queue($bot, $message->threadId, $job);
    }

    public function processPending(string $botName, ThreadId $threadId, int $settled): void
    {
        $bot = $this->registrar->registered($botName);

        if ($this->settling($bot, $threadId, $settled)) {
            return;
        }

        $this->coordinator->withThreadLock($botName, $threadId, function () use ($bot, $threadId): void {
            $this->drain($bot, $threadId);
        });
    }

    public function process(Bot $bot, MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        $this->coordinator->withThreadLock($bot->name, $event->threadId, function () use ($bot, $event): void {
            if ($event->id !== null && $this->coordinator->wasProcessed($event->threadId->connection, $event->id, $bot->name)) {
                return;
            }

            match (true) {
                $event instanceof MessageUpdated => $this->conversations->updateUserMessage($bot->name, $event),
                $event instanceof MessageDeleted => $this->conversations->deleteUserMessage($bot->name, $event),
                $event instanceof Command => $this->conversations->storeCommand($bot->name, $event),
                default => null,
            };

            $this->router->route($bot, $event, $this->registrar->threadFor(
                $event->threadId,
                $event->user,
                $event->isDirectMessage,
                $bot->name,
                $event->id,
            ));

            if ($event->id !== null) {
                $this->coordinator->markProcessed($event->threadId->connection, $event->id, $bot->name);
            }
        });
    }

    public function release(string $bot, ThreadId $threadId): void
    {
        $this->coordinator->clearScheduled($bot, $threadId);
    }

    protected function settling(Bot $bot, ThreadId $threadId, int $settled): bool
    {
        if ($settled >= self::SETTLE_LIMIT) {
            return false;
        }

        $resettled = $this->coordinator->withConcurrencyLock($bot->name, $threadId, function () use ($bot, $threadId): bool {
            $scheduled = $this->coordinator->scheduledArrivals($bot->name, $threadId);

            if ($scheduled === null || $this->coordinator->arrivals($bot->name, $threadId) <= $scheduled) {
                return false;
            }

            $this->coordinator->markScheduled($bot->name, $threadId, $bot->debounceSeconds());

            return true;
        });

        if ($resettled !== true) {
            return false;
        }

        $this->queue($bot, $threadId, new ProcessPendingMessages($bot->name, $threadId, $settled + 1)->delay(self::SETTLE_SECONDS));

        return true;
    }

    protected function queue(Bot $bot, ThreadId $threadId, ProcessPendingMessages $job): void
    {
        try {
            $this->bus->dispatch($job);
        } catch (Throwable $throwable) {
            $this->release($bot->name, $threadId);

            throw $throwable;
        }
    }

    protected function drain(Bot $bot, ThreadId $threadId): void
    {
        while (($batch = $this->batch($bot, $threadId)) !== null) {
            $driving = $this->driving($batch);

            if ($driving === null) {
                return;
            }

            [$message, $skipped] = $driving;

            try {
                $this->route($bot, $message, $skipped);
            } catch (SteeredException) {
                continue;
            } catch (Throwable $throwable) {
                $this->giveUp($bot, $message, $skipped);

                throw $throwable;
            }

            $this->coordinator->clearFailures($bot->name, $threadId);
            $this->complete($bot, [...$skipped, $message]);
        }
    }

    /**
     * @param  array<int, Message>  $batch
     * @return array{Message, array<int, Message>}|null
     */
    protected function driving(array $batch): ?array
    {
        if ($batch === []) {
            return null;
        }

        $messages = collect($batch);

        $index = $messages->reverse()->search(fn (Message $message): bool => ! $message->isScheduled);

        if ($index === false) {
            $index = array_key_last($batch);
        }

        return [$batch[$index], $messages->forget($index)->values()->all()];
    }

    /**
     * @param  array<int, Message>  $skipped
     */
    protected function giveUp(Bot $bot, Message $message, array $skipped): void
    {
        if ($this->coordinator->markFailure($bot->name, $message->threadId) < $this->attempts()) {
            return;
        }

        $this->coordinator->clearFailures($bot->name, $message->threadId);
        $this->complete($bot, [...$skipped, $message]);

        rescue(function () use ($bot, $message): void {
            $this->threadFor($bot, $message)->send(self::FAILURE_MESSAGE);
        }, report: false);
    }

    protected function attempts(): int
    {
        return max(1, (int) config('converse.processing.max_attempts'));
    }

    /**
     * @param  array<int, Message>  $messages
     */
    protected function complete(Bot $bot, array $messages): void
    {
        foreach ($messages as $message) {
            $this->conversations->completeUserMessage($bot->name, $message);
        }
    }

    /**
     * @param  array<int, Message>  $skipped
     */
    protected function route(Bot $bot, Message $message, array $skipped): void
    {
        $this->router->route($bot, $message, $this->threadFor($bot, $message), $skipped);
    }

    protected function threadFor(Bot $bot, Message $message): Thread
    {
        return $this->registrar->threadFor(
            $message->threadId,
            $message->user,
            $message->isDirectMessage,
            $bot->name,
            $message->id,
        );
    }

    /**
     * @return array<int, Message>|null
     */
    protected function batch(Bot $bot, ThreadId $threadId): ?array
    {
        $batch = $this->coordinator->withConcurrencyLock($bot->name, $threadId, function () use ($bot, $threadId): ?array {
            $this->coordinator->clearSteered($bot->name, $threadId);

            $pending = $this->conversations->pendingMessages($bot->name, $threadId);

            if ($pending === []) {
                $this->coordinator->clearScheduled($bot->name, $threadId);

                return null;
            }

            return $pending;
        });

        return is_array($batch) ? $batch : null;
    }
}
