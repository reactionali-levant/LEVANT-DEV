<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountIdentifierResolver;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\ActivationDataEntry\ActivationDataEntryTelegramHandler;
use App\Modules\Accounts\Services\Telegram\EntityTelegramNamePolicy;
use App\Modules\Accounts\Services\Telegram\TelegramEntityContext;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Data\NewActivationData;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Approval\ApprovalCallback;
use App\Modules\StarlinkIntake\Services\Commands\CommandHandler;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\FaultCommand;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\Commands\StepResult;
use App\Modules\StarlinkIntake\Services\Commands\StoppedDeviceReactivationCommand;
use App\Modules\StarlinkIntake\Services\EntityBound\ClassificationChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\CommercialPlanChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\DeviceIdentifierStep;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundIntakeGate;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorIdentity;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\EntityBound\TrustedOwnRequestPolicy;
use App\Modules\StarlinkIntake\Services\ReactivationPayment\ReactivationPaymentTelegramHandler;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\OperatorSupplierHandoffFlow;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffTelegramHandler;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskOperatorFlow;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskTelegramHandler;
use App\Modules\StarlinkIntake\Services\Telegram\CustomerCallback;
use App\Modules\StarlinkIntake\Services\Telegram\DataEntryTelegramDestination;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeLookupPrompt;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeRelayPolicy;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Modules\StarlinkIntake\Services\Telegram\RelayBotService;
use App\Modules\StarlinkIntake\Services\Telegram\RequestNoticeRelay;
use App\Modules\StarlinkIntake\Services\Telegram\TelegramWizardPresenter;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Orchestrates a single Telegram update for the intake bot: authorize the
 * sender, rate-limit, then route to help / cancel / command-start / answer,
 * and on completion persist + forward/approval + confirm.
 *
 * DM-in → topic-out: the wizard runs in the sender's private chat; finished
 * submissions are posted to the supergroup topic for the command.
 */
final class IntakeBotService
{
    private const HELP_TRIGGERS = ['مساعدة', '/help', '/start', 'help', 'start', 'ابدأ', 'مرحبا', 'السلام عليكم', 'menu', 'القائمة'];

    private const CANCEL_TRIGGERS = ['/الغاء', '/إلغاء', '/cancel'];

    private const INQUIRY_PREFIXES = ['/استعلام', '/status'];

    /**
     * The typed door onto the device inquiry.
     *
     * Exact match rather than a prefix, because the device identifier is asked
     * for in the next message (`IntakeLookupPrompt`), not carried like
     * `/استعلام <ref>`. Registered in the slash menu by `intake:set-commands`;
     * both doors call `startDeviceInquiry()`.
     */
    private const DEVICE_INQUIRY_TRIGGERS = ['/device'];

    /**
     * The whole list, as opposed to one device.
     *
     * Two spellings because the Arabic word is what a requester reaches for and
     * the ASCII one is what Telegram can register as a slash command — command
     * NAMES must be ASCII, so `/أجهزتي` is typed text this matches and
     * `/devices` is the menu entry `intake:set-commands` registers.
     */
    private const DEVICE_LIST_TRIGGERS = ['/devices', '/أجهزتي', 'أجهزتي'];

    private const APPROVAL_REJECTION_COMMAND = 'approval_rejection';

    private const SKIP_REJECTION_REASON = ['/تخطي', 'تخطي', '/skip'];

    /**
     * The optional note, asked once between the last required answer and review.
     *
     * Its own step rather than a flag on `review`, because "has not been asked
     * yet" and "was asked and deliberately left empty" are different states that
     * an empty note cannot tell apart — and the difference decides whether the
     * review screen is the next thing the requester sees or the same question
     * again.
     */
    private const STEP_NOTE = 'awaiting_optional_note';

    private const STEP_EDIT_NOTE = 'edit_note';

    /** Resolve the note as intentionally omitted. */
    private const CALLBACK_SKIP_NOTE = 'nt:skip';

    public function __construct(
        private readonly Config $config,
        private readonly ConversationService $conversations,
        private readonly CommandRegistry $registry,
        private readonly SenderDeviceListService $deviceList,
        private readonly EntityTelegramNamePolicy $entityNames,
        private readonly IntakeValidator $validator,
        private readonly IntakeMessageCatalog $messages,
        private readonly IntakeTelegramClient $telegram,
        private readonly ReferenceGenerator $references,
        private readonly OperatorBotService $operators,
        private readonly RelayBotService $relay,
        private readonly IntakeRoutingService $routing,
        private readonly IntakeSubmissionForwardingService $forwarder,
        private readonly IntakeApprovalService $approval,
        private readonly BotAdminService $botAdmins,
        private readonly ActivationWorkflowGate $workflowGate,
        private readonly ActivationTelegramHandler $activationTelegram,
        private readonly SupplierHandoffTelegramHandler $handoffTelegram,
        private readonly SupplierTaskTelegramHandler $supplierTaskTelegram,
        private readonly ReactivationPaymentTelegramHandler $reactivationPaymentTelegram,
        private readonly ActivationDataEntryTelegramHandler $dataEntryTelegram,
        private readonly DataEntryTelegramDestination $dataEntryDestination,
        private readonly RequestInitiatorResolver $senderIdentities,
        private readonly SenderRequestSubmissionService $senderRequests,
        private readonly EntityBoundIntakeGate $entityBound,
        private readonly TelegramWizardPresenter $presenter,
        private readonly IntakeLookupPrompt $lookups,
        private readonly DeviceIdentifierStep $deviceIdentifierStep,
        private readonly AccountScopeResolver $accountScope,
        private readonly AccountIdentifierResolver $accountIdentifiers,
        private readonly TrustedOwnRequestPolicy $ownRequests,
        private readonly IntakeRelayPolicy $relayPolicy,
        private readonly RequestNoticeRelay $noticeRelay,
    ) {}

    /**
     * The wizard message of a conversation this update has just ended.
     *
     * Ending the conversation is what proves the request was written, so it
     * happens before the confirmation is sent — and by then there is no row left
     * to read the message id from. It has to outlive the conversation by exactly
     * one message, or a finished request keeps its Confirm button on screen
     * underneath a fresh success message. Consumed by the next customer message
     * and cleared, so it can never be applied to a later one.
     */
    private ?int $closedWizardMessageId = null;

    /**
     * Whether this update belongs to a request draft held out of its support
     * relay. Reset for every Telegram update.
     */
    private bool $relayHeld = false;

    /** @param array<string,mixed> $update */
    public function handle(array $update): void
    {
        $this->relayHeld = false;

        // Inline-button taps arrive as callback queries (customer menu/review + operator actions).
        if (isset($update['callback_query']) && is_array($update['callback_query'])) {
            $callback = $update['callback_query'];
            $fromId = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
            $data = (string) ($callback['data'] ?? '');
            // Same per-chat throttle as messages — callback paths can mutate state.
            if ($fromId === '' || $this->tooMany($fromId)) {
                if ((str_starts_with($data, 'ia:') || str_starts_with($data, 'sh:') || str_starts_with($data, 'sk:') || str_starts_with($data, 'rpf:')) && isset($callback['id'])) {
                    $this->telegram->answerCallbackQuery((string) $callback['id'], 'حاول مرة أخرى بعد قليل.');
                }

                return;
            }
            RateLimiter::hit($this->rateKey($fromId), 60);

            if ($this->activationTelegram->handleCallback($callback)) {
                return;
            }
            // «إحالة للمورد»: the supplier's answer on a handoff card.
            if ($this->handoffTelegram->handleCallback($callback)) {
                return;
            }
            // «مطلوب دفع بعد إعادة تفعيل»: the supplier's «تم الدفع».
            if ($this->reactivationPaymentTelegram->handleCallback($callback)) {
                return;
            }
            // «طلبات المورد»: the supplier's answer on a supplier task card.
            if ($this->supplierTaskTelegram->handleCallback($callback)) {
                return;
            }
            if (str_starts_with($data, 'apkg:')) {
                $this->handleApprovalPackageCallback($callback);

                return;
            }

            if (str_starts_with($data, 'ap:')) {
                $this->handleApprovalCallback($callback);

                return;
            }

            // Routed on the payload, not on the raw value: a customer button
            // carries a revision suffix and the families are declared without one.
            if ($this->isCustomerCallback(CustomerCallback::parse($data)[0])) {
                // The update id travels with the callback so a failure on the
                // confirm path can be tied to the exact Telegram delivery in the
                // logs — including a redelivery of one that already failed.
                $this->handleCustomerCallback(
                    $callback,
                    isset($update['update_id']) && is_scalar($update['update_id']) ? (string) $update['update_id'] : null,
                );

                return;
            }

            $this->operators->handleCallback($callback);

            return;
        }

        $message = $update['message'] ?? null;
        if (! is_array($message) || ! isset($message['chat']['id'])) {
            return;
        }

        /*
         * The data-entry destination, checked before the private-chat guard below.
         *
         * The request wizard only runs in DMs, and that stays true — this is
         * not the wizard. A message in the saved Data Entry topic or explicit
         * legacy room carrying block markers goes to the data-entry handler;
         * every other message at that destination falls through the guard and is
         * ignored exactly as it was before. `/start` in there starts nothing.
         *
         * The actor is `from.id`, never the chat. A group's id is shared by
         * everybody in it, so authorising on it would hand one member's
         * permission to the whole room — and rooms are things people get added
         * to. The chat id is used only to address the reply.
         *
         * The thread is mirrored, not invented: back to the topic it came from,
         * or to General when it came from General.
         */
        if ($this->handledAsDataEntryGroupMessage($message)) {
            return;
        }

        // The wizard only runs in private chats (DMs).
        if (($message['chat']['type'] ?? 'private') !== 'private') {
            return;
        }

        $chatId = (string) $message['chat']['id'];
        $text = isset($message['text']) ? trim((string) $message['text']) : '';
        $username = isset($message['from']['username']) ? (string) $message['from']['username'] : null;

        $botAdmin = IntakeBotAdmin::where('telegram_id', $chatId)->where('is_active', true)->first();
        // Each identity answers to this chat only while its person still
        // holds it (`answeringTo()`; an Operator by the same rule below).
        $sender = IntakeSender::query()->answeringTo($chatId)->first();
        $supervisor = IntakePartySupervisor::with('party')->answeringTo($chatId)->first();
        $operator = IntakeOperator::with('user')
            ->where('telegram_id', $chatId)
            ->where('is_active', true)
            ->whereHas('user', fn ($q) => $q->whereNull('disabled_at')->where('telegram_chat_id', $chatId))
            ->first();

        $this->logPrivateMessageReceived($message, $chatId, $text, $botAdmin !== null, $sender !== null, $supervisor !== null, $operator !== null);

        // A reply names the question it answers (TG-02).
        $replyTo = is_int($message['reply_to_message']['message_id'] ?? null) ? $message['reply_to_message']['message_id'] : null;
        if (array_key_exists('text', $message) && $this->activationTelegram->handlePrivateMessage($chatId, $text, $replyTo)) {
            return;
        }

        // A supplier's «❌» note on a handoff, after the activation reason.
        // Neither opens while the other is open for the same chat
        // (`SupplierHandoffService::requestNote`, `ActivationWorkflowService::
        // startFailure`), so a private line answers exactly one question.
        if (array_key_exists('text', $message) && $this->handoffTelegram->handlePrivateMessage($chatId, $text)) {
            return;
        }
        // A supplier's «❌» reason on a supplier task. It opens only while
        // neither of the two above is open for this chat, and they refuse to
        // open while it is (`SupplierTaskService::openQuestionIn`).
        if (array_key_exists('text', $message) && $this->supplierTaskTelegram->handlePrivateMessage($chatId, $text)) {
            return;
        }

        /*
         * The provider block that completes an activated account's details.
         *
         * Before the participant lookup on purpose. The person doing this job is
         * a platform employee, not a sender or a supervisor, so they have no
         * `IntakeSender` row and would otherwise be answered "unauthorised" by
         * the customer path below. It claims only text carrying the block
         * markers, so nothing else in the bot changes.
         *
         * The chat id is a lookup key here and nowhere an authority: the handler
         * resolves it to a platform user and the service re-checks the
         * permission on a freshly read row.
         */
        if (array_key_exists('text', $message) && $this->dataEntryTelegram->handlePrivateMessage($chatId, $text)) {
            return;
        }

        if ($text === '') {
            $this->relayHeld = $this->relayPolicy->forUpdate($chatId, false, true)->update;

            /*
             * A photo or a voice note where a note was asked for.
             *
             * Says so instead of doing nothing, because the step stays open and
             * silence reads as the bot having taken it. Throttled with the same
             * counter as everything else — a burst of forwarded media must not
             * become a burst of replies.
             */
            if ($this->isNoteStep((string) ($this->conversations->current($chatId)?->step ?? '')) && ! $this->tooMany($chatId)) {
                RateLimiter::hit($this->rateKey($chatId), 60);
                $this->sendCustomerMessage($chatId, $this->messages->noteExpectsText(), $this->noteKeyboard());
            }

            if ($sender !== null || $supervisor !== null) {
                if (! $this->relayHeld) {
                    $this->relay->handlePrivateMessage($message);
                }

                return;
            }

            if ($botAdmin === null && $supervisor === null && $operator === null) {
                $this->botAdmins->notifyUnauthorized($message);
            }

            return;
        }

        if ($this->botAdmins->handle($chatId, $text, $message) || $this->botAdmins->startCommandIfAllowed($chatId, $text)) {
            return;
        }

        if ($this->handleSupervisorConversation($chatId, $text)) {
            return;
        }
        $participant = $sender !== null
            ? IntakeParticipant::fromSender($sender)
            : ($supervisor !== null
                ? IntakeParticipant::fromSupervisor($supervisor)
                : ($operator !== null ? IntakeParticipant::fromOperator($operator) : null));

        // Operators (internal staff) are a separate population. If the same
        // Telegram user is also an authorised participant, recognised customer
        // commands and active customer conversations remain customer flows.
        if ($operator !== null && ! ($participant !== null && $this->shouldHandleAsParticipant($chatId, $text))) {
            if ($this->tooMany($chatId)) {
                $this->telegram->sendMessage($chatId, $this->messages->rateLimited(RateLimiter::availableIn($this->rateKey($chatId))));

                return;
            }
            RateLimiter::hit($this->rateKey($chatId), 60);
            $this->operators->handleMessage($operator, $chatId, $text);

            return;
        }

        if ($participant === null) {
            if ($this->botAdmins->isActiveBotAdmin($chatId)) {
                $this->telegram->sendMessage($chatId, $this->botAdmins->botAdminOnlyMessage());

                return;
            }

            $this->botAdmins->notifyUnauthorized($message);

            // Unauthorized senders get NO structured-bot reply and are not
            // mirrored into relay conversations.
            return;
        }

        /*
         * Decide relay privacy before this update acts. Request commands may
         * replace an old draft; read-only lookups keep it and remain relayable.
         */
        $commandKey = $this->registry->resolve($text);
        $opensRequest = $commandKey !== null && $this->registry->handlerFor($commandKey) !== null;
        $relayHold = $this->relayPolicy->forUpdate(
            $chatId,
            $opensRequest,
            ! $opensRequest && ! $this->readsOnly($chatId, $text),
        );
        $this->relayHeld = $relayHold->update;

        // Support relay is for an active Sender OR Classification Supervisor.
        // Preserve the held-draft privacy gate for either identity.
        if (($sender !== null || $supervisor !== null) && ! $this->relayHeld) {
            $this->relay->handlePrivateMessage($message);
        }

        if ($this->tooMany($chatId)) {
            $this->sendCustomerMessage($chatId, $this->messages->rateLimited(RateLimiter::availableIn($this->rateKey($chatId))));

            return;
        }
        RateLimiter::hit($this->rateKey($chatId), 60);

        $lower = mb_strtolower($text);
        if (in_array($lower, self::HELP_TRIGGERS, true)) {
            $this->sendAside($chatId, $this->messages->help(), $this->mainMenuKeyboard());

            return;
        }
        if (in_array($lower, self::CANCEL_TRIGGERS, true)) {
            /*
             * A lookup's question is the newest thing asked, so «/الغاء»
             * cancels that — its own prompt and its not-found both offer it.
             * Cancelling the request draft underneath instead would make
             * reading destroy a draft after all. A second «/الغاء» reaches it.
             */
            if ($this->lookups->take($chatId) !== null) {
                $this->sendAside($chatId, $this->messages->lookupCancelled(
                    $this->isRequestDraft($this->conversations->current($chatId)),
                ));

                return;
            }
            $this->closeConversation($chatId, cancelled: true);
            $this->sendCustomerMessage($chatId, $this->messages->cancelled());

            return;
        }

        // Device inquiry: /device, the typed equivalent of the menu button.
        // Above the wizard tier for the same reason every other command word
        // is — typing the command equals tapping its button, mid-wizard too.
        // It reads, so a request draft open underneath is kept.
        if (in_array($lower, self::DEVICE_INQUIRY_TRIGGERS, true)) {
            $this->startDeviceInquiry($chatId);

            return;
        }

        // The whole list. Above the wizard tier like every other command word:
        // typing it equals tapping its button, mid-wizard too.
        if (in_array($lower, self::DEVICE_LIST_TRIGGERS, true)) {
            $this->sendDeviceList($chatId, 0);

            return;
        }

        // Status inquiry: /استعلام <reference> (alias /status). Single-shot,
        // scoped to the sender's own submissions — never another's request.
        foreach (self::INQUIRY_PREFIXES as $prefix) {
            if (str_starts_with($text, $prefix)) {
                $this->handleInquiry($participant, mb_substr($text, mb_strlen($prefix)));

                return;
            }
        }

        // Start a command? Checked before the wizard on purpose — typing a
        // keyword equals tapping its menu button, and that equivalence is the
        // documented behaviour even mid-wizard. No keyword is
        // reference-shaped, so this order costs the detector nothing.
        if ($commandKey !== null) {
            $handler = $this->registry->handlerFor($commandKey);
            if ($handler !== null) {
                $this->beginCommand($chatId, $commandKey, $handler, $relayHold->newDraft);

                return;
            }
        }

        /*
         * A lookup's question, asked over whatever else is open.
         *
         * Above the conversation on purpose: it was asked after the draft's
         * question, so this message is its answer. The draft is not touched —
         * its next message goes on from the step it was on.
         */
        $lookup = $this->lookups->take($chatId);
        if ($lookup !== null) {
            $this->answerLookup($chatId, $participant, $lookup, $text);

            return;
        }

        /*
         * An active conversation owns the next message.
         *
         * Above the bare-reference detector deliberately: a one-word note, a
         * single-token Latin holder name or a mistyped identifier can be
         * reference-shaped, and hijacking it into a status inquiry answers a
         * question nobody asked while the wizard's own question stays open.
         * The immediate-after-submit reference paste cannot be swallowed here,
         * because the submit deletes the conversation row before confirming —
         * RoutingPrecedenceTest pins both directions.
         */
        if ($this->conversations->current($chatId) !== null) {
            $this->answerConversation(
                $chatId,
                $participant,
                $text,
                $username,
                isset($update['update_id']) && is_scalar($update['update_id']) ? (string) $update['update_id'] : null,
            );

            return;
        }

        /*
         * A bare reference — and not a dead end on a miss. An 8-character
         * mini account number (`M2345678`) sits inside the reference grammar,
         * so a miss falls through to the identifier tier instead of answering
         * "no such request" about a device number. The explicit
         * `/استعلام <ref>` form above keeps its terminal behaviour: typed
         * intent gets a reference-only answer.
         */
        if ($this->looksLikeReference($text)) {
            $submission = $this->findScopedSubmission($participant, $text);
            if ($submission !== null) {
                $this->sendCustomerMessage($chatId, $this->messages->statusInquiry($submission), about: $submission);

                return;
            }
        }

        // A bare device identifier, read-scoped: the card can never show more
        // than the web list would show this same user.
        $account = $this->resolveDeviceForRead($chatId, $text);
        if ($account !== null) {
            $this->sendCustomerMessage(
                $chatId,
                $this->messages->deviceCard($account, $this->openRequestsFor($participant, $account)),
                // The smallest useful next action; the card IS the inquiry.
                [[['text' => '🛠 بلاغ عطل', 'callback_data' => 'menu:fault']]],
            );

            return;
        }

        // Both lookups ran and missed. A token shaped like a reference or a
        // structured identifier gets the combined not-found; anything else
        // keeps the teaching menu.
        $this->sendCustomerMessage($chatId, $this->looksLikeReference($text) || $this->looksLikeIdentifierShape($text)
            ? $this->messages->inquiryNothingFound()
            : $this->messages->unknown());
    }

