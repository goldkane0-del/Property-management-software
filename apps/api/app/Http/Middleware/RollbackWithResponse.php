<?php

namespace App\Http\Middleware;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class RollbackWithResponse extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('Request failed; transaction rolled back.');
    }
}
