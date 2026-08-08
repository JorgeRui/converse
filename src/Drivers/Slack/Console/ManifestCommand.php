<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack\Console;

use Illuminate\Console\Command;
use Laravel\Converse\Bot;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Drivers\Slack\SlackDriver;

class ManifestCommand extends Command
{
    /** @var string */
    protected $signature = 'converse:slack-manifest
                            {bot : The Slack bot to generate a manifest for}
                            {--connection= : The Slack connection to use}
                            {--url= : Override the public HTTPS base URL for webhook requests}';

    /** @var string */
    protected $description = 'Generate Slack slash command manifest entries for a bot';

    public function handle(BotRegistrar $registrar): int
    {
        $name = (string) $this->argument('bot');

        if (! $registrar->has($name)) {
            $this->components->error("Bot [{$name}] is not registered.");

            return self::FAILURE;
        }

        $url = rtrim((string) ($this->option('url') ?: config('app.url')), '/');

        if (! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            $this->components->error('Set [APP_URL] to a public HTTPS URL or pass one with [--url].');

            return self::FAILURE;
        }

        $bot = $registrar->bot($name);
        $connection = $this->connection($registrar, $bot);

        if ($connection === null) {
            return self::FAILURE;
        }

        $commands = $bot->commandDescriptions();
        $missing = [];

        foreach ($bot->commandNames() as $command) {
            if (! isset($commands[$command]) || trim($commands[$command]) === '') {
                $missing[] = "/{$command}";
            }
        }

        if ($missing !== []) {
            $this->components->error('Add descriptions to these commands: '.implode(', ', $missing));

            return self::FAILURE;
        }

        foreach (explode(PHP_EOL, $this->manifest($commands, $url, $bot->name, $connection)) as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }

    protected function connection(BotRegistrar $registrar, Bot $bot): ?string
    {
        $connections = collect($bot->connectionNames())
            ->filter(fn (string $connection): bool => $registrar->connection($connection) instanceof SlackDriver)
            ->values();

        $requested = $this->option('connection');

        if (is_string($requested) && $requested !== '') {
            if (! $connections->contains($requested)) {
                $this->components->error("Bot [{$bot->name}] is not bound to the Slack connection [{$requested}].");

                return null;
            }

            return $requested;
        }

        if ($connections->count() !== 1) {
            $this->components->error("Bot [{$bot->name}] must have exactly one Slack connection, or specify [--connection].");

            return null;
        }

        return $connections->first();
    }

    /** @param array<string, string> $commands */
    protected function manifest(array $commands, string $url, string $bot, string $connection): string
    {
        $webhook = "{$url}/converse/{$bot}/{$connection}";
        $slashCommands = [];

        foreach ($commands as $command => $description) {
            $slashCommands[] = [
                'command' => "/{$command}",
                'description' => $description,
                'should_escape' => false,
                'url' => $webhook,
            ];
        }

        return (string) json_encode([
            'features' => ['slash_commands' => $slashCommands],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