    /**
     * The read-scoped device lookup behind the inquiry surfaces.
     *
     * Scope comes from `AccountScopeResolver` — the platform's single VIEW
     * authority (web list, export, lookup bot) — applied BEFORE matching, so
     * a foreign device neither resolves nor manufactures ambiguity, and a
     * chat with no linked platform user or no view scope simply finds
     * nothing. Deliberately not the submission authority: reading is the
     * web-list question, and the answer must never be wider than that page.
     */
    private function resolveDeviceForRead(string $chatId, string $text): ?StarlinkAccount
    {
        $identity = $this->senderIdentities->fromTelegramChat($chatId)['identity'];
        if ($identity === null) {
            return null;
        }

        $resolution = $this->accountIdentifiers->resolve(
            $this->accountScope->apply(StarlinkAccount::query(), $identity->user),
            $text,
        );

        Log::info('intake.telegram.device_inquiry', [
            'actor_type' => $identity->initiatorType,
            'user_id' => $identity->user->getKey(),
            'outcome' => $resolution->outcome,
            'matched_by' => $resolution->matchedBy,
        ]);

        return $resolution->isMatched() ? $resolution->account : null;
    }

    /**
     * The open work on this device that THIS participant may see — their own
     * filings, or their classification's for a supervisor. The same window
     * the duplicate guard shows at filing time.
     *
     * @return Collection<int,IntakeSubmission>
     */
    private function openRequestsFor(IntakeParticipant $participant, StarlinkAccount $account)
    {
        return IntakeSubmission::query()
            ->where('identifier_value', (string) $account->account_number)
            ->when($participant->type === 'party_supervisor', fn ($q) => $q->where('classification_id', $participant->classificationId))
            ->when($participant->type !== 'party_supervisor', fn ($q) => $q->where('sender_telegram_id', $participant->telegramId))
            ->whereNotIn('status', [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE])
            ->orderByDesc('id')
            ->limit(3)
            ->get();
    }

    /**
     * Is this token shaped like a STRUCTURED identifier — account number,
     * serial family, UT? Decides only which not-found copy a miss gets:
     * KIT/ACC are free-form, so an arbitrary token that resolved nothing
     * keeps the generic teaching reply rather than a device-flavoured one.
     */
    private function looksLikeIdentifierShape(string $text): bool
    {
        $token = strtoupper(trim($text));

        return preg_match('/^(?:\d+|M\d+)$/', $token) === 1
            || SerialNumber::looksLikeFamily($token)
            || preg_match('/^(UT)?[0-9A-F]{8}-[0-9A-F]{8}-[0-9A-F]{8}$/', $token) === 1;
    }

