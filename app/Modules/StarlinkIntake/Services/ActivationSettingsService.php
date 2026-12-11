<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\StarlinkIntake\Exceptions\ActivationSettingsException;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

final class ActivationSettingsService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ActivationDestinationValidator $destinations,
    ) {}

    public function get(): IntakeBotSetting
    {
        return IntakeBotSetting::find(IntakeBotSetting::SINGLETON_ID) ?? new IntakeBotSetting;
    }

    /**
     * Whether Hermes's autonomous operator mode is on. Read server-side before
     * any autonomous pull; false until the owner turns it on (and when the
     * settings singleton has never been saved).
     */
    public function hermesAutonomousEnabled(): bool
    {
        return (bool) $this->get()->hermes_autonomous_enabled;
    }

    /** @param array<string,mixed> $data */
    public function update(User $actor, array $data): IntakeBotSetting
    {
        if ($actor->isDisabled() || ! $actor->isAdmin()) {
            $this->audit->denied('starlink-intake', 'intake.activation.settings_update_denied', $actor);
            throw new ActivationSettingsException('forbidden');
        }

        $activationChat = $this->chatId($data['activation_group_chat_id'] ?? null);
        $billingChat = $this->chatId($data['billing_group_chat_id'] ?? null);
        $activationTopic = $this->topicId($data['activation_group_topic_id'] ?? null);
        $billingTopic = $this->topicId($data['billing_group_topic_id'] ?? null);
        // The Data Entry thread lives in the activation group, so it has a
        // topic id and no chat id of its own — one copy of that chat id.
        $dataEntryTopic = $this->topicId($data['data_entry_group_topic_id'] ?? null);

        if (! $this->destinations->destinationsAreValid(
            $activationChat,
            $activationTopic,
            $billingChat,
            $billingTopic,
        )) {
            $sameDestination = $activationChat === $billingChat && $activationTopic === $billingTopic;
            throw new ActivationSettingsException(
                $sameDestination ? 'activation_destinations_must_differ' : 'invalid_activation_destination',
            );
        }

        $settings = DB::transaction(function () use ($actor, $activationChat, $billingChat, $activationTopic, $billingTopic, $dataEntryTopic): IntakeBotSetting {
            $settings = IntakeBotSetting::whereKey(IntakeBotSetting::SINGLETON_ID)->lockForUpdate()->first();
            if ($settings === null) {
                $settings = new IntakeBotSetting;
                $settings->setAttribute('id', IntakeBotSetting::SINGLETON_ID);
            }

            $settings->forceFill([
                'activation_group_chat_id' => $activationChat,
                'activation_group_topic_id' => $activationTopic,
                'billing_group_chat_id' => $billingChat,
                'billing_group_topic_id' => $billingTopic,
                'data_entry_group_topic_id' => $dataEntryTopic,
                'updated_by_user_id' => $actor->id,
            ])->save();

            return $settings;
        });

        $this->audit->success('starlink-intake', 'intake.activation.settings_updated', $actor, [
            'activation_topic_configured' => $activationTopic !== null,
            'billing_topic_configured' => $billingTopic !== null,
        ]);

        return $settings->refresh();
    }

    private function chatId(mixed $value): string
    {
        $value = trim((string) $value);
        if (! $this->destinations->validChat($value)) {
            throw new ActivationSettingsException('invalid_activation_destination');
        }

        return $value;
    }

    private function topicId(mixed $value): ?int
    {
        $topic = $this->destinations->normalizeTopic($value);
        if ($topic === false) {
            throw new ActivationSettingsException('invalid_activation_destination');
        }

        return $topic;
    }
}
