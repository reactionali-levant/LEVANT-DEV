<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Telegram\EntityTelegramNamePolicy;
use App\Modules\Accounts\Services\Telegram\TelegramEntityContext;
use App\Modules\Accounts\ValueObjects\AccountPackage;
use App\Modules\Accounts\ValueObjects\MinorUnits;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Data\TechnicalAccountDetails;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowGate;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Modules\StarlinkIntake\Services\SenderDeviceListPage;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffCopy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use LogicException;

/**
 * Every user-facing Arabic string for the intake bot lives here — prompts,
 * confirmations, help, and all the "exception" messages. One place to edit.
 * Plain text only (no Markdown/HTML) — see config parse_mode rationale.
 */
final class IntakeMessageCatalog
{
    /**
     * None of these is nullable, and that is load-bearing.
     *
     * Laravel's container does not resolve a nullable class-typed parameter
     * that carries a default — it takes the default — so a nullable one is
     * silently null in production. For the entity policy that would quietly
     * stop every branch being named, with no error anywhere. For the workflow
     * gate it did happen: it was nullable so that a few unit tests could build
     * this catalog by hand, and so it was null everywhere, and the /جديد
     * counter read the legacy path's «(3/3)» at the name with the priority
     * still to come. Each is required and resolved by the container, and the
     * unit tests that build the catalog by hand pass them explicitly.
     */
    public function __construct(
        private readonly SubmissionEntityName $entityNames,
        private readonly EntityTelegramNamePolicy $accountEntityNames,
        private readonly ActivationWorkflowGate $workflowGate,
    ) {}

    /**
     * Built from `PublicRequestTypes` rather than written out.
     *
     * It had been written out, and it went stale: stop, temporary stop and
     * reactivation shipped and this text kept offering the three types that
     * predated them.
     */
    public function help(): string
    {
        $offers = '';
        $examples = '';
        foreach (PublicRequestTypes::all() as $type) {
            $offers .= '• '.$type['keyword'].' — '.$type['label']."\n";
            $examples .= $type['keyword']."\n";
        }

        return "أهلاً بك في بوت الاستقبال.\n\n"
            ."يمكنك كتابة:\n\n"
            .$offers
            ."• رقم الطلب — للاستعلام عن حالة طلبك\n"
            // Both lookups, named the way a requester asks for them: one
            // device by its number, or the whole list they may see.
            ."• أجهزتي — لعرض كل الأجهزة ضمن نطاقك\n\n"
            ."أمثلة:\n"
            .$examples
            ."REQA2345\n\n"
            .'يمكنك أيضاً استخدام الأزرار بالأسفل.';
    }

    /**
     * The questions the /جديد wizard asks on one path, in the order it asks
     * them. The «(n/total)» counter takes its position and its total from this
     * list and nowhere else, so no counter can read 5/5 with a question still
     * to come.
     *
     * Two things decide the path. The activation workflow: on, the request is
     * routed by code (the Entity and the Place questions); off, it is the
     * legacy path that asks the customer's party by name and has no
     * Classification to ask a book number for. And «رقم الكتاب»: one question
     * more, after the name, where the destination's Classification asks it.
     * The device type is not a question (owner, 2026-10-14) — it is the
     * serial's.
     *
     * The routing questions are counted even when the router answers one
     * itself (a branch with one place): the counter then jumps, and never runs
     * past its total.
     *
     * @return list<string>
     */
    private function newActivationPath(bool $withBookNumber): array
    {
        if (! $this->workflowGate->enabled()) {
            return ['identifier', 'customer_party', 'name', 'priority'];
        }

        return $withBookNumber
            ? ['identifier', 'entity', 'place', 'name', 'book_number', 'priority']
            : ['identifier', 'entity', 'place', 'name', 'priority'];
    }

    /** «(n/total)» for one question on its path. */
    private function newActivationCounter(string $question, bool $withBookNumber): string
    {
        $path = $this->newActivationPath($withBookNumber);
        $index = array_search($question, $path, true);
        if ($index === false) {
            // A question this path does not ask has no number on it; printing
            // «(1/n)» for it would be the miscount this list exists to stop.
            throw new LogicException("New Activation path does not ask {$question}.");
        }

        return '('.($index + 1).'/'.count($path).')';
    }

    /**
     * The first question, before anybody knows where the request is going.
     *
     * `$mayAskBookNumber` is whether any destination the sender may route to
     * asks «رقم الكتاب». Its total is the longest path they can take; once the
     * destination is known, the name's counter is exact — so a total may
     * shrink by one for a sender whose branches disagree, and it never grows.
     */
    public function askIdentifier(bool $mayAskBookNumber = false): string
    {
        $counter = $this->newActivationCounter('identifier', $mayAskBookNumber);

        return "📝 طلب تفعيل جديد {$counter}\n"
            ."أرسل Serial Number الخاص بالجهاز.\n"
            .'مثال: '.implode(' أو ', array_map(self::ltr(...), SerialNumber::EXAMPLES))."\n"
            .'أو /الغاء للإلغاء.';
    }

    public function askCustomerParty(): string
    {
        return "✅ تم.\n📝 {$this->newActivationCounter('customer_party', false)} أرسل اسم الجهة.";
    }

    /**
     * Hierarchy pickers. The list is numbered rather than an inline keyboard:
     * a branch can hold hundreds of places, and a keyboard that size is
     * unusable on a phone. A sender may reply with the number or type the name.
     *
     * @param  list<string>  $lines
     */
    public function askHierarchyChoice(string $title, array $lines, bool $hasMore, int $total): string
    {
        $body = $title."\n\n".implode("\n", $lines);
        if ($hasMore) {
            $body .= "\n\n".'➡️ أرسل 0 لعرض المزيد ('.$total.' إجمالاً).';
        }

        return $body."\n\n".'↩️ أرسل # للرجوع خطوة.';
    }

    /*
     * The titles of the unreferenced classification → entity → place walk
     * (see `NewActivationCommand::identifier()`) carry no counter: that walk
     * skips the classification question for a sender with one, so its length
     * is not a fixed path, and a counter there could only be wrong.
     */
    public function askClassificationTitle(): string
    {
        return "✅ تم.\n📝 اختر التصنيف بإرسال رقمه أو اسمه:";
    }

    public function askEntityTitle(): string
    {
        return "✅ تم.\n📝 اختر الجهة:";
    }

    public function askPlaceTitle(): string
    {
        return "✅ تم.\n📝 اختر الجهة الفرعية:";
    }

    public function invalidHierarchyChoice(): string
    {
        return '⚠️ الاختيار غير صحيح. أرسل الرقم كما هو معروض، أو اكتب الاسم كاملاً.';
    }

    /** No auto-creation: an unregistered branch is reported, never invented. */
    public function hierarchyMissing(string $level): string
    {
        return "⚠️ لا توجد {$level} مسجلة متاحة لك.\n"
            .'اطلب من المسؤول إضافتها من لوحة التحكم ثم أعد المحاولة.';
    }

    public function noClassificationAccess(): string
    {
        return "⛔ لا يمكن بدء طلب جديد: جهة الاستقبال الخاصة بك غير مرتبطة بتصنيف.\n"
            .'اطلب من المسؤول ربط جهة الاستقبال بتصنيف واحد من لوحة التحكم، ثم أعد المحاولة.';
    }

    public function hierarchyOutsideScope(): string
    {
        return "⛔ التصنيف المختار خارج نطاق جهة الاستقبال الخاصة بك.\n"
            .'أرسل /الغاء وابدأ من جديد.';
    }

    // ---- entity-bound intake -------------------------------------------------
    //
    // In entity-bound mode the bot never shows the hierarchy. What it asks for
    // is a code, never a name from a list, and the two questions below are the
    // only two it asks.
    //
    // A sender assigned to one branch is asked once — which of their delivery
    // locations — because their branch is a fact about them rather than a
    // choice. A sender covering several is asked which branch first, because a
    // Place two branches share cannot say which one the request was for.
    //
    // Nothing in THIS section interpolates. The two questions below are
    // constant strings, so no name can reach them even by accident — which is
    // still the right property for a prompt that asks for a code.
    //
    // It is no longer a statement about the bot as a whole. A Classification
    // may opt its Entity name into the messages that PRESENT a request or an
    // account (`EntityTelegramNamePolicy`); the place name remains
    // unconditional, everywhere, and so does the classification name in every
    // message text — the Operator's own Classification names appear only as
    // button captions on the question below (`ClassificationChooserNamePolicy`).

    /**
     * Which Classification, for an Operator who serves several (owner,
     * 2026-10-21).
     *
     * Takes no name: the Operator's own Classifications are named on the
     * buttons under this, never in the text. `$byBranches` is true when some
     * option is not theirs — one only submit-anywhere reaches — and is drawn by
     * its branches instead; the copy says so, or a list of branch names under a
     * question about Classifications reads like a bug. `$refused` puts the same
     * question back after an answer that was not one of the buttons.
     */
    public function askClassificationChoice(bool $refused = false, bool $byBranches = false): string
    {
        $message = 'اختر التصنيف الذي تريد تقديم الطلب عنه.';
        if ($byBranches) {
            $message .= "\n".'التصنيفات غير المكلّف بها تظهر بأول جهاتها.';
        }

        return $refused
            ? "⚠️ هذا الاختيار غير متاح. اختر التصنيف من الأزرار، أو أرسل /الغاء.\n\n".$message
            : $message;
    }

    public function askEntityCode(): string
    {
        return "أرسل رمز الجهة التي تريد تقديم الطلب عنها (٦ خانات).\n"
            .'تجد رموز جهاتك ومواقعك في صفحة «جهاتي ومواقعي» على المنصّة.';
    }

    /**
     * The same question, for somebody who is being shown branches by name.
     *
     * "Send the six-character code" is wrong copy in front of a keyboard of
     * named buttons — it describes an input the person is not being asked for
     * and sends them to a page to look up something they can already see. The
     * neutral wording asks for the branch rather than for a way of spelling it.
     *
     * `$withCodes` is true for a mixed prompt, where the opted-in branches are
     * buttons and the rest are still codes in the body. Those codes need the
     * explanation they have always had; the ones on buttons do not.
     *
     * `$searchable` is an Operator's question inside a Classification that
     * draws its branches by name, which also takes a typed name or code — the
     * fast way through a long list.
     */
    public function askEntityChoice(bool $withCodes = false, bool $searchable = false): string
    {
        $message = 'اختر الجهة التي تريد تقديم الطلب عنها.';

        if ($searchable) {
            return $message."\n".'أو اكتب اسم الجهة أو رمزها.';
        }

        if (! $withCodes) {
            return $message;
        }

        return $message."\n"
            .'أو أرسل رمز الجهة (٦ خانات) — تجد الرموز في صفحة «جهاتي ومواقعي» على المنصّة.';
    }

    /**
     * A typed name that several branches share exactly. The buttons under this
     * carry each one's code beside the name, because the name alone is what
     * cannot tell them apart.
     */
    public function entitySearchSameName(): string
    {
        return "أكثر من جهة بهذا الاسم.\n"
            .'اختر الجهة المقصودة من الأزرار — يظهر رمز كل منها بجانب اسمها.';
    }

    /**
     * Part of a name: the branches it appears in, to choose from. Never chosen
     * for the person, even when there is one. `$capped` when more matched than
     * one page shows.
     */
    public function entitySearchCandidates(bool $capped = false): string
    {
        $message = "هذه الجهات التي يرد فيها ما كتبت.\n"
            .'اختر منها، أو اكتب اسم الجهة كاملاً أو رمزها.';

        return $capped
            ? $message."\n".'تظهر أول النتائج فقط؛ اكتب جزءاً أطول من الاسم لتضييق البحث.'
            : $message;
    }

    /**
     * Nothing in the chosen Classification matched. One sentence for every
     * cause — a branch of another Classification, one outside the person's
     * authority, and a name nobody has are worded identically, because a
     * difference would say which of them exists. The whole question follows
     * under it.
     */
    public function entitySearchNotFound(): string
    {
        return "⛔ لم أجد جهة مطابقة في هذا التصنيف.\n"
            .'اختر الجهة من الأزرار، أو اكتب اسمها أو رمزها مرة أخرى، أو أرسل /الغاء.';
    }

    public function askPlaceCode(): string
    {
        // A Place is optional (owner, 2026-10-20): the prompt says how to
        // answer "none", which the button under it does.
        return "أرسل رمز الجهة الفرعية (٦ خانات).\n"
            ."تجد رموز الجهات الفرعية الخاصة بجهتك في صفحة «جهتي» على المنصّة.\n"
            .'أو اضغط «بدون جهة فرعية» إن لم يكن الطلب لجهة فرعية محددة.';
    }

