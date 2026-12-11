<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Services;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Telegram\EntityTelegramNamePolicy;
use App\Modules\Accounts\Services\Telegram\TelegramEntityContext;
use App\Modules\Accounts\ValueObjects\AccountPackage;
use App\Modules\Accounts\ValueObjects\AccountPlanPresentation;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use Illuminate\Support\Collection;

/**
 * Arabic replies for the lookup bot.
 *
 * Two details inherited from the Levant Link bot are kept deliberately, because
 * they are what made it usable rather than merely correct:
 *
 *  - Bidi isolation. An Arabic message containing an LTR value like
 *    `ut00508d06-01c9851c` renders with its parts reordered unless the value is
 *    wrapped in a directional isolate. RLM/LRI/PDI are what stop an account
 *    number appearing back to front.
 *  - Copyable identifiers. Every identifier is a code span, so one tap copies it.
 *
 * The service-status colour dots are also carried over: they mirror the colours
 * the operations spreadsheet uses, so the chat and the sheet agree at a glance.
 *
 * What is NOT carried over: the old bot's habit of gating fields on a role
 * name. Sensitive fields are gated on the same permission the web page uses,
 * and account notes on their own channel permission,
 * `telegram-account-lookup.notes.view` (see NOTES_PERMISSION_NOTE below).
 */
