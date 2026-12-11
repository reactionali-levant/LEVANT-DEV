<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

/**
 * There was nothing left to finish.
 *
 * Raised when the canonical completion finds the request already resolved —
 * somebody pressed إنهاء in the bot first, or the same button twice. The
 * completion service decides this under its own lock, which is what makes a
 * second call harmless rather than a second set of effects.
 */
final class AlreadyFinalised extends RuntimeException {}
