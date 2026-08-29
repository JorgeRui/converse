<?php

declare(strict_types=1);

use Illuminate\Support\Str;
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
        'create-attachment',
        'create-direct-message',
        'create-ephemeral-message',
        'create-inline-response',
        'create-reaction',
        'delete-message',
        'delete-reaction',
        'get-attachment',
        'get-channel',
        'get-user',
        'list-messages',
        'update-message',
        'update-status',
    ]],
    'telegram' => [new TelegramDriver(['name' => 'telegram']), [
        'create-attachment',
        'create-direct-message',
        'create-reaction',
        'delete-message',
        'delete-reaction',
        'get-attachment',
        'get-channel',
        'update-message',
        'update-status',
    ]],
    'whatsapp' => [new WhatsAppDriver(['name' => 'whatsapp']), [
        'create-attachment',
        'create-direct-message',
        'create-inline-response',
        'create-reaction',
        'create-read-receipt',
        'create-template-message',
        'delete-reaction',
        'get-attachment',
        'update-status',
    ]],
]);

it('labels every capability for unsupported operation messages', function (): void {
    expect(array_map(fn (Capability $capability): string => $capability->label(), Capability::cases()))
        ->each->not->toBeEmpty();
});

it('names every driver contract after the capability it backs', function (Capability $capability): void {
    $contract = 'Laravel\\Converse\\Contracts\\Drivers\\Supports'.Str::plural($capability->name);

    expect(interface_exists($contract))->toBeTrue("Expected the contract [{$contract}] to exist.")
        ->and($capability->supportedBy(Mockery::mock($contract)))->toBeTrue()
        ->and($capability->supportedBy(Mockery::mock(Driver::class)))->toBeFalse();
})->with(fn (): array => array_map(fn (Capability $capability): array => [$capability], Capability::cases()));

it('backs every driver contract with a capability', function (): void {
    $contracts = collect(glob(__DIR__.'/../../../src/Contracts/Drivers/Supports*.php'))
        ->map(fn (string $path): string => basename($path, '.php'))
        ->sort()
        ->values()
        ->all();

    $expected = collect(Capability::cases())
        ->map(fn (Capability $capability): string => 'Supports'.Str::plural($capability->name))
        ->sort()
        ->values()
        ->all();

    expect($contracts)->toBe($expected);
});
