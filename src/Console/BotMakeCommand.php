<?php

declare(strict_types=1);

namespace Laravel\Converse\Console;

use Illuminate\Console\GeneratorCommand;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'make:bot')]
class BotMakeCommand extends GeneratorCommand
{
    /**
     * @var string
     */
    protected $name = 'make:bot';

    /**
     * @var string
     */
    protected $description = 'Create a new Converse bot handler class';

    /**
     * @var string
     */
    protected $type = 'Bot';

    protected function getStub(): string
    {
        return __DIR__.'/../../stubs/bot.stub';
    }

    /**
     * @param  string  $rootNamespace
     */
    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\Bots';
    }
}
