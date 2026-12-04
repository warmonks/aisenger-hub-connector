<?php

namespace Aisenger\HubConnector\Exceptions;

use RuntimeException;

/** Throw from your Commerce class when a product or order does not exist (answered as 404). */
class NotFoundException extends RuntimeException
{
}
