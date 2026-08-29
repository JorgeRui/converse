<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\ValueObjects\Attachment;

arch()->preset()->php();

arch()->preset()->security();

arch('it does not leave debugging helpers behind')
    ->expect(['dd', 'ddd', 'dump', 'ray', 'var_dump'])
    ->each->not->toBeUsed();

arch('the package source declares strict types')
    ->expect('Laravel\Converse')
    ->toUseStrictTypes();

arch('the package does not call env() outside of the config files')
    ->expect('Laravel\Converse')
    ->not->toUse('env');

arch('attachments never perform their own network requests')
    ->expect(Attachment::class)
    ->not->toUse([Http::class, 'file_get_contents', 'fopen', 'curl_init', 'curl_exec']);
