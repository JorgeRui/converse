<?php

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Notifications\DirectMessageRoute;
use Laravel\Converse\ThreadId;
use Workbench\App\Notifications\DemoNotification;

Route::get('/', function () {
    return response()->json([
        'package' => 'laravel/converse',
        'bots' => array_keys(Converse::bots()),
        'connections' => Converse::bot('knowledge')->connectionNames(),
        'agent_attached' => Converse::bot('knowledge')->agentResolver() !== null,
        'webhook' => url('/converse/{bot}/{connection}'),
        'outbound' => [
            url('/demo/{connection}/channel/{channel}'),
            url('/demo/{connection}/thread/{channel}/{thread}'),
            url('/demo/{connection}/dm/{recipient}'),
            url('/demo/{connection}/notify/{channel}'),
        ],
    ]);
});

Route::get('/demo/{connection}/channel/{channel}', function (string $connection, string $channel) {
    $sent = Converse::bot('knowledge')->channel($connection, $channel)->send('The nightly deploy finished.');

    return response()->json($sent);
});

Route::get('/demo/{connection}/thread/{channel}/{thread}', function (string $connection, string $channel, string $thread) {
    $sent = Converse::bot('knowledge')->thread($connection, $channel, $thread)->send('Replying in an existing thread.');

    return response()->json($sent);
});

Route::get('/demo/{connection}/dm/{recipient}', function (string $connection, string $recipient) {
    $sent = Converse::bot('knowledge')->sendDirectMessage($connection, $recipient)->send('A private note, with no inbound event.');

    return response()->json($sent);
});

Route::get('/demo/{connection}/notify/{channel}', function (string $connection, string $channel) {
    Notification::route('converse', new ThreadId($connection, $channel))
        ->notify(new DemoNotification('An on-demand notification routed by ThreadId.'));

    Notification::route('converse', DirectMessageRoute::make($connection, request()->query('recipient', $channel)))
        ->notify(new DemoNotification('An on-demand notification routed to a direct message.'));

    return response()->json(['notified' => true]);
});
