<?php

declare(strict_types=1);

use Laravel\Converse\Contracts\Drivers\Driver;
use Laravel\Converse\Drivers\Slack\SlackDriver;
use Laravel\Converse\Drivers\Telegram\TelegramDriver;
use Laravel\Converse\Drivers\WhatsApp\WhatsAppDriver;
use Laravel\Converse\Enums\Capability;

it('reports the capabilities of every platform driver', function (Driver $driver, array $expected): void {
    expect(array_values(array_map(
        fn (Capability $capability): string => $capability->value,
        array_filter(Capability::cases(), fn (Capability $capability): bool => $capability->supportedBy($driver)),
    )))->toBe($expected);
})->with([
    'slack' => [new SlackDriver(['name' => 'slack']), [
        'create-direct-message',
        'create-ephemeral-message',
        'create-inline-response',
        'create-reaction',
        'delete-message',
        'delete-reaction',
        'get-channel',
        'get-user',
        'list-messages',
        'update-message',
        'update-status',
    ]],
    'telegram' => [new TelegramDriver(['name' => 'telegram']), [
        'create-direct-message',
        'create-reaction',
        'delete-message',
        'delete-reaction',
        'get-channel',
        'update-message',
        'update-status',
    ]],
    'whatsapp' => [new WhatsAppDriver(['name' => 'whatsapp']), [
        'create-direct-message',
        'create-inline-response',
        'create-reaction',
        'create-read-receipt',
        'create-template-message',
        'delete-reaction',
        'update-status',
    ]],
]);

it('labels every capability for unsupported operation messages', function (): void {
    expect(array_map(fn (Capability $capability): string => $capability->label(), Capability::cases()))
        ->each->not->toBeEmpty();
});
