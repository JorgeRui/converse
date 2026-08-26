<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Laravel\Converse\Drivers\WhatsApp\WhatsAppDriver;
use Laravel\Converse\Facades\Converse;

beforeEach(function (): void {
    config()->set('converse.connections.whatsapp.access_token', 'access-token');
    config()->set('converse.connections.whatsapp.app_secret', 'app-secret');
    config()->set('converse.connections.whatsapp.webhook_secret', 'webhook-secret');
    config()->set('converse.connections.whatsapp.phone_number_id', 'PHONE1');

    $this->driver = Converse::connection('whatsapp');
});

it('verifies webhook challenges and signed payloads', function (): void {
    $challenge = Request::create('/converse/demo/whatsapp', 'GET', [
        'hub.mode' => 'subscribe',
        'hub.verify_token' => 'webhook-secret',
        'hub.challenge' => 'challenge-1',
    ]);
    $invalid = Request::create('/converse/demo/whatsapp', 'GET', [
        'hub.mode' => 'subscribe',
        'hub.verify_token' => 'wrong-token',
    ]);
    $signed = signedWhatsAppRequest(payload('whatsapp/message'));
    $signed->headers->set('X-Hub-Signature-256', 'sha256=invalid');

    expect($this->driver->verify($challenge))->toBeTrue()
        ->and($this->driver->respond($challenge)?->getContent())->toBe('challenge-1')
        ->and($this->driver->verify($invalid))->toBeFalse()
        ->and($this->driver->verify(signedWhatsAppRequest(payload('whatsapp/message'))))->toBeTrue()
        ->and($this->driver->verify($signed))->toBeFalse();
});

it('rejects verification challenges when no secret is configured', function (): void {
    $driver = new WhatsAppDriver(['name' => 'whatsapp', 'driver' => 'whatsapp']);

    $challenge = Request::create('/converse/demo/whatsapp', 'GET', [
        'hub.mode' => 'subscribe',
        'hub.verify_token' => '',
        'hub.challenge' => 'challenge-1',
    ]);

    expect($driver->verify($challenge))->toBeFalse();
});

it('ignores webhook changes for another business phone number', function (): void {
    $payload = payload('whatsapp/message');
    $payload['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = 'PHONE2';

    expect(iterator_to_array($this->driver->events($payload)))->toBeEmpty();
});

it('processes matching changes while ignoring other business phone numbers', function (): void {
    $payload = payload('whatsapp/message');
    $other = $payload['entry'][0]['changes'][0];
    $other['value']['metadata']['phone_number_id'] = 'PHONE2';
    array_unshift($payload['entry'][0]['changes'], $other);

    expect(iterator_to_array($this->driver->events($payload)))->toHaveCount(1);
});
