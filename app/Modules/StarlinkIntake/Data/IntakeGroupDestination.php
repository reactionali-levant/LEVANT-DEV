<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Data;

/**
 * Where a request is forwarded: its own Classification's group, and a topic
 * inside that group.
 *
 * There is no "source" any more, because there is only one: a destination is
 * the Classification's configured, active group with a well-formed chat id, or
 * there is no destination. `IntakeRoutingService` returns null for the second
 * case rather than an object with an empty chat id, so a caller cannot send to
 * a destination that is not there.
 */
final readonly class IntakeGroupDestination
{
    public function __construct(
        public string $chatId,
        public ?int $threadId,
        public int $groupId,
    ) {}
}
