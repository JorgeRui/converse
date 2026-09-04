<?php

declare(strict_types=1);

namespace Laravel\Converse\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\BotEvents\Command as BotCommand;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Drivers\Terminal\TerminalAction;
use Laravel\Converse\Drivers\Terminal\TerminalDriver;
use Laravel\Converse\Drivers\Terminal\TerminalOutput;
use Laravel\Converse\Exceptions\ConverseException;
use Throwable;

#[Signature('converse:chat {bot : The bot to talk to}
                          {--connection=terminal : The connection to talk through}')]
#[Description('Talk to one of your bots from the terminal')]
class ChatCommand extends Command
{
    /** @var array<int, string> */
    protected const array PARTING = ['exit', 'quit'];

    public function handle(BotRegistrar $registrar): int
    {
        $bot = (string) $this->argument('bot');
        $connection = (string) $this->option('connection');

        try {
            $driver = $registrar->connectionFor($bot, $connection);
        } catch (ConverseException $converseException) {
            $this->components->error($converseException->getMessage());

            return static::FAILURE;
        }

        if (! $driver instanceof TerminalDriver) {
            $this->components->error("Connection [{$connection}] does not use the [terminal] driver.");

            return static::FAILURE;
        }

        $this->laravel->instance(TerminalOutput::class, new TerminalOutput($this->output));

        config(['converse.queue.connection' => 'sync']);

        $this->components->info("Talking to [{$bot}]. Type [exit] to leave.");

        while (($event = $this->event($driver)) !== null) {
            $this->deliver($registrar, $bot, $event);
        }

        return static::SUCCESS;
    }

    protected function deliver(BotRegistrar $registrar, string $bot, Message|Action|BotCommand $event): void
    {
        try {
            $registrar->incoming($bot, $event);
        } catch (Throwable $throwable) {
            $this->components->error($throwable->getMessage());
        }
    }

    protected function event(TerminalDriver $driver): Message|Action|BotCommand|null
    {
        $chosen = $this->chosen($driver);

        if ($chosen instanceof TerminalAction && $chosen->id() !== null) {
            return $this->decode($driver, ['action' => ['id' => $chosen->id(), 'value' => $chosen->value()]]);
        }

        $text = $this->read('You');

        return $text === null || in_array(Str::lower(Str::trim($text)), static::PARTING, true)
            ? null
            : $this->decode($driver, ['text' => $text]);
    }

    protected function chosen(TerminalDriver $driver): ?TerminalAction
    {
        $actions = $driver->actions();

        if ($actions->isEmpty()) {
            return null;
        }

        $driver->forgetActions();

        return $this->choose($actions);
    }

    /** @param  Collection<int, TerminalAction>  $actions */
    protected function choose(Collection $actions): ?TerminalAction
    {
        $chosen = $actions->get((int) $this->read('Choose an action, or press enter to keep talking') - 1);

        if (! $chosen instanceof TerminalAction) {
            return null;
        }

        if ($chosen->url() !== null) {
            $this->components->info("That button opens {$chosen->url()}.");

            return null;
        }

        return $chosen;
    }

    protected function read(string $question): ?string
    {
        $answer = rescue(fn (): mixed => $this->ask($question), report: false);

        return is_string($answer) ? $answer : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function decode(TerminalDriver $driver, array $payload): Message|Action|BotCommand|null
    {
        return collect($driver->events($payload))->first();
    }
}
