<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Console\BotMakeCommand;
use Laravel\Converse\Console\ListenCommand;
use Laravel\Converse\Http\Controllers\WebhookController;
use Override;

class ConverseServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__.'/../config/converse.php', 'converse',
        );

        $this->app->singleton(ConverseManager::class, fn (Application $app): ConverseManager => new ConverseManager($app));

        $this->app->singleton(BotRegistrar::class);
        $this->app->singleton(AgentContext::class);
    }

    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerBots();

        if ($this->app->runningInConsole()) {
            $this->registerPublishing();
            $this->registerCommands();
        }
    }

    protected function registerRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::post('/converse/{bot}/{connection}', WebhookController::class)->name('converse.webhook');
    }

    protected function registerBots(): void
    {
        if (file_exists($bots = $this->app->basePath('routes/bots.php'))) {
            require $bots;
        }
    }

    protected function registerPublishing(): void
    {
        $this->publishes([
            __DIR__.'/../config/converse.php' => config_path('converse.php'),
        ], 'converse-config');

        $this->publishes([
            __DIR__.'/../routes/bots.php' => base_path('routes/bots.php'),
        ], 'converse-bots');
    }

    protected function registerCommands(): void
    {
        $this->commands([
            BotMakeCommand::class,
            ListenCommand::class,
        ]);
    }
}
