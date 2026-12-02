<?php

namespace App\Services\Notifications;

use RuntimeException;

final class SmsTransportException extends RuntimeException
{
    public function __construct(public readonly bool $safeToFallback, string $reason)
    {
        // Never attach an HTTP exception: its message may contain credentials or OTPs.
        parent::__construct($reason);
    }
}
