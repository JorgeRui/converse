<?php

declare(strict_types=1);

use Laravel\Converse\Support\CallbackServer;

function browserRequest(CallbackServer $server, string $target): mixed
{
    $client = stream_socket_client(str_replace('http://', 'tcp://', $server->url()));

    fwrite($client, "GET {$target} HTTP/1.1\r\nHost: localhost\r\n\r\n");

    return $client;
}

it('serves the page until the browser returns to the callback', function (): void {
    $server = new CallbackServer;

    $page = browserRequest($server, '/');
    $callback = browserRequest($server, '/callback?code=abc&state=xyz');

    expect($server->await('<p>Continue</p>', '<p>Done</p>'))->toBe(['code' => 'abc', 'state' => 'xyz'])
        ->and(stream_get_contents($page))->toStartWith('HTTP/1.1 200 OK')->toEndWith('<p>Continue</p>')
        ->and(stream_get_contents($callback))->toEndWith('<p>Done</p>');
});

it('closes connections the browser opens without sending a request', function (): void {
    $server = new CallbackServer;

    $preconnect = stream_socket_client(str_replace('http://', 'tcp://', $server->url()));
    browserRequest($server, '/callback?code=abc&state=xyz');

    expect($server->await('<p>Continue</p>', '<p>Done</p>'))->toBe(['code' => 'abc', 'state' => 'xyz'])
        ->and(stream_get_contents($preconnect))->toBe('');
});

it('listens on a local port', function (): void {
    expect((new CallbackServer)->url())->toMatch('#^http://127\.0\.0\.1:\d+$#');
});

it('gives up when the browser never returns', function (): void {
    expect((new CallbackServer)->await('', '', 1))->toBeNull();
});
