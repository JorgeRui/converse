<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Package\LaravelPackage;

it('authorizes the dashboard using the given callback', function () {
    LaravelPackage::auth(fn (Request $request): bool => $request->query('token') === 'secret');

    expect(LaravelPackage::check(Request::create('/laravel-package?token=secret')))->toBeTrue()
        ->and(LaravelPackage::check(Request::create('/laravel-package')))->toBeFalse();
});

it('falls back to the local environment when no callback is set', function () {
    LaravelPackage::$authUsing = null;

    expect(LaravelPackage::check(Request::create('/laravel-package')))->toBeFalse();

    $this->app['env'] = 'local';

    expect(LaravelPackage::check(Request::create('/laravel-package')))->toBeTrue();
});
