<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts\Drivers;

interface SuppliesParticipant extends Driver
{
    public function participant(): ?object;
}
