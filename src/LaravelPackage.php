<?php

declare(strict_types=1);

namespace Laravel\Package;

use Closure;
use Illuminate\Http\Request;

class LaravelPackage
{
    /**
     * The callback that should be used to authenticate LaravelPackage users.
     */
    public static ?Closure $authUsing = null;

    /**
     * Determine if the given request can access the LaravelPackage dashboard.
     */
    public static function check(Request $request): bool
    {
        $callback = static::$authUsing ?? fn (): bool => app()->environment('local');

        return (bool) $callback($request);
    }

    /**
     * Set the callback that should be used to authenticate LaravelPackage users.
     */
    public static function auth(Closure $callback): self
    {
        static::$authUsing = $callback;

        return new self;
    }
}
