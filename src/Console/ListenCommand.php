<?php

declare(strict_types=1);

namespace Laravel\Converse\Console;

use Carbon\CarbonInterval;
use Illuminate\Console\Command;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Contracts\Drivers\SupportsListening;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Throwable;

class ListenCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'converse:listen
                            {bot : The name of the bot to listen for}
                            {connection? : The bot connection to listen on}
                            {--for= : How long to listen before exiting, matching your schedule cadence (e.g. 10m)}
                            {--once : Process a single batch of events and exit}';

    /**
     * @var string
     */
    protected $description = 'Listen for inbound bot events over a connection that cannot use webhooks';

    public function handle(BotRegistrar $registrar): int
    {
        $botName = (string) $this->argument('bot');

        if (! $registrar->has($botName)) {
            $this->components->error("Bot [{$botName}] is not registered.");

            return self::FAILURE;
        }

        $bot = $registrar->bot($botName);
        $connection = $this->argument('connection');
        $drivers = collect($bot->connectionNames())
            ->mapWithKeys(fn (string $name): array => [$name => $registrar->connection($name)])
            ->filter(fn (Driver $driver): bool => $driver instanceof SupportsListening);

        if (is_string($connection)) {
            $driver = $drivers->get($connection);
        } elseif ($drivers->count() === 1) {
            $driver = $drivers->first();
        } else {
            $driver = null;
        }

        if (! $driver instanceof SupportsListening) {
            $message = $drivers->count() > 1 && $connection === null
                ? "Bot [{$bot->name}] has multiple connections that can listen for events. Specify one as the connection argument."
                : "Bot [{$bot->name}] has no matching connection that can listen for events.";

            $this->components->error($message);

            return self::FAILURE;
        }

        $for = $this->option('for');
        $seconds = $for === null ? null : $this->seconds((string) $for);

        if ($for !== null && $seconds === null) {
            $this->components->error('The [--for] option must be a duration such as [10m].');

            return self::FAILURE;
        }

        $this->components->info("Listening for [{$bot->name}] events. Press Ctrl+C to stop.");

        $driver->listen(
            function (array $payload) use ($bot, $driver): void {
                HandleInboundEvent::dispatch($bot->name, $driver->connection(), $payload);

                $this->components->twoColumnDetail('Dispatched event', (string) ($payload['t'] ?? $payload['update_id'] ?? 'unknown'));
            },
            $seconds,
            (bool) $this->option('once'),
        );

        return self::SUCCESS;
    }

    protected function seconds(string $duration): ?int
    {
        try {
            $interval = CarbonInterval::make($duration);
        } catch (Throwable) {
            return null;
        }

        if ($interval === null) {
            return null;
        }

        return (int) $interval->totalSeconds;
    }
}
