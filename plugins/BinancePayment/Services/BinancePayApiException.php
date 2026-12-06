<?php

namespace Plugin\BinancePayment\Services;

use App\Exceptions\ApiException;

/** A Binance Pay API call answered with status FAIL (or a non-2xx HTTP status). */
class BinancePayApiException extends ApiException
{
    public function __construct(string $message, public readonly string $errorCode = '')
    {
        parent::__construct($message);
    }
}
