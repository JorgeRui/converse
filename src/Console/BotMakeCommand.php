<?php

declare(strict_types=1);

namespace Laravel\Converse\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\GeneratorCommand;
use Override;

#[Signature('make:bot {name : The name of the bot}')]
#[Description('Create a new Converse bot handler class')]
class BotMakeCommand extends GeneratorCommand
{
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
    #[Override]
    protected function getDefaultNamespace($rootNamespace): string
    {
        return $rootNamespace.'\Bots';
    }
}
