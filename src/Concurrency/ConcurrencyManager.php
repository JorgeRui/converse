<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Date;
use Laravel\Converse\Action;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Message;
use Laravel\Converse\MessageDeleted;
use Laravel\Converse\MessageUpdated;
use Laravel\Converse\Reaction;
use Laravel\Converse\Routing\EventRouter;
use Laravel\Converse\ThreadId;
use Throwable;

class ConcurrencyManager
{
    public function __construct(
        protected BotRegistrar $registrar,
        protected ThreadCoordinator $coordinator,
        protected ConversationStore $conversations,
        protected EventRouter $router,
        protected Dispatcher $bus,
    ) {}

    public function dispatch(Bot $bot, Driver $driver, Message|MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        if ($event instanceof Message) {
            $this->enqueue($bot, $driver, $event);

            return;
        }

        $this->process($bot, $driver, $event);
    }

    public function enqueue(Bot $bot, Driver $driver, Message $message): void
    {
        $deduplicationId = $message->deduplicationId();

        if ($deduplicationId !== null && $this->coordinator->wasProcessed($message->threadId->connection, $deduplicationId, $bot->name)) {
            return;
        }

        $owner = $this->coordinator->withConcurrencyLock($bot->name, $message->threadId, function () use ($bot, $message): ?string {
            $appended = $this->conversations->appendUserMessage($bot->name, $message);

            $state = $this->coordinator->concurrencyState($bot->name, $message->threadId);

            if ($state['scheduled']) {
                if ($appended && $state['claimed'] && $bot->isAgentBot()) {
                    $this->coordinator->bumpSteerEpoch($bot->name, $message->threadId);
                }

                return null;
            }

            if (! $appended && ! $this->conversations->hasPendingMessages($bot->name, $message->threadId)) {
                return null;
            }

            $state = ['scheduled' => true, 'claimed' => false, 'owner' => bin2hex(random_bytes(16))];

            $this->coordinator->putConcurrencyState($bot->name, $message->threadId, $state);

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
                $this->complete($botName, $threadId, $batch, $owner);
            }
        } while (($batch = $this->batch($botName, $threadId, $owner)) !== null);
    }

    public function process(Bot $bot, Driver $driver, MessageUpdated|MessageDeleted|Action|Reaction|Command $event): void
    {
        $this->coordinator->withThreadLock($event->threadId, function () use ($bot, $event): void {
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
                $event->author,
                $event->isDirectMessage,
                $bot->name,
                $event->id,
            ));

            if ($event->id !== null) {
                $this->coordinator->markProcessed($event->threadId->connection, $event->id, $bot->name);
            }
        });
    }

    public function release(string $bot, ThreadId $threadId, ?string $owner = null): void
    {
        $this->coordinator->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $owner): void {
            $state = $this->coordinator->concurrencyState($bot, $threadId);

            if (! $state['scheduled'] || $state['owner'] !== $owner) {
                return;
            }

            $this->coordinator->forgetConcurrencyState($bot, $threadId);
        });
    }

    /**
     * @param  array<int, Message>  $batch
     */
    protected function processMessages(Bot $bot, Driver $driver, array $batch): bool
    {
        return (bool) $this->coordinator->withThreadLock($batch[0]->threadId, function () use ($batch, $bot): bool {
            $messages = collect($batch)
                ->filter(function (Message $message) use ($bot): bool {
                    $deduplicationId = $message->deduplicationId();

                    return $deduplicationId === null || ! $this->coordinator->wasProcessed($message->threadId->connection, $deduplicationId, $bot->name);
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
                    $this->coordinator->markProcessed($processed->threadId->connection, $deduplicationId, $bot->name);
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
        return $this->coordinator->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $owner): ?array {
            $state = $this->coordinator->concurrencyState($bot, $threadId);

            if (! $state['scheduled'] || $state['owner'] !== $owner) {
                return null;
            }

            $pending = $this->conversations->pendingMessages($bot, $threadId);

            if ($pending === []) {
                $this->coordinator->forgetConcurrencyState($bot, $threadId);

                return null;
            }

            return $pending;
        });
    }

    protected function claim(string $bot, ThreadId $threadId, ?string $owner): bool
    {
        return $this->coordinator->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $owner): bool {
            $state = $this->coordinator->concurrencyState($bot, $threadId);

            if (! $state['scheduled'] || $state['claimed'] || $state['owner'] !== $owner) {
                return false;
            }

            $state['claimed'] = true;
            $this->coordinator->putConcurrencyState($bot, $threadId, $state);

            return true;
        });
    }

    /**
     * @param  array<int, Message>  $batch
     */
    protected function complete(string $bot, ThreadId $threadId, array $batch, ?string $owner): void
    {
        $this->coordinator->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $batch, $owner): void {
            $state = $this->coordinator->concurrencyState($bot, $threadId);

            if (! $state['scheduled'] || $state['owner'] !== $owner) {
                return;
            }

            $this->conversations->completePendingMessages($bot, $threadId, $batch);
        });
    }
}
