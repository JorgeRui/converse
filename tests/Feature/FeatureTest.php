<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Laravel\Package\LaravelPackage;

test('web routes can be reached', function () {
    $response = $this->get('/laravel-package/hello');

    $response->assertStatus(200);
    $response->assertSee('Hello World!');
});

test('api routes can be reached', function () {
    $response = $this->get('/laravel-package/api/stats');

    $response->assertStatus(200);
    $response->assertJson([
        'message' => 'success',
    ]);
});

test('dashboard can be rendered', function () {
    $response = $this->get('/laravel-package');

    $response->assertStatus(200);
    $response->assertSee('<h1>Laravel Package - Laravel</h1>', false);
});

test('dashboard is not accessible to unauthorized users', function () {
    LaravelPackage::$authUsing = fn (): bool => false;

    $this->get('/laravel-package')->assertForbidden();
});

test('the package configuration is merged', function () {
    expect(config('laravel-package.path'))->toBe('laravel-package')
        ->and(config('laravel-package.middleware'))->toBe(['web']);
});

test('the package views and translations are registered', function () {
    expect(view()->exists('laravel-package::layout'))->toBeTrue()
        ->and(trans('laravel-package::messages.installed'))->toBe('LaravelPackage installed successfully.');
});

test('the install command can be run', function () {
    $this->artisan('laravel-package:install')
        ->expectsOutputToContain('LaravelPackage installed successfully.')
        ->assertSuccessful();
});

test('the publishable resources are registered', function () {
    expect(array_keys(ServiceProvider::$publishGroups))->toContain(
        'laravel-package-assets',
        'laravel-package-config',
        'laravel-package-lang',
        'laravel-package-migrations',
        'laravel-package-views',
    );
});
