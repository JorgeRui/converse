<?php

declare(strict_types=1);

namespace Laravel\Package;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Package\Console\InstallCommand;

class LaravelPackageServiceProvider extends ServiceProvider
{
    /**
     * Register any package services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/laravel-package.php', 'laravel-package',
        );
    }

    /**
     * Bootstrap any package services.
     */
    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerResources();
        $this->registerPublishing();
        $this->registerCommands();
    }

    /**
     * Register the package routes.
     */
    protected function registerRoutes(): void
    {
        Route::group([
            'domain' => config('laravel-package.domain'),
            'middleware' => config('laravel-package.middleware', 'web'),
            'prefix' => config('laravel-package.path'),
        ], function (): void {
            $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        });
    }

    /**
     * Register the package resources.
     */
    protected function registerResources(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'laravel-package');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'laravel-package');
    }

    /**
     * Register the package's publishable resources.
     */
    protected function registerPublishing(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'laravel-package-migrations');

        $this->publishes([
            __DIR__.'/../public' => public_path('vendor/laravel-package'),
        ], ['laravel-package-assets', 'laravel-assets']);

        $this->publishes([
            __DIR__.'/../config/laravel-package.php' => config_path('laravel-package.php'),
        ], 'laravel-package-config');

        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/laravel-package'),
        ], 'laravel-package-views');

        $this->publishes([
            __DIR__.'/../lang' => $this->app->langPath('vendor/laravel-package'),
        ], 'laravel-package-lang');
    }

    /**
     * Register the package's commands.
     */
    protected function registerCommands(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands([
            InstallCommand::class,
        ]);
    }
}
