<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\SubmissionEntityName;

/**
 * Every Arabic string the completion card renders.
 *
 * Separate from `IntakeMessageCatalog` only in file, not in principle: that
 * class is already 1,200 lines and this is a self-contained surface with its
 * own vocabulary. Plain text, no Markdown, same as the rest of the bot.
 *
 * The internal account note is never worded as something the customer will
 * see, because it is not: it goes to `starlink_accounts.notes` and stops there.
 * The prompt says so, so nobody types a message to the customer into it.
 */
final readonly class CompletionCardCopy
{
    public function __construct(
        private IntakeMessageCatalog $messages,
        private SubmissionEntityName $entityNames,
    ) {}

    /**
     * The card body: which outcome is staged, on which request, and what is
     * still on offer.
     *
     * «Which request» is `IntakeMessageCatalog::requestSummaryLines()` — the one
     * summary this card, the retired original card and the final card all use,
     * so a request is never called one thing here and another there.
     *
     * The heading is the STAGED outcome, not a fixed «تم». «لم يتم الإيقاف» is a
     * completion too, and a card that opened with a tick above it would tell an
     * operator the opposite of what they pressed.
     *
     * Nothing here has happened yet, and the copy says so: «قبل الإنهاء» is the
     * whole point of the redesign. It deliberately does NOT say the customer has
     * been told anything, because they have not.
     */
    public function card(IntakeSubmission $submission, IntakeCompletionDraft $draft, ?string $prompt): string
    {
        $status = $draft->stagedStatus() ?? IntakeSubmission::STATUS_DONE;

        $lines = [
            $this->outcomeHeading($submission, $status),
            ...$this->messages->requestSummaryLines($submission),
            '',
        ];

        $enriches = $draft->appliesAccountEffect();

        $lines[] = $enriches
            ? 'يمكنك إضافة بيانات اختيارية قبل الإنهاء:'
            : 'يمكنك إضافة ملاحظة للعميل قبل الإنهاء:';

        /*
         * The account fields appear only where finishing would write them.
         *
         * On a `not_done`, or on a request type with no lifecycle effect, there
         * is no account write to enrich — offering a financial status there
         * invites one for an operation nobody performed, and the operator would
         * reasonably expect it to be saved somewhere.
         */
        if ($enriches) {
            $lines[] = $draft->hasFinancialStatus()
                ? '✓ الحالة المالية: '.$this->preview($draft->financial_status)
                : '• الحالة المالية';
            $lines[] = $draft->hasAccountNote()
                ? '✓ ملاحظات الحساب: '.$this->preview($draft->account_note)
                : '• ملاحظات الحساب';
        }

        $lines[] = $draft->hasCustomerNote()
            ? '✓ ملاحظة للعميل: '.$this->preview($draft->customer_note)
            : '• ملاحظة للعميل';

        if ($prompt !== null) {
            $lines[] = '';
            $lines[] = $prompt;
        }

        return implode("\n", $lines);
    }

    /** «✅ تم الإيقاف» or «⛔ لم يتم الإيقاف», from the canonical labels. */
    public function outcomeHeading(IntakeSubmission $submission, string $status): string
    {
        $mark = $status === IntakeSubmission::STATUS_DONE ? '✅' : '⛔';

        return $mark.' '.$this->messages->statusLabel($submission->command, $status);
    }

    /**
     * The original request card, once an outcome is staged on it.
     *
     * Its buttons are gone by the time this is written; without a line saying
     * why, the card simply looks broken. An operator scrolling a long chat can
     * now see at a glance which requests they have already acted on and which
     * are still waiting for them — the pain the owner reported. The request
     * summary says WHICH request, in the same words as the completion card.
     */
    public function originalStaged(IntakeSubmission $submission, string $status): string
    {
        return implode("\n", [
            "⏳ تم اختيار الإجراء: {$this->messages->statusLabel($submission->command, $status)}",
            'بانتظار الإنهاء',
            ...$this->messages->requestSummaryLines($submission),
        ]);
    }

    /** The same card after إنهاء committed. */
    public function originalFinished(IntakeSubmission $submission, string $status): string
    {
        return implode("\n", [
            "✅ تم إنهاء الطلب — {$this->messages->statusLabel($submission->command, $status)}",
            ...$this->messages->requestSummaryLines($submission),
        ]);
    }

    public function financialPrompt(): string
    {
        return '💵 أرسل الحالة المالية كنص. ستُحفظ على الحساب.';
    }

    /**
     * The note prompt, and it says where the note goes.
     *
     * There are three notes in this system and only this one is invisible to
     * the customer. An operator who thinks they are writing to the customer
     * here would write something the customer never reads.
     */
    public function accountNotePrompt(): string
    {
        return "📝 أرسل ملاحظة داخلية للحساب.\n"
            .'لن تُرسل للعميل — تُضاف إلى ملاحظات الحساب للاستخدام الداخلي.';
    }

    public function financialButton(): string
    {
        return 'الحالة المالية';
    }

    public function noteButton(): string
    {
        return 'ملاحظات الحساب';
    }

    public function customerNoteButton(): string
    {
        return 'ملاحظة للعميل';
    }

    /**
     * The note the CUSTOMER receives, and the prompt says so.
     *
     * There are three notes in this system and the operator is the one person
     * who sees all three. The account note directly above this says it is
     * internal; this one has to say the opposite just as plainly, or the two
     * buttons are a coin flip.
     *
     * It also says the customer has not been told yet, because that is the
     * change: nothing has been sent, and this is the message that will go with
     * the completion rather than after it.
     */
    public function customerNotePrompt(): string
    {
        return "📨 أرسل ملاحظة للعميل.\n"
            .'ستُرسل مع إشعار إنهاء الطلب. لم يتم إشعار العميل بعد.';
    }

    public function finishButton(): string
    {
        return 'إنهاء';
    }

    public function finished(IntakeSubmission $submission): string
    {
        return '✅ تم إنهاء الطلب '.($submission->reference ?? '').'.';
    }

    /**
     * The card itself, after إنهاء — a compact summary with no buttons.
     *
     * Preferred over posting another «تم إنهاء» message and leaving a stale
     * card above it: the operator would then have two messages about one
     * request, the older of which still looks actionable.
     */
    public function finalCard(IntakeSubmission $submission, string $status, ?string $customerNote): string
    {
        $lines = [
            $this->outcomeHeading($submission, $status),
            ...$this->messages->requestSummaryLines($submission),
            'تم إنهاء الطلب وإشعار العميل.',
        ];

        if ($customerNote !== null && trim($customerNote) !== '') {
            $lines[] = 'ملاحظة للعميل: '.$this->preview($customerNote);
        }

        return implode("\n", $lines);
    }

    /** Already handled, and saying so is kinder than a silent tap. */
    public function alreadyFinished(): string
    {
        return 'تمت معالجة الطلب مسبقاً.';
    }

    /**
     * The button pressed was drawn for a type this request no longer is — it
     * was converted since. Nothing was changed; the current card is the one to
     * use.
     */
    public function requestChanged(): string
    {
        return 'تغيّر نوع هذا الطلب بعد إرسال هذه البطاقة، ولم يتم تنفيذ أي إجراء. استخدم بطاقة الطلب الحالية.';
    }

    /** A Supervisor has not approved this request, so there is nothing to act on yet. */
    public function awaitingApproval(): string
    {
        return 'هذا الطلب بانتظار موافقة المشرف، ولا يمكن تنفيذه قبلها.';
    }

    /** The request is handed to the supplier; it is back with the Operator once they answer. */
    public function awaitingSupplier(): string
    {
        return 'هذا الطلب محال إلى المورد وبانتظار رده، ولا يمكن تنفيذه قبل ذلك.';
    }

    /**
     * A «تم» whose account change had no account to land on.
     *
     * Says what failed, which number, that nothing changed, and what to do —
     * including that «لم يتم» is still available, because that outcome has no
     * account effect and is the honest answer when the device was not touched.
     * The number is the request's own and already on its card; no hierarchy.
     */
    public function accountNotFound(string $accountNumber): string
    {
        $which = $accountNumber === '' ? 'هذا الطلب لا يحمل رقم حساب' : "رقم الحساب {$accountNumber} غير موجود في LEVANT";

        return $which.'، لذلك لم يتم تغيير أي شيء وبقي الطلب قيد الانتظار. '
            .'تحقّق من رقم الحساب مع الإدارة ثم أعد المحاولة، أو اختر «لم يتم» إن لم يُنفَّذ الإجراء.';
    }

    /**
     * A card with no staged outcome — one opened before staging existed.
     *
     * It tells the operator exactly what to do, because the recovery is one
     * press and everything they typed survives it. The alternative was
     * inferring `done`, which would have been almost always right and is not a
     * basis for completing a request and telling a customer.
     */
    public function outcomeMissing(): string
    {
        return 'لم يتم اختيار الإجراء لهذا الطلب. اضغط «تم» أو «لم يتم» من بطاقة الطلب، وستبقى البيانات التي أدخلتها كما هي.';
    }

    /**
     * What the customer is told, and the whole of it.
     *
     * The request's own status, nothing from the card. The internal account
     * note is written for whoever opens the account next; sending it here would
     * publish an internal remark to the person it is about. The financial
     * status is an estate figure and not the customer's business either.
     */
    /**
     * What the customer is told — ONE message, carrying the operator's note.
     *
     * It used to be two: a completion notice sent the moment an outcome was
     * pressed, and a note sent afterwards if the operator wrote one. That order
     * is what the owner reversed. A note arriving second is a second message
     * about a decision the person has already read and acted on, and it reads
     * as an afterthought even when it is the important half.
     *
     * The status is the one that was actually committed, not a hardcoded
     * `done`: «لم يتم» is a completion too and the customer is owed the truth
     * about which one happened.
     *
     * The internal account note and the financial status are still absent, and
     * that has not changed. The first is written for whoever opens the account
     * next; sending it here would publish an internal remark to the person it
     * is about. The second is an estate figure and not the customer's business.
     */
    public function customerCompleted(IntakeSubmission $submission, ?string $status = null): string
    {
        $status ??= (string) $submission->status;

        $body = $this->messages->completionHeadline(
            (string) $submission->command,
            $status,
            $this->messages->deviceNumberOf($submission),
            $submission->payload,
        )
            ."\n\nنوع الطلب: ".PublicRequestTypes::label((string) $submission->command)
            ."\nالحالة: ".$this->messages->statusLabel($submission->command, $status)
            // The branch, under the same policy as every other requester
            // message. This is the last thing they hear about the request,
            // so omitting it here would make the flag look intermittent.
            .$this->entityNames->line($submission);

        $note = trim((string) $submission->note);
        if ($note !== '') {
            $body .= "\n\nملاحظة: ".$note;
        }

        return $body."\n\nرقم الطلب: ".($submission->reference ?? '—');
    }

    public function refused(string $reason): string
    {
        return '⚠️ تعذّر إنهاء الطلب: '.$reason;
    }

    /**
     * A short echo of what was captured, so the tick is checkable at a glance.
     *
     * Truncated because the card is a keyboard, not a document — a 2,000
     * character note would push the buttons off a phone screen.
     */
    private function preview(?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return '—';
        }

        return mb_strlen($value) > 60 ? mb_substr($value, 0, 60).'…' : $value;
    }
}
