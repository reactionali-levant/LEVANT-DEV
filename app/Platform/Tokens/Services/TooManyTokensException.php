<?php

declare(strict_types=1);

namespace App\Platform\Tokens\Services;

use RuntimeException;

/**
 * Thrown by PairingService::exchange() when the calling user already has the
 * maximum number of usable extension tokens. The controller maps this to a
 * 422 with code='too_many_tokens' so the extension can guide the user to
 * revoke an old device.
 */
class TooManyTokensException extends RuntimeException
{
}
