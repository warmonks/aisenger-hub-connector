<?php

namespace Aisenger\HubConnector\Exceptions;

use RuntimeException;

/**
 * Throw from quoteOrder() or placeOrder() when the order cannot go ahead. The message is
 * said to the customer, so write it for them; the code tells the assistant what to do next
 * (quote_changed, quote_expired, slot_unavailable, cod_not_allowed, ...). Answered as 409.
 */
class CannotPlaceOrderException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'other')
    {
        parent::__construct($message);
    }
}
