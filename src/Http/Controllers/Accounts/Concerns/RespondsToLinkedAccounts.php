<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Accounts\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

trait RespondsToLinkedAccounts
{
    protected function account(Request $request): Model
    {
        return $request->user() ?? abort(401);
    }

    protected function linked(Request $request, string $connection): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['connection' => $connection]);
        }

        return redirect()->to((string) config('converse.accounts.redirect', '/'))->with('converse.linked', $connection);
    }
}
