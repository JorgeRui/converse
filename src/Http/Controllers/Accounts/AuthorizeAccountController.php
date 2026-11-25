<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Accounts;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Accounts\PendingLink;
use Laravel\Converse\BotRegistrar;
use Laravel\Converse\Contracts\Drivers\AuthorizesAccounts;
use Laravel\Converse\Http\Controllers\Accounts\Concerns\RespondsToLinkedAccounts;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeAccountController
{
    use RespondsToLinkedAccounts;

    protected const string SESSION_KEY = 'converse.accounts.authorization';

    public function __construct(protected AccountLinker $linker, protected BotRegistrar $registrar) {}

    public function redirect(Request $request, string $connection): Response
    {
        $driver = $this->driver($connection);
        $state = Str::random(40);

        $request->session()->put(static::SESSION_KEY, [
            'state' => $state,
            'connection' => $connection,
            'link' => $request->string('link')->toString(),
        ]);

        return redirect()->away($driver->authorizationUrl($this->callbackUrl($connection), $state));
    }

    public function callback(Request $request, string $connection): Response
    {
        $driver = $this->driver($connection);
        $account = $this->account($request);
        $session = (array) $request->session()->pull(static::SESSION_KEY, []);

        abort_unless(
            ($session['connection'] ?? null) === $connection
                && is_string($session['state'] ?? null)
                && hash_equals($session['state'], $request->string('state')->toString())
                && $request->filled('code'),
            403,
        );

        $user = $driver->authorizedUser($request->string('code')->toString(), $this->callbackUrl($connection));
        $link = $this->pendingLinkFor((string) ($session['link'] ?? ''), $connection, $this->linker->key($connection, $user));

        $link instanceof PendingLink
            ? $this->linker->complete($link, $account)
            : $this->linker->link($connection, $user, $account);

        return $this->linked($request, $connection);
    }

    protected function pendingLinkFor(string $token, string $connection, ?string $key): ?PendingLink
    {
        $link = $token === '' || $key === null ? null : $this->linker->pending($token);

        if (! $link instanceof PendingLink || $link->connection() !== $connection || $this->linker->key($connection, $link->user()) !== $key) {
            return null;
        }

        return $this->linker->claim($token);
    }

    protected function driver(string $connection): AuthorizesAccounts
    {
        abort_unless(array_key_exists($connection, (array) config('converse.connections', [])), 404);

        $driver = $this->registrar->connection($connection);

        abort_unless($driver instanceof AuthorizesAccounts, 404);

        return $driver;
    }

    protected function callbackUrl(string $connection): string
    {
        return route('converse.accounts.callback', ['connection' => $connection]);
    }
}
