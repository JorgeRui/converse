<?php

declare(strict_types=1);

namespace Laravel\Converse\Exceptions;

use Illuminate\Http\Client\Response;

class DriverRequestException extends DriverException
{
    public function __construct(string $message, public readonly Response $response)
    {
        parent::__construct($message, $response->status());
    }
}
