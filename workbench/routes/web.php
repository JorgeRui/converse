<?php

use Illuminate\Support\Facades\Route;
use Laravel\Converse\Facades\Converse;

Route::get('/', function () {
    return response()->json([
        'package' => 'laravel/converse',
        'bots' => array_keys(Converse::bots()),
        'webhook' => url('/converse/{bot}'),
    ]);
});