    /**
     * One answer to whatever the wizard last asked.
     *
     * Extracted from `handle()` so a tapped button and a typed message reach it
     * by the same road. `RequestRoutingStateMachine::apply()` already treats
     * those two as one act — "two handlers would be two places for the
     * authorisation to drift" — and a second copy of the advance-and-send
     * sequence up here would have re-created exactly that split one layer
     * above it.
     *
     * The caller owns rate limiting and update deduplication. A tapped button
     * arrives as one Telegram update and is counted once, which is why this
     * takes the answer rather than re-entering `handle()` with a message
     * fabricated from the callback.
     */
    private function answerConversation(
        string $chatId,
        IntakeParticipant $participant,
        string $text,
        ?string $username,
        ?string $updateId,
    ): void {
        $conversation = $this->conversations->current($chatId);
        if ($conversation === null) {
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        if ($this->handleSpecialConversation($chatId, $participant, $conversation, $text, $username)) {
            return;
        }

        $handler = $this->registry->handlerFor($conversation->command);
        if ($handler === null) {
            $this->closeConversation($chatId, cancelled: true);
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        $result = $handler->handleAnswer($conversation, $text);

        if ($result->failed) {
            // Only refusals the wizard blames on the estate carry a code, so
            // this stays quiet for the ordinary "that is not a valid account
            // number" and speaks up for the ones an operator has to fix.
            if ($result->reasonCode !== null) {
                Log::warning('intake.telegram.request_unavailable', [
                    'update_id' => $updateId,
                    'actor_type' => $participant->type,
                    'command' => (string) $conversation->command,
                    'stage' => 'wizard_step',
                    'reason_code' => $result->reasonCode,
                    'alert_queued' => false,
                ]);
            }

            $this->sendCustomerMessage($chatId, $result->message, $this->keyboardFor($result, $conversation->command, $conversation->step));

            return;
        }

        if (! $result->finished) {
            $this->conversations->advance($conversation, $result->patch, (string) $result->nextStep);
            $this->sendCustomerMessage($chatId, $result->message, $this->keyboardFor($result, $conversation->command, (string) $result->nextStep));

            return;
        }

        $this->showReview($chatId, $conversation->command, $result->attributes, $username);
    }

    /**
     * The buttons for one answer: the step's own, unless the step could not
     * know them.
     *
     * `keyboardForStep()` maps a step name to a fixed keyboard, which is right
     * for the package and priority questions — every sender sees the same two
     * or three options. The Entity question cannot be answered that way: its
     * buttons depend on which branches this person is authorised for and on
     * what their Classification allows them to be called, so the step that
     * built the prompt hands them over on the result.
     */
    private function keyboardFor(StepResult $result, string $command, string $step): ?array
    {
        return $result->keyboard ?? $this->keyboardForStep($command, $step);
    }

    /** @param array<string,mixed> $callback */
    private function handleCustomerCallback(array $callback, ?string $updateId = null): void
    {
        $id = (string) ($callback['id'] ?? '');
        $chatId = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
        $data = (string) ($callback['data'] ?? '');
        if ($id === '' || $chatId === '' || ! preg_match('/^\d{1,32}$/', $chatId)) {
            return;
        }

        $participant = $this->participantFor($chatId);
        if ($participant === null) {
            $this->telegram->answerCallbackQuery($id, 'غير مصرّح');

            return;
        }

        [$data, $revision] = CustomerCallback::parse($data);
        $this->relayHeld = $this->relayPolicy
            ->forUpdate($chatId, false, CustomerCallback::requiresRevision($data))
            ->update;

        /*
         * Which screen this tap came from, before anything acts on it.
         *
         * Only for the families that continue a conversation, and only when
         * there is one to compare against: with no conversation the existing
         * guards already answer better than a generic refusal could — a Send tap
         * after the request went through is told the reference number, not that
         * its button is old.
         */
        if (CustomerCallback::requiresRevision($data)) {
            $conversation = $this->conversations->current($chatId);
            $stale = $conversation === null
                ? null
                : $this->staleCallbackReason($conversation, $revision, $callback);

            if ($stale !== null) {
                Log::info('intake.callback.rejected', [
                    'reason' => $stale,
                    'command' => (string) $conversation->command,
                    'step' => (string) $conversation->step,
                ]);
                /*
                 * Acknowledged and nothing else.
                 *
                 * Deliberately no re-render. The wizard draws every state onto
                 * one message, so "showing the current state" would mean editing
                 * that message — and the current state is already on it. A
                 * generic redraw would have to invent a keyboard for whatever
                 * step is open, and the one step whose keyboard cannot be rebuilt
                 * from a step name is the branch list; getting it wrong there
                 * replaces a live keyboard with none and strands the sender.
                 * The toast clears the spinner and leaves the real screen alone.
                 */
                $this->telegram->answerCallbackQuery($id, $this->messages->staleButton());

                return;
            }
        }

        $this->telegram->answerCallbackQuery($id);
        // Every request type's menu button, from the one public list: a type
        // added there is started here with no branch of its own.
        $menuType = PublicRequestTypes::keyForCallback($data);

        match (true) {
            $menuType !== null => $this->startCommand($chatId, $menuType),
            $data === 'menu:status' => $this->startInquiry($chatId),
            $data === 'menu:device' => $this->startDeviceInquiry($chatId),
            /*
             * The button and the slash command reach the SAME method. A second
             * entry point that built its own query is how one of them ends up
             * with a filter the other does not have.
             */
            $data === 'menu:devices' => $this->sendDeviceList($chatId, 0),
            str_starts_with($data, self::DEVICE_LIST_CALLBACK) => $this->sendDeviceList(
                $chatId,
                (int) substr($data, strlen(self::DEVICE_LIST_CALLBACK)),
            ),
            $data === 'rv:send' => $this->confirmReview($chatId, $participant, $updateId),
            $data === 'rv:edit_menu' => $this->showEditMenu($chatId),
            str_starts_with($data, 'na:package:') => $this->handleNewActivationChoice($chatId, 'package', substr($data, strlen('na:package:')), isset($callback['from']['username']) ? (string) $callback['from']['username'] : null),
            // The device-type question was removed (2026-10-14). The route
            // stays for a button still on screen from before: the answer is
            // the serial's, whatever was tapped (see handleNewActivationChoice).
            str_starts_with($data, 'na:type:') => $this->handleNewActivationChoice($chatId, 'device_type', substr($data, strlen('na:type:')), isset($callback['from']['username']) ? (string) $callback['from']['username'] : null),
            // «لا يوجد كتاب»: the same answer as typing those words.
            $data === 'na:book:none' => $this->handleNewActivationChoice($chatId, 'book_number', BookNumber::NONE_LABEL, isset($callback['from']['username']) ? (string) $callback['from']['username'] : null),
            str_starts_with($data, 'rq:priority:') => $this->handlePriorityChoice($chatId, substr($data, strlen('rq:priority:')), isset($callback['from']['username']) ? (string) $callback['from']['username'] : null),
            // A fault on a device LEVANT last saw stopped: reactivate, or report it.
            $data === FaultCommand::CHOICE_REACTIVATE, $data === FaultCommand::CHOICE_FAULT => $this->handleStoppedFaultChoice(
                $chatId,
                $data,
                isset($callback['from']['username']) ? (string) $callback['from']['username'] : null,
            ),
            str_starts_with($data, 'rv:edit:') => $this->startEdit($chatId, substr($data, strlen('rv:edit:'))),
            /*
             * A tapped branch is a typed code.
             *
             * The button carries the public code and the caption is thrown
             * away, so this hands the code to the same wizard answer a typed
             * message would reach — which is what keeps a renamed branch
             * resolving to the branch that was chosen, and what keeps the
             * authorisation in one place.
             */
            /*
             * The page counter between the arrows. Telegram needs callback data
             * on every button; this one means nothing and does nothing, which
             * is safer than letting it fall through to a handler written for
             * something else.
             */
            $data === EntityChoice::PAGE_NOOP => null,
            /*
             * The plan chooser's inert counter — nothing, like the Entity one.
             * Checked before its own page prefix so the counter is never read
             * as "go to page …".
             */
            $data === CommercialPlanChoice::PAGE_NOOP => null,
            /*
             * The plan chooser's Previous / Next. Handed over whole, like the
             * Entity pager: the step that is open decides it means "redraw the
             * plan list at this page" and refuses it anywhere else. The page
             * carries no plan, so a stale page cannot pick one.
             */
            str_starts_with($data, CommercialPlanChoice::PAGE_CALLBACK_PREFIX) => $this->answerConversation(
                $chatId,
                $participant,
                $data,
                isset($callback['from']['username']) ? (string) $callback['from']['username'] : null,
                isset($callback['id']) && is_scalar($callback['id']) ? (string) $callback['id'] : null,
            ),
            /*
             * A tapped plan is a typed position: the caption is thrown away and
             * the 1-based number is handed to the same wizard answer a typed
             * reply reaches, so the choice is resolved against the stored list
             * in one place. The stale guard above has already refused a button
             * from a list the sender has left.
             */
            str_starts_with($data, CommercialPlanChoice::CALLBACK_PREFIX) => $this->answerConversation(
                $chatId,
                $participant,
                substr($data, strlen(CommercialPlanChoice::CALLBACK_PREFIX)),
                isset($callback['from']['username']) ? (string) $callback['from']['username'] : null,
                isset($callback['id']) && is_scalar($callback['id']) ? (string) $callback['id'] : null,
            ),
            /*
             * Previous / Next. Carries a page number and no Entity, so the
             * branch list is rebuilt from the actor's current grants when it
             * lands — a stale page cannot resurrect a branch they have lost.
             */
            str_starts_with($data, EntityChoice::PAGE_CALLBACK_PREFIX) => $this->answerConversation(
                $chatId,
                $participant,
                $data,
                isset($callback['from']['username']) ? (string) $callback['from']['username'] : null,
                isset($callback['id']) && is_scalar($callback['id']) ? (string) $callback['id'] : null,
            ),
            /*
             * «بدون جهة فرعية» at the Place question — handed over whole, like
             * the pager, so the routing state machine decides what it means
             * at the step that is open (and only the Place step accepts it).
             */
            $data === EntityChoice::NO_PLACE_CALLBACK => $this->answerConversation(
                $chatId,
                $participant,
                $data,
                isset($callback['from']['username']) ? (string) $callback['from']['username'] : null,
                isset($callback['id']) && is_scalar($callback['id']) ? (string) $callback['id'] : null,
            ),
            /*
             * An Operator's Classification button, and its pager — handed over
             * whole like the two above. The routing state machine accepts the
             * id only at the Classification question and only while it is one
             * of the Operator's current choices; the pager carries a page and
             * no Classification.
             */
            str_starts_with($data, ClassificationChoice::CALLBACK_PREFIX),
            str_starts_with($data, ClassificationChoice::PAGE_CALLBACK_PREFIX) => $this->answerConversation(
                $chatId,
                $participant,
                $data,
                isset($callback['from']['username']) ? (string) $callback['from']['username'] : null,
                isset($callback['id']) && is_scalar($callback['id']) ? (string) $callback['id'] : null,
            ),
            str_starts_with($data, EntityChoice::CALLBACK_PREFIX) => $this->answerConversation(
                $chatId,
                $participant,
                substr($data, strlen(EntityChoice::CALLBACK_PREFIX)),
                isset($callback['from']['username']) ? (string) $callback['from']['username'] : null,
                isset($callback['id']) && is_scalar($callback['id']) ? (string) $callback['id'] : null,
            ),
            $data === self::CALLBACK_SKIP_NOTE => $this->resolveNoteAsOmitted(
                $chatId,
                isset($callback['from']['username']) ? (string) $callback['from']['username'] : null,
            ),
            $data === 'rv:cancel' => $this->cancelConversation($chatId),
            $data === 'dup:status' => $this->showDuplicateStatus($chatId),
            $data === 'dup:create' => $this->createDuplicateAnyway($chatId, $participant, $updateId),
            $data === 'dup:cancel' => $this->cancelConversation($chatId),
            default => null,
        };
    }

    /**
     * The families are declared in `CustomerCallback`, not here.
     *
     * This was a hand-written list, and a button whose prefix was missing from
     * it did not error: it fell through to the operator handler, which did not
     * recognise it either, and the tap did nothing at all. Keeping the list next
     * to the code that stamps and parses these values means the routing test can
     * check the keyboards against one surface instead of a copy.
     */
    private function isCustomerCallback(string $data): bool
    {
        return CustomerCallback::isCustomer($data);
    }

    /**
     * Why this tap must not be acted on, or null if it may be.
     *
     * Two separate failures, in the order they can be decided. A tap from a
     * message the wizard has abandoned is stale whatever it carries. A tap from
     * the live message is stale when the screen has been redrawn since — which
     * message it came from cannot answer that, because the same message id is
     * reused for every state on purpose.
     *
     * A missing revision is a button from before this release. It is refused
     * rather than trusted: the dangerous ones are terminal — an old Confirm
     * would file a second request — and there is no way to tell a harmless old
     * button from a dangerous one without the number that is missing.
     *
     * @param  array<string,mixed>  $callback
     */
    private function staleCallbackReason(IntakeConversation $conversation, ?int $revision, array $callback): ?string
    {
        $messageId = isset($callback['message']['message_id']) && is_numeric($callback['message']['message_id'])
            ? (int) $callback['message']['message_id']
            : null;

        if (! $this->presenter->ownsMessage($conversation, $messageId)) {
            return 'superseded_message';
        }

        if ($revision === null) {
            return 'legacy_unversioned';
        }

        return $revision === (int) $conversation->state_version ? null : 'stale_revision';
    }

    /** @param array<string,mixed> $callback */
    private function handleApprovalCallback(array $callback): void
    {
        $id = (string) ($callback['id'] ?? '');
        $fromId = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
        $chatId = isset($callback['message']['chat']['id']) ? (string) $callback['message']['chat']['id'] : $fromId;
        $parsed = ApprovalCallback::parseDecision((string) ($callback['data'] ?? ''));
        if ($id === '' || $fromId === '' || $parsed === null) {
            return;
        }
        $submissionId = $parsed['submission_id'];
        $revision = $parsed['revision'];

        $supervisor = $this->approval->activeSupervisorByTelegramIdForSubmission($fromId, $submissionId);
        if ($supervisor === null) {
            $this->approval->recordUnresolvedApprover($fromId, $submissionId);
            $this->telegram->answerCallbackQuery($id, $this->messages->approvalForbidden());

            return;
        }

        if ($parsed['action'] === ApprovalCallback::APPROVE) {
            $submission = IntakeSubmission::find($submissionId);

            /*
             * «موافقة» means two different things and the request type decides
             * which. For New Activation, approving IS choosing the package —
             * the activation workflow cannot start without one — so the
             * supervisor is asked next and nothing is committed yet.
             *
             * For a stop, a temporary stop or a reactivation there is no
             * package, and asking for one would offer a choice that changes
             * nothing. Approving commits.
             */
            if ($submission !== null && ! $this->registry->approvalSelectsPackage((string) $submission->command)) {
                $result = $this->approval->approve($supervisor, $submissionId, $revision);

                $this->telegram->answerCallbackQuery($id, match ($result->status) {
                    'approved' => '✅',
                    'already_handled' => $this->messages->approvalAlreadyHandled(),
                    'stale' => $this->messages->approvalStale(),
                    default => $this->messages->approvalForbidden(),
                });

                if ($result->status === 'approved' && $result->submission !== null) {
                    $fresh = $result->submission->fresh();
                    $this->telegram->sendMessage(
                        $chatId,
                        $result->conversion !== null
                            ? $this->messages->conversionApprovedForSupervisor($fresh)
                            : $this->messages->approvalApprovedForSupervisor($fresh),
                    );
                }

                return;
            }

            // Asked before the package is: a keyboard whose every button
            // refuses is the unusable card again, one step later. The package
            // buttons inherit the card's revision, so they are as stale as it.
            if ($submission === null || ! $this->approval->isCurrentRevision($submission, $revision)) {
                $this->telegram->answerCallbackQuery($id, $this->messages->approvalStale());

                return;
            }
            if ($this->approval->refusalFor($supervisor, $submission) !== null) {
                $this->telegram->answerCallbackQuery($id, $this->messages->approvalForbidden());

                return;
            }

            $this->telegram->answerCallbackQuery($id, 'اختر الباقة');
            $this->telegram->sendMessage($chatId, $this->messages->askPackage($submission), null, $this->approvalPackageKeyboard($submissionId, $revision));

            return;
        }

        $result = $this->approval->reject($supervisor, $submissionId, $revision);

        // A rejected CONVERSION closed nothing and concerns nobody outside
        // LEVANT: no reason is asked for the requester, because they are told
        // nothing. The Supervisor is told the request went back to its type.
        if ($result->status === 'conversion_rejected' && $result->submission !== null) {
            $this->telegram->answerCallbackQuery($id, '✅');
            $this->telegram->sendMessage($chatId, $this->messages->conversionRejectedForSupervisor($result->submission->fresh()));

            return;
        }

        if ($result->status === 'rejected' && $result->submission !== null) {
            $this->telegram->answerCallbackQuery($id, '✅');
            $this->conversations->startWith($chatId, self::APPROVAL_REJECTION_COMMAND, 'await_reason', [
                'submission_id' => $result->submission->id,
                'supervisor_id' => $supervisor->id,
                'revision' => $revision,
            ]);
            $this->telegram->sendMessage($chatId, $this->messages->approvalAskRejectionReason($result->submission));

            return;
        }

        $this->telegram->answerCallbackQuery($id, $this->approvalRefusalText($result->status));
    }

    /** @param array<string,mixed> $callback */
    private function handleApprovalPackageCallback(array $callback): void
    {
        $id = (string) ($callback['id'] ?? '');
        $fromId = isset($callback['from']['id']) ? (string) $callback['from']['id'] : '';
        $chatId = isset($callback['message']['chat']['id']) ? (string) $callback['message']['chat']['id'] : $fromId;
        $parsed = ApprovalCallback::parsePackage((string) ($callback['data'] ?? ''));
        if ($id === '' || $fromId === '' || $parsed === null) {
            return;
        }

        $submissionId = $parsed['submission_id'];
        $package = $parsed['package'];
        $revision = $parsed['revision'];
        $supervisor = $this->approval->activeSupervisorByTelegramIdForSubmission($fromId, $submissionId);
        $identity = $this->senderIdentities->fromTelegramChat($fromId)['identity'];
        $submission = IntakeSubmission::find($submissionId);
        $trustedOwnRequest = $identity !== null
            && $submission !== null
            && $this->ownRequests->settles($identity, $submission);
        if ($supervisor === null && ! $trustedOwnRequest) {
            $this->approval->recordUnresolvedApprover($fromId, $submissionId);
            $this->telegram->answerCallbackQuery($id, $this->messages->approvalForbidden());

            return;
        }

        $result = $trustedOwnRequest
            ? $this->approval->approveTrustedWithPackage($identity->user, $submissionId, $package, $revision)
            : $this->approval->approveWithPackage($supervisor, $submissionId, $package, $revision);
        if ($result->status === 'approved' && $result->submission !== null) {
            $this->telegram->answerCallbackQuery($id, '✅');
            $this->telegram->sendMessage($chatId, $this->messages->approvalApprovedForSupervisor($result->submission->fresh()));

            return;
        }

        $serialReply = match ($result->status) {
            'no_stock' => $this->messages->noReadyStock(),
            // The filer committing their own request is its requester: the
            // status, never the account's notes. A Supervisor deciding
            // somebody else's is the approver, and keeps them as on the web.
            'serial_not_eligible' => $trustedOwnRequest
                ? $this->messages->serialNotEligible($result->resolution?->forRequester()['service_status'])
                : $this->messages->serialNotEligibleForApprover(
                    $result->resolution?->serviceStatus,
                    $result->resolution?->notes,
                ),
            'serial_foreign' => $this->messages->serialForeignEntity(),
            'serial_duplicate' => $this->messages->serialDuplicate(),
            'serial_in_flight' => $this->messages->serialInFlight(),
            default => null,
        };
        if ($serialReply !== null) {
            $this->telegram->answerCallbackQuery($id, 'تعذرت الموافقة');
            $this->telegram->sendMessage($chatId, $serialReply);

            return;
        }

        if (in_array($result->status, ['prerequisite_failed', 'incomplete_data', 'operational_error'], true)) {
            $message = $this->messages->activationApprovalBlocked($result->status);
            $this->telegram->answerCallbackQuery($id, 'تعذرت الموافقة');
            $this->telegram->sendMessage($chatId, $message);

            return;
        }

        $this->telegram->answerCallbackQuery($id, $this->approvalRefusalText($result->status));
    }

    /** What a refused or superseded approval press is told. */
    private function approvalRefusalText(string $status): string
    {
        return match ($status) {
            'already_handled' => $this->messages->approvalAlreadyHandled(),
            'stale' => $this->messages->approvalStale(),
            // Not "outside your scope": the package does not fit the request.
            'package_not_accepted' => $this->messages->approvalPackageNotAccepted(),
            default => $this->messages->approvalForbidden(),
        };
    }

    /** @param array<string,mixed> $message */
    private function logPrivateMessageReceived(array $message, string $chatId, string $text, bool $isBotAdmin, bool $isSender, bool $isSupervisor, bool $isOperator): void
    {
        Log::info('intake.telegram.private_message_received', [
            'telegram_id' => isset($message['from']['id']) ? (string) $message['from']['id'] : $chatId,
            'chat_id' => $chatId,
            'message_id' => isset($message['message_id']) && is_numeric($message['message_id']) ? (int) $message['message_id'] : null,
            'text_command' => $this->safeTextCommand($text),
            'has_text' => $text !== '',
            'is_bot_admin' => $isBotAdmin,
            'is_sender' => $isSender,
            'is_supervisor' => $isSupervisor,
            'is_operator' => $isOperator,
        ]);
    }

    private function safeTextCommand(string $text): ?string
    {
        $lower = mb_strtolower(trim($text));
        if ($lower === '') {
            return null;
        }

        $known = ['/admin', 'إدارة', 'ادارة', '/mine', '/طلباتي', '/help', '/start', 'إضافة مرسل', 'إضافة مشغّل', 'إضافة تصنيف', 'إضافة جهة', 'إضافة مجموعة', 'ربط مشغّل بتصنيف', 'ربط مشغّل بجهة', 'إعداد مجموعة مشغّل'];
        if (str_starts_with($lower, '/') || in_array($text, $known, true) || in_array($lower, $known, true)) {
            return mb_substr($text, 0, 64);
        }

        return null;
    }

    private function handleSupervisorConversation(string $chatId, string $text): bool
    {
        $conversation = $this->conversations->current($chatId);
        if ($conversation === null || $conversation->command !== self::APPROVAL_REJECTION_COMMAND) {
            return false;
        }

        $submissionId = (int) ($conversation->collected['submission_id'] ?? 0);
        $supervisorId = (int) ($conversation->collected['supervisor_id'] ?? 0);
        $supervisor = IntakePartySupervisor::whereKey($supervisorId)
            ->where('telegram_id', $chatId)
            ->where('is_active', true)
            ->first();
        $this->closeConversation($chatId);

        if ($supervisor === null) {
            $this->telegram->sendMessage($chatId, $this->messages->approvalForbidden());

            return true;
        }

        $submission = IntakeSubmission::find($submissionId);
        if ($submission === null) {
            $this->telegram->sendMessage($chatId, $this->messages->operatorNotFound());

            return true;
        }

        $lower = mb_strtolower($text);
        if (in_array($lower, self::SKIP_REJECTION_REASON, true) || in_array($lower, self::CANCEL_TRIGGERS, true)) {
            $this->telegram->sendMessage($chatId, $this->messages->rejectionReasonSkipped($submission));

            return true;
        }

        /*
         * A command or a greeting is never the reason (TG-13). The prompt took
         * the Supervisor's next message of any kind and wrote it to the
         * requester as «سبب الرفض» — a `/start`, a new `/جديد`, an `/استعلام`
         * naming another request. The prompt ends as skipped (the requester
         * already has the plain rejection) and the message goes on to be
         * handled as it would have been without it.
         */
        if (str_starts_with($text, '/') || in_array($lower, self::HELP_TRIGGERS, true)) {
            $this->telegram->sendMessage($chatId, $this->messages->rejectionReasonSkipped($submission));

            return false;
        }

        // The revision the rejection itself was decided at; a conversation
        // opened before revisions were recorded is revision 0, as a
        // revisionless card is.
        $revision = (int) ($conversation->collected['revision'] ?? 0);
        if ($this->approval->saveRejectionReason($supervisor, $submission->id, $text, $revision)) {
            $this->telegram->sendMessage($chatId, $this->messages->rejectionReasonSaved($submission->fresh()));

            return true;
        }

        $this->telegram->sendMessage($chatId, $this->messages->approvalForbidden());

        return true;
    }

    /**
     * Reads never become part of a request draft. An open lookup makes its
     * answer (and its cancel) a read as well.
     */
    private function readsOnly(string $chatId, string $text): bool
    {
        $lower = mb_strtolower($text);

        if (in_array($lower, self::HELP_TRIGGERS, true)
            || in_array($lower, self::DEVICE_INQUIRY_TRIGGERS, true)
            || in_array($lower, self::DEVICE_LIST_TRIGGERS, true)
            || $this->lookups->isOpen($chatId)) {
            return true;
        }

        foreach (self::INQUIRY_PREFIXES as $prefix) {
            if (str_starts_with($text, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function shouldHandleAsParticipant(string $chatId, string $text): bool
    {
        $lower = mb_strtolower($text);
        if (in_array($lower, self::HELP_TRIGGERS, true)) {
            return true;
        }
        if (in_array($lower, self::CANCEL_TRIGGERS, true)) {
            // An Operator's «إحالة للمورد» question, and their «طلبات المورد»,
            // are the Operator bot's to cancel: the customer path would answer
            // that «the request and its draft» were cancelled, which reads as
            // though a request had gone.
            return ! in_array($this->conversations->current($chatId)?->command, [OperatorSupplierHandoffFlow::COMMAND, SupplierTaskOperatorFlow::COMMAND], true);
        }

        if ($this->registry->resolve($text) !== null || $this->looksLikeReference($text)) {
            return true;
        }

        foreach (self::INQUIRY_PREFIXES as $prefix) {
            if (str_starts_with($text, $prefix)) {
                return true;
            }
        }

        if ($this->lookups->isOpen($chatId)) {
            return true;
        }

        return $this->isRequestDraft($this->conversations->current($chatId));
    }

    private function participantFor(string $chatId): ?IntakeParticipant
    {
        $sender = IntakeSender::query()->answeringTo($chatId)->first();
        if ($sender !== null) {
            return IntakeParticipant::fromSender($sender);
        }

        $supervisor = IntakePartySupervisor::with('party')->answeringTo($chatId)->first();

        if ($supervisor !== null) {
            return IntakeParticipant::fromSupervisor($supervisor);
        }

        $operator = IntakeOperator::with(['user', 'assignedClassifications'])
            ->where('telegram_id', $chatId)
            ->where('is_active', true)
            ->whereHas('user', fn ($q) => $q->whereNull('disabled_at')->where('telegram_chat_id', $chatId))
            ->first();

        return $operator === null ? null : IntakeParticipant::fromOperator($operator);
    }

    private function startCommand(string $chatId, string $commandKey): void
    {
        $handler = $this->registry->handlerFor($commandKey);
        if ($handler === null) {
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        $relayHold = $this->relayPolicy->forUpdate($chatId, true, false);
        $this->relayHeld = $relayHold->update;
        $this->beginCommand($chatId, $commandKey, $handler, $relayHold->newDraft);
    }

    /**
     * Open a request's wizard on a fresh conversation and a fresh message —
     * throwing away any unfinished request draft the chat still holds.
     *
     * Every caller is a request type the registry knows (typed, its Arabic
     * word, or its menu button), so starting one over any other request draft
     * — the same type or another — discards that draft: its screen is closed
     * with one line and no buttons, and the new first question is a new
     * message below (owner, 2026-10-15). Starting used to overwrite the row in
     * place and keep the message its wizard was drawn on, so the new question
     * was edited into that message, often far up the chat, and the sender's
     * command looked unanswered. Until 2026-10-15 only «تفعيل جديد» over
     * «تفعيل جديد» restarted; every other pair still did that.
     *
     * A draft is a conversation whose command is a registered request type,
     * expired or not: an expired one still holds its old screen until the
     * hourly prune. An operator or approval prompt is not a draft — it is
     * replaced as it always was, without the notice, but still never drawn on.
     * A lookup's open question is not a conversation at all
     * (`IntakeLookupPrompt`); starting the request ends it
     * (`ConversationService::start()`).
     *
     * Only the draft goes. Nothing was sent from it and a request already
     * filed is never touched. A draft being sent at this instant
     * (`submitting`) is left to finish rather than raced, whatever the two
     * types are.
     */
    private function beginCommand(string $chatId, string $commandKey, CommandHandler $handler, bool $relaySuppressed): void
    {
        $left = $this->conversations->stored($chatId);
        if ($this->isRequestDraft($left)) {
            if ($left->step === 'submitting') {
                $this->sendCustomerMessage($chatId, $this->messages->submissionInProgress());

                return;
            }

            $this->closeConversation($chatId, cancelled: true);
            $this->renderCustomer($chatId, $this->messages->requestDraftDiscarded());
        } elseif ($left !== null) {
            $this->conversations->cancel($chatId);
        }

        $conversation = $this->conversations->start($chatId, $commandKey, $relaySuppressed);
        $this->sendCustomerMessage($chatId, $handler->firstPrompt($conversation));
    }

    /** A conversation for a request type the registry knows: a draft to keep or discard. */
    private function isRequestDraft(?IntakeConversation $conversation): bool
    {
        return $conversation !== null && $this->registry->handlerFor((string) $conversation->command) !== null;
    }

    /**
     * Ask for a lookup's reference or device number, keeping any request draft.
     *
     * The owner's rule (2026-10-16): starting a request replaces a request
     * draft; reading never does. These asked through the conversation row,
     * which is the draft's, so tapping «استعلام عن جهاز» halfway through a
     * fault report threw the report away. The question is kept beside the
     * draft instead, and the draft goes on from its step once it is answered.
     *
     * An operator's or a Supervisor's open prompt is still replaced, as it
     * always was: it would otherwise take this lookup's answer as its own —
     * a device number filed as a rejection reason.
     */
    private function askLookup(string $chatId, string $kind, string $question): void
    {
        $open = $this->conversations->stored($chatId);
        if ($open !== null && ! $this->isRequestDraft($open)) {
            $this->conversations->cancel($chatId);
        }

        $this->lookups->ask($chatId, $kind);
        $this->sendAside($chatId, $question);
    }

    private function startInquiry(string $chatId): void
    {
        $this->askLookup($chatId, IntakeLookupPrompt::REFERENCE, $this->messages->inquiryUsage());
    }

    /**
     * The page callback prefix. Only a page number ever rides on it.
     */
    private const DEVICE_LIST_CALLBACK = 'dv:list:';

    /**
     * Send one page of the requester's devices.
     *
     * ## Every page is a fresh authorisation
     *
     * The chat is resolved to a platform identity here, on every call, and the
     * scope query runs again from that user. Page two is not a continuation of
     * page one: a grant revoked between the two takes effect on the next tap,
     * and a request from somebody since disabled returns the same refusal a
     * stranger gets.
     *
     * The callback carries a PAGE NUMBER and nothing else — no account ids, no
     * entity ids, no names. An id list would be faster and would mean the
     * button, rather than the grant, decided what its holder could see.
     *
     * ## It reads, and only reads
     *
     * No conversation is started and none is cancelled, and the page is sent
     * aside rather than drawn on the wizard: a requester checking their
     * devices halfway through filling in a request comes back to the question
     * they were on.
     */
    private function sendDeviceList(string $chatId, int $page): void
    {
        $identity = $this->senderIdentities->fromTelegramChat($chatId)['identity'];
        if ($identity === null) {
            $this->sendAside($chatId, $this->messages->entityBoundSetupIncomplete());

            return;
        }

        $result = $this->deviceList->page($identity->user, $page);

        Log::info('intake.telegram.device_list', [
            'user_id' => $identity->user->getKey(),
            'initiator_type' => $identity->initiatorType,
            'page' => $result->page,
            'total' => $result->total,
        ]);

        $this->sendAside(
            $chatId,
            $this->messages->deviceList($result, $this->deviceListBranches($result)),
            $this->deviceListKeyboard($result),
        );
    }

    /**
     * The branch names the heading may carry, deduplicated.
     *
     * Asked per account through the shared policy rather than decided once for
     * the requester: a person with grants in two Classifications may be allowed
     * to see one branch named and not the other, and the flag belongs to the
     * branch rather than to the reader.
     *
     * @return list<string>
     */
    private function deviceListBranches(SenderDeviceListPage $page): array
    {
        $names = [];
        foreach ($page->accounts as $account) {
            $name = $this->entityNames->forAccount($account, TelegramEntityContext::Presentation);
            if ($name !== null) {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }

    /** @return array<int,array<int,array<string,string>>> */
    private function deviceListKeyboard(SenderDeviceListPage $page): array
    {
        $row = [];
        if ($page->hasPrevious()) {
            $row[] = ['text' => '⬅️ السابق', 'callback_data' => self::DEVICE_LIST_CALLBACK.($page->page - 1)];
        }
        if ($page->hasNext()) {
            $row[] = ['text' => 'التالي ➡️', 'callback_data' => self::DEVICE_LIST_CALLBACK.($page->page + 1)];
        }

        return $row === [] ? [] : [$row];
    }

    private function startDeviceInquiry(string $chatId): void
    {
        $this->askLookup($chatId, IntakeLookupPrompt::DEVICE, $this->messages->deviceInquiryUsage());
    }

    /**
     * The answer to a lookup's question.
     *
     * A miss asks again rather than closing: the reply says to check the
     * number and send it again, and with a request draft open underneath the
     * resent number would otherwise be read as the draft's answer — a device
     * number filed as a fault's description.
     */
    private function answerLookup(string $chatId, IntakeParticipant $participant, string $kind, string $text): void
    {
        $found = $kind === IntakeLookupPrompt::DEVICE
            ? $this->answerDeviceInquiry($chatId, $participant, $text)
            : $this->answerReferenceInquiry($participant, $text);

        if (! $found) {
            $this->lookups->ask($chatId, $kind);
        }
    }

    private function answerDeviceInquiry(string $chatId, IntakeParticipant $participant, string $text): bool
    {
        $account = $this->resolveDeviceForRead($chatId, $text);
        if ($account === null) {
            $this->sendAside($chatId, $this->messages->deviceNotFoundInScope());

            return false;
        }

        $this->sendAside(
            $chatId,
            $this->messages->deviceCard($account, $this->openRequestsFor($participant, $account)),
        );

        return true;
    }

    private function answerReferenceInquiry(IntakeParticipant $participant, string $text): bool
    {
        $submission = $this->findScopedSubmission($participant, $text);
        if ($submission === null) {
            $this->sendAside($participant->telegramId, $this->messages->inquiryNotFoundAskAgain());

            return false;
        }

        $this->sendAside($participant->telegramId, $this->messages->statusInquiry($submission), about: $submission);

        return true;
    }

    private function handleNewActivationChoice(string $chatId, string $field, string $value, ?string $username): void
    {
        $participant = $this->participantFor($chatId);
        $conversation = $this->conversations->current($chatId);
        $expectedStep = match ($field) {
            'package' => 'ask_package',
            'book_number' => 'ask_book_number',
            'device_type' => 'ask_device_type',
            default => 'ask_type',
        };
        $editStep = 'edit_'.$field;
        $acceptedSteps = $field === 'device_type' ? [$expectedStep, 'ask_type', $editStep] : [$expectedStep, $editStep];
        if ($participant === null || $conversation === null || $conversation->command !== 'new_activation' || ! in_array($conversation->step, $acceptedSteps, true)) {
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        if ($conversation->step === $editStep) {
            $attributes = $conversation->collected['attributes'] ?? [];
            if (! is_array($attributes)) {
                $this->closeConversation($chatId, cancelled: true);
                $this->sendCustomerMessage($chatId, $this->messages->unknown());

                return;
            }
            $patched = $this->validateEdit($conversation, $field, $value);
            if ($patched === null) {
                $this->sendCustomerMessage($chatId, $this->messages->invalidEditValue($field), $this->keyboardForStep('new_activation', $editStep));

                return;
            }
            $this->showReview($chatId, 'new_activation', array_merge($attributes, $patched), $username);

            return;
        }

        $handler = $this->registry->handlerFor('new_activation');
        if ($handler === null) {
            $this->closeConversation($chatId, cancelled: true);
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        $result = $handler->handleAnswer($conversation, $value);
        if ($result->failed) {
            $this->sendCustomerMessage($chatId, $result->message, $result->keyboard ?? $this->keyboardForStep('new_activation', $expectedStep));

            return;
        }

        if (! $result->finished) {
            $this->conversations->advance($conversation, $result->patch, (string) $result->nextStep);
            $this->sendCustomerMessage($chatId, $result->message, $result->keyboard ?? $this->keyboardForStep('new_activation', (string) $result->nextStep));

            return;
        }

        $this->showReview($chatId, 'new_activation', $result->attributes, $username);
    }

    private function cancelConversation(string $chatId): void
    {
        $this->closeConversation($chatId, cancelled: true);
        $this->sendCustomerMessage($chatId, $this->messages->cancelled());
    }

    /**
     * «🔄 طلب إعادة تفعيل» / «🛠️ متابعة كبلاغ عطل» on a fault whose device
     * LEVANT last saw stopped.
     *
     * Only on that one question of a fault conversation: anywhere else the
     * button is not this conversation's and does nothing. The device is the
     * one the fault already resolved and holds in the conversation — never
     * anything the button carries — so the reactivation asks for no second
     * identifier. It becomes an ordinary `stopped_device_reactivation`, built
     * by that command's own attribute builder, through the same note, review
     * and submit path as one started from the menu: authorisation, the
     * Supervisor's approval, routing and the duplicate guard all run there.
     * Nothing was filed as a fault, so nothing is converted.
     */
    private function handleStoppedFaultChoice(string $chatId, string $choice, ?string $username): void
    {
        $conversation = $this->conversations->current($chatId);
        if ($conversation === null || $conversation->command !== FaultCommand::KEY || $conversation->step !== FaultCommand::STEP_STOPPED_CHOICE) {
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        // Asked again from the review (the device was edited): back to it,
        // with everything already answered kept.
        $fromReview = ($conversation->collected['from_review'] ?? false) === true && is_array($conversation->collected['attributes'] ?? null);
        if ($fromReview) {
            $attributes = $conversation->collected['attributes'];
            $who = isset($conversation->collected['sender_username']) ? (string) $conversation->collected['sender_username'] : $username;
            if ($choice === FaultCommand::CHOICE_FAULT) {
                $this->showReview($chatId, FaultCommand::KEY, $attributes, $who, noteResolved: true);

                return;
            }
            $reactivation = StoppedDeviceReactivationCommand::attributesFor($attributes);
            if (isset($attributes['note'])) {
                $reactivation['note'] = $attributes['note'];
            }
            $this->showReview($chatId, StoppedDeviceReactivationCommand::KEY, $reactivation, $who, noteResolved: true);

            return;
        }

        if ($choice === FaultCommand::CHOICE_FAULT) {
            $this->conversations->advance($conversation, [], 'ask_problem');
            $this->sendCustomerMessage($chatId, $this->messages->askProblem());

            return;
        }

        $this->showReview(
            $chatId,
            StoppedDeviceReactivationCommand::KEY,
            StoppedDeviceReactivationCommand::attributesFor($conversation->collected),
            $username,
        );
    }

    private function handlePriorityChoice(string $chatId, string $value, ?string $username): void
    {
        $participant = $this->participantFor($chatId);
        $conversation = $this->conversations->current($chatId);
        if ($participant === null || $conversation === null || ! in_array($conversation->step, ['ask_priority', 'edit_priority'], true)) {
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        if ($conversation->step === 'edit_priority') {
            $attributes = $conversation->collected['attributes'] ?? [];
            if (! is_array($attributes)) {
                $this->closeConversation($chatId, cancelled: true);
                $this->sendCustomerMessage($chatId, $this->messages->unknown());

                return;
            }
            $patched = $this->validateEdit($conversation, 'priority', $value);
            if ($patched === null) {
                $this->sendCustomerMessage($chatId, $this->messages->invalidPriority(), $this->priorityKeyboard());

                return;
            }
            $this->showReview($chatId, (string) $conversation->command, array_merge($attributes, $patched), $username);

            return;
        }

        $handler = $this->registry->handlerFor((string) $conversation->command);
        if ($handler === null) {
            $this->closeConversation($chatId, cancelled: true);
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        $result = $handler->handleAnswer($conversation, $value);
        if ($result->failed) {
            $this->sendCustomerMessage($chatId, $result->message, $this->priorityKeyboard());

            return;
        }

        $this->showReview($chatId, (string) $conversation->command, $result->attributes, $username);
    }

    private function handleSpecialConversation(string $chatId, IntakeParticipant $participant, $conversation, string $text, ?string $username): bool
    {
        if ($conversation->step === 'review' || $conversation->step === 'duplicate') {
            $this->sendCustomerMessage($chatId, $this->messages->reviewUseButtons(), $conversation->step === 'duplicate'
                ? $this->duplicateKeyboard((bool) ($conversation->collected['duplicate_owned'] ?? false))
                : $this->reviewKeyboard((string) $conversation->command));

            return true;
        }

        if ($conversation->step === 'ask_priority' || $conversation->step === 'edit_priority') {
            $this->sendCustomerMessage($chatId, $this->messages->invalidPriority(), $this->priorityKeyboard());

            return true;
        }

        /*
         * The note, before the generic `edit_` branch below.
         *
         * `edit_note` starts with that prefix and would otherwise be validated
         * as an ordinary field edit, which for a note means being refused for
         * being empty — and an empty note is the one answer this step exists to
         * accept.
         */
        if ($this->isNoteStep((string) $conversation->step)) {
            $attributes = $conversation->collected['attributes'] ?? [];
            if (! is_array($attributes)) {
                $this->closeConversation($chatId, cancelled: true);
                $this->sendCustomerMessage($chatId, $this->messages->unknown());

                return true;
            }

            $this->captureNote($chatId, $conversation, $attributes, $text);

            return true;
        }

        if (str_starts_with($conversation->step, 'edit_')) {
            $field = substr($conversation->step, strlen('edit_'));
            $attributes = $conversation->collected['attributes'] ?? [];
            if (! is_array($attributes)) {
                $this->closeConversation($chatId, cancelled: true);
                $this->sendCustomerMessage($chatId, $this->messages->unknown());

                return true;
            }

            if ($field === 'identifier' && (string) $conversation->command === FaultCommand::KEY) {
                $this->editFaultDevice($chatId, $conversation, $attributes, $text);

                return true;
            }

            $patched = $this->validateEdit($conversation, $field, $text);
            if ($patched === null) {
                // With the step's buttons, where it has them: a refused book
                // number keeps «لا يوجد كتاب» in reach.
                $this->sendCustomerMessage(
                    $chatId,
                    $this->messages->invalidEditValue($field),
                    $this->keyboardForStep((string) $conversation->command, (string) $conversation->step),
                );

                return true;
            }

            $this->showReview(
                $chatId,
                (string) $conversation->command,
                array_merge($attributes, $patched),
                isset($conversation->collected['sender_username']) ? (string) $conversation->collected['sender_username'] : null,
            );

            return true;
        }

        return false;
    }

    /**
     * A fault's device, changed from its review. The same question a first
     * answer gets: a device LEVANT last saw stopped asks whether this is a
     * reactivation (`FaultCommand::STEP_STOPPED_CHOICE`) — the edit used to
     * skip it and file a fault on a stopped line. The choice then returns to
     * the review this edit came from (`from_review`): the problem, priority
     * and note were already answered.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function editFaultDevice(string $chatId, IntakeConversation $conversation, array $attributes, string $text): void
    {
        $username = isset($conversation->collected['sender_username']) ? (string) $conversation->collected['sender_username'] : null;
        $resolved = $this->deviceIdentifierStep->attempt($conversation, $text);
        if ($resolved['failed'] !== null) {
            $this->sendCustomerMessage($chatId, $this->messages->invalidEditValue('identifier'));

            return;
        }
        $edited = array_merge($attributes, $resolved['patch']);

        $account = $resolved['account'];
        if ($account !== null && FaultCommand::isStopped($account)) {
            $this->conversations->startWith($chatId, FaultCommand::KEY, FaultCommand::STEP_STOPPED_CHOICE, [
                'attributes' => $edited,
                'sender_username' => $username,
                'note_resolved' => true,
                'from_review' => true,
            ]);
            $this->sendCustomerMessage(
                $chatId,
                $this->deviceIdentifierStep->prompt(
                    $resolved['notice'],
                    $this->messages->faultOnStoppedDevice(ProviderSyncRun::lastCleanLiveSyncAt((int) $account->getKey())),
                ),
                FaultCommand::stoppedChoiceKeyboard(),
            );

            return;
        }

        $this->showReview($chatId, FaultCommand::KEY, $edited, $username);
    }

    /** @return array<string,mixed>|null */
    private function validateEdit(IntakeConversation $conversation, string $field, string $text): ?array
    {
        $command = (string) $conversation->command;

        try {
            return match ($field) {
                'identifier' => $this->validateEditedIdentifier($conversation, $command, $text),
                'entity' => $command === 'new_activation' && $this->workflowGate->enabled() ? ['entity' => $this->validator->validateEntity($text)] : null,
                'customer_party' => $command === 'new_activation' ? [($this->workflowGate->enabled() ? 'entity' : 'customer_party') => $this->validator->validateCustomerParty($text)] : null,
                'distribution_place' => $command === 'new_activation' && $this->workflowGate->enabled() ? ['distribution_place' => $this->validator->validateDistributionPlace($text)] : null,
                'holder_name' => $command === 'new_activation' ? ['holder_name' => $this->validator->validateName($text)] : null,
                // A reference, or «لا يوجد كتاب» tapped or typed — either way
                // round. `editableField()` let this edit open only where the
                // question was asked.
                'book_number' => $command === 'new_activation' ? BookNumber::fromAnswer($text)->columns() : null,
                'package' => $command === 'new_activation' ? ['payload' => ['package' => $this->normalizePackage($text)]] : null,
                /*
                 * Not editable any more: the type is the serial's. Only a
                 * conversation that opened this edit before the change can be
                 * here, and whatever it answers, the type is re-read from the
                 * serial it already holds — editing the serial is how the type
                 * changes now.
                 */
                'device_type' => $command === 'new_activation' ? $this->deviceTypeOfReviewedSerial($conversation) : null,
                'priority' => ['priority' => $this->normalizePriority($text)],
                'problem' => $command === 'fault' ? ['payload' => ['problem' => $this->validator->validateProblem($text)]] : null,
                default => null,
            };
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function normalizePackage(string $text): string
    {
        return match (mb_strtolower(trim($text))) {
            '100gb', '100 gb', '100', 'باقة 100 gb', 'باقة 100 جيجا' => '100gb',
            'unlimited', 'open', 'مفتوحة', 'الباقة المفتوحة', 'مفتوح' => 'unlimited',
            default => throw new \InvalidArgumentException('invalid_package'),
        };
    }

    private function normalizePriority(string $text): string
    {
        return match (mb_strtolower(trim($text))) {
            'critical' => 'critical',
            'urgent' => 'urgent',
            'high' => 'high',
            'normal' => 'normal',
            'low' => 'low',
            default => throw new \InvalidArgumentException('invalid_priority'),
        };
    }

    /** @return array{identifier_type:string,identifier_value:string} */
    private function validateEditedIdentifier(IntakeConversation $conversation, string $command, string $text): array
    {
        if ($command === 'new_activation') {
            // Activation V2: the identity is the Serial and nothing else —
            // derive its device type from that exact validated family as well.
            $id = $this->validator->validateIdentifier($text);

            return ['identifier_type' => $id['type'], 'identifier_value' => $id['value'], 'device_type' => $id['device_type']];
        }

        /*
         * The same resolution the ask_identifier step runs, so an edited
         * identifier canonicalises exactly like a first-typed one. A refusal
         * (unknown/foreign/collision) surfaces as the generic edit refusal —
         * the review screen is not a place to widen the refusal vocabulary.
         */
        $resolved = $this->deviceIdentifierStep->attempt($conversation, $text);
        if ($resolved['failed'] !== null) {
            throw new \InvalidArgumentException('device_identifier_unavailable');
        }

        return $resolved['patch'];
    }

    /**
     * The device type of the serial a New Activation review holds.
     *
     * @return array{device_type:string}
     */
    private function deviceTypeOfReviewedSerial(IntakeConversation $conversation): array
    {
        $attributes = $conversation->collected['attributes'] ?? [];
        $id = $this->validator->validateIdentifier((string) (is_array($attributes) ? ($attributes['identifier_value'] ?? '') : ''));

        return ['device_type' => $id['device_type']];
    }

    private function showEditMenu(string $chatId): void
    {
        $conversation = $this->conversations->current($chatId);
        if ($conversation === null || $conversation->step !== 'review') {
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        $attributes = $conversation->collected['attributes'] ?? [];
        $this->sendCustomerMessage($chatId, $this->messages->editMenuPrompt(), $this->editKeyboard(
            (string) $conversation->command,
            is_array($attributes) ? $attributes : [],
        ));
    }

    private function startEdit(string $chatId, string $field): void
    {
        $conversation = $this->conversations->current($chatId);
        $attributes = $conversation?->collected['attributes'] ?? null;
        if ($conversation === null || ! is_array($attributes) || ! $this->editableField((string) $conversation->command, $field, $attributes)) {
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        $this->conversations->startWith($chatId, (string) $conversation->command, 'edit_'.$field, [
            'attributes' => $attributes,
            'sender_username' => $conversation->collected['sender_username'] ?? null,
            // Editing is only reachable from the review, so the note question
            // has already been answered. Dropping the marker here would send the
            // requester back to it after changing an unrelated field.
            'note_resolved' => true,
        ]);
        /*
         * With the step's own buttons where it has them.
         *
         * Package, device type and priority are answered by tapping, and the
         * edit prompt used to arrive as a new message with none — acceptable
         * while the previous message kept its edit menu on screen. On one
         * evolving message it is not: the buttons would be replaced by a
         * question that can only be answered with the buttons.
         */
        $this->sendCustomerMessage(
            $chatId,
            $this->messages->editPrompt($field),
            $this->keyboardForStep((string) $conversation->command, 'edit_'.$field),
        );
    }

    /** @param  array<string,mixed>  $attributes  the review being edited */
    private function editableField(string $command, string $field, array $attributes): bool
    {
        /*
         * The note is editable on every request type, including the three whose
         * data fields are not.
         *
         * Those three refuse field edits because an account number re-validated
         * on its own could be paired with a destination chosen for a different
         * one. A note is not part of that pairing — it is free text attached to
         * the request — so the reason does not reach it.
         */
        if ($field === 'note') {
            return true;
        }

        // «رقم الكتاب» only where this request was asked it. A request that was
        // not has no answer to correct, and offering one would ask the
        // question its Classification does not.
        if ($field === 'book_number') {
            return $command === 'new_activation' && $this->reviewAsksBookNumber($attributes);
        }

        return in_array($field, match ($command) {
            // No `device_type`: it is the serial's, so changing the serial is
            // how it changes.
            'new_activation' => $this->workflowGate->enabled()
                ? ['identifier', 'entity', 'customer_party', 'distribution_place', 'holder_name', 'priority']
                : ['identifier', 'customer_party', 'holder_name', 'priority'],
            'fault' => ['identifier', 'problem', 'priority'],
            'password_change' => ['identifier', 'priority'],
            // Nothing is editable from the review screen on these three. The
            // edit path re-validates one field in isolation, and for these the
            // account number and the destination are checked *together* — an
            // edited number against a destination chosen for a different one is
            // exactly the pairing the submission service refuses. Cancel and
            // refile is the honest correction.
            'device_stop', 'device_temporary_stop', 'stopped_device_reactivation' => [],
            // Its one data field is the device, and its package pair is
            // derived from that device — neither is the requester's to edit.
            'plan_change' => [],
            // Three answers, re-validated together when filed; cancel and
            // refile is the correction, as for the stops.
            'technical_account_addition' => [],
            default => [],
        }, true);
    }

    /**
     * The review screen — once the note has been asked for.
     *
     * Every request type reaches review through here, which is why the note
     * question sits at the front of it rather than at the end of each command
     * handler: six handlers each remembering to ask is five chances to forget,
     * and a forgotten one is a request type that silently cannot carry a note.
     *
     * The gate is `note_resolved` in the conversation, never `note === null`.
     * An empty note is a legitimate answer, so using it as the marker would ask
     * the question again every time the requester chose «بدون ملاحظة» — the
     * review-note-review loop, which is the failure this shape exists to avoid.
     *
     * @param  array<string,mixed>  $attributes
     * @param  bool  $noteResolved  set by the note step itself, which has just
     *                              answered the question and is about to write
     *                              the marker rather than read it.
     */
    private function showReview(string $chatId, string $command, array $attributes, ?string $username = null, bool $noteResolved = false): void
    {
        if (! $noteResolved && ! $this->noteAlreadyResolved($chatId)) {
            $this->askForNote($chatId, $command, $attributes, $username);

            return;
        }

        $reviewAttributes = $attributes;
        if ($command === 'new_activation' && $this->workflowGate->enabled()) {
            $reviewAttributes['classification_name'] = $this->participantFor($chatId)?->classification?->name;
        }
        $this->conversations->startWith($chatId, $command, 'review', [
            'attributes' => $attributes,
            'sender_username' => $username,
            // Carried on every rewrite of the row. Losing it here would send a
            // requester who edited one field back to the note question.
            'note_resolved' => true,
            '_activation_notice_draft' => $command === 'new_activation' ? (string) Str::uuid() : null,
        ]);
        /*
         * The summary goes to the relay exactly as before the notice; the
         * notice never does.
         *
         * A Sender's private conversation is mirrored into their support relay
         * (owner, 2026-10-22), and only a submit-anywhere holder's draft is held
         * out of it (2026-10-18, `relayHeld`). The notice's first version drew
         * this screen with `renderCustomer()` alone, which dropped the New
         * Activation summary from every relay along with the consent copy —
         * nothing ruled that. `renderCustomer()` appends the whole approved
         * notice to any New Activation acceptance screen, so the requester
         * still sees `reviewFor()` exactly; the relay gets the summary only.
         */
        $this->sendCustomerMessage($chatId, $this->messages->reviewSummaryFor($command, $reviewAttributes), $this->reviewKeyboard($command));
    }

    private function noteAlreadyResolved(string $chatId): bool
    {
        return (bool) ($this->conversations->current($chatId)?->collected['note_resolved'] ?? false);
    }

    /** @param array<string,mixed> $attributes */
    private function askForNote(string $chatId, string $command, array $attributes, ?string $username): void
    {
        $this->conversations->startWith($chatId, $command, self::STEP_NOTE, [
            'attributes' => $attributes,
            'sender_username' => $username,
        ]);
        $this->sendCustomerMessage($chatId, $this->messages->askNote(), $this->noteKeyboard());
    }

    /**
     * «بدون ملاحظة» — the requester answered the question by declining it.
     *
     * Reached from the note step and from editing a note already written, where
     * it means "remove it". Both end at the review with the stage marked
     * resolved, so neither can ask again.
     */
    private function resolveNoteAsOmitted(string $chatId, ?string $username): void
    {
        $conversation = $this->conversations->current($chatId);
        $attributes = $conversation?->collected['attributes'] ?? null;
        if ($conversation === null || ! is_array($attributes) || ! $this->isNoteStep((string) $conversation->step)) {
            $this->sendCustomerMessage($chatId, $this->messages->unknown());

            return;
        }

        unset($attributes['note']);
        $this->showReview(
            $chatId,
            (string) $conversation->command,
            $attributes,
            $username ?? (isset($conversation->collected['sender_username']) ? (string) $conversation->collected['sender_username'] : null),
            noteResolved: true,
        );
    }

    /**
     * A note the requester typed.
     *
     * Refused when too long and never cut: the note is their own words, and a
     * truncated one is something the operator reads that the requester did not
     * write. Refusal leaves the step where it is so the next message is still
     * understood as the note.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function captureNote(string $chatId, IntakeConversation $conversation, array $attributes, string $text): void
    {
        try {
            $note = $this->validator->validateNote($text);
        } catch (\InvalidArgumentException) {
            $this->sendCustomerMessage($chatId, $this->messages->noteTooLong(IntakeValidator::NOTE_LIMIT), $this->noteKeyboard());

            return;
        }

        if ($note === '') {
            // Whitespace, or a message that trims to nothing. Treated as the
            // button: the requester answered, and the answer is no note.
            unset($attributes['note']);
        } else {
            $attributes['note'] = $note;
        }

        $this->showReview(
            $chatId,
            (string) $conversation->command,
            $attributes,
            isset($conversation->collected['sender_username']) ? (string) $conversation->collected['sender_username'] : null,
            noteResolved: true,
        );
    }

    private function isNoteStep(string $step): bool
    {
        return $step === self::STEP_NOTE || $step === self::STEP_EDIT_NOTE;
    }

    /** @return array<int,array<int,array<string,string>>> */
    private function noteKeyboard(): array
    {
        return [
            [['text' => '⏭️ '.IntakeMessageCatalog::NO_NOTE, 'callback_data' => self::CALLBACK_SKIP_NOTE]],
            [['text' => '❌ إلغاء', 'callback_data' => 'rv:cancel']],
        ];
    }

    private function confirmReview(string $chatId, IntakeParticipant $participant, ?string $updateId = null): void
    {
        $conversation = $this->conversations->current($chatId);
        $attributes = $conversation?->collected['attributes'] ?? null;
        if ($conversation === null || $conversation->step !== 'review' || ! is_array($attributes)) {
            $this->answerStaleConfirm($chatId, $conversation);

            return;
        }

        // A keyboard from before this copy was approved is not consent. Keep
        // every draft answer and redraw the current notice, never file it.
        if ($conversation->command === 'new_activation'
            && ($conversation->collected['activation_notice_version'] ?? null) !== NewActivationNotice::VERSION) {
            $this->showReview($chatId, 'new_activation', $attributes,
                $conversation->collected['sender_username'] ?? null, true);

            return;
        }

        if (! $this->claimConversationStep($conversation, 'review', 'submitting')) {
            return;
        }

        if ($conversation->command === 'new_activation') {
            $attributes['_activation_notice_version'] = NewActivationNotice::VERSION;
        }
        $duplicate = $this->openDuplicateFor($attributes);
        $override = $attributes['_notice_duplicate_override'] ?? null;
        if ($duplicate !== null && is_array($override)
            && ($override['duplicate_id'] ?? null) === (int) $duplicate->id
            && ($override['attributes_hash'] ?? null) === $this->noticeDraftHash($attributes)) {
            $duplicate = null;
        }
        if ($duplicate !== null) {
            $owned = $duplicate->sender_telegram_id === $chatId;
            $this->conversations->startWith($chatId, (string) $conversation->command, 'duplicate', [
                'attributes' => $attributes,
                'sender_username' => $conversation->collected['sender_username'] ?? null,
                'duplicate_id' => $duplicate->id,
                'duplicate_owned' => $owned,
            ]);
            $this->sendCustomerMessage($chatId, $this->messages->duplicateWarning($duplicate, $owned), $this->duplicateKeyboard($owned), about: $duplicate);

            return;
        }

        /*
         * The conversation is not spent until the request exists.
         *
         * `claimConversationStep()` above moved it out of `review` before any of
         * this ran, which is what stops a double tap becoming two requests — and
         * it also meant that a write which threw left the conversation parked in
         * `submitting` forever. The person got no reply at all (the webhook
         * logs the exception and answers 200), and their next tap on the same
         * button fell through to "لم أفهم طلبك", because the step was no longer
         * `review`. Their answers were still in the row; nothing could reach
         * them.
         *
         * So the claim is released on the way out. Not swallowed: the failure is
         * logged with enough structure to diagnose, and the person is told
         * something true instead of something confusing.
         */
        try {
            $this->finalize($chatId, $participant, $attributes, isset($conversation->collected['sender_username']) ? (string) $conversation->collected['sender_username'] : null, $updateId);
        } catch (Throwable $e) {
            $this->recoverFromFailedSubmission($chatId, $conversation, 'review', 'rv:send', $e, $updateId);
        }
    }

    /**
     * Put the conversation back where the sender can retry, and say so.
     *
     * Whether it can be put back is the whole question, and the answer is a
     * fact rather than a judgement: `finalize()` deletes the conversation once
     * the request is committed, so a row still sitting at `submitting` proves
     * nothing was written, and a missing one proves something was. The
     * conditional update asks exactly that and cannot disagree with itself.
     *
     * Getting it wrong in the generous direction is the expensive one — telling
     * somebody to press send again when their request already exists produces a
     * duplicate nobody asked for.
     */
    private function recoverFromFailedSubmission(
        string $chatId,
        IntakeConversation $conversation,
        string $restoreStep,
        string $callbackData,
        Throwable $e,
        ?string $updateId,
    ): void {
        $restored = $this->claimConversationStep($conversation, 'submitting', $restoreStep);

        $this->logSubmissionFailure(
            $conversation,
            $callbackData,
            $e,
            $updateId,
            $restored ? 'submission_persist' : 'post_persist',
        );

        if (! $restored) {
            $this->sendCustomerMessage($chatId, $this->messages->submissionRecordedWithoutConfirmation());

            return;
        }

        // Back to the screen they were on, keyboard included. Restoring the
        // step without resending the buttons would leave a message whose only
        // controls belong to a screen the conversation has left.
        $this->sendCustomerMessage(
            $chatId,
            $this->messages->submissionTemporaryFailure(),
            $restoreStep === 'duplicate'
                ? $this->duplicateKeyboard((bool) ($conversation->collected['duplicate_owned'] ?? false))
                : $this->reviewKeyboard((string) $conversation->command),
        );
    }

    /**
     * Enough to diagnose the next one, and nothing that should not leave the
     * server.
     *
     * The driver's message is never logged whole: for a duplicate-key error it
     * embeds the offending value, which here would be an account number. Only
     * the identifier it names — a column or a key — is pulled out, so the line
     * says which constraint refused without saying what was refused.
     *
     * Also absent: the Telegram payload, the free-text problem description, the
     * sender's label, and the query bindings.
     */
    private function logSubmissionFailure(
        IntakeConversation $conversation,
        string $callbackData,
        Throwable $e,
        ?string $updateId,
        string $stage,
    ): void {
        $context = [
            'update_id' => $updateId,
            'stage' => $stage,
            'command' => (string) $conversation->command,
            'callback' => $callbackData,
            'exception_class' => $e::class,
        ];

        if ($e instanceof QueryException) {
            $info = $e->errorInfo ?? [];
            $context['sqlstate'] = isset($info[0]) ? (string) $info[0] : null;
            $context['driver_code'] = isset($info[1]) ? (int) $info[1] : null;
            $context['constraint'] = $this->constraintNameFrom(isset($info[2]) ? (string) $info[2] : '');
        }

        Log::error('intake.telegram.submission_failed', $context);
    }

    /** The column or key a driver message names, and never the value it carried. */
    private function constraintNameFrom(string $driverMessage): ?string
    {
        foreach (["/column '([^']+)'/", "/for key '([^']+)'/", '/constraint: ([A-Za-z0-9_.]+)/'] as $pattern) {
            if (preg_match($pattern, $driverMessage, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * A send tap that arrives when there is no review screen to send.
     *
     * Three different situations that all used to answer "لم أفهم طلبك" — the
     * message for text the bot could not parse, which on a button is never the
     * reason and reads as though the request vanished.
     */
    private function answerStaleConfirm(string $chatId, ?IntakeConversation $conversation): void
    {
        // Still being written by the tap before this one. Telegram redelivers a
        // callback it thinks went unanswered, so this is the ordinary shape of a
        // retry, not just an impatient second press.
        if ($conversation !== null && $conversation->step === 'submitting') {
            $this->sendCustomerMessage($chatId, $this->messages->submissionInProgress());

            return;
        }

        // No conversation at all: it was completed, which for this button means
        // the request went through. Bounded to the conversation's own lifetime
        // so a button rediscovered tomorrow does not claim yesterday's request.
        $recent = $this->lastSubmissionFrom($chatId);
        if ($conversation === null && $recent !== null) {
            $this->sendCustomerMessage($chatId, $this->messages->alreadySubmitted($recent));

            return;
        }

        $this->sendCustomerMessage($chatId, $this->messages->unknown());
    }

    private function lastSubmissionFrom(string $chatId): ?IntakeSubmission
    {
        $minutes = (int) $this->config->get('starlink_intake.conversation_ttl_minutes', 15);

        return IntakeSubmission::query()
            ->where('sender_telegram_id', $chatId)
            ->where('created_at', '>=', now()->subMinutes($minutes))
            ->latest('id')
            ->first();
    }

    private function claimConversationStep(IntakeConversation $conversation, string $expected, string $next): bool
    {
        return IntakeConversation::where('id', $conversation->id)
            ->where('step', $expected)
            ->update(['step' => $next]) === 1;
    }

    /** The duplicate override is consent for exactly this draft and record. */
    private function noticeDraftHash(array $attributes): string
    {
        unset($attributes['_activation_notice_version'], $attributes['_notice_duplicate_override']);
        ksort($attributes);

        return hash('sha256', json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $attributes */
    private function openDuplicateFor(array $attributes): ?IntakeSubmission
    {
        $identifier = (string) ($attributes['identifier_value'] ?? '');
        if ($identifier === '') {
            return null;
        }

        // Intentionally cross-command: one open work item for the same device
        // should be visible before creating another request of any type.
        return IntakeSubmission::where('identifier_value', $identifier)
            ->whereNotIn('status', [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE])
            ->orderByDesc('id')
            ->first();
    }

    private function showDuplicateStatus(string $chatId): void
    {
        $conversation = $this->conversations->current($chatId);
        $duplicateId = (int) ($conversation?->collected['duplicate_id'] ?? 0);
        $duplicate = IntakeSubmission::find($duplicateId);
        if ($conversation === null || $conversation->step !== 'duplicate' || $duplicate === null || $duplicate->sender_telegram_id !== $chatId) {
            $this->sendCustomerMessage($chatId, $this->messages->inquiryNotFound());

            return;
        }

        /*
         * The choice is redrawn with the answer.
         *
         * The wizard draws every state onto one message, so sending the status
         * without the keyboard would replace the three buttons with none — and
         * "view the open request" would become the way to lose the ability to
         * file anyway. Looking at something is not a decision about it.
         */
        $this->sendCustomerMessage(
            $chatId,
            $this->messages->statusInquiry($duplicate),
            $this->duplicateKeyboard((bool) ($conversation->collected['duplicate_owned'] ?? false)),
            about: $duplicate,
        );
    }

    private function createDuplicateAnyway(string $chatId, IntakeParticipant $participant, ?string $updateId = null): void
    {
        $conversation = $this->conversations->current($chatId);
        $attributes = $conversation?->collected['attributes'] ?? null;
        if ($conversation === null || $conversation->step !== 'duplicate' || ! is_array($attributes)) {
            $this->answerStaleConfirm($chatId, $conversation);

            return;
        }

        if ($conversation->command === 'new_activation'
            && ($attributes['_activation_notice_version'] ?? null) !== NewActivationNotice::VERSION) {
            $attributes['_notice_duplicate_override'] = [
                'duplicate_id' => (int) ($conversation->collected['duplicate_id'] ?? 0),
                'attributes_hash' => $this->noticeDraftHash($attributes),
            ];
            $this->showReview($chatId, 'new_activation', $attributes,
                $conversation->collected['sender_username'] ?? null, true);

            return;
        }

        if (! $this->claimConversationStep($conversation, 'duplicate', 'submitting')) {
            return;
        }

        // The same claim, the same write and therefore the same recovery as the
        // review button. This path was equally able to strand a conversation in
        // `submitting`; leaving it out would have fixed the failure people
        // happened to report and not the one they happened not to.
        try {
            $this->finalize($chatId, $participant, $attributes, isset($conversation->collected['sender_username']) ? (string) $conversation->collected['sender_username'] : null, $updateId);
        } catch (Throwable $e) {
            $this->recoverFromFailedSubmission($chatId, $conversation, 'duplicate', 'dup:create', $e, $updateId);
        }
    }

    private function keyboardForStep(string $command, string $step): ?array
    {
        if ($this->isNoteStep($step)) {
            return $this->noteKeyboard();
        }

        if (in_array($step, ['ask_priority', 'edit_priority'], true)) {
            return $this->priorityKeyboard();
        }

        if ($command !== 'new_activation') {
            return null;
        }

        return match ($step) {
            'ask_package', 'edit_package' => $this->packageKeyboard(),
            'ask_book_number', 'edit_book_number' => [[['text' => BookNumber::NONE_LABEL, 'callback_data' => 'na:book:none']]],
            default => null,
        };
    }

    private function packageKeyboard(): array
    {
        return [
            [['text' => 'باقة 100 GB', 'callback_data' => 'na:package:100gb']],
            [['text' => 'الباقة المفتوحة', 'callback_data' => 'na:package:unlimited']],
        ];
    }

    private function priorityKeyboard(): array
    {
        return [
            [['text' => 'عاجل جداً', 'callback_data' => 'rq:priority:critical']],
            [['text' => 'عاجل', 'callback_data' => 'rq:priority:urgent']],
            [['text' => 'مرتفع', 'callback_data' => 'rq:priority:high']],
            [['text' => 'عادي', 'callback_data' => 'rq:priority:normal']],
            [['text' => 'منخفض', 'callback_data' => 'rq:priority:low']],
        ];
    }

    /**
     * The one surface that had been kept current, now reading the same list as
     * the other three so it cannot drift ahead of them again.
     *
     * @return array<int,array<int,array<string,string>>>
     */
    private function mainMenuKeyboard(): array
    {
        $rows = [];
        foreach (PublicRequestTypes::all() as $type) {
            $rows[] = [['text' => $type['menu'], 'callback_data' => $type['callback']]];
        }
        // Lookups rather than requests, so they sit after them.
        $rows[] = [['text' => '🔎 الاستعلام عن طلب', 'callback_data' => 'menu:status']];
        $rows[] = [['text' => '🔎 استعلام عن جهاز', 'callback_data' => 'menu:device']];
        $rows[] = [['text' => '📋 أجهزتي', 'callback_data' => 'menu:devices']];

        return $rows;
    }

    /** @return array<int,array<int,array<string,string>>> */
    private function reviewKeyboard(string $command): array
    {
        if ($command === 'new_activation') {
            return [
                [['text' => NewActivationNotice::ACCEPT, 'callback_data' => 'rv:send']],
                [['text' => '✏️ تعديل البيانات', 'callback_data' => 'rv:edit_menu']],
                [['text' => NewActivationNotice::CANCEL, 'callback_data' => 'rv:cancel']],
            ];
        }

        $sendText = match ($command) {
            'fault' => '✅ إرسال البلاغ',
            'plan_change' => '✅ تأكيد طلب تغيير الباقة',
            default => '✅ إرسال الطلب',
        };

        return [
            [['text' => $sendText, 'callback_data' => 'rv:send']],
            [['text' => '✏️ تعديل البيانات', 'callback_data' => 'rv:edit_menu']],
            [['text' => '❌ إلغاء', 'callback_data' => 'rv:cancel']],
        ];
    }

    /** @return array<int,array<int,array<string,string>>> */
    private function approvalPackageKeyboard(int $submissionId, int $revision): array
    {
        $submission = IntakeSubmission::query()->find($submissionId);
        $selection = is_array($submission?->payload) ? ($submission->payload['commercial_selection'] ?? null) : null;
        if (is_array($selection)) {
            return [[['text' => '✅ الموافقة على '.$selection['plan_name_ar'], 'callback_data' => ApprovalCallback::package($submissionId, 'commercial', $revision)]]];
        }

        return [
            [['text' => 'باقة 100 GB', 'callback_data' => ApprovalCallback::package($submissionId, '100gb', $revision)]],
            [['text' => 'الباقة المفتوحة', 'callback_data' => ApprovalCallback::package($submissionId, 'unlimited', $revision)]],
        ];
    }

    /** @param  array<string,mixed>  $attributes  the review being edited */
    private function editKeyboard(string $command, array $attributes): array
    {
        return match ($command) {
            'new_activation' => $this->newActivationEditKeyboard($attributes),
            'fault' => [
                [['text' => 'رقم الجهاز', 'callback_data' => 'rv:edit:identifier']],
                [['text' => 'وصف المشكلة', 'callback_data' => 'rv:edit:problem']],
                [['text' => 'الأولوية', 'callback_data' => 'rv:edit:priority']],
                [['text' => 'الملاحظة', 'callback_data' => 'rv:edit:note']],
                [['text' => '❌ إلغاء', 'callback_data' => 'rv:cancel']],
            ],
            // The note is the only thing a plan change lets its requester edit.
            'plan_change' => [
                [['text' => 'الملاحظة', 'callback_data' => 'rv:edit:note']],
                [['text' => '❌ إلغاء', 'callback_data' => 'rv:cancel']],
            ],
            // Every other type, including the three with no editable data
            // fields: the note is still theirs to change before they send.
            default => [
                [['text' => 'رقم الجهاز', 'callback_data' => 'rv:edit:identifier']],
                [['text' => 'الأولوية', 'callback_data' => 'rv:edit:priority']],
                [['text' => 'الملاحظة', 'callback_data' => 'rv:edit:note']],
                [['text' => '❌ إلغاء', 'callback_data' => 'rv:cancel']],
            ],
        };
    }

    /**
     * @param  array<string,mixed>  $attributes
     * @return array<int,array<int,array<string,string>>>
     */
    private function newActivationEditKeyboard(array $attributes): array
    {
        $rows = [
            [['text' => 'رقم الجهاز', 'callback_data' => 'rv:edit:identifier']],
            [['text' => 'الجهة', 'callback_data' => $this->workflowGate->enabled() ? 'rv:edit:entity' : 'rv:edit:customer_party']],
        ];
        if ($this->workflowGate->enabled()) {
            $rows[] = [['text' => 'الجهة الفرعية', 'callback_data' => 'rv:edit:distribution_place']];
        }

        $rows[] = [['text' => 'اسم العميل', 'callback_data' => 'rv:edit:holder_name']];
        if ($this->reviewAsksBookNumber($attributes)) {
            $rows[] = [['text' => 'رقم الكتاب', 'callback_data' => 'rv:edit:book_number']];
        }

        return array_merge($rows, [
            [['text' => 'الأولوية', 'callback_data' => 'rv:edit:priority']],
            [['text' => 'الملاحظة', 'callback_data' => 'rv:edit:note']],
            [['text' => '❌ إلغاء', 'callback_data' => 'rv:cancel']],
        ]);
    }

    /**
     * Whether the review in hand was asked «رقم الكتاب» — answered with a
     * reference or with «لا يوجد كتاب». The menu row and the edit gate read
     * this one answer.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function reviewAsksBookNumber(array $attributes): bool
    {
        return in_array($attributes['book_number_status'] ?? null, [BookNumber::NONE, BookNumber::PROVIDED], true);
    }

    /** @return array<int,array<int,array<string,string>>> */
    private function duplicateKeyboard(bool $owned): array
    {
        $rows = [];
        if ($owned) {
            $rows[] = [['text' => '🔎 عرض حالة الطلب', 'callback_data' => 'dup:status']];
        }
        $rows[] = [['text' => '➕ إنشاء طلب جديد رغم ذلك', 'callback_data' => 'dup:create']];
        $rows[] = [['text' => '❌ إلغاء', 'callback_data' => 'dup:cancel']];

        return $rows;
    }

    /**
     * Which classification a legacy-path request is filed against, or null.
     *
     * Two sources, in this order, and no third:
     *
     *  1. `classification_id` in the wizard's attributes. The workflow-gated
     *     `/جديد` collects it and authorises it against
     *     `IntakeHierarchyService::classificationsFor()` before it ever reaches
     *     here, so it is an explicit, already-checked choice. Re-read from the
     *     database rather than trusted as an id, because a conversation is a
     *     stored row that can be replayed and a classification can be retired
     *     between the choice and the write.
     *  2. The participant's own single classification, which is what a sender
     *     and a single-classification operator have and is exactly the previous
     *     behaviour for them.
     *
     * Null when neither answers, and the caller refuses. Deliberately NOT
     * "the operator's first classification": that is the guess this method
     * exists to prevent.
     */
    private function resolveLegacyDestination(IntakeParticipant $participant, array $attributes): ?Classification
    {
        $fromWizard = $attributes['classification_id'] ?? null;
        if (is_numeric($fromWizard) && (int) $fromWizard > 0) {
            $chosen = Classification::query()
                ->where('is_active', true)
                ->find((int) $fromWizard);
            if ($chosen !== null) {
                return $chosen;
            }
        }

        return $participant->classification;
    }

    /** @param array<string,mixed> $attributes */
    private function finalize(string $chatId, IntakeParticipant $participant, array $attributes, ?string $username = null, ?string $updateId = null): void
    {
        $noticeAccepted = ($attributes['_activation_notice_version'] ?? null) === NewActivationNotice::VERSION;
        // Entity-bound requests are created by the shared service, not here.
        // That is the whole point of it: the readiness gate, the place
        // re-authorisation, the attribution and the routing then happen once,
        // in one place, whichever surface the request came from.
        //
        // Checked BEFORE the NewActivationData round-trip below, which rebuilds
        // `$attributes` from a fixed field list and would drop the resolved
        // place and its code on the way through. The command handler has
        // already validated the same data through NewActivationData, so
        // nothing is skipped by taking this exit first.
        /*
         * Every initiator, not only the ones holding an `intake_senders` row.
         *
         * This used to read `&& $participant->sender !== null`, from when a
         * sender was the only person who could file anything. A classification
         * supervisor and an operator both have `sender` null by design — that
         * table is the Telegram chat allow-list for senders, and giving them a
         * row would hand them a second, weaker route to authority they already
         * hold — so both silently fell through to the legacy write below.
         *
         * That write is not a slower path to the same row. It never calls
         * `authorizeExistingAccount()`, so an existing-account request was
         * filed against **any** account number the initiator typed, with no
         * check that the account was inside their scope; and it wrote
         * `classification_id` from the person rather than from the account,
         * leaving `entity_id` and `distribution_place_id` null — a request with
         * a genuinely unknown destination.
         *
         * The gate is now the feature flag alone. `finalizeEntityBound()`
         * resolves the initiator itself and refuses plainly when it cannot,
         * which is the right answer for a chat that reaches this point without
         * a usable platform identity — the legacy path accepted it.
         */
        if ($this->entityBound->enabled()) {
            $this->finalizeEntityBound($chatId, $attributes, $username, $updateId);

            return;
        }

        /*
         * The destination, resolved before anything is written, and never null.
         *
         * This used to be read straight off the participant at the moment of
         * the write:
         *
         *     classification_id = $participant->classificationId
         *     owner_operator_id = primaryOperatorFor($participant->classification)
         *
         * `IntakeParticipant::fromOperator()` reports null for both whenever an
         * operator serves anything other than exactly ONE active classification
         * — correctly, because there is no single one to name and picking the
         * first would file the request against a branch nobody chose. So a
         * multi-classification operator produced a row with both columns null,
         * and was told «تم استلام طلبك».
         *
         * That row is not a degraded request, it is an invisible one:
         * `operatorsForSubmission()` finds no operators for a null
         * classification and then falls back to the owner, which is also null,
         * so nobody is notified; and `operatorCanManage()` has no
         * classification to check and falls back to the owner column, so no
         * operator may act on it. Only an administrator, who has no reason to
         * be looking.
         *
         * Nothing about it is new — what changed is that assigning several
         * classifications is now one save on the operator screen, so operators
         * serving more than one stopped being rare.
         *
         * Resolved rather than guessed: an explicit `classification_id` in the
         * wizard's own attributes wins, because the workflow-gated wizard
         * collected it and already authorised it against
         * `IntakeHierarchyService::classificationsFor()`. Only when the wizard
         * carries none does the participant's single classification stand in.
         * Neither available is a refusal, not a null write.
         */
        $classification = $this->resolveLegacyDestination($participant, $attributes);

        /*
         * Scoped to OPERATORS, deliberately.
         *
         * A sender or a supervisor whose own record carries no classification
         * produces the same orphan row, and it is the same defect — but it is
         * their record that is misconfigured, not their role, and refusing them
         * here would take a live sender workflow offline the next morning for a
         * data problem an administrator can fix in one click. That is a product
         * decision and not a bug fix, so it is reported rather than taken.
         *
         * An operator is different in kind: nothing is misconfigured. Serving
         * several classifications is exactly what the role is for, and the
         * platform now assigns them in one save, so this is the ORDINARY state
         * rather than a broken one — and it is the state that produced a
         * request nobody could see.
         */
        if ($classification === null && $participant->type === 'operator') {
            $this->closeConversation($chatId);
            $this->sendCustomerMessage($chatId, $this->messages->noClassificationAccess());

            return;
        }

        if ((string) $attributes['command'] === 'new_activation' && $this->workflowGate->enabled()) {
            try {
                // The RESOLVED classification, not the participant's. They are
                // the same thing for a sender and for a single-classification
                // operator; where they differ, the wizard's own authorised
                // choice is the one that means something.
                if ($classification === null) {
                    // Unchanged for a sender: the workflow-gated shape needs a
                    // classification and there is none, which is exactly what
                    // `incompleteActivationData()` has always said here.
                    throw new \InvalidArgumentException('missing_classification');
                }
                $attributes = NewActivationData::fromArray($attributes, $this->validator)
                    ->withClassification($classification)
                    ->toWizardAttributes();
            } catch (\InvalidArgumentException) {
                $this->closeConversation($chatId);
                $this->sendCustomerMessage($chatId, $this->messages->incompleteActivationData());

                return;
            }
        }

        $submission = new IntakeSubmission(array_diff_key($attributes, array_flip(['_activation_notice_version', '_notice_duplicate_override'])));
        $submission->reference = $this->references->generate();
        $submission->sender_telegram_id = $chatId;
        $submission->sender_label = $participant->label;
        $submission->sender_username = $username;
        // Who filed it, as a person rather than a chat. Resolved from the exact
        // chat id and nothing else, and left null when the chat is not linked
        // to a platform user — an unattributed request is readable and honest,
        // a guessed one is neither. This is what `طلباتي` reads, so a request
        // filed here and one filed on the web answer to the same owner.
        $submission->created_by_user_id = $this->senderIdentities
            ->fromTelegramChat($chatId)['identity']?->user->getKey();
        if ($noticeAccepted && $submission->command === 'new_activation') {
            $submission->payload = array_merge($submission->payload ?? [], ['activation_notice_consent' => NewActivationNotice::receipt($submission->created_by_user_id, 'telegram')]);
        }
        $submission->classification_id = $classification?->id;
        // party_name_snapshot is the historical text column; it keeps recording
        // the name so old rows and new ones read the same way.
        $submission->party_name_snapshot = $classification?->name;
        // Nobody's, for a type that is not Operator work (New Activation).
        $submission->owner_operator_id = IntakeSubmission::isOperatorWork((string) $attributes['command'])
            ? $this->routing->autoOwnerFor($classification)?->id
            : null;
        $submission->status = IntakeSubmission::STATUS_PENDING;

        $command = (string) $attributes['command'];

        /*
         * The gate is the registry's, on this path too.
         *
         * This is the legacy finalize — `entity_bound.enabled` defaults to
         * false, so it is not dead code, and a gate applied only to
         * `finalizeEntityBound()` would have left whichever surface the flag
         * happens to select routing unapproved work to an Operator.
         */
        if (! $this->registry->requiresSupervisorApproval($command)) {
            $submission->approval_status = IntakeSubmission::APPROVAL_NOT_REQUIRED;
            $submission->save();
            $this->forwarder->forward($submission);
            $this->operators->notifyNewSubmission($submission);
            $this->closeConversation($chatId);
            $this->rememberConfirmationMessage(
                $submission,
                $this->sendFiledRequestMessage($chatId, $submission, $this->messages->confirmationFor($submission)),
            );

            return;
        }

        $submission->approval_status = IntakeSubmission::APPROVAL_PENDING;
        $submission->approval_requested_at = now();
        $submission->save();
        $this->closeConversation($chatId);

        $supervisor = $participant->supervisor ?? ($participant->sender !== null ? $this->approval->senderSupervisor($participant->sender) : null);
        if ($supervisor !== null) {
            /*
             * The requester IS the Classification Supervisor for their own
             * request, so there is nobody above them to ask. Unchanged for New
             * Activation: the bot asks THEM for the package, and that choice is
             * the approval.
             *
             * For a request whose approval carries no package there is nothing
             * left to ask, so the equivalent is to commit it — through the
             * trusted path, which attributes the approval to the person without
             * fabricating a self-approval row.
             */
            if ($this->registry->approvalSelectsPackage($command)) {
                $this->rememberConfirmationMessage(
                    $submission,
                    $this->renderCustomer($chatId, $this->messages->askPackage($submission), $this->approvalPackageKeyboard($submission->id, (int) $submission->command_revision)),
                );

                return;
            }

            $this->rememberConfirmationMessage(
                $submission,
                $this->sendFiledRequestMessage($chatId, $submission, $this->messages->confirmationFor($submission)),
            );
            $this->approveOwnGatedRequest($chatId, $submission);

            return;
        }

        $this->approval->requestApproval($submission);
        $this->rememberConfirmationMessage(
            $submission,
            $this->sendFiledRequestMessage($chatId, $submission, $this->messages->approvalPendingForSender($submission)),
        );
    }

    /**
     * Commit a trusted initiator's own gated request, with no package step.
     *
     * Kept here rather than inlined twice because both finalize paths need it
     * and the failure mode is quiet: a trusted request that is neither approved
     * nor sent to a supervisor simply sits `pending` forever, looking filed to
     * the requester and invisible to everyone else. If the commit is refused
     * the request falls back to the ordinary route and a supervisor is asked,
     * which is the safe direction.
     */
    private function approveOwnGatedRequest(string $chatId, IntakeSubmission $submission): void
    {
        $actor = $this->senderIdentities->fromTelegramChat($chatId)['identity']?->user;

        if ($actor === null) {
            Log::warning('intake.approval.trusted_direct_refused', [
                'submission_id' => $submission->getKey(),
                'command' => $submission->command,
                'status' => null,
            ]);
            $this->approval->requestApproval($submission->refresh());

            return;
        }

        // The web files through the same method, so a Supervisor's own stop
        // settles identically whichever surface they used.
        $this->approval->settleTrustedOwnRequest($actor, $submission);
    }

    /**
     * The Classification the routing fixed for this chat — an Operator's
     * choice, or their only one — or null for a Sender and a Supervisor.
     */
    private function chosenClassificationOf(string $chatId): ?int
    {
        $chosen = $this->conversations->current($chatId)?->selected_classification_id;

        return $chosen === null ? null : (int) $chosen;
    }

    /**
     * Anchor later status updates onto the message the requester actually saw.
     *
     * Post-commit and best-effort by design: the request already exists and
     * was confirmed, and losing this write only degrades a future update to
     * the plain send every pre-anchor row gets anyway.
     */
    private function rememberConfirmationMessage(IntakeSubmission $submission, ?int $messageId): void
    {
        if ($messageId === null) {
            return;
        }

        $submission->forceFill(['confirmation_telegram_message_id' => $messageId])->saveQuietly();
    }

    /**
     * The entity-bound finish: hand the collected answers to the shared
     * service and report whatever it decided.
     *
     * The one piece of Telegram-specific behaviour kept here is the package
     * keyboard shown when the sender is also the supervisor for their own
     * request — that is a chat affordance, not a routing rule, so the service
     * marks the request as awaiting approval and this decides how to ask.
     *
     * @param  array<string,mixed>  $attributes
     */
    private function finalizeEntityBound(string $chatId, array $attributes, ?string $username, ?string $updateId = null): void
    {
        $resolved = $this->senderIdentities->fromTelegramChat($chatId);
        $identity = $resolved['identity'];
        if ($identity === null) {
            $this->closeConversation($chatId);
            $this->sendCustomerMessage($chatId, $this->messages->entityBoundSetupIncomplete());

            return;
        }

        $command = (string) $attributes['command'];
        // The registry's gate, so this surface and the web cannot disagree.
        $isGated = $this->registry->requiresSupervisorApproval($command);
        $selectsPackage = $this->registry->approvalSelectsPackage($command);
        /*
         * A supervisor's own request has no supervisor to route to.
         *
         * `senderSupervisor()` answers "who approves this sender's work", and
         * for a classification supervisor filing their own request the answer
         * would be themselves. Self-approval is not a control, so the lookup is
         * skipped and the request follows the no-supervisor path — the same one
         * a sender whose classification has no supervisor already takes.
         */
        $supervisor = $isGated && $identity->sender !== null
            ? $this->approval->senderSupervisor($identity->sender)
            : null;
        $trustedInitiator = $isGated && $identity->isTrustedInitiator();

        $result = $this->senderRequests->submit(
            $identity,
            $command,
            $attributes + ['sender_username' => $username],
            (string) ($attributes['place_public_code'] ?? ''),
            null,
            SenderRequestSubmissionService::SOURCE_TELEGRAM,
            // The bot has already shown the duplicate screen and the sender
            // chose to continue; re-applying the guard here would refuse the
            // request they just confirmed.
            allowDuplicate: true,
            deferApprovalRequest: $supervisor !== null || $trustedInitiator,
            // The branch the wizard resolved, carried through rather than
            // guessed here. Without it the submission falls back to the
            // sender's compatibility Entity, which for anybody covering two
            // branches is whichever one happens to sort first.
            entityId: isset($attributes['entity_id']) ? (int) $attributes['entity_id'] : null,
            // The Classification an Operator filed inside — read off the
            // routing state, not the answers, and held against the branch
            // once more at the write.
            classificationId: $this->chosenClassificationOf($chatId),
        );

        $this->closeConversation($chatId);

        if ($result['submission'] === null) {
            if ($result['error'] === SenderRequestSubmissionService::ERR_NOT_READY) {
                $this->reportTechnicallyUnavailable($chatId, $identity, $command, $result, $updateId);

                return;
            }

            /*
             * The serial decision table's refusals get their own words: the
             * generic "check the place code" copy below describes a routing
             * problem, and none of these is one. Case B names the requester's
             * own device's status and never the account's internal notes —
             * this is the requester's chat (`SerialResolution::forRequester()`).
             */
            $refusal = $result['refusal'] ?? null;
            $serialReply = match ($result['error']) {
                SenderRequestSubmissionService::ERR_SERIAL_INVALID => $this->messages->invalidIdentifier(),
                SenderRequestSubmissionService::ERR_SERIAL_NOT_ELIGIBLE => $this->messages->serialNotEligible(
                    $refusal?->forRequester()['service_status'],
                ),
                SenderRequestSubmissionService::ERR_SERIAL_FOREIGN => $this->messages->serialForeignEntity(),
                SenderRequestSubmissionService::ERR_SERIAL_DUPLICATE => $this->messages->serialDuplicate(),
                SenderRequestSubmissionService::ERR_SERIAL_IN_FLIGHT => $this->messages->serialInFlight(),
                default => null,
            };
            /*
             * The plan change's two refusals. The conversation is already
             * closed, so both say to start again — the requester confirmed
             * one change and is never filed for the other.
             */
            $planChangeReply = match ($result['error']) {
                SenderRequestSubmissionService::ERR_PLAN_CHANGE_CHANGED => $this->messages->planChangeIntentChanged(),
                SenderRequestSubmissionService::ERR_PLAN_CHANGE_UNSUPPORTED => $this->messages->planChangePackageUnknownAtSubmit(),
                default => null,
            };
            /*
             * The device already holds the state this asks for — checked at the
             * write, so it can be news after the wizard's own question passed
             * (a sync moved the device in between). Named in the estate's word.
             */
            if ($result['error'] === SenderRequestSubmissionService::ERR_ALREADY_IN_STATE) {
                $held = ServiceStatus::match((string) ($result['service_status'] ?? ''));
                if ($held !== null) {
                    $planChangeReply = $this->messages->deviceAlreadyInStateAtSubmit($held);
                }
            }
            if ($planChangeReply !== null) {
                Log::info('intake.telegram.submission_refused', [
                    'update_id' => $updateId,
                    'actor_type' => $identity->initiatorType,
                    'user_id' => $identity->user->getKey(),
                    'command' => $command,
                    'stage' => 'plan_change_intent',
                    'reason_code' => (string) $result['error'],
                ]);
                $this->sendCustomerMessage($chatId, $planChangeReply);

                return;
            }

            if ($serialReply !== null) {
                Log::info('intake.telegram.submission_refused', [
                    'update_id' => $updateId,
                    'actor_type' => $identity->initiatorType,
                    'user_id' => $identity->user->getKey(),
                    'command' => $command,
                    'stage' => 'serial_probe',
                    'reason_code' => (string) $result['error'],
                ]);
                $this->sendCustomerMessage($chatId, $serialReply);

                return;
            }

            $this->reportSubmissionRefused(
                $chatId,
                $identity,
                $command,
                (string) $result['error'],
                isset($result['resolution']) ? (string) $result['resolution'] : null,
                $updateId,
            );

            return;
        }

        $submission = $result['submission'];

        $selfSettles = ($supervisor !== null
                && (int) $supervisor->classification_id === (int) $submission->classification_id)
            || ($trustedInitiator && $this->ownRequests->settles($identity, $submission));

        if (($supervisor !== null || $trustedInitiator) && ! $selfSettles) {
            $this->approval->requestApproval($submission);
        }

        if ($selfSettles) {
            // Unchanged for New Activation: the package choice IS the approval,
            // so the requester is asked for it. Where approval carries no
            // package there is nothing to ask and the request is committed.
            if ($selectsPackage) {
                $this->rememberConfirmationMessage(
                    $submission,
                    $this->renderCustomer($chatId, $this->messages->askPackage($submission), $this->approvalPackageKeyboard($submission->id, (int) $submission->command_revision)),
                );

                return;
            }

            $this->rememberConfirmationMessage(
                $submission,
                $this->sendFiledRequestMessage($chatId, $submission, $this->messages->confirmationFor($submission)),
            );
            $this->approveOwnGatedRequest($chatId, $submission);

            return;
        }

        // "Awaiting approval" is what every GATED type is now waiting for, not
        // only New Activation — telling a requester their stop request was
        // filed, when it is sitting in front of a supervisor, is the confusion
        // this copy exists to prevent.
        $this->rememberConfirmationMessage($submission, $this->sendFiledRequestMessage($chatId, $submission, $isGated
            ? $this->messages->approvalPendingForSender($submission)
            : $this->messages->confirmationFor($submission)));
    }

    /**
     * A refusal, explained in the terms the request was actually made in.
     *
     * This branch used to send `placeCodeUnavailable()` for **every** error the
     * submission service returned other than readiness. That is correct for a
     * new activation, which picks its destination by public code, and nonsense
     * for the five existing-account types, which resolve an account number and
     * never see a code.
     *
     * The production report is what it looks like from the other side: a
     * classification supervisor typed `500` into `/fault`, reached a review
     * screen that correctly said «بلاغ عطل», pressed send, and was told to
     * check a six-character code on the «جهتي» page. Nothing in `/fault` asks
     * for a code — `NewActivationCommand` is the only command that uses
     * `RoutesRequestDestination` — so the message described a flow the request
     * was never in. It reads like the request fell into code routing at the
     * last step, which is why it cost a production round trip to diagnose.
     *
     * The wording is now taken from `CommandRegistry`'s destination mode, which
     * is the same authority that decided the flow in the first place. A request
     * type that is account-scoped cannot be explained with place-code copy,
     * because there is no branch left that can reach it.
     */
    private function reportSubmissionRefused(
        string $chatId,
        RequestInitiatorIdentity $identity,
        string $command,
        string $reasonCode,
        ?string $resolutionReason,
        ?string $updateId,
    ): void {
        $accountScoped = $this->registry->isAccountScoped($command);

        /*
         * Its own event, not `request_unavailable`.
         *
         * `request_unavailable` means the service cannot take requests — a
         * disabled gate or an unhealthy estate — and it is the line monitoring
         * should be allowed to treat as an incident. A mistyped account number
         * or an account in another branch is neither. Filing them under the
         * same event would page somebody every time an operator fat-fingers a
         * number, and the alert that matters would be lost in it.
         *
         * `resolution_reason` is the precise predicate from
         * `ExistingAccountResolution`. It is safe here — a machine code, on our
         * server — and a test asserts it never reaches Telegram.
         */
        Log::info('intake.telegram.submission_refused', [
            'update_id' => $updateId,
            'actor_type' => $identity->initiatorType,
            'user_id' => $identity->user->getKey(),
            'command' => $command,
            'destination_mode' => $this->registry->destinationModeFor($command)?->value,
            'stage' => 'submission_refused',
            'reason_code' => $reasonCode,
            'resolution_reason' => $resolutionReason,
        ]);

        $this->sendCustomerMessage($chatId, $accountScoped
            ? $this->messages->accountNumberUnavailable()
            : $this->messages->placeCodeUnavailable());
    }

    /**
     * The estate is broken — say so, claim only what is true, and leave a trace.
     *
     * The three INFO lines this path used to leave said a message had arrived
     * and nothing about why the answer was a refusal, so the production report
     * arrived with no way to tell a disabled feature flag from an unhealthy
     * estate from a scope problem. This names the reason.
     *
     * @param  array{submission:?IntakeSubmission,error:?string,alert_delivered?:bool}  $result
     */
    private function reportTechnicallyUnavailable(
        string $chatId,
        RequestInitiatorIdentity $identity,
        string $command,
        array $result,
        ?string $updateId,
    ): void {
        $alerted = (bool) ($result['alert_delivered'] ?? false);

        Log::warning('intake.telegram.request_unavailable', [
            'update_id' => $updateId,
            'actor_type' => $identity->initiatorType,
            'user_id' => $identity->user->getKey(),
            'command' => $command,
            'stage' => 'submission_readiness',
            'reason_code' => SenderRequestSubmissionService::ERR_NOT_READY,
            'alert_queued' => $alerted,
        ]);

        // Only the variant that matches what actually happened. The estate
        // report's individual reasons stay out of the chat — they name rows in
        // the hierarchy, and a refusal is not a reason to start describing it.
        $this->sendCustomerMessage($chatId, $alerted
            ? $this->messages->entityBoundNotReadyAdminNotified()
            : $this->messages->entityBoundNotReady());
    }

    private function handleInquiry(IntakeParticipant $participant, string $rest): void
    {
        if (trim($rest) === '') {
            $this->sendAside($participant->telegramId, $this->messages->inquiryUsage());

            return;
        }

        $submission = $this->findScopedSubmission($participant, $rest);
        if ($submission === null) {
            $this->sendAside($participant->telegramId, $this->messages->inquiryNotFound());

            return;
        }

        $this->sendAside($participant->telegramId, $this->messages->statusInquiry($submission), about: $submission);
    }

    /**
     * The reference lookup itself, scoped to what this participant may see.
     * Deliberately status-free: pending, awaiting approval, in activation and
     * finished requests all resolve — a reference is valid for the lifetime
     * of its request.
     */
    private function findScopedSubmission(IntakeParticipant $participant, string $rest): ?IntakeSubmission
    {
        $reference = strtoupper(trim($rest));
        if ($reference === '') {
            return null;
        }

        return IntakeSubmission::where('reference', $reference)
            ->when($participant->type === 'party_supervisor', fn ($q) => $q->where('classification_id', $participant->classificationId))
            ->when($participant->type !== 'party_supervisor', fn ($q) => $q->where('sender_telegram_id', $participant->telegramId))
            ->first();
    }

    private function looksLikeReference(string $text): bool
    {
        return ReferenceGenerator::matchesShape($text);
    }

    /**
     * @param  array<int,array<int,array<string,string>>>|null  $inlineKeyboard
     * @return ?int the effective Telegram message id the text landed on —
     *              consumed only by the confirmation anchor; every other
     *              caller ignores it
     */
    private function sendCustomerMessage(
        string $chatId,
        string $text,
        ?array $inlineKeyboard = null,
        ?IntakeSubmission $about = null,
    ): ?int {
        $messageId = $this->renderCustomer($chatId, $text, $inlineKeyboard);

        if (! $this->relayHeld) {
            $this->mirrorToRelay($chatId, $text, $about);
        }

        return $messageId;
    }

    /**
     * Read-only output lives beside the request draft and is never part of its
     * relay hold. If it describes a filed request, Classification privacy still
     * applies to the outgoing copy.
     *
     * @param  array<int,array<int,array<string,string>>>|null  $inlineKeyboard
     */
    private function sendAside(
        string $chatId,
        string $text,
        ?array $inlineKeyboard = null,
        ?IntakeSubmission $about = null,
    ): void {
        $this->presenter->sendAside(
            $chatId,
            $this->conversations->current($chatId),
            $text,
            $inlineKeyboard,
        );
        $this->mirrorToRelay($chatId, $text, $about);
    }

    /**
     * Confirmation of an already-filed request: the draft has ended, so the
     * Classification rule alone decides whether its support relay receives it.
     */
    private function sendFiledRequestMessage(
        string $chatId,
        IntakeSubmission $submission,
        string $text,
    ): ?int {
        $messageId = $this->renderCustomer($chatId, $text);
        $this->mirrorToRelay($chatId, $text, $submission);

        return $messageId;
    }

    /** One copy path: current Sender or Classification Supervisor identity, then generic or request-bound relay. */
    private function mirrorToRelay(
        string $chatId,
        string $text,
        ?IntakeSubmission $about = null,
    ): void {
        // Both are legitimate requester roles in this support conversation.
        // The live identity scopes reject disabled/unlinked people; Operators
        // alone never become relay participants via this convenience path.
        if (! IntakeSender::query()->answeringTo($chatId)->exists()
            && ! IntakePartySupervisor::query()->answeringTo($chatId)->exists()) {
            return;
        }

        if ($about === null) {
            $this->relay->mirrorBotMessage($chatId, $text);

            return;
        }

        $this->noticeRelay->mirrorBotMessage($chatId, $about, $text);
    }

    /**
     * The one place a customer screen reaches Telegram.
     *
     * Two things happen here and nowhere else, which is the point: the
     * conversation's interaction revision is allocated, and the buttons about to
     * be drawn are stamped with it. Doing it at the render rather than at the
     * state transition is what makes the revision mean "these are the buttons
     * that are valid now" — a repaginate and a Back are new screens without
     * being new steps, and a step-shaped revision would leave their predecessors
     * live.
     *
     * The order matters and is easy to get backwards: allocate, then stamp, then
     * draw. Stamping with the revision that was current *before* the allocation
     * would draw a keyboard that is stale the instant it appears.
     *
     * Separate from `sendCustomerMessage()` only so the approval-package prompt
     * can use it without being mirrored into the relay topic, which it never was.
     *
     * @param  array<int,array<int,array<string,string>>>|null  $inlineKeyboard
     */
    private function renderCustomer(string $chatId, string $text, ?array $inlineKeyboard = null): ?int
    {
        $conversation = $this->conversations->current($chatId);

        // Every rendered acceptance button carries the whole current copy —
        // the review itself (showReview() hands over the summary alone, so the
        // relay never gets the notice) and the retry/error/reminder paths.
        $noticeVersion = null;
        $hasAcceptance = false;
        foreach ($inlineKeyboard ?? [] as $row) {
            foreach ($row as $button) {
                if (($button['callback_data'] ?? null) === 'rv:send') {
                    $hasAcceptance = true;
                }
            }
        }
        if ($conversation?->command === 'new_activation' && $conversation->step === 'review' && $hasAcceptance) {
            $noticeVersion = NewActivationNotice::VERSION;
            if (! str_contains($text, NewActivationNotice::TEXT)) {
                $text = NewActivationNotice::telegramReview($text);
            }
        }

        // Consumed here whether or not it is used, so a message id belonging to
        // a conversation that ended can never be applied to a later screen.
        $closed = $this->closedWizardMessageId;
        $this->closedWizardMessageId = null;

        if ($conversation !== null) {
            $inlineKeyboard = CustomerCallback::stamp($inlineKeyboard, $this->conversations->nextRevision($conversation));
        }

        $render = $this->presenter
            ->renderDetailed($chatId, $conversation, $text, $inlineKeyboard, $conversation === null ? $closed : null);
        if ($noticeVersion !== null && $render->visible && $conversation !== null
            && is_string($conversation->collected['_activation_notice_draft'] ?? null)) {
            $collected = $conversation->collected;
            $collected['activation_notice_version'] = $noticeVersion;
            // Do not let a delayed network result bless another screen/draft.
            IntakeConversation::query()->whereKey($conversation->id)
                ->where('state_version', $conversation->state_version)
                ->where('step', 'review')
                ->where('collected->_activation_notice_draft', $conversation->collected['_activation_notice_draft'])
                ->update(['collected' => json_encode($collected, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }

        return $render->messageId;
    }

    /**
     * Finish with this conversation, keeping the screen it was drawn on.
     *
     * @param  bool  $cancelled  cancel and complete both delete the row; the flag
     *                           only records which of the two the caller meant,
     *                           because the surrounding code reads differently.
     */
    private function closeConversation(string $chatId, bool $cancelled = false): void
    {
        $this->closedWizardMessageId = $cancelled
            ? $this->conversations->cancel($chatId)
            : $this->conversations->complete($chatId);
    }

    private function rateKey(string $chatId): string
    {
        return 'intake-bot:'.$chatId;
    }

    private function tooMany(string $chatId): bool
    {
        $perMinute = (int) $this->config->get('starlink_intake.rate_limit.per_minute', 12);

        return RateLimiter::tooManyAttempts($this->rateKey($chatId), $perMinute);
    }

    /**
     * Was this a provider block in the saved Data Entry topic or legacy room?
     *
     * @param  array<string,mixed>  $message
     */
    private function handledAsDataEntryGroupMessage(array $message): bool
    {
        if (! $this->dataEntryDestination->matches($message)) {
            return false;
        }

        $chatId = (string) $message['chat']['id'];

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $actorId = isset($from['id']) && is_scalar($from['id']) ? (string) $from['id'] : '';
        if ($actorId === '') {
            // A message with no author — a channel post forwarded in, or an
            // anonymous group admin. There is nobody to authorise, and there is
            // deliberately no fallback to the chat id.
            return false;
        }

        $text = isset($message['text']) ? trim((string) $message['text']) : '';
        $threadId = isset($message['message_thread_id']) && is_numeric($message['message_thread_id'])
            ? (int) $message['message_thread_id']
            : null;

        return $this->dataEntryTelegram->handleMessage($actorId, $chatId, $text, $threadId);
    }
}
