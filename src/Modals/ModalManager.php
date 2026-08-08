<?php

declare(strict_types=1);

namespace Laravel\Converse\Modals;

use Closure;
use Illuminate\Contracts\Container\Container;
use Laravel\Converse\Action;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Command;
use Laravel\Converse\ModalSubmission;
use Laravel\Converse\OptionsLoad;
use RuntimeException;

class ModalManager
{
    public function __construct(protected Container $container, protected BotRegistrar $registrar) {}

    public function resolve(Bot $bot, Action|Command $trigger): ?Modal
    {
        $resolver = $bot->modalFor($trigger);

        if ($resolver === null || $resolver instanceof Modal) {
            return $resolver;
        }

        $user = $this->registrar->resolveUser($trigger->author, $trigger->threadId->connection);
        $parameters = $trigger instanceof Action
            ? compact('trigger', 'user') + ['event' => $trigger, 'action' => $trigger]
            : compact('trigger', 'user') + ['event' => $trigger, 'command' => $trigger];
        $modal = $this->container->call($resolver, $parameters);

        if (! $modal instanceof Modal) {
            throw new RuntimeException("Modal trigger [{$this->triggerId($trigger)}] did not resolve a modal.");
        }

        return $modal;
    }

    public function validate(Bot $bot, ModalSubmission $submission): ?ModalResponse
    {
        $validator = $bot->modalValidator($submission->modalId);

        if ($validator === null) {
            return null;
        }

        $result = $this->call($validator, [
            'submission' => $submission,
            'event' => $submission,
            'user' => $submission->user(),
        ]);

        if (is_array($result)) {
            if ($result === []) {
                return null;
            }

            /** @var array<string, string> $result */
            return ModalResponse::errors($result);
        }

        if ($result !== null && ! $result instanceof ModalResponse) {
            throw new RuntimeException("Modal validator [{$submission->modalId}] must return a modal response, errors array, or null.");
        }

        return $result;
    }

    /** @return array<int, SelectOption|OptionGroup> */
    public function options(Bot $bot, OptionsLoad $event): array
    {
        $handler = $bot->optionsLoadHandler($event->inputId, $event->modalId);

        if ($handler === null) {
            return [];
        }

        $result = $this->call($handler, [
            'options' => $event,
            'event' => $event,
            'user' => $event->user(),
        ]);
        $items = is_iterable($result) ? collect($result)->values()->all() : [];

        foreach ($items as $item) {
            if (! $item instanceof SelectOption && ! $item instanceof OptionGroup) {
                throw new RuntimeException("Options loader [{$event->inputId}] must return select options or option groups.");
            }
        }

        return $items;
    }

    /**
     * @param  Closure|string|array<int, string>  $handler
     * @param  array<string, mixed>  $parameters
     */
    protected function call(Closure|string|array $handler, array $parameters): mixed
    {
        return $this->container->call(match (true) {
            is_string($handler) => $this->container->make($handler),
            is_array($handler) => [$this->container->make($handler[0]), $handler[1]],
            default => $handler,
        }, $parameters);
    }

    protected function triggerId(Action|Command $trigger): string
    {
        return $trigger instanceof Action ? $trigger->actionId : $trigger->command;
    }
}
