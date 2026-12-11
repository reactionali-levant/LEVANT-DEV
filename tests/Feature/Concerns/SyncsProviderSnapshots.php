<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncAccess;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncResult;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncService;
use Illuminate\Support\Str;

/**
 * A Starlink snapshot as the extension sends it, and the accounts it lands on.
 *
 * The default snapshot is the live-verified shape: one company login, one
 * selected terminal, an active Roam Unlimited line, billing day 13. Tests
 * change only what they are about.
 */
trait SyncsProviderSnapshots
{
    protected const SERIAL = '4PBA068083778CT';

    protected const KIT = 'KIT406770602WWC';

    protected const UT = '2130880c-80616403-d992e656';

    protected const ACC = 'ACC-DF-15668511-24635-49';

    protected const UNLIMITED = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';

    protected const ROAM_100 = 'cy-consumer-subscription-roam-100';

    /** Which accounts the fake access lets the actor operate; null means all. */
    public ?array $operableAccountIds = null;

    /** Which accounts the fake access lets the actor be told about; null means all. */
    public ?array $identifiableAccountIds = null;

    public bool $mayOperate = true;

    protected function bindFakeSyncAccess(): void
    {
        $test = $this;

        $this->app->instance(ProviderSyncAccess::class, new class($test) implements ProviderSyncAccess
        {
            public function __construct(private readonly object $test) {}

            public function mayOperate(User $actor): bool
            {
                return $this->test->mayOperate;
            }

            public function mayOperateAccount(User $actor, StarlinkAccount $account): bool
            {
                return $this->test->operableAccountIds === null
                    || in_array((int) $account->getKey(), $this->test->operableAccountIds, true);
            }

            public function mayIdentify(User $actor, int $accountId): bool
            {
                return $this->test->identifiableAccountIds === null
                    || in_array($accountId, $this->test->identifiableAccountIds, true);
            }
        });
    }

    /**
     * @param  array<string,mixed>  $overrides  merged one level deep
     * @return array<string,mixed>
     */
    protected function payload(array $overrides = []): array
    {
        $base = [
            'snapshot_version' => ProviderSnapshot::VERSION,
            'client_operation_id' => (string) Str::uuid(),
            'extension_version' => '0.6.0',
            'observed_at' => '2026-09-20T09:00:00Z',
            'account' => [
                'provider_account_reference' => self::ACC,
                'account_name' => 'CUSTOMER NAME',
                'account_name_source' => ProviderSnapshot::NAME_FROM_ACCOUNT,
            ],
            'alias_evidence' => [
                ['source' => 'auth_rp_user', 'email' => 'ahmadsyria1300@shamstar.site'],
                ['source' => 'auth_user', 'email' => 'ahmadsyria1300@shamstar.site'],
            ],
            'service_line' => [
                'service_line_id' => 'SL-623000-80',
                'account_reference_id' => self::ACC,
                'terminal_status' => ProviderSnapshot::TERMINAL_SELECTED,
                'terminal' => [
                    'dish_serial_number' => self::SERIAL,
                    'kit_number' => self::KIT,
                    'user_terminal_id' => self::UT,
                ],
                'subscription' => [
                    'product_id' => self::UNLIMITED,
                    'product_description' => 'Roam - Unlimited',
                    'active' => true,
                    'is_suspended' => false,
                    'is_paused' => false,
                ],
            ],
            'billing' => [
                'account_reference' => self::ACC,
                'billing_day_of_month' => 13,
                'previous_due_date' => '2026-09-13',
                'next_due_date' => '2026-10-13',
            ],
            'billing_contacts' => null,
            'read_errors' => [],
        ];

        foreach ($overrides as $key => $value) {
            $base[$key] = is_array($value) && is_array($base[$key] ?? null) && ! array_is_list($value)
                ? array_replace($base[$key], $value)
                : $value;
        }

        return $base;
    }

    /** @param array<string,mixed> $overrides */
    protected function snapshot(array $overrides = []): ProviderSnapshot
    {
        return ProviderSnapshot::fromValidated($this->payload($overrides));
    }

    /** @return list<array{source:string,email:string}> */
    protected function aliases(string ...$emails): array
    {
        return array_map(static fn (string $email): array => ['source' => 'auth_user', 'email' => $email], $emails);
    }

    /** @param array<string,mixed> $terminal */
    protected function terminal(array $terminal): array
    {
        return ['terminal' => $terminal + [
            'dish_serial_number' => null,
            'kit_number' => null,
            'user_terminal_id' => null,
        ]];
    }

    protected function sync(User $actor, ProviderSnapshot $snapshot, string $mode = ProviderSyncMode::LIVE): ProviderSyncResult
    {
        return app(ProviderSyncService::class)->sync($actor, $snapshot, $mode);
    }

    /** @param array<string,mixed> $attributes */
    protected function account(string $number, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill($attributes + [
            'device_type' => str_starts_with($number, 'M') ? DeviceType::Mini : DeviceType::Standard,
        ])->saveQuietly();

        return $account->fresh();
    }

    protected function pendingTask(StarlinkAccount $account): ActivationDataEntryTask
    {
        $task = new ActivationDataEntryTask;
        $task->forceFill([
            'starlink_account_id' => $account->getKey(),
            'operation' => ActivationDataEntryTask::OPERATION_NEW_ACTIVATION,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
        ])->save();

        return $task;
    }
}
