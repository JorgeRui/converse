<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\Action;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Message;
use Laravel\Converse\Reaction;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\State\ThreadStore;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadId;
use Throwable;

class ConcurrencyManager
{
    public function __construct(
        protected BotRegistrar $registrar,
        protected ThreadStore $store,
        protected EventRouter $router,
        protected Dispatcher $bus,
    ) {}

    public function dispatch(Bot $bot, Driver $driver, Message|Action|Reaction|Command $event): void
    {
        $event instanceof Message
            ? $this->enqueue($bot, $driver, $event)
            : $this->process($bot, $driver, $event);
    }

    public function enqueue(Bot $bot, Driver $driver, Message $message): void
    {
        $deduplicationId = $message->deduplicationId();

        if ($deduplicationId !== null && $this->store->wasProcessed($message->threadId->connection, $deduplicationId, $bot->name)) {
            return;
        }

        $shouldDispatch = $this->store->withConcurrencyLock($bot->name, $message->threadId, function () use ($bot, $message): bool {
            $state = $this->store->concurrencyState($bot->name, $message->threadId);
            $this->append($state, $message);

            $shouldDispatch = ! $state['scheduled'];
            $state['scheduled'] = true;

            $this->store->putConcurrencyState($bot->name, $message->threadId, $state);

            return $shouldDispatch;
        });

        if (! $shouldDispatch) {
            return;
        }

        $debounce = $bot->debounceMilliseconds();

        try {
            $job = new ProcessPendingMessages($bot->name, $message->threadId);

            if ($debounce > 0) {
                $job->delay(Date::now()->addMilliseconds($debounce));
            }

            $this->bus->dispatch($job);
        } catch (Throwable $throwable) {
            $this->release($bot->name, $message->threadId);

            throw $throwable;
        }
    }

    public function processPending(string $botName, ThreadId $threadId): void
    {
        $bot = $this->registrar->bot($botName);
        $driver = $this->registrar->connection($threadId->connection);

        while (($batch = $this->batch($botName, $threadId)) !== []) {
            $this->processMessages($bot, $driver, $batch);

            $this->complete($botName, $threadId, count($batch));
        }
    }

    public function process(Bot $bot, Driver $driver, Action|Reaction|Command $event): void
    {
        $this->store->withThreadLock($event->threadId, function () use ($bot, $driver, $event): void {
            if ($event->id !== null && $this->store->wasProcessed($event->threadId->connection, $event->id, $bot->name)) {
                return;
            }

            $this->router->route($bot, $event, new Thread(
                $event->threadId,
                $driver,
                $this->store,
                $event->author,
                $event->isDirectMessage,
                $bot->name,
                $event->id,
            ));

            if ($event->id !== null) {
                $this->store->markProcessed($event->threadId->connection, $event->id, $bot->name);
            }
        });
    }

    public function release(string $bot, ThreadId $threadId): void
    {
        $this->store->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId): void {
            $state = $this->store->concurrencyState($bot, $threadId);

            if ($state['messages'] === []) {
                $this->store->forgetConcurrencyState($bot, $threadId);
            } else {
                $state['scheduled'] = false;
                $this->store->putConcurrencyState($bot, $threadId, $state);
            }
        });
    }

    /**
     * @param  array{scheduled: bool, messages: array<int, Message>}  $state
     */
    protected function append(array &$state, Message $message): void
    {
        $deduplicationId = $message->deduplicationId();
        $isPending = $deduplicationId !== null && array_any(
            $state['messages'],
            fn (Message $pending): bool => $pending->deduplicationId() === $deduplicationId,
        );

        if (! $isPending) {
            $state['messages'][] = $message;
        }
    }

    /**
     * @param  array<int, Message>  $batch
     */
    protected function processMessages(Bot $bot, Driver $driver, array $batch): void
    {
        $this->store->withThreadLock($batch[0]->threadId, function () use ($batch, $bot, $driver): void {
            $messages = collect($batch)
                ->filter(function (Message $message) use ($bot): bool {
                    $deduplicationId = $message->deduplicationId();

                    return $deduplicationId === null || ! $this->store->wasProcessed($message->threadId->connection, $deduplicationId, $bot->name);
                })
                ->values()
                ->all();

            $message = array_pop($messages);

            if (! $message instanceof Message) {
                return;
            }

            $this->router->route(
                $bot,
                $message,
                new Thread($message->threadId, $driver, $this->store, $message->author, $message->isDirectMessage, $bot->name, $message->id),
                $messages,
            );

            foreach ([...$messages, $message] as $processed) {
                if (($deduplicationId = $processed->deduplicationId()) !== null) {
                    $this->store->markProcessed($processed->threadId->connection, $deduplicationId, $bot->name);
                }
            }
        });
    }

    /**
     * @return array<int, Message>
     */
    protected function batch(string $bot, ThreadId $threadId): array
    {
        return $this->store->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId): array {
            $state = $this->store->concurrencyState($bot, $threadId);

            if ($state['messages'] === []) {
                $this->store->forgetConcurrencyState($bot, $threadId);
            }

            return $state['messages'];
        });
    }

    protected function complete(string $bot, ThreadId $threadId, int $processed): void
    {
        $this->store->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $processed): void {
            $state = $this->store->concurrencyState($bot, $threadId);
            $state['messages'] = array_slice($state['messages'], $processed);

            $this->store->putConcurrencyState($bot, $threadId, $state);
        });
    }
}
