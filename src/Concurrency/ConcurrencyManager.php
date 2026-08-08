<?php

declare(strict_types=1);

namespace Laravel\Converse\Concurrency;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Laravel\Converse\Action;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Command;
use Laravel\Converse\Contracts\Driver;
use Laravel\Converse\Jobs\ProcessPendingMessages;
use Laravel\Converse\Message;
use Laravel\Converse\ModalClosed;
use Laravel\Converse\ModalSubmission;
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

    public function dispatch(Bot $bot, Driver $driver, Message|Action|Reaction|Command|ModalSubmission|ModalClosed $event): void
    {
        $event instanceof Message
            ? $this->enqueue($bot, $driver, $event)
            : $this->process($bot, $driver, $event);
    }

    public function enqueue(Bot $bot, Driver $driver, Message $message): void
    {
        if ($message->id !== null && $this->store->wasProcessed($driver->connection(), $message->id)) {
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
        } catch (Throwable $exception) {
            $this->release($bot->name, $message->threadId);

            throw $exception;
        }
    }

    public function processPending(string $botName, ThreadId $threadId): void
    {
        $bot = $this->registrar->bot($botName);
        $driver = $this->registrar->connection($threadId->connection);

        while (($batch = $this->batch($botName, $threadId)) !== []) {
            $this->processMessages($bot, $driver, $batch);

            $this->complete($botName, $threadId, array_column($batch, 'id'));
        }
    }

    public function process(Bot $bot, Driver $driver, Action|Reaction|Command|ModalSubmission|ModalClosed $event): void
    {
        $this->store->withThreadLock($event->threadId, function () use ($bot, $driver, $event): void {
            if ($event->id !== null && $this->store->wasProcessed($driver->connection(), $event->id)) {
                return;
            }

            $this->router->route($bot, $event, new Thread($event->threadId, $driver, $this->store, $event->author));

            if ($event->id !== null) {
                $this->store->markProcessed($driver->connection(), $event->id);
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
     * @param  array{scheduled: bool, messages: array<int, array{id: string, message: Message}>}  $state
     */
    protected function append(array &$state, Message $message): void
    {
        $isPending = $message->id !== null && collect($state['messages'])->contains(
            fn (array $entry): bool => $entry['message']->id === $message->id,
        );

        if (! $isPending) {
            $state['messages'][] = [
                'id' => (string) Str::uuid(),
                'message' => $message,
            ];
        }
    }

    /**
     * @param  array<int, array{id: string, message: Message}>  $batch
     */
    protected function processMessages(Bot $bot, Driver $driver, array $batch): void
    {
        $this->store->withThreadLock($batch[0]['message']->threadId, function () use ($batch, $bot, $driver): void {
            $messages = collect($batch)
                ->pluck('message')
                ->filter(fn (Message $message): bool => $message->id === null || ! $this->store->wasProcessed($driver->connection(), $message->id))
                ->values()
                ->all();

            $message = array_pop($messages);

            if (! $message instanceof Message) {
                return;
            }

            $this->router->route(
                $bot,
                $message,
                new Thread($message->threadId, $driver, $this->store, $message->author, $message->isDirectMessage),
                new MessageContext($messages),
            );

            foreach ([...$messages, $message] as $processed) {
                if ($processed->id !== null) {
                    $this->store->markProcessed($driver->connection(), $processed->id);
                }
            }
        });
    }

    /**
     * @return array<int, array{id: string, message: Message}>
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

    /**
     * @param  array<int, string>  $ids
     */
    protected function complete(string $bot, ThreadId $threadId, array $ids): void
    {
        $this->store->withConcurrencyLock($bot, $threadId, function () use ($bot, $threadId, $ids): void {
            $state = $this->store->concurrencyState($bot, $threadId);
            $state['messages'] = array_values(array_filter(
                $state['messages'],
                fn (array $entry): bool => ! in_array($entry['id'], $ids, true),
            ));

            $this->store->putConcurrencyState($bot, $threadId, $state);
        });
    }
}
