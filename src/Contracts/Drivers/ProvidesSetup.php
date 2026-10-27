<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

use Laravel\Converse\Setup;

interface ProvidesSetup extends Driver
{
    public function setup(Setup $setup): void;

    /**
     * @return array<int, string>
     */
    public function setupRequirements(): array;
}
