<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Conversion;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\OperatorCardKeyboard;

/**
 * Operator conversion UI. Every callback rechecks authority and revision.
 * Dynamic Plan Change offers published commercial IDs and timing; an expiring
 * conversation binds the menu nonce/index and then an immutable preview token.
 * Saving the reason revalidates current identity, target, price and timing in
 * RequestConversionService. Legacy previews retain their derived package pair.
 * No callback writes the conversion directly. Every conversion goes back to the
 * Classification Supervisor; the requester is not notified of internal routing.
 */
final readonly class OperatorConversionFlow
{
    public const COMMAND = 'operator_conversion';

    public const STEP_REASON = 'await_conversion_reason';

    public function __construct(
        private RequestConversionService $conversions,
        private RequestConversionCopy $copy,
        private ConversationService $conversationState,
        private IntakeTelegramClient $telegram,
        private IntakeMessageCatalog $messages,
        private OperatorCardKeyboard $keyboards,
        private IntakeAuthorizationService $authorization,
        private PlanChangeIntentResolver $planChanges,
    ) {}

    public function handles(string $data): bool
    {
        return str_starts_with($data, 'cv:') || str_starts_with($data, 'cvt:')
            || str_starts_with($data, 'cvp:') || str_starts_with($data, 'cvd:') || str_starts_with($data, 'cvx:');
    }

    public function handleCallback(IntakeOperator $operator, string $chatId, string $callbackId, string $data, ?int $messageId): void
    {
        $parts = explode(':', $data);
        $action = $parts[0];
        $submission = IntakeSubmission::find((int) ($parts[1] ?? 0));
        $revision = (int) ($parts[2] ?? -1);

        // Authority first, for EVERY action including «رجوع»: the id in a
        // callback is whatever the sender chose, and redrawing a card renders
        // that request into the caller's chat.
        if ($submission === null || ! $this->authorization->operatorMayWork($operator, $submission)) {
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused('forbidden'));

            return;
        }

        if ($action === 'cvx') {
            // Back to the ordinary card. Harmless whatever the state: the
            // keyboard drawn is the one the request's CURRENT state allows.
            $this->redrawCard($operator, $chatId, $messageId, $submission);
            $this->telegram->answerCallbackQuery($callbackId);

            return;
        }

        $refusal = $this->conversions->refusalFor($operator, $submission, $revision);
        if ($refusal !== null) {
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused($refusal));
            if ($refusal === 'stale') {
                $this->redrawCard($operator, $chatId, $messageId, $submission);
            }

            return;
        }

        if ($action === 'cv') {
            if ($messageId !== null) {
                $this->telegram->editMessageText(
                    $chatId,
                    $messageId,
                    $this->messages->operatorCard($submission),
                    $this->keyboards->targets($submission),
                );
            }
            $this->telegram->answerCallbackQuery($callbackId);

            return;
        }

        if (config('accounts.dynamic_plans_enabled') && in_array($action, ['cvd', 'cvp'], true)) {
            $this->commercialChoice($chatId, $callbackId, $messageId, $submission, $revision, $action, (string) ($parts[3] ?? ''));

            return;
        }

        if ($action === 'cvp') {
            $this->continuePlanChange($operator, $chatId, $callbackId, $messageId, $submission, $revision, (string) ($parts[3] ?? ''));

            return;
        }

        $target = RequestConversionService::TARGETS[$parts[3] ?? ''] ?? null;
        if ($target === null || ! in_array($target, $this->conversions->targetsFor($submission), true)) {
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused('invalid_target'));

            return;
        }

        if ($target === 'plan_change') {
            $this->previewPlanChange($chatId, $callbackId, $messageId, $submission);

            return;
        }

        $this->askForReason($chatId, $callbackId, $messageId, $submission, $revision, $target, null);
    }

    /**
     * «📦 تحويل الطلب إلى تغيير باقة»: what the request would become, drawn
     * on the card itself with «متابعة» and «رجوع». Reads only.
     */
    private function previewPlanChange(string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission): void
    {
        if (config('accounts.dynamic_plans_enabled')) {
            $account = StarlinkAccount::query()->where('account_number', $submission->identifier_value)->first();
            // A conversion is the MANUAL flow: the current plan is LEVANT's own
            // record (`commercialStatePlan`), exactly what the choice below and
            // the conversion under the lock re-derive through `resolve()`. It
            // read the last sync's provider identity until 2026-11-12, and that
            // goes through the legacy product map, which cannot name a Priority
            // plan or a Roam id outside the five it holds: once a sync had read
            // such a line, its known plan was refused as unknown, a plan LEVANT
            // does not hold was offered from Starlink's read, and a read that
            // disagreed with LEVANT offered a list the next step refused.
            $current = $account === null ? null : $this->planChanges->commercialStatePlan($account);
            if ($current === null) {
                $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused('package_unknown'));

                return;
            }
            $options = [];
            $keyboard = [];
            $menuToken = bin2hex(random_bytes(4));
            // Conversion offers fixed targets only, and leaving a data-block
            // plan is not a built transition whatever its flag (DECISIONS;
            // `PlanChangeIntentResolver::resolve()` refuses it), so such a line
            // is offered none here rather than a list that dead-ends after a choice.
            if (! $current->hasDataBlocks()) {
                foreach (app(CommercialCatalogQuery::class)->customerOffersAnyRegion('plan_change', 'USD', (string) $account->account_number) as $offer) {
                    if ($offer['plan']['id'] === $current->id) {
                        continue;
                    }
                    foreach ($offer['timing_options'] as $timing) {
                        $index = count($options);
                        $options[] = ['current_plan_id' => $current->id, 'target_plan_id' => $offer['plan']['id'], 'price_id' => $offer['price']['id'], 'timing' => $timing];
                        $label = $timing === 'immediate' ? 'فوري' : 'الدورة القادمة';
                        $amount = number_format($offer['price']['sell_price_minor'] / (10 ** $offer['price']['minor_unit_exponent']), $offer['price']['minor_unit_exponent']);
                        $keyboard[] = [['text' => "{$offer['plan']['name_ar']} — {$amount} USD — {$label}", 'callback_data' => "cvd:{$submission->id}:{$submission->command_revision}:{$menuToken}.{$index}"]];
                    }
                }
            }
            if ($options === []) {
                // The plan is known; there is simply nothing to change it to.
                $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused('no_plan_change_target'));

                return;
            }
            $this->conversationState->startWith($chatId, self::COMMAND, 'choose_commercial_plan', ['submission_id' => $submission->id, 'revision' => (int) $submission->command_revision, 'options' => $options, 'menu_token' => $menuToken]);
            $keyboard[] = [['text' => '↩️ رجوع', 'callback_data' => "cvx:{$submission->id}:{$submission->command_revision}"]];
            $this->renderPreview($chatId, $messageId, "الباقة الحالية: {$current->name_ar}\nاختر الباقة المطلوبة وتوقيت التغيير:", $keyboard);
            $this->telegram->answerCallbackQuery($callbackId);

            return;
        }
        $intent = $this->planChanges->forSubmission($submission);
        if ($intent === null) {
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused('package_unknown'));

            return;
        }

        $text = $this->copy->planChangePreview($submission, $intent, $this->planChanges->lastSyncedAtForSubmission($submission));
        $keyboard = $this->keyboards->planChangePreview($submission, $intent);
        $edited = $messageId !== null && $this->telegram->editMessageText($chatId, $messageId, $text, $keyboard)->ok;
        if (! $edited) {
            $this->telegram->sendMessage($chatId, $text, inlineKeyboard: $keyboard);
        }
        $this->telegram->answerCallbackQuery($callbackId);
    }

    private function commercialChoice(string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission, int $revision, string $action, string $choice): void
    {
        $conversation = $this->conversationState->current($chatId);
        $data = $conversation?->collected ?? [];
        if (! in_array('plan_change', $this->conversions->targetsFor($submission), true)
            || $conversation?->command !== self::COMMAND || (int) ($data['submission_id'] ?? 0) !== $submission->id
            || ($data['revision'] ?? null) !== $revision) {
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused('intent_changed'));

            return;
        }
        if ($action === 'cvp') {
            if ($conversation->step !== 'commercial_preview' || ! hash_equals((string) ($data['token'] ?? ''), $choice) || $choice === '') {
                $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused('intent_changed'));

                return;
            }
            $this->askForReason($chatId, $callbackId, $messageId, $submission, $revision, 'plan_change', null, $data['commercial_preview']);

            return;
        }
        [$menuToken, $index] = array_pad(explode('.', $choice, 2), 2, '');
        $option = ctype_digit($index) && $conversation->step === 'choose_commercial_plan' && hash_equals((string) ($data['menu_token'] ?? ''), $menuToken)
            ? ($data['options'][(int) $index] ?? null) : null;
        $account = StarlinkAccount::query()->where('account_number', $submission->identifier_value)->first();
        $intent = $account !== null && $option !== null ? $this->planChanges->resolve($account, (int) $option['target_plan_id']) : null;
        $selection = $option === null ? null : app(CustomerPlanSelection::class)->snapshot((int) $option['target_plan_id'], (int) $option['price_id'], 'plan_change', 'USD', (string) $submission->identifier_value, $option['timing']);
        if ($intent === null || $intent->currentPlanId !== $option['current_plan_id'] || $selection === null) {
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused('intent_changed'));

            return;
        }
        $token = bin2hex(random_bytes(8));
        $this->conversationState->startWith($chatId, self::COMMAND, 'commercial_preview', ['submission_id' => $submission->id, 'revision' => $revision, 'token' => $token, 'commercial_preview' => ['intent' => $intent->payload(), 'selection' => $selection]]);
        $amount = number_format($selection['sell_price_minor'] / (10 ** $selection['minor_unit_exponent']), $selection['minor_unit_exponent']);
        $timing = $selection['plan_change_timing'] === 'immediate' ? 'فوري' : 'الدورة القادمة';
        $this->renderPreview($chatId, $messageId, $this->copy->planChangePreview($submission, $intent, $this->planChanges->lastSyncedAtForSubmission($submission))."\nالسعر: {$amount} USD\nالتوقيت: {$timing}", [
            [['text' => '✅ متابعة التحويل', 'callback_data' => "cvp:{$submission->id}:{$revision}:{$token}"]],
            [['text' => '↩️ رجوع', 'callback_data' => "cvx:{$submission->id}:{$revision}"]],
        ]);
        $this->telegram->answerCallbackQuery($callbackId);
    }

    private function renderPreview(string $chatId, ?int $messageId, string $text, array $keyboard): void
    {
        if ($messageId === null || ! $this->telegram->editMessageText($chatId, $messageId, $text, $keyboard)->ok) {
            $this->telegram->sendMessage($chatId, $text, inlineKeyboard: $keyboard);
        }
    }

    /**
     * «✅ متابعة التحويل» — still the change the preview showed? Then the
     * reason, with that target package carried to the conversion.
     */
    private function continuePlanChange(IntakeOperator $operator, string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission, int $revision, string $shownTarget): void
    {
        if (! in_array('plan_change', $this->conversions->targetsFor($submission), true)) {
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused('invalid_target'));

            return;
        }

        $intent = $this->planChanges->forSubmission($submission);
        if ($intent === null || $intent->targetPackage !== $shownTarget) {
            // The preview no longer describes the request: say so and hand the
            // card back with its ordinary buttons, so it is opened afresh.
            $this->telegram->answerCallbackQuery($callbackId, $this->copy->refused($intent === null ? 'package_unknown' : 'intent_changed'));
            $this->redrawCard($operator, $chatId, $messageId, $submission);

            return;
        }

        $this->askForReason($chatId, $callbackId, $messageId, $submission, $revision, 'plan_change', $intent->targetPackage);
    }

    private function askForReason(string $chatId, string $callbackId, ?int $messageId, IntakeSubmission $submission, int $revision, string $target, ?string $expectedTargetPackage, ?array $commercialPreview = null): void
    {
        $this->conversationState->startWith($chatId, self::COMMAND, self::STEP_REASON, [
            'submission_id' => $submission->id,
            'revision' => $revision,
            'target' => $target,
            'expected_target_package' => $expectedTargetPackage,
            'origin_message_id' => $messageId,
            ...($commercialPreview === null ? [] : ['commercial_preview' => $commercialPreview]),
        ]);
        $this->telegram->sendMessage($chatId, $this->copy->reasonPrompt($submission, $target));
        $this->telegram->answerCallbackQuery($callbackId);
    }

    /** The reason arrived: convert, then tell whoever needs to know. */
    public function captureReason(IntakeOperator $operator, string $chatId, IntakeConversation $conversation, string $text): void
    {
        if ($conversation->step !== self::STEP_REASON) {
            return;
        }
        $collected = $conversation->collected;
        $result = $this->conversions->convert(
            $operator,
            (int) ($collected['submission_id'] ?? 0),
            (int) ($collected['revision'] ?? -1),
            (string) ($collected['target'] ?? ''),
            $text,
            isset($collected['expected_target_package']) ? (string) $collected['expected_target_package'] : null,
            $collected['commercial_preview'] ?? null,
        );

        if (! $result->ok()) {
            // A reason too short or too long can simply be typed again; every
            // other refusal ends the conversation — the request moved on.
            if ($result->refusal !== 'invalid_reason') {
                $this->conversationState->complete($chatId);
            }
            $this->telegram->sendMessage($chatId, $this->copy->refused((string) $result->refusal));

            return;
        }

        $this->conversationState->complete($chatId);
        $submission = $result->submission;
        $summary = $this->copy->converted($submission, $result->conversion);

        $originMessageId = $collected['origin_message_id'] ?? null;
        $edited = $originMessageId !== null
            ? $this->telegram->editMessageText($chatId, (int) $originMessageId, $summary, null)->ok
            : false;
        if (! $edited) {
            $this->telegram->sendMessage($chatId, $summary);
        }

        /*
         * Resolved here rather than injected: IntakeApprovalService depends
         * on OperatorBotService (its approval path notifies the Operator),
         * which depends on this flow — a constructor cycle the container
         * cannot build. Asked after commit, so a Supervisor is never shown
         * a conversion that rolled back.
         */
        app(IntakeApprovalService::class)->requestApproval($submission);
    }

    private function redrawCard(IntakeOperator $operator, string $chatId, ?int $messageId, IntakeSubmission $submission): void
    {
        if ($messageId === null) {
            return;
        }
        $fresh = $submission->fresh() ?? $submission;
        $this->telegram->editMessageText($chatId, $messageId, $this->messages->operatorCard($fresh), $this->keyboards->for($fresh, $operator));
    }
}
