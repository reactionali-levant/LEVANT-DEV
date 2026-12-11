<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Console\Commands;

use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Modules\TelegramAccountLookup\Services\LookupUpdateGuard;
use App\Modules\TelegramAccountLookup\Services\Telegram\LookupSendResult;
use App\Modules\TelegramAccountLookup\Services\Telegram\LookupTelegramClient;
use Illuminate\Console\Command;

/**
 * Drives the bot with a fake Telegram update and prints the reply to the
 * terminal instead of sending it.
 *
 * This exists so the whole flow — identity, scope, search, formatting — can be
 * exercised locally without a bot token and without registering a webhook. The
 * outbound client is replaced with a capture double for the duration of the
 * command, so no HTTP request to Telegram is possible even if a token happens
 * to be configured.
 *
 * Local and testing environments only.
 */
final class SimulateLookupUpdateCommand extends Command
{
    protected $signature = 'telegram-lookup:simulate
        {chat : Telegram chat id, as linked on users.telegram_chat_id}
        {text : The message text to deliver}
        {--update-id= : Reuse an update id to exercise deduplication}';

    protected $description = 'Deliver a fake account-lookup update locally and print the reply.';

    public function handle(LookupUpdateGuard $guard): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error('Refusing: telegram-lookup:simulate is for local development only.');

            return self::FAILURE;
        }

        $capture = new class extends LookupTelegramClient
        {
            /** @var list<string> */
            public array $sent = [];

            public function __construct() {}

            public function sendMessage(int|string $chatId, string $text): LookupSendResult
            {
                $this->sent[] = $text;

                return LookupSendResult::success(1);
            }
        };

        $this->laravel->instance(LookupTelegramClient::class, $capture);

        $chat = (string) $this->argument('chat');
        $updateId = (string) ($this->option('update-id') ?: random_int(100000, 999999));

        $update = [
            'update_id' => $updateId,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => $chat, 'type' => 'private'],
                'text' => (string) $this->argument('text'),
            ],
        ];

        if (! $guard->claim($updateId)) {
            $this->warn("update_id {$updateId} was already processed — nothing sent (this is the dedup guard).");

            return self::SUCCESS;
        }

        $this->laravel->make(AccountLookupBotService::class)->handle($update);

        if ($capture->sent === []) {
            $this->warn('No reply produced. The update was ignored (not a text message, or empty text).');

            return self::SUCCESS;
        }

        foreach ($capture->sent as $index => $message) {
            $this->newLine();
            $this->line('--- reply #'.($index + 1).' (MarkdownV2, as Telegram would receive it) ---');
            $this->line($message);
        }
        $this->newLine();

        return self::SUCCESS;
    }
}
