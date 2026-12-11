<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Conversion;

use RuntimeException;

/**
 * Thrown inside the conversion transaction to roll it back: no Supervisor of
 * the request's Classification could approve the conversion as written, so
 * the request is left exactly as it was (`RequestConversionService`).
 */
final class NoConversionApprover extends RuntimeException {}
