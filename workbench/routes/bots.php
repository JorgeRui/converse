<?php

use Laravel\Converse\Facades\Converse;
use Workbench\App\Bots\SupportBot;

Converse::bot('support', SupportBot::class)
    ->connection('slack', 'telegram');
