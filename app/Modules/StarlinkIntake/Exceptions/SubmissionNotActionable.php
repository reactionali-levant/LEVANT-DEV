<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Exceptions;

use RuntimeException;

/**
 * An Operator tried to finish a request nobody may act on yet: it waits on a
 * Classification Supervisor — for its own approval, or for a decision on an
 * Operator's type conversion. `IntakeSubmission::isOperatorActionable()` is the
 * rule; the bot's completion always asked it, and the web's direct status
 * change now does too, under the same row lock.
 */
final class SubmissionNotActionable extends RuntimeException {}