final readonly class AccountCardFormatter
{
    public function __construct(private EntityTelegramNamePolicy $entityNames) {}

    /** Right-to-Left Mark — anchors each line's base direction to RTL. */
    private const RLM = "\u{200F}";

    /** Left-to-Right Isolate / Pop Directional Isolate — wrap one LTR value. */
    private const LRI = "\u{2066}";

    private const PDI = "\u{2069}";

    /**
     * What the sender / supervisor card may contain, in the order it renders.
     *
     * The owner's detailed card: identity, identifiers, the two payment dates,
     * ownership, notes, the operational state and the activation date — every
     * one of them only ever for an account `AccountScopeResolver` has already
     * placed inside the reader's scope. It replaced a thirteen-field card that
     * carried the legacy `type` text under «النوع» and no payment dates.
     *
     * **Still never here: the hierarchy.** Telegram is a third party — every
     * byte crosses their servers and stays in a chat history on a phone this
     * company does not administer — and the Classification and Distribution
     * Place names do not go there for anybody. The owner is considering a
     * narrower rule for THIS channel (hierarchy widening — OWNER DECISION
     * PENDING); until that decision is made the card is exactly as private as
     * before. It is laid out as an ordered list precisely so the pending rows
     * can be added at one place without redesigning it.
     *
     * The list is the authority. A field added to a card without being added
     * here is a leak, and `ScopedLookupMatrixTest` fails on it.
     *
     * @var list<string>
     */
    public const RESTRICTED_KEYS = [
        'account_number', 'device_type', 'account_name',
        'serial_number', 'kit_number', 'ut_number', 'acc_number',
        // Due and paid dates: operational, not sensitive — neither is in
        // `StarlinkAccount::SENSITIVE_FIELDS`, and the web shows both to this
        // same reader. The money itself stays in FINANCIAL_KEYS.
        'payment_due_date', 'payment_date',
        'ownership_type',
        // Only with `telegram-account-lookup.notes.view`.
        'notes',
        'service_status', 'package', 'activated_at',
        'updated_at',
    ];

    /**
     * Fields that must never appear in a Telegram reply, whoever is asking.
     *
     * Named rather than merely absent, so the rule is greppable and so the
     * test that enforces it reads from the same list the comment above
     * describes.
     *
     * `entity` used to be here and is not any more. That is the ONLY change to
     * this contract: the owner decided a Classification may opt its own branch
     * names into Telegram, so the Entity moved to the conditional list below.
     * The Classification, the Distribution Place and the Ameen code are
     * unchanged, unconditional and have no flag — and the two lists are
     * deliberately separate so relaxing one cannot be mistaken for relaxing the
     * other.
     *
     * @var list<string>
     */
    public const NEVER_SENT = [
        'classification', 'distribution_place', 'ameen_code',
    ];

    /**
     * Fields a Classification may opt into, and nobody else may.
     *
     * One entry, and the shape exists so a second one has to be added
     * deliberately. `EntityTelegramNamePolicy` is the authority over whether it
     * renders; this list is what the matrix test reads so "conditionally sent"
     * is a stated category rather than a field that fell out of NEVER_SENT.
     *
     * @var list<string>
     */
    public const CONDITIONALLY_SENT = ['entity'];

    /**
     * The financial block, and the one card that may carry it.
     *
     * The full card carries it for whoever holds the effective
     * `starlink-accounts.sensitive-fields.view` — the caller decides that
     * through `AccountCapabilities::canViewSensitive()` and passes a boolean.
     * It used to be "the admin role AND the permission"; RBAC v2 made the
     * permission the authority, so a custom role granted it on the roles page
     * gets the block and an admin denied it does not.
     * `restrictedCard()` never renders it whatever the caller passes: the
     * sender / supervisor projection is the stronger boundary.
     *
     * The two payment DATES used to be here too and moved to every card: they
     * say when an account is due and was paid, not what anybody is charged,
     * and are not sensitive fields anywhere else on the platform.
     *
     * @var list<string>
     */
    public const FINANCIAL_KEYS = [
        'billing_account', 'financial_status',
    ];

    /**
     * Renders one account.
     *
     * @param  bool  $canViewFinancial  the caller's decision on the money block:
     *                                  the effective sensitive-fields
     *                                  permission. Ignored on a restricted card.
     * @param  bool  $restricted  the sender / supervisor projection
     * @param  bool  $canViewNotes  `telegram-account-lookup.notes.view`.
     *                              Defaults to false: a caller that has not
     *                              answered the question sends no notes.
     */
    public function card(StarlinkAccount $account, bool $canViewFinancial, bool $restricted = false, bool $canViewNotes = false): string
    {
        // A restricted card never carries money, whatever the caller decided.
        // The projection is the authority, not the argument.
        return $restricted
            ? $this->restrictedCard($account, $canViewNotes)
            : $this->fullCard($account, $canViewFinancial, $canViewNotes);
    }

    /**
     * The card a Classification Supervisor or a Sender receives.
     *
     * Built from RESTRICTED_KEYS above — not a full card with fields removed.
     * A field added to the full card tomorrow must not appear here by accident,
     * which is the same rule the API resource and the export already follow.
     * No availability, inventory state or activation job: those are internal
     * to operations.
     */
    private function restrictedCard(StarlinkAccount $account, bool $canViewNotes): string
    {
        $lines = $this->header($account);

        $lines[] = '';
        $lines[] = self::RLM.MarkdownV2::bold('الحساب');
        $lines[] = $this->row('رقم الحساب', $this->ltr(MarkdownV2::code($account->account_number)));
        $lines[] = $this->row('النوع', MarkdownV2::text($this->deviceType($account)));
        $lines[] = $this->row('اسم الحساب', MarkdownV2::code($account->account_name));

        // The branch, when its Classification has opted in. Nothing else from
        // the hierarchy — see NEVER_SENT and the pending decision above.
        foreach ($this->entityLine($account) as $line) {
            $lines[] = $line;
        }

        array_push($lines, ...$this->identifiers($account));
        array_push($lines, ...$this->paymentDates($account));

        $lines[] = '';
        $lines[] = self::RLM.MarkdownV2::bold('الحالة التشغيلية');
        $lines[] = $this->row('حالة الخدمة', $this->serviceStatus($account));
        $lines[] = $this->row('الباقة', MarkdownV2::text($this->package($account)));
        $lines[] = $this->row('نوع الملكية', MarkdownV2::text($account->ownership_type ?: '—'));
        $lines[] = $this->row('تاريخ التفعيل', MarkdownV2::text($account->activated_at?->format('Y-m-d') ?: '—'));

        array_push($lines, ...$this->notes($account, $canViewNotes));
        $lines[] = '';
        $lines[] = $this->row('آخر تحديث', MarkdownV2::text($account->updated_at?->format('Y-m-d') ?: '—'));

        return implode("\n", $lines);
    }

    /**
     * The card everybody else receives — an employee, an administrator, a
     * custom role.
     *
     * Wider than the restricted card by a live activation job and the money,
     * and the same in the hierarchy: no Classification and no Distribution
     * Place, for an administrator either. Notes follow their permission; money
     * follows FINANCIAL_KEYS.
     *
     * No «الإتاحة», «حالة المخزون» or «حالة المخزون التقنية» (owner,
     * 2026-10-14). They described the FIFO allocation queue Activation V2
     * retired; nothing writes them any more, and a card telling the reader
     * «حالة المخزون: غير متاح» beside «الإتاحة: متاح» confused the people it
     * was for. The web table dropped them for the same reason
     * (`AccountCapabilities::COLUMN_ORDER`). «حالة الخدمة» is the state.
     */
    private function fullCard(StarlinkAccount $account, bool $canViewFinancial, bool $canViewNotes): string
    {
        $lines = $this->header($account);

        $lines[] = '';
        $lines[] = self::RLM.MarkdownV2::bold('الحساب');
        $lines[] = $this->row('رقم الحساب', $this->ltr(MarkdownV2::code($account->account_number)));
        $lines[] = $this->row('اسم الحساب', MarkdownV2::code($account->account_name));
        $lines[] = $this->row('نوع الجهاز', MarkdownV2::text($this->deviceType($account)));

        // The branch, when its Classification has opted in — the same rule and
        // the same policy object as the restricted card, so the two cards can
        // never disagree about what a reader may see. See NEVER_SENT.
        foreach ($this->entityLine($account) as $line) {
            $lines[] = $line;
        }

        array_push($lines, ...$this->identifiers($account));
        array_push($lines, ...$this->paymentDates($account));

        $lines[] = '';
        $lines[] = self::RLM.MarkdownV2::bold('الحالة التشغيلية');
        $lines[] = $this->row('حالة الخدمة', $this->serviceStatus($account));
        $lines[] = $this->row('الباقة', MarkdownV2::text($this->package($account)));
        $lines[] = $this->row('نوع الملكية', MarkdownV2::text($account->ownership_type ?: '—'));
        $lines[] = $this->row('تاريخ التفعيل', MarkdownV2::text($account->activated_at?->format('Y-m-d') ?: '—'));

        $active = $account->activeActivationJob;
        if ($active !== null) {
            $lines[] = $this->row('مهمة تفعيل نشطة', MarkdownV2::text($this->activationLabel($active->status->value)));
        }

        array_push($lines, ...$this->notes($account, $canViewNotes));

        /*
         * The financial block: the sensitive-fields permission decides.
         *
         * See FINANCIAL_KEYS. The caller decides eligibility once and passes a
         * boolean; this renders the fields or omits the section entirely,
         * never a heading with dashes under it, which would tell a reader
         * without the permission that there was something to see.
         */
        if ($canViewFinancial) {
            $lines[] = '';
            $lines[] = self::RLM.MarkdownV2::bold('البيانات المالية');
            $lines[] = $this->row('حساب الفوترة', MarkdownV2::code($account->billing_account));
            $lines[] = $this->row('الحالة المالية', MarkdownV2::text($account->financial_status ?: '—'));
        }

        return implode("\n", $lines);
    }

    /** @return list<string> */
    private function header(StarlinkAccount $account): array
    {
        $lines = [self::RLM.'✅ '.MarkdownV2::bold('تم العثور على الحساب')];
        foreach ($this->badges($account) as $badge) {
            $lines[] = self::RLM.$badge;
        }

        return $lines;
    }

    /** @return list<string> */
    private function identifiers(StarlinkAccount $account): array
    {
        return [
            '',
            self::RLM.MarkdownV2::bold('المعرفات'),
            $this->row('السيريال', $this->ltr(MarkdownV2::code($account->serial_number))),
            $this->row('KIT', $this->ltr(MarkdownV2::code($account->kit_number))),
            $this->row('UT', $this->ltr(MarkdownV2::code($account->ut_number))),
            $this->row('ACC', $this->ltr(MarkdownV2::code($account->acc_number))),
        ];
    }

    /**
     * When the account is due and when it was last paid. Dates, not money —
     * the amounts and the billing account stay in the financial block.
     *
     * @return list<string>
     */
    private function paymentDates(StarlinkAccount $account): array
    {
        return [
            '',
            self::RLM.MarkdownV2::bold('الدفع'),
            $this->row('تاريخ الاستحقاق', MarkdownV2::text($account->payment_due_date?->format('Y-m-d') ?: '—')),
            // Free text as the workbook stores it, never parsed into a date.
            $this->row('تاريخ الدفع', MarkdownV2::text($account->payment_date ?: '—')),
        ];
    }

    /**
     * The account's own notes — the `starlink_accounts.notes` column and
     * nothing else: no audit text, no request or completion notes.
     *
     * NOTES_PERMISSION_NOTE: gated on `telegram-account-lookup.notes.view`, a
     * permission about the CHANNEL. The web shows notes to every reader of an
     * account; Telegram is a third party, so whether they may travel there is
     * its own decision, per role and per person, from the roles page. Without
     * it the line is omitted entirely rather than shown empty.
     *
     * @return list<string>
     */
    private function notes(StarlinkAccount $account, bool $canViewNotes): array
    {
        if (! $canViewNotes) {
            return [];
        }

        return ['', $this->row('ملاحظات', MarkdownV2::text($account->notes ?: '—'))];
    }

    /**
     * The numbered chooser shown when several accounts match.
     *
     * @param  Collection<int,StarlinkAccount>  $accounts  the current page
     */
    public function selectionList(
        Collection $accounts,
        int $page,
        int $pageCount,
        int $total,
        int $offset,
    ): string {
        $lines = [];
        $lines[] = self::RLM.'🔎 '.MarkdownV2::bold(sprintf('%d حساباً مطابقاً', $total));
        $lines[] = self::RLM.MarkdownV2::text('أرسل رقم الاختيار للحصول على تفاصيل الحساب.');
        $lines[] = '';

        $number = $offset + 1;
        foreach ($accounts as $account) {
            $dot = $this->statusDot($account->service_status);
            /*
             * The account's own name, not its entity.
             *
             * This line read `account_number — entity name`, which put the
             * hierarchy into every multi-result search even though no card
             * carried it. A leak in the chooser is worse than one in the card:
             * a search that matches ten accounts sends ten of them at once,
             * and nobody has to open anything.
             */
            $label = $account->account_name ?: '—';

            /*
             * The branch is APPENDED, never substituted.
             *
             * This line once read `account_number — entity name`, which put the
             * hierarchy into every multi-result search while no card carried it,
             * and the fix at the time was to print the account's own name
             * instead. That fix stays: the account name is the useful half, and
             * losing it again to make room for a branch would undo the repair.
             *
             * The branch joins it where the Classification has opted in, under
             * the same policy as the cards — so a chooser and the card it opens
             * cannot disagree about what a reader may see.
             */
            $branch = $this->entityNames->forAccount($account, TelegramEntityContext::Presentation);
            $lines[] = self::RLM.MarkdownV2::bold((string) $number).'\\. '
                .$dot.' '.$this->ltr(MarkdownV2::code($account->account_number))
                .' — '.MarkdownV2::text($label)
                .($branch === null ? '' : ' — '.MarkdownV2::text($branch));
            $number++;
        }

        $lines[] = '';
        if ($pageCount > 1) {
            $lines[] = self::RLM.MarkdownV2::text(sprintf('صفحة %d من %d', $page + 1, $pageCount));
            $lines[] = self::RLM.MarkdownV2::text('أرسل 0 للصفحة التالية، أو # للصفحة السابقة.');
        }
        $lines[] = self::RLM.MarkdownV2::text('أرسل /cancel للإلغاء.');

        return implode("\n", $lines);
    }

    public function tooManyResults(int $cap): string
    {
        return self::RLM.'⚠️ '.MarkdownV2::bold('النتائج كثيرة').
            "\n".self::RLM.MarkdownV2::text(sprintf(
                'يوجد أكثر من %d حساب مطابق. أضف مزيداً من الخانات لتحديد البحث.',
                $cap,
            ));
    }

    /**
     * The single answer for "no such account" and "not yours".
     *
     * Identical on purpose. A distinct "you may not see this one" would confirm
     * the account number exists, which is all an enumeration attempt needs.
     */
    public function notFound(bool $listStillPending = false): string
    {
        $text = self::RLM.'❌ '.MarkdownV2::bold('لا يوجد حساب مطابق').
            "\n".self::RLM.MarkdownV2::text('تأكد من المعرف وأعد المحاولة، أو أرسل /help لمعرفة صيغ البحث.');

        if ($listStillPending) {
            // The sender may have meant a menu position outside the list's range,
            // which is read as a search. Saying so avoids a dead end, and reveals
            // nothing about what does or does not exist.
            $text .= "\n".self::RLM.MarkdownV2::text('القائمة السابقة ما زالت متاحة — أرسل رقم الاختيار منها.');
        }

        return $text;
    }

    public function unauthorized(): string
    {
        return self::RLM.'⛔ '.MarkdownV2::bold('غير مصرح لك باستخدام هذا البوت').
            "\n".self::RLM.MarkdownV2::text('راجع الإدارة لربط حسابك.');
    }

    public function rateLimited(int $seconds): string
    {
        return self::RLM.'⏳ '.MarkdownV2::bold('طلبات كثيرة').
            "\n".self::RLM.MarkdownV2::text(sprintf('انتظر %d ثانية ثم أعد المحاولة.', max(1, $seconds)));
    }

    public function inputTooLong(int $max): string
    {
        return self::RLM.'⚠️ '.MarkdownV2::text(sprintf('النص طويل. الحد الأقصى %d خانة.', $max));
    }

    public function cancelled(): string
    {
        return self::RLM.'✅ '.MarkdownV2::text('تم الإلغاء. أرسل معرفاً جديداً للبحث.');
    }

    public function nothingToCancel(): string
    {
        return self::RLM.MarkdownV2::text('لا يوجد بحث معلّق. أرسل معرفاً للبحث.');
    }

    public function selectionExpired(): string
    {
        return self::RLM.MarkdownV2::text('انتهت صلاحية القائمة السابقة. أعد إرسال المعرف للبحث من جديد.');
    }

    public function unavailableService(): string
    {
        return self::RLM.MarkdownV2::text('الخدمة غير متاحة حالياً. حاول لاحقاً.');
    }

    public function start(): string
    {
        return self::RLM.'👋 '.MarkdownV2::bold('خدمة استعلام الحسابات').
            "\n".self::RLM.MarkdownV2::text('أرسل معرف الحساب مباشرة — لا حاجة لأي أمر.').
            "\n".self::RLM.MarkdownV2::text('أرسل /help لمعرفة صيغ البحث المدعومة.');
    }

    public function help(): string
    {
        $lines = [];
        $lines[] = self::RLM.'📘 '.MarkdownV2::bold('صيغ البحث المدعومة');
        $lines[] = '';
        $lines[] = self::RLM.MarkdownV2::text('أرسل أياً من التالي كما هو، بدون أمر:');
        $lines[] = self::RLM.'• '.MarkdownV2::bold('رقم الحساب').' — '.MarkdownV2::text('كاملاً، مثل ').$this->ltr(MarkdownV2::code('550')).MarkdownV2::text(' أو ').$this->ltr(MarkdownV2::code('M500'));
        $lines[] = self::RLM.'• '.MarkdownV2::bold('السيريال').' — '.MarkdownV2::text('كاملاً كما هو مطبوع على الجهاز');
        $lines[] = self::RLM.'• '.MarkdownV2::bold('رقم الطقم KIT').' — '.MarkdownV2::text('كاملاً');
        $lines[] = self::RLM.'• '.MarkdownV2::bold('معرف ACC').' — '.MarkdownV2::text('كاملاً');
        // Whole, never its last digits: the suffix search is retired.
        $lines[] = self::RLM.'• '.MarkdownV2::bold('معرف UT').' — '.MarkdownV2::text('كاملاً، مع ut في أوله أو بدونها');
        $lines[] = '';
        $lines[] = self::RLM.MarkdownV2::text('عند تعدد النتائج ترسل لك قائمة مرقّمة، فترد برقم الاختيار.');
        $lines[] = self::RLM.MarkdownV2::text('تظهر لك الحسابات التابعة لنطاق وصولك فقط.');
        $lines[] = '';
        $lines[] = self::RLM.MarkdownV2::bold('الأوامر').': /start · /help · /cancel';

        return implode("\n", $lines);
    }

    /** @return list<string> */
    private function badges(StarlinkAccount $account): array
    {
        // No «غير متاح» badge: it meant `availability_status`, the retired
        // allocation concept the card no longer prints (see fullCard()).
        $badges = [];
        if (! $account->is_active) {
            $badges[] = MarkdownV2::bold('مؤرشف / غير نشط');
        }
        if ($account->hasUnresolvedHierarchy()) {
            $badges[] = MarkdownV2::bold('قيمة مستوردة غير مربوطة');
        }

        return $badges;
    }

    /**
     * The «الجهة» block, or nothing at all.
     *
     * Returns a LIST so the caller appends without a conditional of its own:
     * the blank separator has to come with the line or the card grows a stray
     * empty row on every account whose branch may not be named. Both cards call
     * it in the same position, so the layout is identical whether or not the
     * Classification opted in.
     *
     * `Presentation` is correct for both: the reader reached this card through
     * `AccountScopeResolver`, which has already decided they may see the
     * account. This only decides whether the branch is named or left out.
     *
     * @return list<string>
     */
    private function entityLine(StarlinkAccount $account): array
    {
        $name = $this->entityNames->forAccount($account, TelegramEntityContext::Presentation);
        if ($name === null) {
            return [];
        }

        return ['', $this->row('الجهة', MarkdownV2::text($name))];
    }

    private function row(string $label, string $value): string
    {
        return self::RLM.'• '.MarkdownV2::bold($label).': '.$value;
    }

    /** Wraps an already-rendered LTR fragment so RTL context cannot reorder it. */
    private function ltr(string $rendered): string
    {
        return self::LRI.$rendered.self::PDI;
    }

    private function deviceType(StarlinkAccount $account): string
    {
        return match ($account->device_type?->value) {
            'mini' => 'ميني',
            'standard' => 'ستاندرد',
            default => '—',
        };
    }

    /**
     * «الباقة» for this card, as its label — never the amount.
     *
     * A linked commercial plan takes precedence. For unlinked accounts, preserve
     * the owner's legacy lookup rule (2026-10-14): the `package` the
     * activation workflow recorded, when it names a package we sell; otherwise
     * the plan value Provider Sync wrote, read strictly through
     * `ProviderPlanValue::packageFor()` (65 or 130, nothing rounded into
     * either); otherwise the dash. Reading `package` alone printed «—» for
     * nearly the whole estate, which predates the workflow that writes it.
     *
     * Deliberately NOT `StoredPlan`, whose order is the reverse (the synced
     * value first). That order stays the authority for plan change and the
     * Extension's panel (owner, 2026-10-03); this card's order is a display
     * decision for this card alone, so it lives here rather than in a shared
     * rule another flow would inherit.
     *
     * Only the label leaves this method. The amount is a sensitive field and a
     * restricted card carries no money; the plan's NAME is a field both cards
     * show. Read raw, as `StoredPlan` reads it: the decimal cast turns a value
     * it cannot parse into an exception instead of "unknown".
     */
    private function package(StarlinkAccount $account): string
    {
        if ($account->commercial_plan_id !== null) {
            return AccountPlanPresentation::label($account) ?? AccountPackage::UNKNOWN_LABEL;
        }

        if (AccountPackage::isKnown($account->package)) {
            return AccountPackage::label($account->package);
        }

        $amount = $account->getAttributes()['financial_value_amount'] ?? null;

        return AccountPackage::label(ProviderPlanValue::packageFor($amount === null ? null : (string) $amount));
    }

    private function activationLabel(string $status): string
    {
        return match ($status) {
            'waiting_for_account' => 'بانتظار حساب',
            'pending' => 'قيد التنفيذ',
            'awaiting_failure_reason' => 'بانتظار سبب عدم التفعيل',
            'dispatch_failed' => 'فشل الإرسال',
            'activated' => 'تم التفعيل',
            'failed' => 'فشل',
            'cancelled' => 'ملغى',
            default => $status,
        };
    }

    private function serviceStatus(StarlinkAccount $account): string
    {
        $value = trim((string) ($account->service_status ?? ''));
        if ($value === '') {
            return MarkdownV2::text('—');
        }

        return $this->statusDot($account->service_status).' '.MarkdownV2::text($value);
    }

    /** Colour dots mirroring the operations spreadsheet, so the two agree. */
    private function statusDot(?string $status): string
    {
        return match (trim((string) $status)) {
            InventoryServiceStatus::ACTIVE => '🟢',
            'الايميل محظور', 'عطل كهرباء', 'عطل مدخل الصحن', 'مضروب', 'لا يوجد عليه حساب' => '🔴',
            'الغاء خدمة لحين معرفة الجهة' => '🟣',
            'ايقاف مؤقت' => '🟠',
            'تم تفعيله من قبل الجهة' => '🔵',
            'محظور' => '🟡',
            'غير مفعل بعد' => '🔘',
            'متوقف بسبب الفاتورة' => '💎',
            default => '⚪',
        };
    }
}
