<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Console\Commands;

use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Console\Command;

/**
 * Registers the bot's slash-command menu via setMyCommands. Telegram command
 * names must be ASCII, so the menu uses English aliases (the bot also accepts
 * the Arabic commands); each description names its Arabic equivalent.
 *
 * Default scope = sender commands (everyone). Each active operator's chat scope
 * = operator commands, which override the default for that chat.
 */
final class SetIntakeCommandsCommand extends Command
{
    protected $signature = 'intake:set-commands';

    protected $description = 'Register the intake bot slash-command menu (sender defaults + per-operator scope).';

    public function handle(IntakeTelegramClient $telegram): int
    {
        /*
         * Built from PublicRequestTypes, not listed here.
         *
         * Listed here is what went wrong: this menu registered four commands
         * while the bot accepted six, so stop, temporary stop and reactivation
         * existed for anyone who knew the word and for nobody else.
         */
        $senderCommands = [];
        foreach (PublicRequestTypes::all() as $type) {
            $senderCommands[] = [
                'command' => $type['command'],
                'description' => $type['description'].' ('.$type['slash'].')',
            ];
        }
        // Not request types — lookups — so they are appended rather than
        // listed among them, and stay last. The device lookup was reachable
        // only by tapping a button or pasting a bare number until it was
        // added here; the flow itself is unchanged.
        $senderCommands[] = ['command' => 'status', 'description' => 'حالة طلب عبر رقمه (/استعلام)'];
        $senderCommands[] = ['command' => 'device', 'description' => 'استعلام عن جهاز'];
        // The whole list beside the single lookup. `/device` is kept: one
        // device by identifier and all of them by scope are different
        // questions, and the second does not answer the first.
        $senderCommands[] = ['command' => 'devices', 'description' => 'عرض أجهزتي (/أجهزتي)'];

        $telegram->setMyCommands($senderCommands);

        $operatorCommands = [
            ['command' => 'mine', 'description' => 'الطلبات المعلّقة ضمن تصنيفاتك (/طلباتي)'],
            ['command' => 'req',  'description' => 'فتح طلب عبر رقمه (/طلب)'],
            ['command' => 'note', 'description' => 'إضافة ملاحظة للعميل (/ملاحظة)'],
            ['command' => 'supplier', 'description' => 'طلب من المورد: دفع أو إضافة بطاقة (/مورد)'],
        ];
        // Only chat-bound operators get a per-chat slash menu. A chat-less row
        // (a `pending:` placeholder — the Hermes service identity, or a human
        // mid-unlink) has no chat: `(int) 'pending:5'` is 0, and setMyCommands
        // on chat 0 is a wasted, Telegram-rejected call.
        $operators = IntakeOperator::where('is_active', true)->get()
            ->filter(fn (IntakeOperator $operator): bool => preg_match('/^\d{1,32}$/', (string) $operator->telegram_id) === 1)
            ->values();
        foreach ($operators as $operator) {
            $telegram->setMyCommands($operatorCommands, ['type' => 'chat', 'chat_id' => (int) $operator->telegram_id]);
        }

        $this->info("Intake slash-menu set: sender defaults + {$operators->count()} operator scope(s).");

        return self::SUCCESS;
    }
}
