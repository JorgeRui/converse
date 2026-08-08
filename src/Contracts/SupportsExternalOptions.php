<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

use Illuminate\Http\Request;
use Laravel\Converse\Modals\OptionGroup;
use Laravel\Converse\Modals\SelectOption;
use Laravel\Converse\OptionsLoad;
use Symfony\Component\HttpFoundation\Response;

interface SupportsExternalOptions extends Driver
{
    public function optionsLoad(Request $request): ?OptionsLoad;

    /** @param array<int, SelectOption|OptionGroup> $options */
    public function respondToOptions(array $options): Response;
}
