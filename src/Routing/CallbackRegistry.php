<?php

declare(strict_types=1);

namespace Laravel\Converse\Routing;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;
use Laravel\Converse\ActionCallback;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Exceptions\InvalidActionCallbackException;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

class CallbackRegistry
{
    public const string PREFIX = '__cb:';

    public function __construct(protected Factory $cache, protected ThreadContext $context) {}

    public function register(Card $card): void
    {
        $this->registerElements($card->children(), $this->context->thread()?->forChannel(), $this->context->bot());
    }

    public function resolve(Action $action, ?string $bot = null): ?ActionCallback
    {
        $token = $this->token($action->value());

        if ($token === null) {
            return null;
        }

        $callback = $this->get($token);

        if (! $callback instanceof ActionCallback || ! $callback->matches($action, $bot)) {
            return null;
        }

        if ($callback->isOnce()) {
            $this->cache()->forget($this->key($token));
        }

        return $callback;
    }

    protected function token(?string $value): ?string
    {
        return $value !== null && Str::startsWith($value, static::PREFIX) ? Str::after($value, static::PREFIX) : null;
    }

    protected function find(?string $value): ?ActionCallback
    {
        $token = $this->token($value);

        return $token === null ? null : $this->get($token);
    }

    protected function get(string $token): ?ActionCallback
    {
        $callback = rescue(fn (): mixed => $this->cache()->get($this->key($token)), report: false);

        return $callback instanceof ActionCallback ? $callback : null;
    }

    /** @param  array<int, CardElement>  $elements */
    protected function registerElements(array $elements, ?Thread $channel, ?string $bot): void
    {
        foreach ($elements as $element) {
            if ($element instanceof Section) {
                $this->registerElements($element->children(), $channel, $bot);
            }

            if ($element instanceof Actions) {
                collect($element->children())->each(fn (ActionElement $action) => $this->registerAction($action, $channel, $bot));
            }
        }
    }

    protected function registerAction(ActionElement $action, ?Thread $channel, ?string $bot): void
    {
        if (! $action instanceof Button || $action->callbackUrl() === null) {
            return;
        }

        if (! $channel instanceof Thread) {
            throw new InvalidActionCallbackException('A portable card callback button may only be rendered while sending to a thread.');
        }

        $registered = $this->find($action->value());

        if ($registered instanceof ActionCallback && $registered->channel()->encode() === $channel->encode() && $registered->bot() === $bot) {
            return;
        }

        $token = Str::random(32);

        $this->cache()->put(
            $this->key($token),
            new ActionCallback($action->callbackUrl(), $this->value($action, $registered), $channel, $action->id(), $bot, $action->isOnce()),
            config()->integer('converse.callbacks.ttl', 60 * 60 * 24 * 30),
        );

        $action->withValue(static::PREFIX.$token);
    }

    protected function value(Button $action, ?ActionCallback $registered): ?string
    {
        if ($registered instanceof ActionCallback) {
            return $registered->value();
        }

        return $action->value() !== null && Str::startsWith($action->value(), static::PREFIX) ? null : $action->value();
    }

    protected function key(string $token): string
    {
        return 'laravel_converse:callback:'.hash('sha256', $token);
    }

    protected function cache(): Repository
    {
        return $this->cache->store(config('converse.cache.store'));
    }
}
