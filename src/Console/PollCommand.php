<?php

declare(strict_types=1);

namespace Laravel\Converse\Console;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\Driver;
use Laravel\Converse\Contracts\SupportsPolling;
use Laravel\Converse\Jobs\HandleInboundEvent;

class PollCommand extends Command
{
    public const int BACKOFF = 5;

    /**
     * @var string
     */
    protected $signature = 'converse:poll
                            {bot : The name of the bot to poll for}
                            {--timeout=30 : The long-poll timeout in seconds}
                            {--once : Process a single batch of updates and exit}';

    /**
     * @var string
     */
    protected $description = 'Long-poll a bot for updates during local development';

    public function handle(BotRegistrar $registrar): int
    {
        $bot = $registrar->bot((string) $this->argument('bot'));

        $driver = collect($bot->connectionNames())
            ->map(fn (string $name): Driver => $registrar->connection($name))
            ->first(fn (Driver $driver): bool => $driver instanceof SupportsPolling);

        if (! $driver instanceof SupportsPolling) {
            $this->components->error("Bot [{$bot->name}] has no connection that supports polling.");

            return self::FAILURE;
        }

        $this->components->info("Polling for [{$bot->name}] updates. Press Ctrl+C to stop.");

        $offset = 0;

        do {
            try {
                $updates = $driver->updates($offset, (int) $this->option('timeout'));
            } catch (ConnectionException|RequestException $e) {
                $this->components->warn('Polling failed, retrying in '.self::BACKOFF." seconds: {$e->getMessage()}");

                sleep(self::BACKOFF);

                continue;
            }

            foreach ($updates as $update) {
                $offset = ((int) ($update['update_id'] ?? 0)) + 1;

                HandleInboundEvent::dispatch($bot->name, $driver->connection(), $update);

                $this->components->twoColumnDetail('Dispatched update', (string) ($update['update_id'] ?? 'unknown'));
            }
        } while (! $this->option('once'));

        return self::SUCCESS;
    }
}
