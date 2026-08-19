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
use Laravel\Converse\MessageDeleted;
use Laravel\Converse\MessageUpdated;
use Laravel\Converse\Reaction;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\State\ThreadStore;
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

    public function dispatch(Bot $bot, Driver $driver, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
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

        $owner = $this->store->withConcurrencyLock($bot->name, $message->threadId, function () use ($bot, $message): ?string {
            $state = $this->store->concurrencyState($bot->name, $message->threadId);
            $appended = $this->append($state, $message);

            if ($state['scheduled']) {
                $this->store->putConcurrencyState($bot->name, $message->threadId, $state);

                if ($appended && $state['claimed'] && $bot->isAgentBot()) {
                    $this->store->bumpSteerEpoch($bot->name, $message->threadId);
                }

                return null;
            }

            $state['scheduled'] = true;
            $state['claimed'] = false;
            $state['owner'] = bin2hex(random_bytes(16));

            $this->store->putConcurrencyState($bot->name, $message->threadId, $state);

            return $state['owner'];
        });

        if ($owner === null) {
            return;
        }

        $debounce = $bot->debounceMilliseconds();

        try {
            $job = new ProcessPendingMessages($bot->name, $message->threadId, $owner);

            if ($debounce > 0) {
                $job->delay(Date::now()->addMilliseconds($debounce));
            }

            $this->bus->dispatch($job);
        } catch (Throwable $throwable) {
            $this->release($bot->name, $message->threadId, $owner);

            throw $throwable;
        }
    }

    public function processPending(string $botName, ThreadId $threadId, ?string $owner = null): void
    {
        if (! $this->claim($botName, $threadId, $owner)) {
            return;
        }

        $batch = $this->batch($botName, $threadId, $owner);

        if ($batch === null) {
            return;
        }

        $bot = $this->registrar->registered($botName);
        $driver = $this->registrar->connectionFor($botName, $threadId->connection);

        do {
            if (! $this->processMessages($bot, $driver, $batch)) {
                $this->complete($botName, $threadId, count($batch), $owner);
            }
        } while (($batch = $this->batch($botName, $threadId, $owner)) !== null);
    }

    public function process(Bot $bot, Driver $driver, MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        $this->store->withThreadLock($event->threadId, function () use ($bot, $event): void {
            if ($event->id !== null && $this->store->wasProcessed($event->threadId->connection, $event->id, $bot->name)) {
                return;
            }

            $this->router->route($bot, $event, $this->registrar->threadFor(
                $event->threadId,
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

    public function release(string $bot, ThreadId $threadId, ?string $owner = null): void
    {
        $this->store->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $owner): void {
            $state = $this->store->concurrencyState($bot, $threadId);

            if (! $state['scheduled'] || $state['owner'] !== $owner) {
                return;
            }

            if ($state['messages'] === []) {
                $this->store->forgetConcurrencyState($bot, $threadId);
            } else {
                $state['scheduled'] = false;
                $state['claimed'] = false;
                $state['owner'] = null;
                $this->store->putConcurrencyState($bot, $threadId, $state);
            }
        });
    }

    /**
     * @param  array{scheduled: bool, claimed: bool, messages: array<int, Message>, owner: string|null}  $state
     */
    protected function append(array &$state, Message $message): bool
    {
        $deduplicationId = $message->deduplicationId();
        $isPending = $deduplicationId !== null && array_any(
            $state['messages'],
            fn (Message $pending): bool => $pending->deduplicationId() === $deduplicationId,
        );

        if (! $isPending) {
            $state['messages'][] = $message;
        }

        return ! $isPending;
    }

    /**
     * @param  array<int, Message>  $batch
     */
    protected function processMessages(Bot $bot, Driver $driver, array $batch): bool
    {
        return (bool) $this->store->withThreadLock($batch[0]->threadId, function () use ($batch, $bot): bool {
            $messages = collect($batch)
                ->filter(function (Message $message) use ($bot): bool {
                    $deduplicationId = $message->deduplicationId();

                    return $deduplicationId === null || ! $this->store->wasProcessed($message->threadId->connection, $deduplicationId, $bot->name);
                })
                ->values()
                ->all();

            $message = array_pop($messages);

            if (! $message instanceof Message) {
                return false;
            }

            try {
                $this->router->route(
                    $bot,
                    $message,
                    $this->registrar->threadFor($message->threadId, $message->author, $message->isDirectMessage, $bot->name, $message->id),
                    $messages,
                );
            } catch (Steered) {
                return true;
            }

            foreach ([...$messages, $message] as $processed) {
                if (($deduplicationId = $processed->deduplicationId()) !== null) {
                    $this->store->markProcessed($processed->threadId->connection, $deduplicationId, $bot->name);
                }
            }

            return false;
        });
    }

    /**
     * @return array<int, Message>|null
     */
    protected function batch(string $bot, ThreadId $threadId, ?string $owner): ?array
    {
        return $this->store->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $owner): ?array {
            $state = $this->store->concurrencyState($bot, $threadId);

            if (! $state['scheduled'] || $state['owner'] !== $owner) {
                return null;
            }

            if ($state['messages'] === []) {
                $this->store->forgetConcurrencyState($bot, $threadId);

                return null;
            }

            return $state['messages'];
        });
    }

    protected function claim(string $bot, ThreadId $threadId, ?string $owner): bool
    {
        return $this->store->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $owner): bool {
            $state = $this->store->concurrencyState($bot, $threadId);

            if (! $state['scheduled'] || $state['claimed'] || $state['owner'] !== $owner) {
                return false;
            }

            $state['claimed'] = true;
            $this->store->putConcurrencyState($bot, $threadId, $state);

            return true;
        });
    }

    protected function complete(string $bot, ThreadId $threadId, int $processed, ?string $owner): void
    {
        $this->store->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $processed, $owner): void {
            $state = $this->store->concurrencyState($bot, $threadId);

            if (! $state['scheduled'] || $state['owner'] !== $owner) {
                return;
            }

            $state['messages'] = array_slice($state['messages'], $processed);

            $this->store->putConcurrencyState($bot, $threadId, $state);
        });
    }
}
