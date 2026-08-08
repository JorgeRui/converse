<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers;

use Illuminate\Http\Request;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\SupportsExternalOptions;
use Laravel\Converse\Contracts\SupportsInlineResponses;
use Laravel\Converse\Contracts\SupportsModals;
use Laravel\Converse\Jobs\HandleInboundEvent;
use Laravel\Converse\Modals\ModalManager;
use Laravel\Converse\ModalSubmission;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

class WebhookController
{
    public function __construct(protected BotRegistrar $registrar, protected ModalManager $modals) {}

    public function __invoke(Request $request, string $bot, ?string $connection = null): Response
    {
        abort_unless($this->registrar->has($bot), 404);

        try {
            $driver = $this->registrar->connectionFor($bot, $connection);
        } catch (RuntimeException) {
            abort(404);
        }

        abort_unless($driver->verify($request), 401);

        $registeredBot = $this->registrar->bot($bot);
        $response = null;

        if ($driver instanceof SupportsExternalOptions && ($options = $driver->optionsLoad($request)) !== null) {
            return $driver->respondToOptions($this->modals->options($registeredBot, $options));
        }

        if ($driver instanceof SupportsModals) {
            if (($trigger = $driver->modalTrigger($request)) !== null && ($modal = $this->modals->resolve($registeredBot, $trigger)) !== null) {
                return $driver->openModal($trigger, $modal);
            }

            $event = $driver->modalEvent($request);

            if ($event instanceof ModalSubmission) {
                $modalResponse = $driver->supportsModalValidation()
                    ? $this->modals->validate($registeredBot, $event)
                    : null;
                $response = $driver->respondToModal($event, $modalResponse);

                if ($modalResponse?->action === 'errors') {
                    return $response;
                }
            }
        }

        $response ??= $driver instanceof SupportsInlineResponses ? $driver->respond($request) : null;

        HandleInboundEvent::dispatch($bot, $driver->connection(), $request->all());

        return $response ?? response()->noContent();
    }
}
