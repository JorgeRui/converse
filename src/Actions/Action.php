<?php

declare(strict_types=1);

namespace Laravel\Converse\Actions;

use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Enums\Capability;
use Laravel\Converse\Exceptions\UnsupportedCapabilityException;
use Laravel\Converse\Thread;
use Laravel\Converse\ValueObjects\Markdown;

abstract class Action
{
    /**
     * @template TDriver of Driver
     *
     * @param  class-string<TDriver>  $contract
     * @return TDriver
     */
    protected function driverFor(Thread $thread, string $contract, Capability ...$capabilities): Driver
    {
        if (! $thread->driver() instanceof $contract) {
            throw $this->unsupported($thread, ...$capabilities);
        }

        return $thread->driver();
    }

    /**
     * @template TDriver of Driver
     *
     * @param  class-string<TDriver>  $contract
     * @return TDriver|null
     */
    protected function optionalDriverFor(Thread $thread, string $contract): ?Driver
    {
        return $thread->driver() instanceof $contract ? $thread->driver() : null;
    }

    protected function unsupported(Thread $thread, Capability ...$capabilities): UnsupportedCapabilityException
    {
        return new UnsupportedCapabilityException(sprintf(
            'The [%s] connection does not support %s.',
            $thread->threadId()->connection,
            collect($capabilities)->map->label()->implode(' or '),
        ));
    }

    protected function textFor(Card|Markdown|string $content): string
    {
        return $content instanceof Card ? $content->fallbackText() : (string) $content;
    }
}
