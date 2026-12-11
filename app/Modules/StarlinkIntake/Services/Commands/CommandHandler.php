<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\StarlinkIntake\Models\IntakeConversation;

/**
 * A bot command's wizard: its key (matches the conversation `command`), the
 * first prompt shown when it starts, and how each answer is handled.
 *
 * The first prompt is given the conversation it opens, already started: a
 * wizard whose length depends on who is asking (/جديد and «رقم الكتاب») counts
 * its questions from that person's own branches.
 */
interface CommandHandler
{
    public function key(): string;

    public function firstPrompt(IntakeConversation $conversation): string;

    public function handleAnswer(IntakeConversation $conversation, string $text): StepResult;
}
