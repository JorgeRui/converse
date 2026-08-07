<?php

declare(strict_types=1);

namespace Laravel\Package\Tests;

use Illuminate\Foundation\Application;
use Laravel\Package\LaravelPackage;
use Laravel\Package\LaravelPackageServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        LaravelPackage::$authUsing = fn (): bool => true;
    }

    protected function tearDown(): void
    {
        LaravelPackage::$authUsing = null;

        parent::tearDown();
    }

    /**
     * Get the package providers.
     *
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            LaravelPackageServiceProvider::class,
        ];
    }
}
