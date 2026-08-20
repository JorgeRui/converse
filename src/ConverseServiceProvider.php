<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\DevCommands;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Callbacks\CallbackRegistry;
use Laravel\Converse\Console\BotMakeCommand;
use Laravel\Converse\Console\ListenCommand;
use Laravel\Converse\Contracts\ConversationStore;
use Laravel\Converse\Contracts\Drivers\SupportsListening;
use Laravel\Converse\Http\Controllers\WebhookController;
use Laravel\Converse\Storage\ConversationStoreManager;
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
        $this->app->singleton(CallbackRegistry::class);
        $this->app->singleton(ConversationStoreManager::class);
        $this->app->singleton(ConversationStore::class, fn (Application $app): ConversationStore => $app->make(ConversationStoreManager::class)->store());
    }

    public function boot(): void
    {
        if (ConverseManager::$runsMigrations) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        $this->registerRoutes();
        $this->registerBots();

        if ($this->app->runningInConsole()) {
            $this->registerPublishing();
            $this->registerCommands();
            $this->app->booted(function (): void {
                $this->registerDevCommands();
            });
        }
    }

    protected function registerRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }

        Route::match(['GET', 'POST'], '/converse/{bot}/{connection}', WebhookController::class)->name('converse.webhook');
    }

    protected function registerBots(): void
    {
        if (file_exists($bot = $this->app->basePath('routes/bot.php'))) {
            require $bot;
        }
    }

    protected function registerPublishing(): void
    {
        $this->publishes([
            __DIR__.'/../config/converse.php' => config_path('converse.php'),
        ], 'converse-config');

        $this->publishes([
            __DIR__.'/../routes/bot.php' => base_path('routes/bot.php'),
        ], 'converse-bots');

        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'converse-migrations');
    }

    protected function registerCommands(): void
    {
        $this->commands([
            BotMakeCommand::class,
            ListenCommand::class,
        ]);
    }

    protected function registerDevCommands(): void
    {
        $registrar = $this->app->make(BotRegistrar::class);

        foreach ($registrar->bots() as $bot) {
            foreach ($bot->connectionNames() as $connection) {
                if ($registrar->connection($connection) instanceof SupportsListening) {
                    DevCommands::artisan('converse:listen', 'converse');

                    return;
                }
            }
        }
    }
}
