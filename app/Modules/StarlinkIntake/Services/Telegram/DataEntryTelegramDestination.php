<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Telegram;

use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * The saved Data Entry topic belongs to the bot, not to the customer relay.
 *
 * The settings page names an activation group and a separate Data Entry topic.
 * Recognise that pair without claiming the group's other supplier/relay topics.
 * The explicit legacy inbound room still accepts any topic or General, as it
 * always did. A destination only selects the handler; the sender's own identity
 * and permission still decide whether a provider block may be applied.
 */
final readonly class DataEntryTelegramDestination
{
    public function __construct(private Config $config) {}

    /** @param array<string, mixed> $message */
    public function matches(array $message): bool
    {
        $chatId = isset($message['chat']['id']) && is_scalar($message['chat']['id']) ? (string) $message['chat']['id'] : '';
        if ($chatId === '') {
            return false;
        }

        $legacyChatId = trim((string) $this->config->get('starlink_intake.activation_data_entry.group_chat_id', ''));
        if ($legacyChatId !== '' && $chatId === $legacyChatId) {
            return true;
        }

        // Telegram supplies an integer. Do not truncate a fractional value or
        // coerce malformed text into the id of a real Data Entry topic.
        $topicId = $message['message_thread_id'] ?? null;
        if (! is_int($topicId) || $topicId <= 0) {
            return false;
        }

        // Reading the settings must not create its singleton or change it.
        $settings = IntakeBotSetting::query()->find(IntakeBotSetting::SINGLETON_ID, [
            'activation_group_chat_id', 'data_entry_group_topic_id',
        ]);

        return $settings !== null
            && trim((string) $settings->activation_group_chat_id) === $chatId
            && $settings->data_entry_group_topic_id === $topicId;
    }
}
