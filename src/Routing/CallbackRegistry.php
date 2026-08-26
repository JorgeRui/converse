<?php

declare(strict_types=1);

namespace Laravel\Converse\Routing;

use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;
use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\ValueObjects\ActionCallback;

class CallbackRegistry
{
    public const string PREFIX = '__cb:';

    public function __construct(protected Factory $cache) {}

    public function register(Card $card): void
    {
        $this->registerElements($card->children);
    }

    public function resolve(?string $value): ?ActionCallback
    {
        if ($value === null || ! str_starts_with($value, self::PREFIX)) {
            return null;
        }

        $callback = $this->cache()->get('laravel_converse:callback:'.substr($value, strlen(self::PREFIX)));

        return $callback instanceof ActionCallback ? $callback : null;
    }

    /** @param  array<int, CardElement>  $elements */
    protected function registerElements(array $elements): void
    {
        foreach ($elements as $element) {
            if ($element instanceof Section) {
                $this->registerElements($element->children);
            }

            if ($element instanceof Actions) {
                foreach ($element->children as $action) {
                    $this->registerAction($action);
                }
            }
        }
    }

    protected function registerAction(ActionElement $action): void
    {
        if (! $action instanceof Button || $action->callbackUrl === null) {
            return;
        }

        if ($action->value !== null && str_starts_with($action->value, self::PREFIX)) {
            return;
        }

        $token = Str::random(32);

        $this->cache()->put(
            'laravel_converse:callback:'.$token,
            new ActionCallback($action->callbackUrl, $action->value),
            config()->integer('converse.callbacks.ttl', 60 * 60 * 24 * 30),
        );

        $action->value = self::PREFIX.$token;
    }

    protected function cache(): Repository
    {
        return $this->cache->store(config('converse.cache.store'));
    }
}
