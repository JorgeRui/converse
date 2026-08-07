<?php

declare(strict_types=1);

namespace Laravel\Converse\Tests;

use Illuminate\Foundation\Application;
use Laravel\Ai\AiServiceProvider;
use Laravel\Converse\ConverseServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
    }

    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            AiServiceProvider::class,
            ConverseServiceProvider::class,
        ];
    }
}
