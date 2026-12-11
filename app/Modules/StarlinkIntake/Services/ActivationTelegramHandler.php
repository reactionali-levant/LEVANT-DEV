<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Data\ActivationProcessResult;
use App\Modules\StarlinkIntake\Data\ActivationRolloverResult;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationFailureReason;
use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Throwable;

final readonly class ActivationTelegramHandler
{
    private const CANCEL = ['/الغاء', '/إلغاء', '/cancel'];

    public function __construct(
        private ActivationWorkflowGate $gate,
        private ActivationWorkflowService $workflow,
        private ActivationRolloverService $rollover,
        private ActivationCompletionNotifier $notifications,
        private ActivationOperationalNotifier $alerts,
        private IntakeTelegramClient $telegram,
    ) {}

    /** @param array<string,mixed> $callback */
    public function handleCallback(array $callback): bool
    {
        $data = (string) ($callback['data'] ?? '');
        if (str_starts_with($data, 'iafr:')) {
            return $this->handleReasonCallback($callback, substr($data, 5));
        }
        if (str_starts_with($data, 'iatn:')) {
            return $this->handleTakeNextCallback($callback, substr($data, 5));
        }
        if (! str_starts_with($data, 'ia:')) {
            return false;
        }
        $callbackId = (string) ($callback['id'] ?? '');
        $actor = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
        $token = substr($data, 3);
        if (! $this->gate->enabled()) {
            $this->answer($callbackId, 'هذه العملية غير متاحة حالياً.');

            return true;
        }

        try {
            $action = $this->actionType($token);
            $result = $action === 'activate'
                ? $this->workflow->activate($token, $actor)
                : ($action === 'fail' ? $this->startFailure($token, $actor, $callbackId) : new ActivationProcessResult('invalid'));
            if ($action === 'fail') {
                return true;
            }
            if ($result->status === 'invalid_relationship' && $result->job !== null) {
                $job = $result->job->loadMissing('submission');
                if ($job->submission !== null) {
                    $this->alerts->notify(ActivationOperationalAlertType::InvalidRelationship, $job->submission, $job);
                }
            }
            if ($result->status === 'activated' && $result->job !== null) {
                $this->answer($callbackId, '✅ تم التفعيل');
                if ($result->newlyProcessed) {
                    $this->notifications->success($result->job);
                }

                return true;
            }
            $this->answerResult($callbackId, $result);
        } catch (Throwable $e) {
            report($e);
            $this->answer($callbackId, 'تعذرت معالجة الطلب حالياً.');
        }

        return true;
    }

    /**
     * @param  int|null  $replyTo  the message this one replies to: a reply to a
     *                             question binds the answer to that question
     */
    public function handlePrivateMessage(string $chatId, string $text, ?int $replyTo = null): bool
    {
        if (! $this->gate->enabled() || $this->workflow->readyPromptFor($chatId) === null) {
            return false;
        }

        try {
            if (in_array(mb_strtolower(trim($text)), self::CANCEL, true)) {
                $result = $this->workflow->cancelFailurePrompt($chatId, $replyTo);
                $this->telegram->sendMessage($chatId, match ($result->status) {
                    'cancelled' => 'تم إلغاء إدخال السبب وإبقاء الحساب محجوزاً.',
                    'stale_prompt', 'ambiguous_prompt' => $this->unboundText($result->status),
                    default => 'تعذر الإلغاء.',
                });

                return true;
            }

            $result = $this->workflow->submitFailureReason($chatId, $text, $replyTo);
            if ($result->status === 'failed' && $result->job !== null) {
                $this->telegram->sendMessage($chatId, 'تم حفظ سبب عدم التفعيل.');
                if ($result->newlyProcessed) {
                    $this->notifications->failure($result->job);
                }
            } elseif ($result->status === 'invalid_reason') {
                $this->telegram->sendMessage($chatId, 'أرسل سبباً من 1 إلى 500 حرف، أو /الغاء.');
            } elseif (in_array($result->status, ['stale_prompt', 'ambiguous_prompt'], true)) {
                $this->telegram->sendMessage($chatId, $this->unboundText($result->status));
            } else {
                $this->telegram->sendMessage($chatId, 'تعذرت معالجة السبب أو انتهت صلاحيته.');
            }
        } catch (Throwable $e) {
            report($e);
            $this->telegram->sendMessage($chatId, 'تعذرت معالجة السبب حالياً.');
        }

        return true;
    }

    private function startFailure(string $token, string $actor, string $callbackId): ActivationProcessResult
    {
        $result = $this->workflow->startFailure($token, $actor);
        if ($result->status !== 'prompt_sending' || $result->prompt === null) {
            $this->answerResult($callbackId, $result);

            return $result;
        }

        // The question names its device — the identifier the supplier's card
        // showed — so an answer is never given for the wrong one (TG-02).
        $device = $result->job?->identifier_value;
        $sent = $this->telegram->sendMessageDetailed(
            $result->prompt->telegram_user_id,
            ($device === null || $device === '' ? 'ما سبب عدم التفعيل؟' : "ما سبب عدم التفعيل للجهاز {$device}؟")
            ."\nاختر سبباً من الأزرار، أو اكتب السبب مباشرة، أو /الغاء.",
            null,
            $this->reasonKeyboard(),
        );
        $confirmed = $this->workflow->confirmFailurePrompt($result->prompt->id, $sent->ok, $sent->messageId, $sent->uncertain);
        if ($confirmed->status === 'awaiting_reason') {
            $this->answer($callbackId, 'أرسل سبب عدم التفعيل في رسالة خاصة.');
        } else {
            $this->answer($callbackId, 'تعذر إرسال رسالة خاصة. افتح البوت واضغط /start ثم أعد المحاولة.');
            $job = $confirmed->job?->loadMissing('submission');
            if ($job?->submission !== null) {
                $this->alerts->notify(ActivationOperationalAlertType::FailureDmFailed, $job->submission, $job);
            }
        }

        return $confirmed;
    }

    /**
     * A tap on the reason keyboard in the Billing DM.
     *
     * The structured codes conclude the failure through the same transition
     * the typed reason uses — same locks, same idempotency, same audit — so a
     * replayed tap answers "expired" instead of failing twice. «سبب آخر» just
     * re-opens the typed prompt the old flow always had.
     */
    private function handleReasonCallback(array $callback, string $code): bool
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $actor = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
        // The keyboard is on the question's own message: a tap answers THAT
        // question, and a button left on an old one answers nothing (TG-02).
        $messageId = is_int($callback['message']['message_id'] ?? null) ? $callback['message']['message_id'] : null;
        if (! $this->gate->enabled()) {
            $this->answer($callbackId, 'هذه العملية غير متاحة حالياً.');

            return true;
        }

        try {
            if ($code === ActivationFailureReason::Other->value) {
                if ($this->workflow->promptAnsweredBy($actor, $messageId) === null) {
                    $this->answer($callbackId, 'تعذر تنفيذ الإجراء أو انتهت صلاحيته.');

                    return true;
                }
                $this->answer($callbackId, '');
                $this->telegram->sendMessage($actor, 'اكتب سبب عدم التفعيل (من 1 إلى 500 حرف)، أو /الغاء.');

                return true;
            }

            if ($code === ActivationFailureReason::EmailUsed->value) {
                $this->offerTakeNext($callbackId, $actor, $messageId);

                return true;
            }

            $result = $this->workflow->submitStructuredFailureReason($actor, $code, $messageId);
            if ($result->status === 'failed' && $result->job !== null) {
                $this->answer($callbackId, '✅ تم حفظ السبب');
                if ($result->newlyProcessed) {
                    $this->notifications->failure($result->job);
                }

                return true;
            }

            $this->answer($callbackId, 'تعذر تنفيذ الإجراء أو انتهت صلاحيته.');
        } catch (Throwable $e) {
            report($e);
            $this->answer($callbackId, 'تعذرت معالجة السبب حالياً.');
        }

        return true;
    }

    /**
     * «الايميل مستخدم» does not conclude anything: it offers «خذ التالي», drawn
     * for this supplier's open prompt. Nothing changes until that is pressed,
     * and the other reasons stay available meanwhile.
     */
    private function offerTakeNext(string $callbackId, string $actor, ?int $messageId): void
    {
        $offer = $this->rollover->offer($actor, $messageId);
        if ($offer->status === 'no_prompt') {
            $this->answer($callbackId, 'تعذر تنفيذ الإجراء أو انتهت صلاحيته.');

            return;
        }
        $this->answer($callbackId, '');
        if ($offer->status === 'known_serial' && $offer->promptId !== null) {
            // The serial is this account's own: nothing may move, so there is
            // nothing to confirm — the attempt is held and the Operators told.
            $held = $this->rollover->holdKnownSerial($actor, $offer->promptId);
            $this->telegram->sendMessage($actor, $held->status === ActivationRolloverResult::HELD
                ? $this->heldText($offer->email)
                : 'تعذر تنفيذ الإجراء أو انتهت صلاحيته. أعد اختيار السبب.');

            return;
        }
        if (! $offer->available()) {
            $this->telegram->sendMessage($actor, $this->takeNextUnavailableText());

            return;
        }

        $this->telegram->sendMessage(
            $actor,
            "📧 الايميل مستخدم\n\n"
            .($offer->email === null ? '' : "الحساب: {$offer->email}\n\n")
            ."اضغط «خذ التالي» لاستبعاد هذا الحساب ومتابعة نفس الطلب بالحساب التالي.\n"
            .'أو اختر سبباً آخر من الرسالة السابقة، أو /الغاء.',
            null,
            [[['text' => '⏭️ خذ التالي', 'callback_data' => 'iatn:'.$offer->promptId]]],
        );
    }

    /**
     * «خذ التالي». The requester is told nothing — whatever happens here, their
     * request is still running.
     *
     * @param  array<string,mixed>  $callback
     */
    private function handleTakeNextCallback(array $callback, string $promptId): bool
    {
        $callbackId = (string) ($callback['id'] ?? '');
        $actor = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
        if (! $this->gate->enabled()) {
            $this->answer($callbackId, 'هذه العملية غير متاحة حالياً.');

            return true;
        }
        if (preg_match('/^[1-9]\d{0,18}$/', $promptId) !== 1) {
            $this->answer($callbackId, 'تعذر تنفيذ الإجراء أو انتهت صلاحيته.');

            return true;
        }

        try {
            $result = $this->rollover->takeNext($actor, (int) $promptId);
            if (! $result->isCommitted()) {
                $this->answer($callbackId, match ($result->status) {
                    'unauthorized' => 'ليس لديك صلاحية معالجة طلبات التفعيل.',
                    'concurrent' => 'حاول مرة أخرى بعد قليل.',
                    default => 'تعذر تنفيذ الإجراء أو انتهت صلاحيته.',
                });
                if (in_array($result->status, ['legacy_reservation', 'not_resolvable', 'serial_refused', 'inventory_invalid'], true)) {
                    $this->telegram->sendMessage($actor, $this->takeNextUnavailableText());
                }

                return true;
            }

            $this->answer($callbackId, '✅ تم');
            $this->retireTakeNextButton($callback);
            $this->telegram->sendMessage($actor, match ($result->status) {
                ActivationRolloverResult::REPLACED => "✅ تم استبعاد الحساب.\nسيصل الحساب التالي لنفس الطلب إلى مجموعة التفعيل في رسالة جديدة.",
                ActivationRolloverResult::HELD => $this->heldText(null),
                default => "✅ تم استبعاد الحساب.\nلا يوجد حساب متاح الآن، والطلب بانتظار توفر حساب. سيصل الحساب التالي إلى مجموعة التفعيل تلقائياً عند توفره.",
            });
        } catch (Throwable $e) {
            report($e);
            $this->answer($callbackId, 'تعذرت معالجة الطلب حالياً.');
        }

        return true;
    }

    /** An answer that named no open question, or a question no longer open: nothing was filed. */
    private function unboundText(string $status): string
    {
        return $status === 'stale_prompt'
            ? 'هذا السؤال لم يعد مفتوحاً، ولم يُحفظ شيء.'
            : 'لديك أكثر من سؤال مفتوح عن سبب عدم التفعيل. رُدّ (Reply) على رسالة السؤال الذي تقصده، ولم يُحفظ شيء.';
    }

    private function takeNextUnavailableText(): string
    {
        return "تعذر أخذ حساب آخر لهذا الطلب.\nاختر سبباً آخر من الرسالة السابقة، أو /الغاء.";
    }

    /**
     * The known-serial exception, told plainly: nothing to choose, nothing to
     * press. Its buttons stay usable for when the email is sorted out.
     */
    private function heldText(?string $email): string
    {
        return "⚠️ الايميل مستخدم — يحتاج معالجة داخلية\n\n"
            .($email === null ? '' : "الحساب: {$email}\n\n")
            ."هذا الجهاز مسجل مسبقاً على هذا الحساب نفسه، لذلك لا يمكن أخذ حساب آخر تلقائياً.\n"
            ."أُبلغ فريق التشغيل ليتابع الطلب داخلياً، والطلب باقٍ كما هو.\n"
            .'لا حاجة لاختيار سبب آخر أو اتخاذ أي إجراء الآن.';
    }

    /** @param array<string,mixed> $callback */
    private function retireTakeNextButton(array $callback): void
    {
        $chatId = $callback['message']['chat']['id'] ?? null;
        $messageId = $callback['message']['message_id'] ?? null;
        if ((! is_int($chatId) && ! is_string($chatId)) || ! is_int($messageId)) {
            return;
        }
        try {
            $this->telegram->editMessageReplyMarkupDetailed($chatId, $messageId);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return list<list<array{text:string,callback_data:string}>> */
    private function reasonKeyboard(): array
    {
        $rows = [];
        foreach (ActivationFailureReason::structured() as $reason) {
            $rows[] = [['text' => $reason->label(), 'callback_data' => 'iafr:'.$reason->value]];
        }
        $rows[] = [[
            'text' => ActivationFailureReason::EmailUsed->label(),
            'callback_data' => 'iafr:'.ActivationFailureReason::EmailUsed->value,
        ]];
        $rows[] = [[
            'text' => ActivationFailureReason::Other->label(),
            'callback_data' => 'iafr:'.ActivationFailureReason::Other->value,
        ]];

        return $rows;
    }

    private function actionType(string $token): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{20,64}$/', $token) !== 1) {
            return null;
        }
        $action = IntakeActivationAction::query()
            ->where('token_hash', hash('sha256', $token))->value('action');

        return $action instanceof ActivationActionType
            ? $action->value
            : (is_string($action) ? $action : null);
    }

    private function answerResult(string $callbackId, ActivationProcessResult $result): void
    {
        $text = match ($result->status) {
            'unauthorized' => 'ليس لديك صلاحية معالجة طلبات التفعيل.',
            'already_processed' => 'تمت معالجة الطلب مسبقاً.',
            'dispatch_incomplete' => 'لم يكتمل إرسال طلب التفعيل إلى الجهات المطلوبة.',
            'failure_prompt_active', 'prompt_exists' => 'بانتظار سبب عدم التفعيل.',
            'failure_prompt_open' => 'لديك سؤال مفتوح عن سبب عدم تفعيل جهاز آخر. أجب عنه في الرسالة الخاصة أو أرسل /الغاء، ثم أعد المحاولة.',
            'handoff_note_open' => 'أكمل ملاحظة الإحالة المفتوحة في الرسالة الخاصة أولاً، أو أرسل /الغاء.',
            'handoff_reason_open' => 'أكمل سبب الإحالة للمورد المفتوح في الرسالة الخاصة أولاً، أو أرسل /إلغاء.',
            'supplier_task_note_open' => 'أكمل سبب الرد على طلب المورد المفتوح في الرسالة الخاصة أولاً، أو أرسل /الغاء.',
            'supplier_task_flow_open' => 'أكمل طلب المورد المفتوح في الرسالة الخاصة أولاً، أو أرسل /إلغاء.',
            default => 'تعذر تنفيذ الإجراء أو انتهت صلاحيته.',
        };
        $this->answer($callbackId, $text);
    }

    private function answer(string $callbackId, string $text): void
    {
        if ($callbackId !== '') {
            $this->telegram->answerCallbackQuery($callbackId, $text);
        }
    }
}