    /**
     * Nothing to file against at all.
     *
     * Distinct from an unusable code and deliberately so: the sender sent
     * nothing wrong, and telling them to check a code they were never asked for
     * would send them looking for a problem they do not have. It still says
     * nothing about *why* — a revoked assignment and a deactivated branch are
     * the same message, because the difference is information about the estate.
     *
     * Branches only: a branch with no «الجهة الفرعية» is somewhere to file
     * (owner, 2026-10-20), so a missing Place is never what this reports.
     */
    public function noRoutingTargets(): string
    {
        return "⚠️ لا توجد جهات متاحة لتقديم الطلب حالياً.\n"
            .'راجع المسؤول، ثم أعد المحاولة.';
    }

    /**
     * The conversation cannot be continued — expired, replayed, or the sender's
     * assignments changed underneath it.
     *
     * Also not a refusal. A timeout told as an accusation for something the
     * person did not do trains people to ignore refusals, including the ones
     * that matter.
     */
    public function routingRestart(): string
    {
        return "⚠️ انتهت جلسة الطلب أو تعذّر متابعتها.\n"
            .'أرسل /جديد لبدء طلب جديد.';
    }

    /**
     * One answer for every reason a code cannot be used.
     *
     * Malformed, unknown, another entity's, another classification's, inactive,
     * or inactive further up the tree — all of them land here, worded
     * identically. Telling the sender *which* would tell them whether a code
     * they guessed belongs to somebody, and that is the whole thing this
     * message exists to prevent. The specific reason goes to the audit trail.
     */
    public function placeCodeUnavailable(): string
    {
        return "⛔ لا يمكن استخدام هذا الرمز.\n"
            ."تأكد من الرمز (٦ خانات) من صفحة «جهتي» على المنصّة، ثم أعد الإرسال.\n"
            .'أو أرسل /الغاء للإلغاء.';
    }

    /**
     * An existing-account request that cannot be filed against the number given.
     *
     * The counterpart of `placeCodeUnavailable()`, and it exists because that
     * one was being used for both. A supervisor who typed an account number
     * into `/fault` was answered "check the six-character code on the «جهتي»
     * page" — about a code the flow never asks for, in a wizard that has no
     * step that could resolve one. They went looking for a problem they did not
     * have, in a place unrelated to their request.
     *
     * Same discipline as its sibling: one sentence for every cause. An unknown
     * number, another branch's account and an account with no Entity on its
     * row are all worded identically, because a caller able to tell them apart
     * can walk the number space from one valid account. The specific cause
     * goes to the audit trail and the log. A missing or retired «الجهة
     * الفرعية» is never one of them (owner, 2026-10-20): it is left off the
     * request, which is filed.
     */
    public function accountNumberUnavailable(): string
    {
        return "⛔ لا يمكن تقديم طلب على رقم الحساب هذا.\n"
            ."تأكد من رقم الحساب وأنه ضمن الحسابات التابعة لك، ثم أعد الإرسال.\n"
            .'أو أرسل /الغاء للإلغاء.';
    }

    // ---- asking for the device -----------------------------------------------
    //
    // Every account-scoped flow asks for the DEVICE, by whichever identifier
    // the sender holds: the operational number is the example — it is what
    // most people know — and Serial/UT/KIT/ACC are accepted because they are
    // what is printed on the hardware and its box. The server resolves any of
    // them to the canonical account; the sender never chooses a "type".
    //
    // Every word in the stop prompts is about stopping. Nothing says عطل: a
    // device stopped because a school closed for the summer is not a fault,
    // and wording that says otherwise puts the wrong thing in front of the
    // operator and in the history.

    /** The one line every device prompt shares — the identifier kinds the server resolves. */
    private const DEVICE_IDENTIFIER_KINDS = 'يمكنك أيضاً إرسال Serial أو UT أو KIT أو ACC.';

    public function askAccountNumber(): string
    {
        return "أرسل رقم الجهاز المطلوب (مثل 1300 أو M1514).\n"
            .self::DEVICE_IDENTIFIER_KINDS."\n"
            .'أو /الغاء للإلغاء.';
    }

    public function askAccountNumberToStop(): string
    {
        return "أرسل رقم الجهاز المراد إيقافه (مثل 1300 أو M1514).\n"
            .self::DEVICE_IDENTIFIER_KINDS."\n"
            .'أو /الغاء للإلغاء.';
    }

    public function askAccountNumberToReactivate(): string
    {
        return "أرسل رقم الجهاز الذي تريد إعادة تفعيله (مثل 1300 أو M1514).\n"
            .self::DEVICE_IDENTIFIER_KINDS."\n"
            .'أو /الغاء للإلغاء.';
    }

    public function askAccountNumberForPlanChange(): string
    {
        return "📦 طلب تغيير الباقة\n"
            ."أرسل رقم الجهاز الذي تريد تغيير باقته (مثل 1300 أو M1514).\n"
            .self::DEVICE_IDENTIFIER_KINDS."\n"
            .'أو /الغاء للإلغاء.';
    }

    /**
     * The device is the requester's, and LEVANT cannot name its package — so
     * it cannot say which change this would be. Nothing is filed; another
     * device or a cancel is still possible.
     */
    public function planChangePackageUnknown(): string
    {
        return "⛔ تعذّر تحديد الباقة الحالية لهذا الجهاز، لذلك لا يمكن تقديم طلب تغيير الباقة له.\n"
            ."تواصل مع الإدارة لتحديث بيانات الجهاز، أو أرسل رقم جهاز آخر.\n"
            .'أو أرسل /الغاء للإلغاء.';
    }

    /** The same, discovered at the final confirmation; the conversation has ended. */
    public function planChangePackageUnknownAtSubmit(): string
    {
        return "⛔ لم يتم إرسال الطلب: تعذّر تحديد الباقة الحالية لهذا الجهاز.\n"
            .'تواصل مع الإدارة لتحديث بيانات الجهاز.';
    }

    /**
     * The device's package changed between the review and the confirmation,
     * so the change the requester confirmed is no longer the change it would
     * be. Nothing was filed, and it is never filed as the opposite change.
     */
    public function planChangeIntentChanged(): string
    {
        return "⚠️ لم يتم إرسال الطلب: تغيّرت باقة الجهاز الحالية بعد عرض المراجعة.\n"
            .'ابدأ طلب تغيير الباقة من جديد لتراجع الباقة المطلوبة الصحيحة.';
    }

    /**
     * The identifier resolved to a device the paste did not name directly.
     *
     * The teaching moment the flow exists for: a sender who pasted a Serial
     * learns the operational number their device answers to, at the exact
     * moment it is useful. Never sent for a paste that already was the number.
     */
    public function deviceIdentified(string $accountNumber): string
    {
        return "✅ تم تحديد الجهاز: {$accountNumber}";
    }

    /**
     * One sentence for every unusable device identifier.
     *
     * Unknown, another branch's, and colliding identifiers all land here,
     * worded identically — a reply that could tell them apart would let the
     * identifier space be walked from one valid device.
     */
    public function deviceNotFoundInScope(): string
    {
        return "⛔ لم يتم العثور على جهاز بهذا الرقم ضمن الجهات المسموح لك بها.\n"
            ."تحقّق من الرقم ثم أعد الإرسال.\n"
            .'أو أرسل /الغاء للإلغاء.';
    }

    /** The paste is not shaped like any identifier — spaces, or absurd length. */
    public function invalidDeviceIdentifier(): string
    {
        return "⛔ أرسل معرّف الجهاز في رسالة واحدة بدون مسافات.\n"
            ."مثل رقم الجهاز (1300 أو M1514)، أو Serial أو UT أو KIT أو ACC.\n"
            .'أو أرسل /الغاء للإلغاء.';
    }

    public function askStopReason(): string
    {
        return 'اكتب سبب الإيقاف.';
    }

    public function askTemporaryStopReason(): string
    {
        return 'اكتب سبب الإيقاف المؤقت.';
    }

    /**
     * One answer for every unusable account number.
     *
     * Malformed, unknown, and belonging to another destination all land here.
     * Telling them apart would let somebody holding one valid place code walk
     * the number space and learn which accounts exist and where.
     */
    public function invalidAccountNumber(): string
    {
        return "⛔ رقم الحساب غير صالح أو غير متاح.\n"
            ."تحقّق من الرقم (مثل 1300 أو M1514) ثم أعد الإرسال.\n"
            .'أو أرسل /الغاء للإلغاء.';
    }

    public function invalidStopReason(): string
    {
        return "⛔ سبب الإيقاف مطلوب.\n"
            ."اكتب السبب بنص واضح (حتى 1000 حرف)، ثم أعد الإرسال.\n"
            .'أو أرسل /الغاء للإلغاء.';
    }

    /** The sender's own setup is incomplete — not a rejection of what they sent. */
    /**
     * The account cannot start a request, and it does not guess why.
     *
     * The previous wording named one cause — link your account to one Entity —
     * for every refusal the resolver can produce: a wrong role, a disabled
     * user, an inactive sender record, a duplicated assignment. A classification
     * supervisor was told to get an Entity linked, which their role does not
     * have and does not need, and the owner went looking for a link problem
     * that was not there.
     *
     * It now says what is true for all of them, and names nothing about the
     * hierarchy — which does not belong in a Telegram message anyway.
     */
    public function entityBoundSetupIncomplete(): string
    {
        return "⚠️ لا يمكن بدء طلب جديد: إعداد حسابك غير مكتمل.\n"
            .'اطلب من المسؤول مراجعة دورك وتعييناتك من لوحة التحكم، ثم أعد المحاولة.';
    }

    /**
     * The estate is not ready. A configuration state, said plainly.
     *
     * This is the **safe default and claims nothing about an administrator**,
     * and the asymmetry is the point. It used to read "تم إبلاغ المسؤول" —
     * the administrator has been notified — on every call site, and not one of
     * the five raised an alert of any kind. Nobody was ever told, so the estate
     * stayed broken while every refused operator believed somebody was already
     * working on it.
     *
     * A message that claims an action has to be chosen by whoever performed
     * that action, so the claim lives in `entityBoundNotReadyAdminNotified()`
     * and is reachable only from a caller holding a delivery result. A new call
     * site that forgets to alert gets this one and is merely unhelpful; the
     * other arrangement makes it dishonest.
     */
    public function entityBoundNotReady(): string
    {
        return "⚠️ خدمة الطلبات غير متاحة حالياً لأسباب فنية.\n"
            .'أعد المحاولة لاحقاً أو تواصل مع المسؤول.';
    }

    /** The same state, when an administrator has genuinely been reached. */
    public function entityBoundNotReadyAdminNotified(): string
    {
        return "⚠️ خدمة الطلبات غير متاحة حالياً لأسباب فنية.\n"
            .'تم إبلاغ المسؤول. أعد المحاولة لاحقاً.';
    }

    /** `$withBookNumber`: the destination's Classification asks «رقم الكتاب» after the name. */
    public function askName(bool $withBookNumber = false): string
    {
        $counter = $this->newActivationCounter('name', $withBookNumber);

        return "✅ تم.\n📝 {$counter} أرسل الاسم — مطابقاً للجواز بالإنجليزية أو للهوية بالعربية.";
    }

    public function askBookNumber(): string
    {
        $counter = $this->newActivationCounter('book_number', true);

        return "✅ تم.\n📝 {$counter} أرسل رقم الكتاب كما هو مكتوب، أو اضغط «".BookNumber::NONE_LABEL.'» إن لم يكن هناك كتاب.';
    }

    public function invalidBookNumber(): string
    {
        return '⚠️ رقم الكتاب غير مقبول. أرسله كما هو مكتوب — أحرف وأرقام وعلامات مثل / و - — بحد أقصى '.BookNumber::MAX_LENGTH.' حرفاً، أو اضغط «'.BookNumber::NONE_LABEL.'».';
    }

    public function askPackage(?IntakeSubmission $submission = null): string
    {
        $selection = is_array($submission?->payload) ? ($submission->payload['commercial_selection'] ?? null) : null;
        if (is_array($selection)) {
            $price = MinorUnits::toDecimal(
                (int) ($selection['sell_price_minor'] ?? 0),
                (int) ($selection['minor_unit_exponent'] ?? 2),
            );

            return "✅ اختار صاحب الطلب هذه الباقة:\n{$selection['plan_name_ar']} — {$price} {$selection['currency']}\nهل توافق على التفعيل؟";
        }

        return "✅ تم.\n📝 ما الباقة التي تريدها؟";
    }

    /**
     * Built from `SerialNumber` — the families, and which of them must end in
     * the three characters — so the reply can never name fewer families than
     * the grammar accepts. It once said `4PBA` or `M1HT` to somebody whose
     * `M1FV` serial was being refused.
     */
    public function invalidIdentifier(): string
    {
        $required = array_values(array_filter(SerialNumber::FAMILIES, SerialNumber::suffixRequired(...)));
        $suffix = match (true) {
            $required === [] => 'وقد ينتهي بـ 3 حروف أو أرقام',
            count($required) === count(SerialNumber::FAMILIES) => 'ثم 3 حروف أو أرقام',
            default => 'ثم 3 حروف أو أرقام، لازمة مع '.implode(' و', array_map(self::ltr(...), $required)).' واختيارية مع غيرها',
        };

        return "⚠️ Serial Number غير صحيح.\n"
            .'يبدأ بـ '.implode(' أو ', array_map(self::ltr(...), SerialNumber::FAMILIES))." ويتبعه 8 أرقام، {$suffix}.\n"
            .'أعد الإرسال، أو /الغاء.';
    }

