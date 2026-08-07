<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect(config('laravel-package.path'));
});
