<?php

declare(strict_types=1);

namespace Laravel\Converse\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\Exceptions\InvalidActionCallbackException;

class DeliverActionCallback implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries;

    /** @var array<int, int> */
    public array $backoff;

    public function __construct(public string $url, public Action $action, public string $deliveryId)
    {
        $this->tries = config()->integer('converse.callbacks.tries', 3);
        $this->backoff = array_map(intval(...), config()->array('converse.callbacks.backoff', [10, 60, 300]));
        $this->onConnection(config('converse.callbacks.queue.connection', config('converse.queue.connection')));
        $this->onQueue(config('converse.callbacks.queue.name', config('converse.queue.name')));
    }

    public function handle(): void
    {
        $this->validateDestination();

        $payload = [
            'type' => 'action',
            'actionId' => $this->action->actionId,
            'value' => $this->action->value,
            'user' => ['id' => $this->action->user->id, 'name' => $this->action->user->name],
            'threadId' => $this->action->threadId->encode(),
            'messageId' => $this->action->messageId,
            'deliveryId' => $this->deliveryId,
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $nonce = Str::random(32);
        $signature = hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$body, config()->string('converse.callbacks.signing_secret', config()->string('app.key')));

        Http::withBody($body, 'application/json')
            ->withHeaders([
                'Converse-Delivery' => $this->deliveryId,
                'Converse-Timestamp' => $timestamp,
                'Converse-Nonce' => $nonce,
                'Converse-Signature' => 'v1='.$signature,
            ])
            ->timeout(config()->integer('converse.callbacks.timeout', 10))
            ->throw()
            ->post($this->url);
    }

    protected function validateDestination(): void
    {
        $uri = Uri::of($this->url);
        $host = (string) $uri->host();

        if ($host === '' || ($uri->scheme() !== 'https' && ! config()->boolean('converse.callbacks.allow_http', App::environment(['local', 'testing'])))) {
            throw new InvalidActionCallbackException("Action callback destination [{$this->url}] must use HTTPS.");
        }

        if (config()->boolean('converse.callbacks.allow_private_networks', App::environment(['local', 'testing']))) {
            return;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : gethostbynamel($host);

        if ($addresses === false || array_any($addresses, fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false)) {
            throw new InvalidActionCallbackException("Action callback destination [{$host}] must resolve to a public IP address.");
        }
    }
}