    /** A Latin token inside Arabic text, kept left-to-right (U+200E). */
    private static function ltr(string $token): string
    {
        return "\u{200E}".$token;
    }

    public function invalidName(): string
    {
        return '⚠️ اسم غير صالح. استخدم أحرفاً عربية أو إنجليزية فقط (بدون أرقام أو رموز)، من حرفين حتى 80 حرفاً. أعد الإرسال، أو /الغاء.';
    }

    public function invalidEntity(): string
    {
        return '⚠️ اسم الجهة غير صالح. أرسل اسم الجهة كنص قصير، أو /الغاء.';
    }

    public function invalidCustomerParty(): string
    {
        return $this->invalidEntity();
    }

    public function invalidDistributionPlace(): string
    {
        return '⚠️ الجهة الفرعية مطلوبة ويجب ألا يتجاوز اسمها 160 حرفاً. أعد الإرسال، أو /الغاء.';
    }

    public function incompleteActivationData(): string
    {
        return '⚠️ بيانات طلب التفعيل غير مكتملة. ألغِ المسودة وابدأ طلباً جديداً.';
    }

    public function invalidPackage(): string
    {
        return '⚠️ الباقة غير معروفة. اختر: باقة 100 GB أو الباقة المفتوحة. أو /الغاء.';
    }

    public function confirmation(IntakeSubmission $s): string
    {
        /*
         * The classification and the distribution place, for nobody.
         *
         * Telegram is a third party: every byte crosses their servers and stays
         * in the chat history of a phone this company does not control. Those
         * two do not go there — not to a sender, not to an operator, not to an
         * administrator — and that rule still has no exception for seniority.
         *
         * The ENTITY may, where its own Classification opted in. That is the
         * owner widening a decision about their own branch names, and this
         * confirmation is an ordinary authorised presentation like every other
         * message in this file. `AccountCardFormatter::NEVER_SENT` and
         * `CONDITIONALLY_SENT` state the same split for the lookup bot.
         */
        $details = "النوع: {$this->typeAr($s->device_type)} — {$this->commercialPlanLine($s)} — الأولوية: {$this->priorityAr($s->priority)}";

        return "✅ تم استلام طلب التفعيل الجديد وإرساله للقسم المختص.\n"
            .$details." — المعرّف: {$s->identifier_value}"
            .$this->entityNames->line($s)
            .$this->referenceFooter($s);
    }

    // --- /أعطال + /تغيير-كلمة-مرور shared device prompt ----------------------

    /**
     * The priority question as the /جديد wizard's last one, counted: the
     * wizard's other questions are numbered, and an unnumbered last one after
     * «(4/4)» read as a question too many.
     */
    public function askActivationPriority(bool $withBookNumber): string
    {
        return "✅ تم.\n📝 {$this->newActivationCounter('priority', $withBookNumber)} ".$this->askPriority();
    }

    public function askPriority(): string
    {
        return "ما أولوية الطلب؟\n\n"
            ."تنبيه: يرجى اختيار «عاجل» أو «عاجل جداً» فقط إذا كان الأمر فعلاً عاجلاً.\n"
            ."قد يحدث تأخر حتى في الحالات العاجلة إذا كان وقت الإرسال يشهد ضغط عمل على الفريق، وسيتم التعامل مع الطلبات حسب الإمكانية والأولوية.\n"
            .'جزاكم الله خيراً.';
    }

    public function invalidPriority(): string
    {
        return '⚠️ الأولوية غير معروفة. اختر أحد الأزرار: عاجل جداً، عاجل، مرتفع، عادي، منخفض. أو اكتب /الغاء.';
    }

    public function priorityAr(?string $priority): string
    {
        return match ($priority) {
            'critical' => 'عاجل جداً',
            'urgent' => 'عاجل',
            'high' => 'مرتفع',
            'normal' => 'عادي',
            'low' => 'منخفض',
            default => '—',
        };
    }

    /**
     * A fault on a device LEVANT last saw stopped: reactivation, or the fault
     * after all. Said as LEVANT's last sync, never as Starlink's live state —
     * the bot reads nothing live — with when that sync was, when known.
     */
    public function faultOnStoppedDevice(?CarbonInterface $lastSyncedAt): string
    {
        return '⚠️ حسب آخر مزامنة مع Starlink، هذا الجهاز موقوف حالياً. هل تريد طلب إعادة تفعيل الخدمة أم متابعة بلاغ العطل؟'
            .($lastSyncedAt === null ? '' : "\n\n".$this->planChangeSyncLine($lastSyncedAt));
    }

    public function askProblem(): string
    {
        return "✅ تم.\nما المشكلة؟ اكتب وصف العطل.";
    }

    public function invalidProblem(): string
    {
        return '⚠️ من فضلك اكتب وصف المشكلة (نص قصير). أو /الغاء.';
    }

    /** «إضافة حساب تقني», second of its three questions — the owner's words. */
    public function askTechnicalEmail(): string
    {
        return 'أرسل الإيميل.';
    }

    public function invalidTechnicalEmail(): string
    {
        return '⚠️ هذا ليس إيميلاً صحيحاً. أرسل الإيميل مرة أخرى، أو /الغاء.';
    }

    /** «إضافة حساب تقني», the last question — the owner's words. */
    public function askTechnicalNumber(): string
    {
        return 'أرسل الرقم.';
    }

    public function invalidTechnicalNumber(): string
    {
        return '⚠️ أرسل الرقم في سطر واحد، حتى '.TechnicalAccountDetails::NUMBER_MAX.' حرفاً، أو /الغاء.';
    }

    // --- per-command rendering ------------------------------------------------

    public function topicFor(IntakeSubmission $s, ?string $senderLabel, string $senderId, ?string $username = null): string
    {
        return match ($s->command) {
            'fault' => $this->faultForTopic($s, $senderLabel, $senderId, $username),
            'password_change' => $this->passwordForTopic($s, $senderLabel, $senderId, $username),
            'device_stop' => $this->stopForTopic($s, $senderLabel, $senderId, $username, '⛔ طلب إيقاف جهاز', 'سبب الإيقاف'),
            'device_temporary_stop' => $this->stopForTopic($s, $senderLabel, $senderId, $username, '⏸️ طلب إيقاف مؤقت', 'سبب الإيقاف المؤقت'),
            'stopped_device_reactivation' => $this->reactivationForTopic($s, $senderLabel, $senderId, $username),
            'plan_change' => $this->planChangeForTopic($s, $senderLabel, $senderId, $username),
            'technical_account_addition' => $this->technicalAccountForTopic($s, $senderLabel, $senderId, $username),
            default => $this->submissionForTopic($s, $senderLabel, $senderId, $username),
        };
    }

    /**
     * The requester's own confirmation that their request was filed.
     *
     * The comment here used to say "nothing about where the account sits. Same
     * rule as every other message this bot sends." The first half is no longer
     * true for the ENTITY and the second half is still exactly right — every
     * other message follows the same rule, and the rule changed: a
     * Classification may opt its own branch names into Telegram.
     *
     * The classification and the distribution place are still absent, with no
     * flag and no exception.
     */
    public function confirmationFor(IntakeSubmission $s): string
    {
        $branch = $this->entityNames->line($s);

        return match ($s->command) {
            'fault' => "✅ تم استلام بلاغ العطل وإرساله للقسم المختص.\nرقم الجهاز: {$s->identifier_value}".$branch.$this->referenceFooter($s),
            'password_change' => "✅ تم استلام طلب تغيير كلمة المرور وإرساله للقسم المختص.\nرقم الجهاز: {$s->identifier_value}".$branch.$this->referenceFooter($s),
            'device_stop' => "✅ تم استلام طلب إيقاف الجهاز وإرساله للقسم المختص.\nرقم الجهاز: {$s->identifier_value}".$branch.$this->referenceFooter($s),
            'device_temporary_stop' => "✅ تم استلام طلب الإيقاف المؤقت وإرساله للقسم المختص.\nرقم الجهاز: {$s->identifier_value}".$branch.$this->referenceFooter($s),
            'stopped_device_reactivation' => "✅ تم استلام طلب إعادة التفعيل وإرساله للقسم المختص.\nرقم الجهاز: {$s->identifier_value}".$branch.$this->referenceFooter($s),
            'plan_change' => "✅ تم استلام طلب تغيير الباقة وإرساله للقسم المختص.\nرقم الجهاز: {$s->identifier_value}"
                .$this->planChangeLines($s).$branch.$this->referenceFooter($s),
            'technical_account_addition' => "✅ تم استلام طلب إضافة الحساب التقني وإرساله للقسم المختص.\nرقم الجهاز: {$s->identifier_value}".$branch.$this->referenceFooter($s),
            default => $this->confirmation($s),
        };
    }

    /** The request reference + how to check its status later — appended to every confirmation. */
    private function referenceFooter(IntakeSubmission $s): string
    {
        return "\nرقم الطلب: {$s->reference}\n"
            ."للاستعلام عن حالة الطلب لاحقاً اكتب: /استعلام {$s->reference}";
    }

    /** Human label for a (command, status) pair. Storage is neutral; copy is per command. */
    public function statusLabel(string $command, string $status): string
    {
        if ($status === IntakeSubmission::STATUS_PENDING) {
            return 'قيد المعالجة';
        }
        $done = $status === IntakeSubmission::STATUS_DONE;

        return match ($command) {
            'fault' => $done ? 'تم الحل' : 'لم يتم الحل',
            'password_change' => $done ? 'تم التغيير' : 'لم يتم التغيير',
            'device_stop', 'device_temporary_stop' => $done ? 'تم الإيقاف' : 'لم يتم الإيقاف',
            'stopped_device_reactivation' => $done ? 'تمت إعادة التفعيل' : 'لم تتم إعادة التفعيل',
            'plan_change' => $done ? 'تم تغيير الباقة' : 'لم يتم تغيير الباقة',
            'technical_account_addition' => $done ? 'تمت إضافة الحساب التقني' : 'لم تتم إضافة الحساب التقني',
            default => $done ? 'تم التفعيل' : 'لم يتم التفعيل',
        };
    }

    /** Reply to /استعلام for a found submission. Note shown only when present. */
    /**
     * The device this submission is about, when it is canonically known.
     *
     * Null for historic rows whose identifier is a raw serial/UT string and
     * for activation requests before an account exists — the callers fall
     * back to neutral wording rather than presenting a raw identifier as a
     * device number.
     */
    public function deviceNumberOf(IntakeSubmission $s): ?string
    {
        $value = trim((string) $s->identifier_value);

        return $s->identifier_type === 'account_number' && $value !== '' ? $value : null;
    }

    /**
     * Which request this is, in the operator's words — the one summary every
     * operator surface uses after the request card itself.
     *
     * An operator handling several requests at once was shown «رقم الطلب:
     * FSK…» and nothing else on the completion card, which does not say what
     * they are completing. This adds what does, and nothing more:
     *
     *   نوع الطلب      the same label the request card uses (`commandAr`)
     *   رقم الطلب      the reference
     *   رقم الجهاز     the identifier the request was filed with, labelled by
     *                  what it is — رقم الجهاز, Serial (a new activation), UT,
     *                  or المعرّف when the type is not one of those
     *   المشكلة/السبب  the fault's problem or the stop's reason, cut short
     *
     * A row with no value is left out rather than printed with a dash: «رقم
     * الجهاز:» on a request that has no device reads as a fact about it.
     *
     * Deliberately short. It sits above a keyboard, and a full request dump
     * pushes the buttons off a phone screen; the request card above it in the
     * chat still carries the rest. No Classification or Distribution Place
     * name, and no Entity name either — the operator card already names the
     * branch where the policy allows, and nothing here needs it.
     *
     * @return list<string>
     */
    public function requestSummaryLines(IntakeSubmission $s): array
    {
        $lines = ['نوع الطلب: '.$this->commandAr((string) $s->command)];

        $reference = trim((string) $s->reference);
        if ($reference !== '') {
            $lines[] = "رقم الطلب: {$reference}";
        }

        $identifier = trim((string) $s->identifier_value);
        if ($identifier !== '') {
            $lines[] = $this->identifierLabel($s).': '.$identifier;
        }

        $payload = is_array($s->payload) ? $s->payload : [];
        [$label, $detail] = match ((string) $s->command) {
            'fault' => ['المشكلة', $payload['problem'] ?? null],
            'device_stop', 'device_temporary_stop' => ['السبب', $payload['stop_reason'] ?? null],
            'plan_change' => ['الباقة المطلوبة', PlanChangeIntent::fromPayload($payload)?->targetLabel()],
            default => [null, null],
        };
        $detail = $this->shortText($detail);
        if ($label !== null && $detail !== '') {
            $lines[] = "{$label}: {$detail}";
        }

        return $lines;
    }

