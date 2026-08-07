<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Static Analysis Bootstrap
|--------------------------------------------------------------------------
|
| Larastan boots a bare Laravel application to resolve views, config, and
| container bindings. The package service provider is not registered in
| that application, so the package view namespace is registered here to
| let Larastan verify every "laravel-package::" view reference.
|
*/

use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\View;

if (Facade::getFacadeApplication() !== null) {
    View::addNamespace('laravel-package', __DIR__.'/resources/views');
}
