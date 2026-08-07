<?php

declare(strict_types=1);

namespace Laravel\Package\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\App;

class HomeController extends Controller
{
    /**
     * Single page application catch-all route.
     */
    public function index(): View
    {
        return view('laravel-package::layout', [
            'isDownForMaintenance' => App::isDownForMaintenance(),
            'scriptVariables' => [
                'path' => config('laravel-package.path'),
                'timezone' => config('app.timezone'),
            ],
        ]);
    }
}