    /** What the submitted identifier is, named the way the operator knows it. */
    private function identifierLabel(IntakeSubmission $s): string
    {
        return match ((string) $s->identifier_type) {
            'account_number' => 'رقم الجهاز',
            'serial' => 'Serial',
            'ut' => 'UT',
            default => 'المعرّف',
        };
    }

    /** One line, whitespace collapsed, at most eighty characters. */
    private function shortText(mixed $value): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return mb_strlen($text) > 80 ? mb_substr($text, 0, 80).'…' : $text;
    }

    /** The identity line every device-centric message carries. */
    public function deviceLine(IntakeSubmission $s): string
    {
        $label = $this->deviceNumberOf($s) !== null ? 'رقم الجهاز' : 'المعرّف';

        return "{$label}: {$s->identifier_value}";
    }

    /**
     * The one-line headline of a requester update: the device, and what
     * happened to it. People know «الجهاز 1036», not the reference the bot
     * minted — so the device leads and the reference moves to the footer.
     * With no canonical device the neutral form survives unchanged.
     */
    public function completionHeadline(string $command, string $status, ?string $device, mixed $payload = null): string
    {
        if ($device === null) {
            return '📋 تحديث على طلبك';
        }
        if ($status !== IntakeSubmission::STATUS_DONE && $status !== IntakeSubmission::STATUS_NOT_DONE) {
            return "📋 تحديث على طلب الجهاز {$device}";
        }

        $done = $status === IntakeSubmission::STATUS_DONE;

        return match ($command) {
            'fault' => $done ? "✅ تم حل عطل الجهاز {$device}" : "⚠️ تعذر حل عطل الجهاز {$device}",
            'password_change' => $done ? "✅ تم تغيير كلمة مرور الجهاز {$device}" : "⚠️ لم يتم تغيير كلمة مرور الجهاز {$device}",
            'device_stop' => $done ? "✅ تم إيقاف الجهاز {$device}" : "⚠️ لم يتم إيقاف الجهاز {$device}",
            'device_temporary_stop' => $done ? "✅ تم الإيقاف المؤقت للجهاز {$device}" : "⚠️ لم يتم الإيقاف المؤقت للجهاز {$device}",
            'stopped_device_reactivation' => $done ? "✅ تمت إعادة تفعيل الجهاز {$device}" : "⚠️ لم تتم إعادة تفعيل الجهاز {$device}",
            'new_activation' => $done ? "✅ تم تفعيل الجهاز {$device}" : "⚠️ لم يتم تفعيل الجهاز {$device}",
            'plan_change' => $this->planChangeHeadline($done, $device, PlanChangeIntent::fromPayload($payload)),
            'technical_account_addition' => $done ? "✅ تمت إضافة الحساب التقني للجهاز {$device}" : "⚠️ لم تتم إضافة الحساب التقني للجهاز {$device}",
            default => "📋 تحديث على طلب الجهاز {$device}",
        };
    }

    /**
     * «تم تغيير الباقة إلى …» names the package the request asked for. It is
     * the request's own payload — what the Operator was asked to do and said
     * they did — never a reading of the account after the fact.
     */
    private function planChangeHeadline(bool $done, string $device, ?PlanChangeIntent $intent): string
    {
        if (! $done) {
            return "⚠️ لم يتم تغيير باقة الجهاز {$device}";
        }

        return $intent === null
            ? "✅ تم تغيير باقة الجهاز {$device}"
            : "✅ تم تغيير الباقة إلى «{$intent->targetLabel()}» للجهاز {$device}";
    }

    public function statusInquiry(IntakeSubmission $s): string
    {
        $msg = "📋 تفاصيل الطلب\n"
            .$this->deviceLine($s)."\n"
            // The type the requester filed while an Operator's conversion
            // waits on the Supervisor — the same answer «طلباتي» gives. It
            // used to name the proposed type beside a status that never
            // mentions a conversion.
            .'نوع الطلب: '.PublicRequestTypes::label($s->requesterFacing()['command'])."\n"
            .'الحالة: '.$this->stageLabel($s)
            // The branch, when its Classification has opted in. `/استعلام` is
            // an ordinary authorised presentation like every other card.
            .$this->entityNames->line($s);
        if ($s->approval_status === IntakeSubmission::APPROVAL_REJECTED && trim((string) $s->rejection_reason) !== '') {
            $msg .= "\nالسبب: {$s->rejection_reason}";
        }
        if ($s->priority !== null && $s->priority !== '') {
            $msg .= "\nالأولوية: {$this->priorityAr($s->priority)}";
        }
        if ($s->note !== null && $s->note !== '') {
            $msg .= "\nملاحظة: {$s->note}";
        }

        return $msg."\n\nرقم الطلب: {$s->reference}";
    }

    public function inquiryUsage(): string
    {
        return "🔎 للاستعلام عن حالة طلب اكتب:\n/استعلام <رقم الطلب>\nأو أرسل رقم الطلب الآن. رقم الطلب وصلك في رسالة تأكيد التقديم.";
    }

    /** The closing question every review ends with, and the anchor the note sits above. */
    private const REVIEW_QUESTION = 'هل البيانات صحيحة؟';

    /** The plan change asks its own question: the requester confirms a CHANGE. */
    private const PLAN_CHANGE_QUESTION = 'هل تريد إرسال طلب تغيير الباقة للمراجعة؟';

    /** The package as LEVANT recorded it — said so wherever it is shown. */
    private const PLAN_CHANGE_CURRENT_LABEL = 'الباقة الحالية حسب LEVANT';

    /** What an intentionally empty note reads as — on the review and in the button. */
    public const NO_NOTE = 'بدون ملاحظة';

    /**
     * Ask for the optional note.
     *
     * Worded so that skipping is obviously allowed. A question that looks
     * required gets answered with "لا يوجد" typed into the field, and that
     * string then travels into the request as if it were the requester's note.
     */
    public function askNote(): string
    {
        return 'هل تريد إضافة ملاحظة للطلب؟'."\n"
            .'اكتب الملاحظة، أو اضغط «'.self::NO_NOTE.'».';
    }

    public function noteTooLong(int $limit): string
    {
        return "⚠️ الملاحظة طويلة. الحد الأقصى {$limit} حرف. أعد إرسالها أقصر، أو اضغط «".self::NO_NOTE.'».';
    }

    public function noteExpectsText(): string
    {
        return 'أرسل الملاحظة كنص، أو اضغط «'.self::NO_NOTE.'».';
    }

    /**
     * The requester's review screen: the summary, and on a New Activation the
     * approved notice after it (`NewActivationNotice::telegramReview()`).
     *
     * @param  array<string,mixed>  $attributes
     */
    public function reviewFor(string $command, array $attributes): string
    {
        $review = $this->reviewSummaryFor($command, $attributes);

        return $command === 'new_activation'
            ? NewActivationNotice::telegramReview($review)
            : $review;
    }

    /**
     * The review summary alone, without the requester-only notice — what the
     * support relay mirrors (owner, 2026-10-22), as it did before the notice.
     *
     * @param  array<string,mixed>  $attributes
     */
    public function reviewSummaryFor(string $command, array $attributes): string
    {
        return $this->withNoteLine($this->reviewBody($command, $attributes), $attributes);
    }

    /**
     * The note, shown on every review whether or not there is one.
     *
     * Always present, deliberately. An absent line reads as "the note was lost"
     * to somebody who just typed one, and reads as nothing at all to somebody
     * who meant to skip — neither of them can tell from the screen which
     * happened. «بدون ملاحظة» says the stage was answered.
     *
     * Placed above the closing question rather than appended, so the last thing
     * the requester reads is still the thing they are being asked.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function withNoteLine(string $review, array $attributes): string
    {
        $note = trim((string) ($attributes['note'] ?? ''));
        $line = 'ملاحظة: '.($note === '' ? self::NO_NOTE : $note);

        $question = str_contains($review, self::PLAN_CHANGE_QUESTION) ? self::PLAN_CHANGE_QUESTION : self::REVIEW_QUESTION;
        $at = mb_strrpos($review, $question);
        if ($at === false) {
            return $review."\n".$line;
        }

        return rtrim(mb_substr($review, 0, $at))."\n".$line."\n\n".$question;
    }

    /** @param array<string,mixed> $attributes */
    private function reviewBody(string $command, array $attributes): string
    {
        return match ($command) {
            'fault' => "راجع بيانات البلاغ:\n\n"
                ."نوع الطلب: بلاغ عطل\n"
                .'رقم الجهاز: '.(string) ($attributes['identifier_value'] ?? '—')."\n"
                .$this->placeCodeLine($attributes)
                ."وصف المشكلة:\n".(string) (($attributes['payload']['problem'] ?? null) ?: '—')."\n"
                .'الأولوية: '.$this->priorityAr((string) ($attributes['priority'] ?? ''))."\n\n"
                .'هل البيانات صحيحة؟',
            'password_change' => "راجع بيانات الطلب:\n\n"
                ."نوع الطلب: تغيير كلمة المرور\n"
                .'رقم الجهاز: '.(string) ($attributes['identifier_value'] ?? '—')."\n"
                .$this->placeCodeLine($attributes)
                .'الأولوية: '.$this->priorityAr((string) ($attributes['priority'] ?? ''))."\n\n"
                .'هل البيانات صحيحة؟',
            'device_stop' => $this->stopReview($attributes, 'إيقاف الجهاز', 'سبب الإيقاف'),
            'device_temporary_stop' => $this->stopReview($attributes, 'إيقاف مؤقت', 'سبب الإيقاف المؤقت'),
            'stopped_device_reactivation' => "راجع بيانات الطلب:\n\n"
                ."نوع الطلب: إعادة تفعيل جهاز موقوف\n"
                .'رقم الجهاز: '.(string) ($attributes['identifier_value'] ?? '—')."\n"
                .$this->placeCodeLine($attributes)."\n"
                .'هل البيانات صحيحة؟',
            'plan_change' => $this->planChangeReview($attributes),
            'technical_account_addition' => "راجع بيانات الطلب:\n\n"
                ."نوع الطلب: إضافة حساب تقني\n"
                .'رقم الجهاز: '.(string) ($attributes['identifier_value'] ?? '—')."\n"
                .$this->placeCodeLine($attributes)
                .'الإيميل: '.(string) (($attributes['payload'][TechnicalAccountDetails::EMAIL_KEY] ?? null) ?: '—')."\n"
                .'الرقم: '.(string) (($attributes['payload'][TechnicalAccountDetails::NUMBER_KEY] ?? null) ?: '—')."\n\n"
                .'هل البيانات صحيحة؟',
            default => $this->newActivationReview($attributes),
        };
    }

    /**
     * «📦 طلب تغيير الباقة» — the device, the package it is on and the one
     * it moves to, both derived by the server; the requester confirms them,
     * never chooses them.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function planChangeReview(array $attributes): string
    {
        $intent = PlanChangeIntent::fromPayload($attributes['payload'] ?? null);
        $synced = $attributes['plan_change_synced_at'] ?? null;

        return "📦 طلب تغيير الباقة\n\n"
            .'رقم الجهاز: '.(string) ($attributes['identifier_value'] ?? '—')."\n"
            .self::PLAN_CHANGE_CURRENT_LABEL.': '.($intent?->currentLabel() ?? '—')."\n"
            .'الباقة المطلوبة: '.($intent?->targetLabel() ?? '—')."\n"
            .(isset($attributes['commercial_plan_preview']) ? 'الباقة التجارية: '.(string) $attributes['commercial_plan_preview']."\n" : '')
            .(isset($attributes['commercial_timing_preview']) ? 'موعد التغيير: '.(string) $attributes['commercial_timing_preview']."\n" : '')
            .$this->planChangeSyncLine(is_string($synced) ? CarbonImmutable::parse($synced) : null)."\n"
            // Nobody here read Starlink: the package is LEVANT's record, and
            // the requester is the one who may know it is out of date.
            ."إن كانت الباقة الحالية غير صحيحة فألغِ الطلب وتواصل مع القسم المختص.\n\n"
            .self::PLAN_CHANGE_QUESTION;
    }

    /**
     * When LEVANT last brought the account up to date from Starlink — the
     * age of the package every plan-change surface shows, said beside it,
     * because the bot cannot read Starlink live. On the company's clock.
     */
    public function planChangeSyncLine(?CarbonInterface $at): string
    {
        return $at === null
            ? 'آخر مزامنة مع Starlink: لا توجد مزامنة مسجّلة لهذا الجهاز'
            : 'آخر مزامنة مع Starlink: '.ProviderBillingBusinessTime::local($at)->format('Y-m-d H:i');
    }

    /**
     * The review screen both stop requests share.
     *
     * One method, two titles and two labels for the reason — the same split the
     * flow itself uses. The wording is about stopping throughout: نوع الطلب says
     * which stop it is, and the reason is labelled سبب الإيقاف, never وصف العطل.
     * A device stopped because a school closed for the summer is not a fault,
     * and copy that says otherwise misfiles it in the operator's head before it
     * ever reaches their queue.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function stopReview(array $attributes, string $title, string $reasonLabel): string
    {
        $reason = $attributes['payload']['stop_reason'] ?? null;

        return "راجع بيانات الطلب:\n\n"
            ."نوع الطلب: {$title}\n"
            .'رقم الجهاز: '.(string) ($attributes['identifier_value'] ?? '—')."\n"
            .$this->placeCodeLine($attributes)
            ."{$reasonLabel}:\n".((string) ($reason ?: '—'))."\n\n"
            .'هل البيانات صحيحة؟';
    }

    /**
     * The delivery location on a review screen: the code, and only the code.
     *
     * Empty when the flow collected no code, which is every legacy
     * (flag-off) conversation — so the old review reads exactly as it did —
     * and every request whose destination names no Place.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function placeCodeLine(array $attributes): string
    {
        $code = $attributes['place_public_code'] ?? null;

        // Never the place name. A confirmation screen is the least expected
        // place for the hierarchy to leak back into Telegram, and therefore the
        // easiest one to forget.
        return $code === null || $code === '' ? '' : 'رمز الجهة الفرعية: '.(string) $code."\n";
    }

    /** @param array<string,mixed> $attributes */
    private function newActivationReview(array $attributes): string
    {
        $message = "راجع بيانات الطلب:\n\n"
            ."نوع الطلب: تفعيل جديد\n"
            .'رقم الجهاز: '.(string) ($attributes['identifier_value'] ?? '—')."\n";

        /*
         * The classification and the place are never named here.
         *
         * The sender supplied a code, the server resolved it, and echoing back
         * the hierarchy would put it into Telegram through the confirmation
         * screen — the one surface where it is least expected and hardest to
         * notice.
         *
         * The **branch** is named when — and only when — `entity_name_display`
         * is present, which `RoutesRequestDestination::patchFor()` sets for a
         * Classification that has opted its own Entities into being named. The
         * decision is not made here: this prints what it was handed, so there
         * is no policy in the formatter to get out of step with the one that
         * drew the buttons.
         *
         * The key's presence marks a code-routed conversation; an empty code
         * is one routed to a branch with no «الجهة الفرعية», which has no code
         * line to print (owner, 2026-10-20: the Place is optional).
         */
        if (($attributes['place_public_code'] ?? null) !== null) {
            return $message
                .$this->entityNameLine($attributes)
                .$this->placeCodeLine($attributes)
                .$this->newActivationReviewTail($attributes);
        }

        // Reached only by a conversation that predates the code-based
        // route. It shows what the sender typed and no hierarchy, for the
        // same reason the branch above shows a code and nothing around it.

        return $message.$this->newActivationReviewTail($attributes);
    }

    /**
     * The part of the review that is the same either way: the request itself,
     * with no hierarchy in it.
     *
     * @param  array<string,mixed>  $attributes
     */
    /**
     * The branch line on the New Activation review.
     *
     * ## The permission is re-read, not remembered
     *
     * This used to render whenever `entity_name_display` was present in the
     * wizard bag — a key the router writes at ROUTING time if the flag was on
     * then. So a Classification whose setting was turned off while a sender was
     * halfway through the wizard still had its branch named on the review, and
     * the operator revoking it had no way to know.
     *
     * The flag is a CURRENT presentation policy. `entity_id` is in the same bag
     * and is the destination's real key, so the policy is asked about the live
     * Entity and answers with the live name — which also means a branch renamed
     * mid-wizard shows its new name rather than the one captured three
     * questions ago.
     *
     * `entity_name_display` is still written by the router and is left alone:
     * it is the wizard's own record of what it resolved, and this is a
     * presentation decision rather than a reason to change what the router
     * stores.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function entityNameLine(array $attributes): string
    {
        $entityId = $attributes['entity_id'] ?? null;
        if ($entityId === null) {
            return '';
        }

        $name = $this->accountEntityNames->nameFor(
            Entity::query()->find((int) $entityId),
            TelegramEntityContext::Presentation,
        );

        return $name === null ? '' : 'الجهة: '.$name."\n";
    }

    private function newActivationReviewTail(array $attributes): string
    {
        return 'اسم العميل: '.(string) (($attributes['holder_name'] ?? null) ?: '—')."\n"
            .$this->bookNumberBlock(BookNumber::fromStored(
                isset($attributes['book_number_status']) ? (string) $attributes['book_number_status'] : null,
                isset($attributes['book_number']) ? (string) $attributes['book_number'] : null,
            ))
            // A dynamic choice repeats the name and price the requester picked;
            // the legacy package words otherwise.
            .'الباقة: '.(is_string($attributes['commercial_plan_preview'] ?? null)
                ? $attributes['commercial_plan_preview']
                : $this->packageAr((string) (($attributes['payload']['package'] ?? null) ?: ($attributes['package'] ?? ''))))."\n"
            .'نوع الجهاز: '.$this->typeAr((string) ($attributes['device_type'] ?? ''))."\n"
            .'الأولوية: '.$this->priorityAr((string) ($attributes['priority'] ?? ''))."\n\n"
            .'هل البيانات صحيحة؟';
    }

    /**
     * «رقم الكتاب» as one line, the same on every card that carries it — the
     * requester's review, the Supervisor's approval card, the Operator's card,
     * the Classification group's topic message and the internal billing
     * message. Only where the request was asked: a request whose
     * Classification does not ask it carries no line at all, rather than a
     * dash that would read as an unanswered question.
     *
     * Never on the supplier's activation dispatch, nor on anything else that
     * leaves the company: those renderers do not call this.
     */
    public function bookNumberLine(BookNumber $book): ?string
    {
        $display = $book->display();

        return $display === null ? null : 'رقم الكتاب: '.$display;
    }

    /** The same line as a block of a multi-line message: with its break, or nothing. */
    private function bookNumberBlock(BookNumber $book): string
    {
        $line = $this->bookNumberLine($book);

        return $line === null ? '' : $line."\n";
    }

    public function editMenuPrompt(): string
    {
        return 'اختر الحقل الذي تريد تعديله:';
    }

    public function editPrompt(string $field): string
    {
        /*
         * The note has its own sentence.
         *
         * The generic form below is "أرسل <الشيء> الجديد", which is both
         * grammatically wrong for ملاحظة and misleading here — this is the one
         * field a requester may want to remove rather than replace, and the
         * screen has to say so or the only way out is Cancel.
         */
        if ($field === 'note') {
            return 'أرسل الملاحظة الجديدة، أو اضغط «'.self::NO_NOTE.'» لإزالتها.';
        }

        // Like the note, an answer here may be "there is none" — and the
        // screen says so, or the only way to correct a typed reference to
        // «لا يوجد كتاب» would be to cancel.
        if ($field === 'book_number') {
            return 'أرسل رقم الكتاب الجديد كما هو مكتوب، أو اضغط «'.BookNumber::NONE_LABEL.'».';
        }

        // The adjective agrees with the label: «الجهة الفرعية» (the business
        // name for a Distribution Place) is feminine, as are «الجهة» and
        // «القيمة», which used to read «الجديد» too.
        [$label, $new] = match ($field) {
            'identifier' => ['رقم الجهاز', 'الجديد'],
            'entity', 'customer_party' => ['الجهة', 'الجديدة'],
            'distribution_place' => ['الجهة الفرعية', 'الجديدة'],
            'holder_name' => ['اسم العميل', 'الجديد'],
            'device_type' => ['نوع الجهاز', 'الجديد'],
            'problem' => ['وصف المشكلة', 'الجديد'],
            default => ['القيمة', 'الجديدة'],
        };

        return "أرسل {$label} {$new}.";
    }

    public function invalidEditValue(string $field): string
    {
        if ($field === 'book_number') {
            return $this->invalidBookNumber();
        }

        return '⚠️ القيمة غير صالحة. أعد الإرسال، أو /الغاء.';
    }

    public function reviewUseButtons(): string
    {
        return 'استخدم الأزرار للمتابعة، أو /الغاء للإلغاء.';
    }

    /**
     * A tap on a screen the wizard has moved on from.
     *
     * Shown as the callback answer — a toast on the sender's phone — and
     * nothing else happens: the message they are looking at already carries the
     * current question and its current buttons, so it is left exactly as it is.
     * The wording sends them there rather than telling them something failed,
     * because nothing did.
     *
     * Short on purpose: Telegram truncates a callback answer, and this one has
     * to be readable in a toast that disappears.
     */
    public function staleButton(): string
    {
        return 'هذا الزر لم يعد صالحاً. استخدم أزرار آخر رسالة.';
    }

    // --- what the send button says when it does not simply work ---------------
    //
    // All four replaced `unknown()` — "لم أفهم طلبك", the message for text the
    // bot cannot parse. On the confirm path it was never true and always
    // misleading: the bot understood perfectly, and the person was told to
    // rephrase a button. Each of these names what actually happened.
    //
    // None of them says anything about the database, the account, or where the
    // request was going. A failure message is still a message crossing Telegram.

    /**
     * The request could not be written, and nothing was written.
     *
     * The second sentence is the operative one: the answers are still on the
     * conversation and the same button will work. Without it people re-run the
     * whole wizard, and the duplicate guard then makes their retry look like a
     * second request.
     */
    public function submissionTemporaryFailure(): string
    {
        return "⚠️ تعذر إرسال الطلب بسبب خطأ مؤقت.\n"
            .'بيانات الطلب محفوظة، حاول الإرسال مرة أخرى.';
    }

    /**
     * Written, but the confirmation could not be completed.
     *
     * Deliberately does NOT invite a retry. The request exists and the operators
     * already have it; a second one filed because the first looked like it
     * failed is worse than an unconfirmed first.
     */
    public function submissionRecordedWithoutConfirmation(): string
    {
        return "⚠️ تم تسجيل طلبك، لكن تعذّر إظهار التأكيد.\n"
            .'لا ترسله مرة أخرى — استخدم /استعلام لمتابعة الحالة.';
    }

    /** A second tap while the first is still being written. */
    public function submissionInProgress(): string
    {
        return '⏳ جارٍ إرسال طلبك… انتظر لحظة.';
    }

    /** The old screen of a request draft another request was started over. */
    public function requestDraftDiscarded(): string
    {
        return '🔄 أُلغيت المسودة السابقة دون إرسالها، وبدأ طلب جديد.';
    }

    /** A second tap on a review screen whose request already went through. */
    public function alreadySubmitted(IntakeSubmission $s): string
    {
        return '✅ تم إرسال هذا الطلب مسبقاً.'.$this->referenceFooter($s);
    }

    public function duplicateWarning(IntakeSubmission $s, bool $owned): string
    {
        if (! $owned) {
            return "يوجد طلب مفتوح لنفس الجهاز، لكن لا يمكن عرض تفاصيله من هذا الحساب.\n"
                .'إذا كنت متأكداً، يمكنك إنشاء طلب جديد.';
        }

        return "يوجد طلب مفتوح لنفس الجهاز.\n\n"
            ."رقم الطلب: {$s->reference}\n"
            ."الحالة: {$this->statusLabel($s->command, $s->status)}\n\n"
            .'ماذا تريد أن تفعل؟';
    }

    /** Used for both "no such reference" and "not your request" — never leak which. */
    public function inquiryNotFound(): string
    {
        return '❓ لا يوجد طلب بهذا الرقم. تأكد من رقم الطلب الذي وصلك عند التقديم.';
    }

    /**
     * The device already holds the state this request asks for
     * (`ServiceStateNoOp`), in the estate's own word for it.
     */
    public function deviceAlreadyInState(ServiceStatus $state): string
    {
        return $state === ServiceStatus::Active
            ? 'ℹ️ هذا الجهاز «'.$state->value.'» بالفعل ولا يحتاج إلى إعادة تفعيل.'
            : 'ℹ️ هذا الجهاز في حالة «'.$state->value.'» بالفعل.';
    }

    /** The same, at the device question: another device may still be named. */
    public function deviceAlreadyInStateAskAgain(ServiceStatus $state): string
    {
        return $this->deviceAlreadyInState($state)."\nأرسل رقم جهاز آخر، أو /الغاء للإلغاء.";
    }

    /** The same, refused at the submit: nothing was filed. */
    public function deviceAlreadyInStateAtSubmit(ServiceStatus $state): string
    {
        return $this->deviceAlreadyInState($state)."\nلم يُرسَل الطلب.";
    }

    /** «الاستعلام عن طلب» missed, and is still waiting for a reference. */
    public function inquiryNotFoundAskAgain(): string
    {
        return "❓ لا يوجد طلب بهذا الرقم. تأكد من رقم الطلب الذي وصلك عند التقديم ثم أعد الإرسال.\n"
            .'أو أرسل /الغاء للإلغاء.';
    }

    /**
     * «/الغاء» answered a lookup's question. A request draft open underneath
     * is kept, and said to be — the sender may well have meant to cancel it.
     */
    public function lookupCancelled(bool $draftKept): string
    {
        return '✖️ أُلغي الاستعلام.'
            .($draftKept ? "\nطلبك الذي بدأته ما زال مفتوحاً، أكمل من حيث توقفت أو أرسل /الغاء لإلغائه." : '');
    }

    /**
     * A bare token that looked like a reference or an identifier but resolved
     * to neither. One combined sentence, because by this point both lookups
     * ran and answering "no request" alone would send somebody re-pasting a
     * device number to the wrong correction.
     */
    public function inquiryNothingFound(): string
    {
        return "❓ لم يتم العثور على طلب أو جهاز بهذا الرقم ضمن نطاقك.\n"
            .'تأكد من الرقم، أو أرسل «مساعدة» لعرض الخيارات.';
    }

    public function deviceInquiryUsage(): string
    {
        return "🔎 للاستعلام عن جهاز أرسل رقم الجهاز (مثل 1300 أو M1514).\n"
            .self::DEVICE_IDENTIFIER_KINDS."\n"
            .'أو /الغاء للإلغاء.';
    }

    /**
     * Where a request stands, in one phrase — approval first, then status.
     *
     * The approval gate comes before everything: a request a supervisor has
     * not approved is not "قيد المعالجة" whatever its status column says, and
     * a rejected one is finished in a way `statusLabel()` cannot express.
     */
    public function stageLabel(IntakeSubmission $s): string
    {
        if ($s->approval_status === IntakeSubmission::APPROVAL_PENDING) {
            return 'بانتظار موافقة المشرف';
        }
        if ($s->approval_status === IntakeSubmission::APPROVAL_REJECTED) {
            return 'مرفوض';
        }

        return $this->statusLabel((string) $s->command, (string) $s->status);
    }

    /**
     * The device card — the whole answer to «استعلام عن جهاز».
     *
     * The canonical operational number is always the first data line,
     * whatever identifier was pasted: that is the teaching surface. The
     * projection is deliberately minimal — number, type, service status, and
     * the device-borne identifiers (Serial, KIT, UT) when the row carries
     * them. Never a hierarchy name, never `notes`, never the customer name
     * (`account_name`), never a financial field: every byte here crosses
     * Telegram's servers and stays in a chat history this company does not
     * administer.
     *
     * @param  Collection<int,IntakeSubmission>|array<int,IntakeSubmission>  $openRequests
     */
    /**
     * The requester's own devices, one page of them.
     *
     * ## Compact on purpose
     *
     * Four facts per row — number, service status, package, activation date —
     * on one line each. A labelled block per device would be unreadable at
     * fifteen of them and would blow the message limit at half that.
     *
     * A field nobody recorded is simply left out rather than printed as a
     * dash: a row reading `1300 — فعال` says everything known about that
     * device, and `1300 — فعال — — —` says the same thing while looking
     * broken. The dash is right for a CARD, where a labelled row with no value
     * is a question answered; it is wrong for a list.
     *
     * ## The branch is named only where its Classification opted in
     *
     * Through `EntityTelegramNamePolicy`, like every other Telegram surface,
     * and only in the heading — repeating it on fifteen rows that all share it
     * is noise. The list works identically without it: the flag decides a
     * caption, never whether somebody can see their own devices.
     *
     * The classification and the distribution place are not named at all, with
     * no flag and no exception.
     *
     * @param  list<string>  $branches  branch names the policy already allowed
     */
    public function deviceList(SenderDeviceListPage $page, array $branches = []): string
    {
        if ($page->isEmpty()) {
            return "📡 لا توجد أجهزة ضمن نطاقك حالياً.\n"
                .'إن كنت تتوقع وجود أجهزة، راجع المسؤول عن تعييناتك.';
        }

        $lines = ['📡 أجهزتك'];

        if ($branches !== []) {
            $lines[] = implode('، ', $branches);
        }

        $lines[] = "{$page->firstRow()}–{$page->lastRow()} من {$page->total}";
        $lines[] = '';

        $number = $page->firstRow();
        foreach ($page->accounts as $account) {
            $parts = [(string) $account->account_number];

            $status = trim((string) $account->service_status);
            if ($status !== '') {
                $parts[] = $status;
            }

            // The plan the activation workflow recorded, never inferred from
            // money. Omitted when the account predates it being written.
            if (AccountPackage::isKnown($account->package)) {
                $parts[] = AccountPackage::label($account->package);
            }

            $activated = $account->activated_at?->format('Y-m-d');
            if ($activated !== null) {
                $parts[] = $activated;
            }

            $lines[] = "{$number}. ".implode(' — ', $parts);
            $number++;
        }

        if ($page->pageCount > 1) {
            $lines[] = '';
            $lines[] = 'صفحة '.($page->page + 1)." من {$page->pageCount}";
        }

        return implode("\n", $lines);
    }

    /**
     * One device, for a sender or supervisor who asked about it.
     *
     * Leads with the four things the owner asked this card to show clearly —
     * رقم الجهاز, نوع الجهاز, حالة الخدمة, الباقة — then the branch (only where its
     * Classification opted in) and the identifiers printed on the device.
     *
     * The package is `starlink_accounts.package` through `AccountPackage`, the
     * same column and labels the device list uses, never inferred from money.
     * An unknown package is omitted rather than shown as «—», for the reason
     * the identifiers below are: a labelled empty line reads as a fact about
     * the device. This is a different card from the lookup bot's: no notes, no
     * payment dates, no customer name.
     */
    public function deviceCard(StarlinkAccount $account, iterable $openRequests = []): string
    {
        $msg = "📟 بيانات الجهاز\n"
            ."رقم الجهاز: {$account->account_number}\n"
            .'نوع الجهاز: '.$this->typeAr((string) ($account->device_type?->value ?? ''));

        $status = trim((string) $account->service_status);
        if ($status !== '') {
            $msg .= "\nحالة الخدمة: {$status}";
        }

        if (AccountPackage::isKnown($account->package)) {
            $msg .= "\nالباقة: ".AccountPackage::label($account->package);
        }

        /*
         * The branch, from the account's CURRENT relationship.
         *
         * This card said "never a hierarchy name" and that is no longer the
         * rule for the Entity: a Classification may opt its own branch names
         * into Telegram, and the reader here reached the device through the
         * same scope resolver every other surface uses. The classification and
         * the distribution place are still never named, with no flag.
         */
        $branch = $this->accountEntityNames->forAccount($account, TelegramEntityContext::Presentation);
        if ($branch !== null) {
            $msg .= "\nالجهة: {$branch}";
        }
        /*
         * The identifiers printed on the device itself, each included only
         * when it has a value — a labelled empty line is worse than an absent
         * one, because it reads as "this device has no KIT".
         *
         * ACC is deliberately not among them. It stays an ACCEPTED INPUT (see
         * AccountIdentifierResolver) without being projected: the card names
         * the device, and every field added here is one more byte that lives
         * in a chat history this company does not administer.
         */
        $identifiers = [
            'Serial' => $account->serial_number,
            'KIT' => $account->kit_number,
            'UT' => $account->ut_number,
        ];
        foreach ($identifiers as $label => $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $msg .= "\n{$label}: {$value}";
            }
        }

        $lines = '';
        foreach ($openRequests as $request) {
            $lines .= "\n• ".PublicRequestTypes::label((string) $request->command)
                .' — '.$this->stageLabel($request)
                ." (رقم الطلب: {$request->reference})";
        }
        if ($lines !== '') {
            // Listed honestly, never pretended to be one request. Historic
            // rows whose identifier is a raw serial string will not join —
            // best-effort discovery, not a ledger.
            $msg .= "\n\nطلبات حالية:".$lines;
        }

        return $msg;
    }

    private function faultForTopic(IntakeSubmission $s, ?string $senderLabel, string $senderId, ?string $username): string
    {
        $label = $senderLabel ?: '—';
        $problem = is_array($s->payload) ? (string) ($s->payload['problem'] ?? '') : '';

        return "🛠️ بلاغ عطل\n"
            ."رقم الجهاز/المعرّف: {$s->identifier_value}\n"
            ."الأولوية: {$this->priorityAr($s->priority)}\n"
            .'المشكلة: '.($problem !== '' ? $problem : '—')."\n"
            ."—\nالمُرسِل: {$label} ({$this->senderTag($username, $senderId)})";
    }

    /**
     * What the operator sees for a stop request.
     *
     * The account number, the reason and who asked — and no hierarchy, because
     * this message is posted into a Telegram group like every other one.
     */
    private function stopForTopic(
        IntakeSubmission $s,
        ?string $senderLabel,
        string $senderId,
        ?string $username,
        string $title,
        string $reasonLabel,
    ): string {
        $label = $senderLabel ?: '—';
        $reason = is_array($s->payload) ? (string) ($s->payload['stop_reason'] ?? '') : '';

        return "{$title}\n"
            ."رقم الحساب: {$s->identifier_value}\n"
            ."{$reasonLabel}: ".($reason !== '' ? $reason : '—')."\n"
            ."—\nالمُرسِل: {$label} ({$this->senderTag($username, $senderId)})";
    }

    /**
     * The device and who asked — not the e-mail or «الرقم». Those two reach
     * the request's Operator on their card (`operatorCard()`) and nobody else
     * on Telegram.
     */
    private function technicalAccountForTopic(IntakeSubmission $s, ?string $senderLabel, string $senderId, ?string $username): string
    {
        $label = $senderLabel ?: '—';

        return "💻 طلب إضافة حساب تقني\n"
            ."رقم الجهاز: {$s->identifier_value}\n"
            ."—\nالمُرسِل: {$label} ({$this->senderTag($username, $senderId)})";
    }

    private function reactivationForTopic(IntakeSubmission $s, ?string $senderLabel, string $senderId, ?string $username): string
    {
        $label = $senderLabel ?: '—';

        // No reason line. This request has none, and an empty «السبب: —» would
        // read as one somebody failed to give rather than one never asked for.
        return "♻️ طلب إعادة تفعيل جهاز موقوف\n"
            ."رقم الحساب: {$s->identifier_value}\n"
            ."—\nالمُرسِل: {$label} ({$this->senderTag($username, $senderId)})";
    }

    /**
     * The package lines, for a message that already names the type: the
     * package the request was filed on (LEVANT's record, never a live
     * Starlink read), the one it asks for, and how old LEVANT's record is.
     */
    private function planChangeLines(IntakeSubmission $s): string
    {
        $intent = PlanChangeIntent::fromPayload($s->payload);

        return "\n".self::PLAN_CHANGE_CURRENT_LABEL.': '.($intent?->currentLabel() ?? '—')
            ."\nالباقة المطلوبة: ".($intent?->targetLabel() ?? '—')
            ."\n".$this->planChangeSyncLine(app(PlanChangeIntentResolver::class)->lastSyncedAtForSubmission($s));
    }

    /** No hierarchy and no price — the package words and who asked. */
    private function planChangeForTopic(IntakeSubmission $s, ?string $senderLabel, string $senderId, ?string $username): string
    {
        $label = $senderLabel ?: '—';

        return "📦 طلب تغيير الباقة\n"
            ."رقم الحساب: {$s->identifier_value}"
            .$this->planChangeLines($s)."\n"
            ."—\nالمُرسِل: {$label} ({$this->senderTag($username, $senderId)})";
    }

    private function passwordForTopic(IntakeSubmission $s, ?string $senderLabel, string $senderId, ?string $username): string
    {
        $label = $senderLabel ?: '—';

        return "🔑 طلب تغيير كلمة المرور\n"
            ."رقم الجهاز/المعرّف: {$s->identifier_value}\n"
            ."الأولوية: {$this->priorityAr($s->priority)}\n"
            ."—\nالمُرسِل: {$label} ({$this->senderTag($username, $senderId)})";
    }

    public function cancelled(): string
    {
        return 'تم إلغاء الطلب وحذف المسودة.';
    }

    /**
     * The reply somebody gets when they typed something the bot did not
     * recognise — so it is the one that most needs to list everything they
     * could have typed instead.
     */
    public function unknown(): string
    {
        $words = '';
        foreach (PublicRequestTypes::all() as $type) {
            $words .= $type['keyword']."\n";
        }

        return "لم أفهم طلبك. يمكنك كتابة:\n".$words.'أو إرسال رقم الطلب للاستعلام.';
    }

    public function rateLimited(int $seconds): string
    {
        return "⏳ طلبات كثيرة. حاول بعد {$seconds} ثانية.";
    }

    public function submissionForTopic(IntakeSubmission $s, ?string $senderLabel, string $senderId, ?string $username = null): string
    {
        $label = $senderLabel ?: '—';

        /*
         * No hierarchy, for anybody.
         *
         * Telegram is a third party: every byte crosses their servers and stays
         * in the chat history of a phone this company does not control. The
         * classification, the entity and the distribution place do not go
         * there — not to a sender, not to an operator, not to an administrator.
         * A rule about the channel does not have exceptions for seniority.
         *
         * `AccountCardFormatter::NEVER_SENT` states the same rule for the
         * lookup bot; this is the intake side of it.
         */
        $context = '';

        return "🆕 طلب تفعيل جديد\n"
            ."النوع: {$this->typeAr($s->device_type)}\n"
            .$this->commercialPlanLine($s)."\n"
            ."الأولوية: {$this->priorityAr($s->priority)}\n"
            .$context
            ."المعرّف ({$s->identifier_type}): {$s->identifier_value}\n"
            ."الاسم: {$s->holder_name}\n"
            .$this->bookNumberBlock(BookNumber::of($s))
            ."—\nالمُرسِل: {$label} ({$this->senderTag($username, $senderId)})";
    }

    /**
     * Renders the sender as a clickable @handle when Telegram provides a
     * username, falling back to the numeric id (#id) only when there is none —
     * usernames are optional on Telegram.
     */
    // --- operator-facing copy -------------------------------------------------

    public function approvalPendingForSender(IntakeSubmission $s): string
    {
        return '✅ تم استلام طلبك وهو بانتظار موافقة المشرف.'
            .$this->entityNames->line($s)
            ."\nرقم الطلب: {$s->reference}";
    }

    /**
     * The card a Classification Supervisor decides on.
     *
     * ## It is named by request TYPE
     *
     * Every one of these used to open «📩 طلب تفعيل بانتظار الموافقة», because
     * New Activation was the only type that reached a supervisor. Three more do
     * now, and a stop request announcing itself as an activation is worse than
     * unhelpful — it is the one line the supervisor reads before deciding, and
     * it would describe the opposite operation.
     *
     * The noun comes from `PublicRequestTypes::label()`, the same table the
     * menu, the help and the confirmations read, so a seventh request type is
     * named here by existing there rather than by somebody remembering this
     * file.
     *
     * ## The package line belongs to the activation
     *
     * Shown only where approving actually chooses one. On a stop it would
     * present a field that decides nothing and contradicts the buttons below,
     * which do not offer a choice.
     *
     * ## The hierarchy, and the one part of it that may now appear
     *
     * Telegram is a third party: every byte crosses their servers and stays in
     * the chat history of a phone this company does not control. The
     * classification and the distribution place do not go there — not to a
     * sender, not to an operator, not to an administrator — and that rule still
     * has no exception for seniority.
     *
     * The ENTITY may, when its own Classification has opted in through
     * `telegram_show_entity_names`. That is the owner widening a decision about
     * their own branch names, and `EntityTelegramNamePolicy` is the single
     * authority; this card asks it like every other surface does.
     */
    public function approvalRequestCard(IntakeSubmission $s): string
    {
        $conversion = $s->pendingConversion();
        if ($conversion !== null) {
            return $this->conversionApprovalCard($s, $conversion);
        }

        $command = (string) $s->command;

        $lines = [
            '📩 طلب '.PublicRequestTypes::label($command).' بانتظار الموافقة',
            "رقم الطلب: {$s->reference}",
            "المعرّف: {$s->identifier_value}",
        ];

        if ($command === 'new_activation') {
            $lines[] = "النوع: {$this->typeAr((string) $s->device_type)}";
            $lines[] = $this->commercialPlanLine($s);
        }
        if ($command === 'plan_change') {
            // What approving it does: the device moves from this package to
            // that one. Approval chooses nothing — the pair is the request's.
            $lines[] = trim($this->planChangeLines($s));
        }

        $lines[] = "الأولوية: {$this->priorityAr($s->priority)}";

        foreach ($this->entityLineFor($s) as $line) {
            $lines[] = $line;
        }

        // Why the request exists. A supervisor approving a stop is deciding on
        // a reason, and it was the one thing this card never showed.
        if ($s->requester_note !== null && $s->requester_note !== '') {
            $lines[] = "ملاحظة مقدّم الطلب: {$s->requester_note}";
        }

        if ($command === 'new_activation') {
            $lines[] = 'الاسم: '.($s->holder_name ?? '—');
            $book = $this->bookNumberLine(BookNumber::of($s));
            if ($book !== null) {
                $lines[] = $book;
            }
        }

        $lines[] = 'المُرسِل: '.($s->sender_label ?: '—')." ({$this->senderTag($s->sender_username, $s->sender_telegram_id)})";

        return implode("\n", $lines);
    }

    /**
     * An Operator's TYPE CHANGE, awaiting the Classification Supervisor.
     *
     * Said as a type change first — from, to, why, who — so a Supervisor can
     * never read it as approving the request as filed. Then what identifies
     * the request, as on every approval card. The last line says what each
     * button does, because «رفض» here does not close anything.
     */
    private function conversionApprovalCard(IntakeSubmission $s, IntakeSubmissionConversion $conversion): string
    {
        $conversion->loadMissing('convertedByOperator.user');
        $operator = $conversion->convertedByOperator?->user?->name;

        $lines = [
            '🔄 طلب تحويل نوع — بانتظار موافقتك',
            "رقم الطلب: {$s->reference}",
            'من: '.$this->commandAr((string) $conversion->from_command),
            'إلى: '.$this->commandAr((string) $conversion->to_command),
            'السبب: '.trim((string) $conversion->reason),
        ];
        if ($operator !== null && $operator !== '') {
            $lines[] = "المشغل: {$operator}";
        }
        $lines[] = "المعرّف: {$s->identifier_value}";
        if ((string) $conversion->to_command === 'plan_change') {
            // The change the conversion would put into effect, as the server
            // derived it when the Operator converted.
            $lines[] = trim($this->planChangeLines($s));
        }
        $lines[] = "الأولوية: {$this->priorityAr($s->priority)}";
        foreach ($this->entityLineFor($s) as $line) {
            $lines[] = $line;
        }
        if ($s->requester_note !== null && $s->requester_note !== '') {
            $lines[] = "ملاحظة مقدّم الطلب: {$s->requester_note}";
        }
        $lines[] = 'المُرسِل: '.($s->sender_label ?: '—')." ({$this->senderTag($s->sender_username, $s->sender_telegram_id)})";
        $lines[] = 'الموافقة تعتمد النوع الجديد وتعيد الطلب إلى المشغلين؛ الرفض يعيده إلى نوعه السابق دون إغلاقه.';

        return implode("\n", $lines);
    }

    /**
     * The «الجهة» line for a request, as a list to append.
     *
     * The ordering — live relation, then stored snapshot, permission always
     * current — lives in `SubmissionEntityName` because two catalogs need it.
     * This is the list-shaped wrapper the card builders here want.
     *
     * @return list<string>
     */
    private function entityLineFor(IntakeSubmission $s): array
    {
        $name = $this->entityNames->of($s);

        return $name === null ? [] : ["الجهة: {$name}"];
    }

    public function approvalApprovedForSupervisor(IntakeSubmission $s): string
    {
        return "✅ تمت الموافقة على الطلب {$s->reference} وإرساله للقسم المختص.";
    }

    public function conversionApprovedForSupervisor(IntakeSubmission $s): string
    {
        return "✅ تمت الموافقة على تحويل الطلب {$s->reference} إلى «{$this->commandAr((string) $s->command)}»، وأُعيد إلى المشغلين.";
    }

    public function conversionRejectedForSupervisor(IntakeSubmission $s): string
    {
        return "↩️ تم رفض تحويل الطلب {$s->reference}. بقي الطلب «{$this->commandAr((string) $s->command)}» كما كان وأُعيد إلى المشغلين، ولم يُبلَّغ مقدّم الطلب.";
    }

    public function activationApprovalBlocked(string $status): string
    {
        return $status === 'incomplete_data'
            ? '⚠️ تعذرت الموافقة لأن بيانات التفعيل غير مكتملة. راجع الجهة والجهة الفرعية والتصنيف.'
            : '⚠️ تعذرت الموافقة مؤقتاً بسبب عدم اكتمال إعدادات التشغيل. لم يتم تخصيص أي حساب.';
    }

    // ---- the serial decision table, worded for the person who pressed approve ----
    //
    // Every one of these leaves the submission approvable: stock arrives, a
    // running activation finishes, a status changes — and the supervisor
    // simply approves again. None of them names another Entity, prints an
    // account number, or distinguishes states the requester must not learn.

    /**
     * Case B: the device exists but its status forbids activation now — as
     * the REQUESTER is told it.
     *
     * The status only: it is the requester's own device's, and it is what the
     * refusal is about. This took the account's notes as well and printed
     * them as a «ملاحظات:» line in the requester's chat; internal notes never
     * reach a requester (WORKFLOWS § 9), so there is no parameter to pass
     * them through. Never for a foreign device, which is refused before the
     * status is read.
     */
    public function serialNotEligible(?string $status): string
    {
        return "⚠️ لا يمكن تقديم هذا الجهاز للتفعيل حالياً.\n"
            .'حالة الخدمة: '.(($status === null || trim($status) === '') ? '—' : trim($status));
    }

    /**
     * The same refusal, as a Supervisor approving SOMEBODY ELSE'S request is
     * told it: with the account's notes, as the web approval answers it. The
     * approver is not the requester, and reads their Classification's account
     * notes on the website (the restricted projection carries them).
     */
    public function serialNotEligibleForApprover(?string $status, ?string $notes): string
    {
        $lines = $this->serialNotEligible($status);
        if ($notes !== null && trim($notes) !== '') {
            $lines .= "\n".'ملاحظات: '.trim($notes);
        }

        return $lines;
    }

    /** The owner's wording, verbatim: possession is not authorisation. */
    public function serialForeignEntity(): string
    {
        return "هذا الجهاز تابع لجهة أخرى.\n"
            .'إذا تم نقل الجهاز إليكم، يرجى التنسيق مع مشرف الجهة لديكم لإتمام عملية النقل أولًا.';
    }

    public function serialDuplicate(): string
    {
        return '⚠️ تعذر تنفيذ الطلب: هذا الـ Serial Number مسجّل أكثر من مرة في النظام. تم إبلاغ الإدارة للمعالجة.';
    }

    public function serialInFlight(): string
    {
        return '⚠️ يوجد طلب تفعيل قيد المعالجة لهذا الـ Serial Number.';
    }

    public function noReadyStock(): string
    {
        return 'لا يوجد حساب جاهز للتفعيل حاليًا.';
    }

    public function customerApprovalApproved(IntakeSubmission $s): string
    {
        return "✅ تمت الموافقة على طلبك وإرساله للقسم المختص.\n"
            .$this->deviceLine($s)
            .$this->entityNames->line($s)."\n"
            ."رقم الطلب: {$s->reference}";
    }

    /**
     * «تم رفض طلب التفعيل» was hardcoded on both of these.
     *
     * It was true while New Activation was the only type a supervisor could
     * refuse. Three more can be refused now, and telling somebody their
     * ACTIVATION was rejected when they asked for a device to be stopped
     * describes a decision nobody made — about the opposite operation.
     *
     * `PublicRequestTypes::label()` is the canonical noun, so this reads from
     * the same table as the menu and the approval card rather than adding a
     * fourth place where a request type is spelled in Arabic.
     */
    public function customerApprovalRejected(IntakeSubmission $s): string
    {
        return '❌ تم رفض طلب '.PublicRequestTypes::label((string) $s->command).".\n"
            .$this->deviceLine($s)
            .$this->entityNames->line($s)."\n"
            ."رقم الطلب: {$s->reference}";
    }

    public function customerApprovalRejectedWithReason(IntakeSubmission $s): string
    {
        return '❌ تم رفض طلب '.PublicRequestTypes::label((string) $s->command).".\n"
            .$this->deviceLine($s)
            .$this->entityNames->line($s)."\n"
            ."رقم الطلب: {$s->reference}\nالسبب: ".($s->rejection_reason ?: '—');
    }

    public function approvalAskRejectionReason(IntakeSubmission $s): string
    {
        return "تم رفض الطلب {$s->reference}. اكتب سبب الرفض لإرساله للمرسل، أو /تخطي للتجاوز.";
    }

    public function rejectionReasonSaved(IntakeSubmission $s): string
    {
        return "📝 تم حفظ سبب الرفض وإرساله للمرسل للطلب {$s->reference}.";
    }

    public function rejectionReasonSkipped(IntakeSubmission $s): string
    {
        return "تم تجاوز سبب الرفض للطلب {$s->reference}.";
    }

    public function approvalAlreadyHandled(): string
    {
        return 'تم التعامل مع هذا الطلب مسبقاً.';
    }

    public function approvalForbidden(): string
    {
        return '⛔ هذا الطلب ليس ضمن نطاق إشرافك.';
    }

    /** A package button that no longer fits the request — a commercial one takes its own plan only. */
    public function approvalPackageNotAccepted(): string
    {
        return '⚠️ هذه الباقة لا تناسب الطلب. الطلب الذي اختار مقدّمه باقة تجارية يُعتمد بها وحدها.';
    }

    /**
     * The card pressed was drawn for a version of the request that no longer
     * exists — an Operator converted it since. Not a scope refusal, so it must
     * not read like one: the Supervisor may well be entitled to decide the
     * request, from the card that describes it now. Same wording as the
     * Operator's `CompletionCardCopy::requestChanged()`.
     */
    public function approvalStale(): string
    {
        return 'تغيّر نوع هذا الطلب بعد إرسال هذه البطاقة، ولم يتم تنفيذ أي إجراء. استخدم بطاقة الموافقة الحالية.';
    }

    public function operatorHelp(): string
    {
        return "👷 أوامر المشغّل:\n"
            ."• /طلباتي — طلباتك المعلّقة، والطلبات المتاحة للحجز ضمن تصنيفاتك\n"
            ."• /طلب <رقم الطلب> — فتح طلب معيّن للتصرّف به\n"
            ."• /ملاحظة <رقم الطلب> — إضافة ملاحظة للعميل على طلب سابق\n"
            ."• /مورد — طلب من المورد لحساب: دفع، أو إضافة بطاقة\n"
            ."\nبعد فتح الطلب: اضغط (تم) أو (لم يتم) لاختيار الإجراء.\n"
            .'لا يتم إشعار العميل عند هذه الخطوة — تظهر بطاقة يمكنك فيها إضافة ملاحظة للعميل، '
            ."وبيانات الحساب عند الإيقاف أو إعادة التفعيل.\n"
            .'ثم اضغط (إنهاء) لتثبيت الطلب وإشعار العميل مرة واحدة مع ملاحظتك.';
    }

    /** Card shown to the supervising operator: full details + current status. */
    public function operatorCard(IntakeSubmission $s): string
    {
        $lines = [
            "📨 طلب — {$this->commandAr($s->command)}",
            "رقم الطلب: {$s->reference}",
            "المعرّف: {$s->identifier_value}",
        ];
        if ($s->command === 'new_activation') {
            $lines[] = "النوع: {$this->typeAr((string) $s->device_type)}";
            $lines[] = $this->commercialPlanLine($s);
            // No classification, entity or place. See the note on
            // `confirmation()`: the rule is about where the message goes,
            // and an operator's card goes to Telegram like any other.
            $lines[] = 'الاسم: '.($s->holder_name ?? '—');
            $book = $this->bookNumberLine(BookNumber::of($s));
            if ($book !== null) {
                $lines[] = $book;
            }
        }
        $lines[] = 'الأولوية: '.$this->priorityAr($s->priority);

        // The branch, under the same policy as every other Telegram surface.
        foreach ($this->entityLineFor($s) as $line) {
            $lines[] = $line;
        }

        if ($s->command === 'fault') {
            $problem = is_array($s->payload) ? (string) ($s->payload['problem'] ?? '') : '';
            $lines[] = 'المشكلة: '.($problem !== '' ? $problem : '—');
        }
        if ($s->command === 'plan_change') {
            $lines[] = trim($this->planChangeLines($s));
            // The Operator is the one who sees Starlink live; the panel there
            // compares this request with the line before anything is done.
            $lines[] = '⚠️ تحقّق من الباقة الحالية في Starlink قبل التنفيذ.';
        }
        if ($s->command === 'technical_account_addition') {
            $payload = is_array($s->payload) ? $s->payload : [];
            $lines[] = 'الإيميل: '.(((string) ($payload[TechnicalAccountDetails::EMAIL_KEY] ?? '')) ?: '—');
            $lines[] = 'الرقم: '.(((string) ($payload[TechnicalAccountDetails::NUMBER_KEY] ?? '')) ?: '—');
        }
        $label = $s->sender_label ?: '—';
        $lines[] = "المُرسِل: {$label} ({$this->senderTag($s->sender_username, $s->sender_telegram_id)})";
        $lines[] = "الحالة الحالية: {$this->statusLabel($s->command, $s->status)}";
        // «إحالة للمورد»: whose move it is. Operators only — the requester's
        // own view reads «قيد المعالجة» throughout.
        $handoff = $s->command === 'new_activation' ? null : $s->currentSupplierHandoff();
        if ($handoff !== null) {
            $lines[] = '📨 بانتظار المورد — '.SupplierHandoffCopy::reasonOf($handoff);
        }
        if ($s->activeActivationJob !== null) {
            $lines[] = 'حالة التفعيل: '.$this->activationStateAr($s->activeActivationJob->status->value);
            // Operators only (this card never reaches the requester): the
            // attempt is not moving because it waits on people, not on Billing.
            if ($s->activeActivationJob->hold_code !== null) {
                $lines[] = '⚠️ يحتاج معالجة داخلية: الايميل مستخدم، والجهاز مسجل على هذا الحساب نفسه';
            }
        }
        /*
         * Both notes, labelled, because the operator is the one reader who
         * legitimately sees each of them and they mean opposite things: the
         * first is why the request exists, the second is what was already said
         * back to the customer. Unlabelled they are indistinguishable, and an
         * operator answering the wrong one is answering nobody.
         *
         * The internal account note is deliberately not here — it lives on the
         * account, not the request.
         */
        if ($s->requester_note !== null && $s->requester_note !== '') {
            $lines[] = "ملاحظة مقدّم الطلب: {$s->requester_note}";
        }
        if ($s->note !== null && $s->note !== '') {
            $lines[] = "ملاحظة: {$s->note}";
        }

        return implode("\n", $lines);
    }

    public function operatorNotePrompt(IntakeSubmission $s): string
    {
        return "📝 أرسل ملاحظة للطلب {$s->reference}. سيتم حفظها وإرسالها للعميل.";
    }

    public function operatorNoteSaved(IntakeSubmission $s): string
    {
        return "📝 تمت إضافة الملاحظة للطلب {$s->reference} وإرسالها للعميل.";
    }

    public function customerStatusUpdated(IntakeSubmission $s): string
    {
        $device = $this->deviceNumberOf($s);

        $body = "\n\nنوع الطلب: ".PublicRequestTypes::label((string) $s->command)
            ."\nالحالة: {$this->statusLabel($s->command, $s->status)}";
        if ($device === null) {
            // Historic rows keep their identity visible — as what it is.
            $body .= "\n".$this->deviceLine($s);
        }

        return $this->completionHeadline((string) $s->command, (string) $s->status, $device, $s->payload)
            .$body
            ."\n\nرقم الطلب: {$s->reference}";
    }

    public function customerNoteAdded(IntakeSubmission $s): string
    {
        $device = $this->deviceNumberOf($s);
        $headline = $device === null ? '📝 ملاحظة على طلبك' : "📝 ملاحظة على طلب الجهاز {$device}";

        return $headline."\n"
            .'الملاحظة: '.($s->note ?: '—')
            ."\n\nرقم الطلب: {$s->reference}";
    }

    public function operatorRequestUsage(): string
    {
        return 'اكتب: /طلب <رقم الطلب>';
    }

    public function operatorNoteUsage(): string
    {
        return 'اكتب: /ملاحظة <رقم الطلب>';
    }

    public function operatorNotFound(): string
    {
        return '❓ لا يوجد طلب بهذا الرقم ضمن تصنيفاتك.';
    }

    /** A request type an Operator does not work on — a New Activation. */
    public function operatorNotOperatorWork(): string
    {
        return 'ℹ️ هذا طلب تفعيل جديد، يتابعه المورد وقسم التفعيل وإدخال البيانات، وليس من عمل المشغّل.';
    }

    public function operatorNoPending(): string
    {
        return '✅ لا توجد طلبات معلّقة ضمن تصنيفاتك.';
    }

    public function operatorForbidden(): string
    {
        return '⛔ هذا الطلب ليس ضمن تصنيفاتك.';
    }

    /**
     * Somebody else claimed it (2026-10-22). The whole message, on purpose: a
     * retired card and a losing press say only this — not who, not the
     * request's details.
     */
    public function claimTakenByAnother(): string
    {
        return 'تم حجز الطلب من مشغّل آخر.';
    }

    /** A work button on a request nobody has claimed yet. */
    public function claimFirst(): string
    {
        return '📌 احجز الطلب أولاً، ثم اختر الإجراء.';
    }

    /** A claim on a request that is no longer an Operator's to take — finished, or waiting on its Supervisor. */
    public function claimNoLongerAvailable(): string
    {
        return 'لم يعد هذا الطلب متاحاً للحجز.';
    }

    /** The claim worked; the card under it is now the claimant's working card. */
    public function claimSucceeded(): string
    {
        return '📌 تم حجز الطلب لك.';
    }

    /** `/طلباتي`: the requests that are this Operator's. */
    public function operatorMineHeader(): string
    {
        return '👷 طلباتك:';
    }

    /** `/طلباتي`: unowned requests of their Classifications, to claim. */
    public function operatorClaimableHeader(): string
    {
        return '📌 طلبات متاحة للحجز ضمن تصنيفاتك:';
    }

    public function relayTopicName(?string $firstName, ?string $lastName, ?string $username, string $telegramId): string
    {
        $name = trim(implode(' ', array_filter([$firstName, $lastName], fn ($part) => $part !== null && trim($part) !== '')));
        $handle = $username !== null && $username !== '' ? '@'.ltrim($username, '@') : '';
        $label = trim($name.($handle !== '' ? ' '.$handle : ''));
        $label = trim((string) preg_replace('/[\r\n\t]+/u', ' ', $label));
        if ($label === '') {
            $label = '#'.$telegramId;
        }

        return mb_substr('دعم — '.$label.' — '.$telegramId, 0, 120);
    }

    private function commandAr(string $command): string
    {
        return PublicRequestTypes::label($command);
    }

    /** The public label of a request type, as the request card names it. */
    public function requestTypeLabel(string $command): string
    {
        return $this->commandAr($command);
    }

    private function senderTag(?string $username, string $id): string
    {
        return $username !== null && $username !== '' ? '@'.ltrim($username, '@') : '#'.$id;
    }

    public function copyKeyboardFor(IntakeSubmission $s): array
    {
        $buttons = [];
        if ($s->reference !== null && $s->reference !== '') {
            $buttons[] = ['text' => 'نسخ رقم الطلب', 'copy_text' => ['text' => $s->reference]];
        }
        if ($s->holder_name !== null && $s->holder_name !== '') {
            $buttons[] = ['text' => 'نسخ الاسم', 'copy_text' => ['text' => $s->holder_name]];
        }
        if ($s->identifier_value !== '') {
            $label = $s->identifier_type === 'ut' ? 'نسخ UT' : ($s->identifier_type === 'serial' ? 'نسخ السيريال' : 'نسخ المعرّف');
            $buttons[] = ['text' => $label, 'copy_text' => ['text' => $s->identifier_value]];
        }

        return array_chunk($buttons, 2);
    }

    public function operatorActivationActive(): string
    {
        return 'التفعيل قيد المعالجة؛ لا يمكن إنهاء الطلب الآن.';
    }

    public function activationStateAr(string $status): string
    {
        return match ($status) {
            'waiting_for_account' => 'بانتظار توفر حساب',
            'pending' => 'الحساب محجوز — بانتظار المعالجة',
            'awaiting_failure_reason' => 'بانتظار سبب التعذر',
            'dispatch_failed' => 'تعذر الإرسال — بانتظار المعالجة',
            default => 'قيد المعالجة',
        };
    }

    private function entityFor(IntakeSubmission $s): string
    {
        return (string) (($s->entity ?? $s->customer_party) ?: '—');
    }

    private function packageFor(IntakeSubmission $s): string
    {
        return (string) ($s->package ?: (is_array($s->payload) ? ($s->payload['package'] ?? '') : ''));
    }

    private function packageAr(string $package): string
    {
        return PlanChangeIntent::labelOf($package) ?? 'بانتظار اختيار المشرف';
    }

    private function commercialPlanLine(IntakeSubmission $submission): string
    {
        $selection = is_array($submission->payload) ? ($submission->payload['commercial_selection'] ?? null) : null;
        if (! is_array($selection)) {
            return 'الباقة: '.$this->packageAr($this->packageFor($submission));
        }
        $price = MinorUnits::toDecimal(
            (int) ($selection['sell_price_minor'] ?? 0),
            (int) ($selection['minor_unit_exponent'] ?? 2),
        );

        return 'الباقة: '.(string) ($selection['plan_name_ar'] ?? '—')
            .' — '.$price.' '.(string) ($selection['currency'] ?? 'USD');
    }

    private function typeAr(string $type): string
    {
        return match ($type) {
            'mini' => 'ميني',
            'standard' => 'ستاندارد',
            default => '—',
        };
    }
}
