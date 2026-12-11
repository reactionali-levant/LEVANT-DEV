<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\RequestCenter;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;

/**
 * What a request's state is called, in the language of the thing that happened.
 *
 * `intake_submissions.status` is three words — pending, done, not_done — and it
 * is storage, not product. Both Request surfaces were showing it raw, and they
 * were not even showing the same raw: the assigned view fell through to
 * «منجز» because its projection carried no stage, and the admin overview showed
 * «مكتمل» because its projection did. One request, one moment, two words, and
 * neither said what happened to the device.
 *
 * The bot has never had that problem — `IntakeMessageCatalog::statusLabel()`
 * has said «تم الإيقاف» per command since the operator keyboard was written.
 * This is the same idea for the web, in one place both views read, so a third
 * surface cannot invent a third vocabulary.
 *
 * The web wording is deliberately longer than the bot's. «تم الحل» is
 * unambiguous under a device card in a chat; a table column that sits beside a
 * type column needs «تم حل العطل» to stand on its own.
 */
final readonly class RequestStatusPresenter
{
    /** Tones the SPA maps to badge classes. Never a colour, never a class name. */
    public const TONE_OK = 'ok';

    public const TONE_ERROR = 'error';

    public const TONE_WAITING = 'waiting';

    public const TONE_ACTIVE = 'active';

    /**
     * What actually happened, per request type.
     *
     * Keyed by `CommandRegistry` command, which is what `intake_submissions`
     * stores. A type this does not know falls back to the neutral pair rather
     * than throwing: an unrecognised row still has to render.
     *
     * @var array<string,array{0:string,1:string}>
     */
    private const OUTCOMES = [
        'fault' => ['تم حل العطل', 'لم يتم حل العطل'],
        'password_change' => ['تم تغيير كلمة المرور', 'لم يتم تغيير كلمة المرور'],
        'device_stop' => ['تم إيقاف الجهاز', 'لم يتم إيقاف الجهاز'],
        'device_temporary_stop' => ['تم الإيقاف المؤقت للجهاز', 'لم يتم الإيقاف المؤقت للجهاز'],
        'stopped_device_reactivation' => ['تمت إعادة تفعيل الجهاز', 'لم تتم إعادة تفعيل الجهاز'],
        'plan_change' => ['تم تغيير الباقة', 'لم يتم تغيير الباقة'],
        'technical_account_addition' => ['تمت إضافة الحساب التقني', 'لم تتم إضافة الحساب التقني'],
        'new_activation' => ['تم التفعيل', 'لم يتم التفعيل'],
    ];

    private const NEUTRAL_OUTCOME = ['تم تنفيذ الطلب', 'لم يتم تنفيذ الطلب'];

    /**
     * Where the request sits, as one machine key.
     *
     * Lifted out of the projector, which kept it private and used it in exactly
     * one of its five projections — which is how the two surfaces ended up
     * disagreeing. Derived, never stored: a column for it would be a fourth
     * state machine beside the three that already exist.
     */
    public function stage(IntakeSubmission $submission, bool $internal = true): string
    {
        if ($submission->approval_status === IntakeSubmission::APPROVAL_PENDING) {
            return 'awaiting_approval';
        }
        if ($submission->approval_status === IntakeSubmission::APPROVAL_REJECTED) {
            return 'rejected';
        }
        if ($submission->status === IntakeSubmission::STATUS_DONE) {
            return 'completed';
        }
        if ($submission->status === IntakeSubmission::STATUS_NOT_DONE) {
            return 'not_completed';
        }
        // Handed to the supplier: nobody else may act until they answer. An
        // internal fact — the requester's own view reads it as in progress,
        // exactly as they are never told a «no».
        if ($internal && $submission->hasActiveSupplierHandoff()) {
            return 'awaiting_supplier';
        }

        return $submission->activationJobs()->exists() ? 'in_activation' : 'in_progress';
    }

    /**
     * The sentence a person reads, and the tone it is drawn in.
     *
     * Stage decides first: a request the supervisor has not approved is not
     * "قيد المعالجة" whatever the status column says, and a rejected one is
     * finished in a way no outcome wording describes. Only a terminal status
     * reaches the per-type table.
     *
     * @return array{key:string,label:string,tone:string}
     */
    public function display(IntakeSubmission $submission, bool $internal = true): array
    {
        return $this->describe($submission, $internal, namesConversion: true);
    }

    /**
     * What the person who FILED the request reads on «طلباتي».
     *
     * Everything `display($submission, false)` hides, and one thing more: an
     * Operator's type change waiting on the Supervisor reads as the plain
     * «بانتظار موافقة المشرف» — the bot's `/استعلام` wording — never «… على
     * تحويل النوع». The requester is not told a conversion was proposed
     * (WORKFLOWS § 9). The Supervisor's projection keeps the conversion
     * wording: deciding it is their job.
     *
     * The type beside it is `IntakeSubmission::requesterFacing()`'s, so the
     * row names the type the requester filed, not the one proposed.
     *
     * @return array{key:string,label:string,tone:string}
     */
    public function requesterDisplay(IntakeSubmission $submission): array
    {
        return $this->describe($submission, internal: false, namesConversion: false);
    }

    /** @return array{key:string,label:string,tone:string} */
    private function describe(IntakeSubmission $submission, bool $internal, bool $namesConversion): array
    {
        $stage = $this->stage($submission, $internal);
        $command = (string) $submission->command;

        return match ($stage) {
            // Same stage — nobody may act on it yet — but a different wait: an
            // Operator's TYPE CHANGE, not the request as filed.
            'awaiting_approval' => $namesConversion && $submission->pendingConversion() !== null
                ? $this->of($stage, 'بانتظار موافقة المشرف على تحويل النوع', self::TONE_WAITING)
                : $this->of($stage, 'بانتظار موافقة المشرف', self::TONE_WAITING),
            'rejected' => $this->of($stage, 'مرفوض', self::TONE_ERROR),
            'awaiting_supplier' => $this->of($stage, 'بانتظار المورد', self::TONE_WAITING),
            // Billing owns this one, and saying so is the whole point: an
            // operator looking at it has nothing to do and needs to know why.
            'in_activation' => $this->of($stage, 'بانتظار قسم التفعيل', self::TONE_WAITING),
            'in_progress' => $this->of($stage, 'قيد المعالجة', self::TONE_ACTIVE),
            'completed' => $this->of($stage, $this->outcome($command, true), self::TONE_OK),
            'not_completed' => $this->of($stage, $this->outcome($command, false), self::TONE_ERROR),
            default => $this->of($stage, 'قيد المعالجة', self::TONE_ACTIVE),
        };
    }

    /**
     * The actions this row may offer, named after what they do.
     *
     * Derived from the request type and the capabilities the controller already
     * computed — never from the status alone. A capability the actor does not
     * hold produces no action, which is what keeps Billing's activation
     * outcomes out of an operator's dropdown.
     *
     * @param  array<string,bool>  $capabilities
     * @return list<array{key:string,label:string,tone:string}>
     */
    public function actions(IntakeSubmission $submission, array $capabilities): array
    {
        if (($capabilities['can_set_status'] ?? false) !== true) {
            return [];
        }

        $command = (string) $submission->command;

        // Only done and not-done, exactly as the bot's operator keyboard —
        // there is no "put it back to pending", because re-opening a finished
        // request would let its lifecycle effects run a second time.
        return [
            ['key' => IntakeSubmission::STATUS_DONE, 'label' => $this->outcome($command, true), 'tone' => self::TONE_OK],
            ['key' => IntakeSubmission::STATUS_NOT_DONE, 'label' => $this->outcome($command, false), 'tone' => self::TONE_ERROR],
        ];
    }

    private function outcome(string $command, bool $done): string
    {
        $pair = self::OUTCOMES[$command] ?? self::NEUTRAL_OUTCOME;

        return $done ? $pair[0] : $pair[1];
    }

    /** @return array{key:string,label:string,tone:string} */
    private function of(string $key, string $label, string $tone): array
    {
        return ['key' => $key, 'label' => $label, 'tone' => $tone];
    }
}
