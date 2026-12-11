<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\Log;

/**
 * The intake bot's administrators: who is told about a stranger's message,
 * and nothing else any more.
 *
 * It used to administer from the chat — add a Sender by a typed chat id with
 * no Platform User behind it, add an Operator whose chat nobody compared with
 * their user's, give an Operator a relay group outside the Classification's
 * routing, link an Operator to a Classification, add a group no Classification
 * used. Each was a write beside the platform's own, and that is how an Intake
 * identity drifted from its person: the owner relinked a user and their
 * Operator row kept answering to the old phone.
 *
 * «إدارة الاستقبال» is the one control plane (owner, 2026-10-16). Every one of
 * those commands now says where to do it and changes nothing; creating a
 * classification here was retired earlier for the same reason. A wizard left
 * open from before is closed the same way.
 */
final class BotAdminService
{
    /** The words of the retired commands, as an administrator types them. */
    private const RETIRED_COMMANDS = [
        'إضافة تصنيف', 'إضافة جهة', 'إضافة مرسل', 'إضافة مجموعة', 'إضافة مشغّل',
        'ربط مشغّل بتصنيف', 'ربط مشغّل بجهة', 'إعداد مجموعة مشغّل',
    ];

    public function __construct(
        private readonly ConversationService $conversations,
        private readonly IntakeTelegramClient $telegram,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array<string,mixed> $message */
    public function handle(string $chatId, string $text, array $message): bool
    {
        $admin = $this->admin($chatId);
        $lower = mb_strtolower($text);

        if (in_array($lower, ['/admin', 'إدارة', 'ادارة'], true)) {
            $this->logAdminCommand($chatId, $text, $admin);
            if ($admin === null) {
                return false;
            }

            $this->telegram->sendMessage($chatId, self::movedToThePlatform());

            return true;
        }

        if ($this->conversations->current($chatId)?->command === 'bot_admin') {
            $this->conversations->cancel($chatId);
            if ($admin === null) {
                return false;
            }
            $this->telegram->sendMessage($chatId, self::movedToThePlatform());

            return true;
        }

        return false;
    }

    /** A retired administration command: said where it lives now, and refused. */
    public function startCommandIfAllowed(string $chatId, string $text): bool
    {
        $admin = $this->admin($chatId);
        if ($admin === null || ! in_array(mb_strtolower($text), self::RETIRED_COMMANDS, true)) {
            return false;
        }

        $this->audit->denied('starlink-intake', 'intake.bot_admin.command_retired', null, [
            'bot_admin_id' => $admin->id,
            'command' => $text,
        ]);
        $this->telegram->sendMessage($chatId, self::movedToThePlatform());

        return true;
    }

    public static function movedToThePlatform(): string
    {
        return 'تتم إدارة المرسلين ومشرفي التصنيفات والمشغّلين والتصنيفات ومجموعات تيليجرام من صفحة «إدارة الاستقبال» في LEVANT، ولم يعد البوت يغيّر أيّاً منها.';
    }

    private function logAdminCommand(string $chatId, string $command, ?IntakeBotAdmin $admin): void
    {
        Log::info('intake.bot_admin.command_received', [
            'telegram_id' => $chatId,
            'command' => $command,
            'admin_found' => $admin !== null,
            'can_receive_unauthorized' => (bool) ($admin?->can_receive_unauthorized ?? false),
            'can_manage_senders' => (bool) ($admin?->can_manage_senders ?? false),
            'can_manage_operators' => (bool) ($admin?->can_manage_operators ?? false),
            'can_manage_parties' => (bool) ($admin?->can_manage_parties ?? false),
            'can_manage_groups' => (bool) ($admin?->can_manage_groups ?? false),
        ]);
    }

    public function isActiveBotAdmin(string $chatId): bool
    {
        return $this->admin($chatId) !== null;
    }

    public function botAdminOnlyMessage(): string
    {
        return 'هذا الحساب مفعّل كمسؤول بوت فقط، وليس مضافاً كمرسل. تتم الإدارة من صفحة «إدارة الاستقبال» في LEVANT.';
    }

    /** @param array<string,mixed> $message */
    public function notifyUnauthorized(array $message): void
    {
        $chatId = isset($message['chat']['id']) ? (string) $message['chat']['id'] : '';
        if (! preg_match('/^\d{1,32}$/', $chatId)) {
            return;
        }

        $key = 'intake-unauthorized-notify:'.$chatId;
        if (cache()->has($key)) {
            return;
        }
        cache()->put($key, true, now()->addMinutes(5));

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $messageType = $this->messageType($message);
        $body = "رسالة من شخص غير مصرح له\n"
            ."Telegram ID: {$chatId}\n"
            .'الاسم: '.trim((string) ($from['first_name'] ?? '').' '.(string) ($from['last_name'] ?? ''))."\n"
            .'المعرّف: '.((string) ($from['username'] ?? '—'))."\n"
            .'الوقت: '.now()->toDateTimeString()."\n"
            ."نوع الرسالة: {$messageType}\n"
            .'النص: '.(isset($message['text']) ? mb_substr((string) $message['text'], 0, 1000) : '—');

        IntakeBotAdmin::where('is_active', true)->where('can_receive_unauthorized', true)->each(function (IntakeBotAdmin $admin) use ($body): void {
            $sent = $this->telegram->sendMessage($admin->telegram_id, $body);
            if (! $sent) {
                Log::warning('intake.unauthorized_notify.failed', ['bot_admin_id' => $admin->id, 'telegram_id' => $admin->telegram_id]);
            }
        });
    }

    /** @param array<string,mixed> $message */
    private function messageType(array $message): string
    {
        foreach (['text', 'photo', 'video', 'voice', 'audio', 'document', 'sticker', 'contact', 'location', 'poll'] as $type) {
            if (array_key_exists($type, $message)) {
                return $type;
            }
        }

        return 'unknown';
    }

    private function admin(string $chatId): ?IntakeBotAdmin
    {
        return IntakeBotAdmin::where('telegram_id', $chatId)->where('is_active', true)->first();
    }
}
