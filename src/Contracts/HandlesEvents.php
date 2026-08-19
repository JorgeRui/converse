<?php

declare(strict_types=1);

namespace Laravel\Converse\Contracts;

interface HandlesEvents
{
    public function handle(BotEvent $event): void;
}
