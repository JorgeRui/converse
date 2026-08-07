<?php

declare(strict_types=1);

namespace Laravel\Package\Console;

use Illuminate\Console\Command;

class InstallCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'laravel-package:install';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Install LaravelPackage';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->components->info('LaravelPackage installed successfully.');

        return self::SUCCESS;
    }
}
