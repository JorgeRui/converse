<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\Drivers\SupportsInlineResponses;
use Laravel\Converse\Jobs\HandleInboundEvent;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class WebhookController
{
    public function __construct(protected BotRegistrar $registrar) {}

    public function __invoke(Request $request, string $bot, string $connection): Response
    {
        abort_unless($this->registrar->has($bot), 404);

        try {
            $driver = $this->registrar->connectionFor($bot, $connection);
        } catch (RuntimeException) {
            abort(404);
        }

        abort_unless($driver->verify($request), 401);

        $response = $driver instanceof SupportsInlineResponses ? $driver->respond($request) : null;

        if ($response instanceof Response) {
            return $response;
        }

        if ($request->isMethod('POST')) {
            HandleInboundEvent::dispatch($bot, $driver->connection(), $request->all());
        }

        return response()->noContent();
    }
}
