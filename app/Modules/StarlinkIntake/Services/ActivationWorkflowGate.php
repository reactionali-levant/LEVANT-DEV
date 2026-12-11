<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Exceptions\ActivationPrerequisiteFailed;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Schema;

final readonly class ActivationWorkflowGate
{
    public function __construct(
        private Config $config,
        private ActivationDestinationValidator $destinations,
    ) {}

    public function enabled(): bool
    {
        return $this->config->get('starlink_intake.activation_workflow.enabled') === true;
    }

    public function assertReady(): IntakeBotSetting
    {
        if (! $this->enabled()) {
            throw new ActivationPrerequisiteFailed('activation_workflow_disabled');
        }

        if (! Schema::hasTable('intake_operational_alert_deliveries')
            || ! Schema::hasTable('intake_activation_completion_deliveries')) {
            throw new ActivationPrerequisiteFailed('activation_operational_alerts_unavailable');
        }

        /*
         * V2 must fail closed without real serial uniqueness. The active-job
         * uniques cannot stop Smart Import from stamping a held serial onto a
         * second account, so the starlink_accounts unique index IS the
         * one-device-one-account invariant — and a production where the
         * migration was skipped or rolled back must refuse to activate
         * anything rather than quietly mint twins.
         */
        if (! $this->serialUniquenessEnforced()) {
            throw new ActivationPrerequisiteFailed('activation_serial_uniqueness_missing');
        }

        $settings = IntakeBotSetting::find(IntakeBotSetting::SINGLETON_ID);
        if (! $this->destinations->settingsAreValid($settings)) {
            throw new ActivationPrerequisiteFailed('activation_destinations_invalid');
        }

        return $settings;
    }

    /**
     * Is `UNIQUE (serial_number)` actually present on starlink_accounts?
     *
     * Asked of the schema, not assumed from the codebase: the migration
     * shipping in the same release proves nothing about the database this
     * process is talking to. Approvals are human-rate, so the metadata query
     * costs nothing that matters.
     */
    public function serialUniquenessEnforced(): bool
    {
        foreach (Schema::getIndexes('starlink_accounts') as $index) {
            if (($index['unique'] ?? false) === true && ($index['columns'] ?? []) === ['serial_number']) {
                return true;
            }
        }

        return false;
    }
}
