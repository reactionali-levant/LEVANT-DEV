<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Models\IntakeBotSetting;

final class ActivationDestinationValidator
{
    public function settingsAreValid(?IntakeBotSetting $settings): bool
    {
        return $settings !== null && $this->destinationsAreValid(
            $settings->activation_group_chat_id,
            $settings->activation_group_topic_id,
            $settings->billing_group_chat_id,
            $settings->billing_group_topic_id,
        );
    }

    public function destinationsAreValid(
        mixed $activationChatId,
        mixed $activationTopicId,
        mixed $billingChatId,
        mixed $billingTopicId,
    ): bool {
        return $this->validChat($activationChatId)
            && $this->validTopic($activationTopicId)
            && $this->validChat($billingChatId)
            && $this->validTopic($billingTopicId)
            && ! ($activationChatId === $billingChatId && $activationTopicId === $billingTopicId);
    }

    public function validTopic(mixed $value): bool
    {
        return $value === null || (is_int($value) && $value > 0);
    }

    public function normalizeTopic(mixed $value): int|false|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        $topic = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $this->validTopic($topic) ? $topic : false;
    }

    public function validChat(mixed $value): bool
    {
        return is_string($value) && preg_match('/^-?\d{1,32}$/', $value) === 1;
    }
}
