<?php

namespace App\Services\Stripe;

class StripeApiException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0, public readonly string $stripeCode = '', public readonly string $reason = '')
    {
        parent::__construct($message);
    }
}
