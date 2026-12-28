<?php

namespace App\Exceptions;

/** Refused tracking action; the message is for the user, the code is the HTTP status (409 or 422). */
class ProofTrackingException extends \RuntimeException
{
    public function __construct(string $message, int $code = 422)
    {
        parent::__construct($message, $code);
    }
}
