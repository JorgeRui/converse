<?php

declare(strict_types=1);

use Laravel\Converse\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');

/**
 * @return array<string, mixed>
 */
function payload(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__."/Fixtures/{$name}.json"), true);
}
