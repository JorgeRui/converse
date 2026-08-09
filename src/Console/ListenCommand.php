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
    protected const int GRACE = 60;

    /**
     * @var string
     */
    protected $signature = 'converse:listen
                            {bot : The name of the bot to listen for}
                            {--for= : How long to listen before exiting, matching your schedule cadence (e.g. 10m)}
                            {--once : Process a single batch of events and exit}';

    /**
     * @var string
     */
    protected $description = 'Listen for inbound bot events over a connection that cannot use webhooks';

    public function handle(BotRegistrar $registrar): int
    {
        $bot = $registrar->bot((string) $this->argument('bot'));

        $driver = collect($bot->connectionNames())
            ->map(fn (string $name): Driver => $registrar->connection($name))
            ->first(fn (Driver $driver): bool => $driver instanceof SupportsListening);

        if (! $driver instanceof SupportsListening) {
            $this->components->error("Bot [{$bot->name}] has no connection that can listen for events.");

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

        return $interval === null ? null : (int) $interval->totalSeconds + self::GRACE;
    }
}
