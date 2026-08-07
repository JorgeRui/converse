<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\SupportsInlineResponses;
use Laravel\Converse\Jobs\HandleInboundEvent;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class WebhookController
{
    public function __construct(protected BotRegistrar $registrar) {}

    public function __invoke(Request $request, string $bot, ?string $connection = null): Response
    {
        abort_unless($this->registrar->has($bot), 404);

        try {
            $driver = $connection !== null
                ? $this->registrar->connectionFor($bot, $connection)
                : $this->registrar->connectionHandling($bot, $request);
        } catch (RuntimeException) {
            abort(404);
        }

        abort_unless($driver->verify($request), 401);

        $response = $driver instanceof SupportsInlineResponses ? $driver->respond($request) : null;

        HandleInboundEvent::dispatch($bot, $driver->connection(), $request->all());

        return $response ?? response()->noContent();
    }
}
