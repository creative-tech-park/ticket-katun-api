<?php

namespace App\Exceptions;

use App\Enums\ScanResult;
use App\Models\Ticket;
use RuntimeException;

class TokenException extends RuntimeException
{
    /** @param  ?Ticket  $ticket  only for StaleToken: the genuine ticket whose replaced (old) QR was scanned. Never shown to the public. */
    public function __construct(public readonly ScanResult $reason, public readonly ?Ticket $ticket = null)
    {
        parent::__construct($reason->value);
    }
}
