<?php

declare(strict_types=1);

namespace Laravel\Package\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Package\LaravelPackage;
use Symfony\Component\HttpFoundation\Response;

class Authenticate
{
    /**
     * Handle the incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(LaravelPackage::check($request), 403);

        return $next($request);
    }
}
