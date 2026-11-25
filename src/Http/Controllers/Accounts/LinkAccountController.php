<?php

declare(strict_types=1);

namespace Laravel\Converse\Http\Controllers\Accounts;

use Illuminate\Http\Request;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Accounts\PendingLink;
use Laravel\Converse\Http\Controllers\Accounts\Concerns\RespondsToLinkedAccounts;
use Symfony\Component\HttpFoundation\Response;

class LinkAccountController
{
    use RespondsToLinkedAccounts;

    public function __construct(protected AccountLinker $linker) {}

    public function show(Request $request, string $token): mixed
    {
        $link = $this->linker->confirmable($token);

        abort_unless($link instanceof PendingLink, 404);

        return $this->linker->view($link, $request);
    }

    public function store(Request $request, string $token): Response
    {
        $account = $this->account($request);
        $link = $this->linker->confirmable($token) instanceof PendingLink ? $this->linker->claim($token) : null;

        abort_unless($link instanceof PendingLink, 404);

        $this->linker->complete($link, $account);

        return $this->linked($request, $link->connection());
    }
}
