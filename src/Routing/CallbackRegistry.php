<?php

declare(strict_types=1);

namespace Laravel\Converse\Routing;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Exceptions\InvalidActionCallbackException;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\ValueObjects\ActionCallback;
use Laravel\Converse\ValueObjects\ChannelId;

class CallbackRegistry
{
    public const string PREFIX = '__cb:';

    public function __construct(protected Factory $cache, protected ThreadContext $context) {}

    public function register(Card $card): void
    {
        $this->registerElements($card->children, $this->context->threadId()?->channelId());
    }

    public function resolve(Action $action): ?ActionCallback
    {
        $callback = $this->find($action->value);

        return $callback instanceof ActionCallback && $callback->matches($action) ? $callback : null;
    }

    protected function find(?string $value): ?ActionCallback
    {
        if ($value === null || ! Str::startsWith($value, self::PREFIX)) {
            return null;
        }

        $callback = $this->cache()->get($this->key(Str::after($value, self::PREFIX)));

        return $callback instanceof ActionCallback ? $callback : null;
    }

    /** @param  array<int, CardElement>  $elements */
    protected function registerElements(array $elements, ?ChannelId $channelId): void
    {
        foreach ($elements as $element) {
            if ($element instanceof Section) {
                $this->registerElements($element->children, $channelId);
            }

            if ($element instanceof Actions) {
                collect($element->children)->each(fn (ActionElement $action) => $this->registerAction($action, $channelId));
            }
        }
    }

    protected function registerAction(ActionElement $action, ?ChannelId $channelId): void
    {
        if (! $action instanceof Button || $action->callbackUrl === null) {
            return;
        }

        if (! $channelId instanceof ChannelId) {
            throw new InvalidActionCallbackException('A portable card callback button may only be rendered while sending to a thread.');
        }

        $registered = $this->find($action->value);

        if ($registered instanceof ActionCallback && $registered->channelId->encode() === $channelId->encode()) {
            return;
        }

        $token = Str::random(32);

        $this->cache()->put(
            $this->key($token),
            new ActionCallback($action->callbackUrl, $this->value($action, $registered), $channelId, $action->id),
            config()->integer('converse.callbacks.ttl', 60 * 60 * 24 * 30),
        );

        $action->value = self::PREFIX.$token;
    }

    protected function value(Button $action, ?ActionCallback $registered): ?string
    {
        if ($registered instanceof ActionCallback) {
            return $registered->value;
        }

        return $action->value !== null && Str::startsWith($action->value, self::PREFIX) ? null : $action->value;
    }

    protected function key(string $token): string
    {
        return 'laravel_converse:callback:'.$token;
    }

    protected function cache(): Repository
    {
        return $this->cache->store(config('converse.cache.store'));
    }
}
