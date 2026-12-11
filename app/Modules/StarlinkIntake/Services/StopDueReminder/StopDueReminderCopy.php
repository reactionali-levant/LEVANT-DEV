<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\StopDueReminder;

use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder as Reminder;
use App\Modules\StarlinkIntake\Services\Commands\DeviceTemporaryStopCommand;

/**
 * Every word a near-due stop reminder puts on Telegram, above the request's
 * own card.
 *
 * The Operator's own message, and only the operational facts: the request
 * type, the account number, the due date the request qualified against and
 * how far away it is now. No amount, no billing account, no financial status —
 * a due date is operational, as on the lookup card. No hierarchy either: the
 * card underneath already carries what the Telegram channel rule allows.
 *
 * A temporary stop is never called a stop: an Operator ending a subscription
 * and one pausing it are doing different work.
 */
final class StopDueReminderCopy
{
    /** The warning that travels with the request's first card to the Operator. */
    public function first(Reminder $reminder, string $today): string
    {
        $remaining = StopDueReminderRule::daysBetween($today, $reminder->payment_due_date->format('Y-m-d'));

        return implode("\n", [
            $remaining < 0 ? '⚠️ تاريخ استحقاق هذا الجهاز قد مضى.' : '⚠️ تاريخ استحقاق هذا الجهاز قريب جداً.',
            'نوع الطلب: '.$this->type($reminder),
            'رقم الجهاز: '.$reminder->account_number,
            'تاريخ الاستحقاق: '.$reminder->payment_due_date->format('Y-m-d'),
            'المتبقي: '.$this->remaining($remaining),
            'يرجى إكمال الطلب قبل تاريخ الاستحقاق.',
        ]);
    }

    /** Every warning after the first: the request is still open. */
    public function repeat(Reminder $reminder, string $today): string
    {
        $due = $reminder->payment_due_date->format('Y-m-d');
        $remaining = StopDueReminderRule::daysBetween($today, $due);
        $request = $this->subject($reminder);

        return implode("\n", [
            $remaining < 0
                ? "⚠️ تذكير: {$request} ما زال مفتوحاً، وقد مضى تاريخ استحقاقه {$due}. يرجى إكمال الطلب."
                : "⚠️ تذكير: {$request} ما زال مفتوحاً، وتاريخ الاستحقاق {$due} قريب. يرجى إكمال الطلب.",
            'المتبقي: '.$this->remaining($remaining),
        ]);
    }

    private function type(Reminder $reminder): string
    {
        return $reminder->command === DeviceTemporaryStopCommand::KEY ? 'إيقاف مؤقت' : 'إيقاف';
    }

    private function subject(Reminder $reminder): string
    {
        return $reminder->command === DeviceTemporaryStopCommand::KEY
            ? "طلب الإيقاف المؤقت للجهاز {$reminder->account_number}"
            : "طلب إيقاف الجهاز {$reminder->account_number}";
    }

    private function remaining(int $days): string
    {
        return match (true) {
            $days === 0 => 'الاستحقاق اليوم',
            $days === 1 => 'يوم واحد',
            $days === 2 => 'يومان',
            $days > 2 => "{$days} أيام",
            $days === -1 => 'مضى يوم واحد على الاستحقاق',
            $days === -2 => 'مضى يومان على الاستحقاق',
            $days >= -10 => 'مضت '.abs($days).' أيام على الاستحقاق',
            default => 'مضى '.abs($days).' يوماً على الاستحقاق',
        };
    }
}
