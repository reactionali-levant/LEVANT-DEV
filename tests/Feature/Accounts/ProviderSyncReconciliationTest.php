<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\ProviderReconciliationCase;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderSync\ProviderEvidenceInterpreter;
use App\Modules\Accounts\Services\ProviderSync\ProviderReconciler;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncOutcome;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncResult;
use App\Modules\Accounts\ValueObjects\UserTerminalId;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * Which account a Starlink snapshot is about, and whether it may be written.
 *
 * Every refusal here also asserts that the account it names was left exactly
 * as it was — an outcome code that is right while a column moved anyway is
 * the failure this suite exists to catch.
 */
final class ProviderSyncReconciliationTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;
    use SyncsProviderSnapshots;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-09-20 10:00:00');
        $this->actor = User::factory()->admin()->create();
        $this->bindFakeSyncAccess();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    // ---- the company login names the account --------------------------------

    public function test_an_ahmadsyria_login_names_the_plain_number_and_writes_the_provider_fields(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD', 'service_status' => ServiceStatus::Suspended->value]);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $this->assertTrue($result->applied);
        $this->assertSame('1300', $result->providerAccountNumber);
        $this->assertSame(['account_number' => '1300'], $result->account);

        $account->refresh();
        $this->assertSame(self::SERIAL, $account->serial_number);
        $this->assertSame(self::KIT, $account->kit_number);
        $this->assertSame(UserTerminalId::canonical(self::UT), $account->ut_number);
        $this->assertSame(self::ACC, $account->acc_number);
        $this->assertSame('CUSTOMER NAME', $account->account_name);
        $this->assertSame('130.00', (string) $account->financial_value_amount);
        $this->assertSame(ServiceStatus::Active->value, $account->service_status);
        $this->assertSame('2026-09-13', $account->payment_due_date?->format('Y-m-d') ?? substr((string) $account->getRawOriginal('payment_due_date'), 0, 10));
        $this->assertSame('ahmadsyria1300', $account->provider_alias);
    }

    public function test_an_ahmadsham_login_names_the_m_number_and_never_the_plain_one(): void
    {
        // Both exist. They are two businesses' accounts that happen to share
        // digits, and the sham login is only ever M271.
        $plain = $this->account('271', ['device_type' => DeviceType::Mini, 'account_name' => 'PLAIN']);
        $m = $this->account('M271', ['account_name' => 'M']);

        $result = $this->sync($this->actor, $this->snapshot([
            'alias_evidence' => $this->aliases('AhmadSham271@shamstar.site'),
            'service_line' => $this->terminal(['dish_serial_number' => 'M1HT12345678ABC']),
        ]));

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $this->assertSame('M271', $result->providerAccountNumber);
        $this->assertSame('CUSTOMER NAME', $m->fresh()->account_name);
        $this->assertSame('ahmadsham271', $m->fresh()->provider_alias);
        $this->assertSame('PLAIN', $plain->fresh()->account_name);
        $this->assertNull($plain->fresh()->serial_number);
    }

    public function test_an_ahmadsyria_login_never_reaches_the_m_account(): void
    {
        $m = $this->account('M271', ['account_name' => 'M']);

        $result = $this->sync($this->actor, $this->snapshot([
            'alias_evidence' => $this->aliases('ahmadsyria271@shamstar.site'),
        ]));

        $this->assertSame(ProviderSyncOutcome::ACCOUNT_NOT_FOUND, $result->outcome);
        $this->assertSame('271', $result->providerAccountNumber);
        $this->assertSame('M', $m->fresh()->account_name);
    }

    public function test_the_number_is_never_zero_padded_or_unpadded(): void
    {
        $padded = $this->account('0271', ['account_name' => 'PADDED']);

        $result = $this->sync($this->actor, $this->snapshot([
            'alias_evidence' => $this->aliases('ahmadsyria271@shamstar.site'),
        ]));

        $this->assertSame(ProviderSyncOutcome::ACCOUNT_NOT_FOUND, $result->outcome);
        $this->assertSame('PADDED', $padded->fresh()->account_name);
    }

    public function test_no_company_login_is_alias_missing_and_nothing_is_written(): void
    {
        $account = $this->account('1300');

        $result = $this->sync($this->actor, $this->snapshot([
            'alias_evidence' => $this->aliases('someone@gmail.com', 'ahmadsyria1300@elsewhere.example'),
        ]));

        $this->assertSame(ProviderSyncOutcome::ALIAS_MISSING, $result->outcome);
        $this->assertFalse($result->toArray()['success']);
        $this->assertSame('check_login', $result->nextAction);
        $this->assertNull($account->fresh()->serial_number);
        $this->assertSame(0, ProviderReconciliationCase::query()->count());
    }

    public function test_two_logins_naming_different_numbers_are_ambiguous_and_nothing_is_written(): void
    {
        $plain = $this->account('271');
        $m = $this->account('M271');

        $result = $this->sync($this->actor, $this->snapshot([
            'alias_evidence' => $this->aliases('ahmadsham271@shamstar.site', 'ahmadsyria271@shamstar.site'),
        ]));

        $this->assertSame(ProviderSyncOutcome::ALIAS_AMBIGUOUS, $result->outcome);
        $this->assertSame(['271', 'M271'], $result->conflict['candidate_numbers']);
        $this->assertNull($plain->fresh()->serial_number);
        $this->assertNull($m->fresh()->serial_number);
        $this->assertSame(1, ProviderReconciliationCase::query()->where('outcome', ProviderSyncOutcome::ALIAS_AMBIGUOUS)->count());
    }

    public function test_the_same_login_seen_twice_is_one_number(): void
    {
        $this->account('M271');

        $result = $this->sync($this->actor, $this->snapshot([
            'alias_evidence' => $this->aliases('ahmadsham271@shamstar.site', 'AHMADSHAM271@SHAMSTAR.SITE'),
            'service_line' => $this->terminal(['dish_serial_number' => 'M1HT12345678ABC']),
        ]));

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
    }

    public function test_a_failed_login_read_is_a_read_failure_not_a_missing_alias(): void
    {
        $this->account('1300');

        $result = $this->sync($this->actor, $this->snapshot([
            'alias_evidence' => [],
            'read_errors' => [['source' => 'signed_in_user', 'reason' => 'http_503']],
        ]));

        $this->assertSame(ProviderSyncOutcome::PROVIDER_READ_FAILED, $result->outcome);
        $this->assertSame('retry', $result->nextAction);
    }

    public function test_a_failed_service_line_read_writes_nothing(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);

        $result = $this->sync($this->actor, $this->snapshot([
            'service_line' => null,
            'read_errors' => [['source' => 'service_line', 'reason' => 'network']],
        ]));

        $this->assertSame(ProviderSyncOutcome::PROVIDER_READ_FAILED, $result->outcome);
        $this->assertSame('OLD', $account->fresh()->account_name);
    }

    public function test_several_active_terminals_are_refused_rather_than_chosen(): void
    {
        $account = $this->account('1300');

        $result = $this->sync($this->actor, $this->snapshot([
            'service_line' => ['terminal_status' => 'ambiguous', 'terminal' => null],
        ]));

        $this->assertSame(ProviderSyncOutcome::TERMINAL_AMBIGUOUS, $result->outcome);
        $this->assertNull($account->fresh()->serial_number);
    }

    // ---- the device, across the whole estate --------------------------------

    public function test_a_device_already_on_the_named_account_is_accepted(): void
    {
        $account = $this->account('1300', [
            'serial_number' => self::SERIAL, 'kit_number' => self::KIT, 'ut_number' => 'ut'.self::UT,
        ]);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertTrue($result->toArray()['success']);
        // The UT is one terminal with or without its prefix: not a change.
        $this->assertNotContains('ut_number', $result->toArray()['changed_fields']);
        $this->assertSame('ut'.self::UT, $account->fresh()->ut_number);
    }

    public function test_the_named_number_absent_and_the_device_elsewhere_is_a_number_mismatch(): void
    {
        $holder = $this->account('1301', ['serial_number' => self::SERIAL, 'account_name' => 'HOLDER']);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::NUMBER_MISMATCH, $result->outcome);
        $this->assertNull($result->account);
        $this->assertSame([['account_number' => '1301']], $result->conflict['accounts']);
        $this->assertSame('HOLDER', $holder->fresh()->account_name);
        $this->assertSame('1301', $holder->fresh()->account_number);
        // Never created, never renumbered.
        $this->assertFalse(StarlinkAccount::query()->where('account_number', '1300')->exists());

        $case = ProviderReconciliationCase::query()->sole();
        $this->assertSame(ProviderSyncOutcome::NUMBER_MISMATCH, $case->outcome);
        $this->assertSame('1300', $case->provider_account_number);
        $this->assertSame([(int) $holder->id], $case->related_account_ids);
    }

    public function test_the_named_number_absent_and_the_device_unknown_is_account_not_found(): void
    {
        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::ACCOUNT_NOT_FOUND, $result->outcome);
        $this->assertSame(0, StarlinkAccount::query()->count());
        $this->assertSame(1, ProviderReconciliationCase::query()->where('outcome', ProviderSyncOutcome::ACCOUNT_NOT_FOUND)->count());
    }

    /** @return array<string,array{string,string}> */
    public static function deviceColumns(): array
    {
        return [
            'serial' => ['serial_number', self::SERIAL],
            'KIT' => ['kit_number', self::KIT],
            'UT held with its prefix' => ['ut_number', 'ut'.self::UT],
        ];
    }

    #[DataProvider('deviceColumns')]
    public function test_a_device_registered_on_another_account_is_a_collision_and_neither_moves(string $column, string $stored): void
    {
        $target = $this->account('1300', ['account_name' => 'TARGET']);
        $other = $this->account('1301', [$column => $stored, 'account_name' => 'OTHER']);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::NUMBER_COLLISION, $result->outcome);
        $this->assertSame('TARGET', $target->fresh()->account_name);
        $this->assertNull($target->fresh()->getAttribute($column));
        $this->assertSame($stored, $other->fresh()->getAttribute($column));
        $this->assertSame('OTHER', $other->fresh()->account_name);
    }

    public function test_identifiers_split_across_two_accounts_fail_closed(): void
    {
        $target = $this->account('1300');
        $this->account('1301', ['serial_number' => self::SERIAL]);
        $this->account('1302', ['kit_number' => self::KIT]);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::DEVICE_IDENTITY_CONFLICT, $result->outcome);
        $this->assertCount(2, $result->conflict['accounts']);
        $this->assertNull($target->fresh()->serial_number);
    }

    public function test_an_acc_held_by_another_account_is_an_identifier_conflict(): void
    {
        $target = $this->account('1300', ['account_name' => 'TARGET']);
        $this->account('1301', ['acc_number' => self::ACC]);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::IDENTIFIER_CONFLICT, $result->outcome);
        $this->assertSame('acc_number', $result->conflict['column']);
        $this->assertSame('TARGET', $target->fresh()->account_name);
    }

    public function test_a_stale_acc_on_the_target_is_supplementary_and_replaced(): void
    {
        // A transfer issues a new ACC for the same dish. The dish is the
        // identity; the new ACC is metadata that follows it.
        $account = $this->account('1300', ['serial_number' => self::SERIAL, 'acc_number' => 'ACC-OLD-1-1-1']);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $this->assertSame(self::ACC, $account->fresh()->acc_number);
    }

    // ---- a known physical device is never replaced automatically ------------------

    public function test_a_completely_different_device_on_a_known_account_is_refused_and_nothing_changes(): void
    {
        /*
         * The review finding on PR #26: this used to PROCEED with an
         * `identifiers_replaced` warning, so a sync could overwrite a
         * device's whole identity on the company login's word alone. Every
         * incoming identifier is new and unused, the device type agrees, and
         * not one of them matches the account: refused, kept for review.
         */
        $account = $this->account('1300', [
            'serial_number' => '4PBA011111111AA',
            'kit_number' => 'KIT000000001OLD',
            'ut_number' => 'ut11111111-11111111-11111111',
            'acc_number' => 'ACC-OLD-1-1-1',
            'account_name' => 'OLD NAME',
            'service_status' => ServiceStatus::Suspended->value,
            'financial_value_amount' => '65.00',
        ]);
        $task = $this->pendingTask($account);
        $before = $account->fresh()->getAttributes();

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::PHYSICAL_DEVICE_MISMATCH, $result->outcome);
        $this->assertFalse($result->applied);
        $this->assertSame([], $result->changes);
        $this->assertSame('review', $result->nextAction);
        $this->assertSame(ProviderSyncResult::TASK_LEFT_PENDING, $result->task);
        $this->assertSame($before, $account->fresh()->getAttributes(), 'a provider field changed');
        $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->fresh()->status);

        $case = ProviderReconciliationCase::query()->sole();
        $this->assertSame(ProviderSyncOutcome::PHYSICAL_DEVICE_MISMATCH, $case->outcome);
        $this->assertSame((int) $account->id, (int) $case->target_account_id);
        $this->assertSame([], $case->related_account_ids);
        $this->assertSame(['serial_number', 'kit_number', 'ut_number'], $case->evidence['stored_columns']);
    }

    public function test_shadow_reaches_the_same_device_verdict_with_zero_writes(): void
    {
        $account = $this->account('1300', ['serial_number' => '4PBA011111111AA', 'account_name' => 'OLD NAME']);
        $before = $account->fresh()->getAttributes();

        $result = $this->sync($this->actor, $this->snapshot(), ProviderSyncMode::SHADOW);

        $this->assertSame(ProviderSyncOutcome::PHYSICAL_DEVICE_MISMATCH, $result->outcome);
        $this->assertSame($before, $account->fresh()->getAttributes());
    }

    public function test_one_identifier_that_matches_proves_the_device_and_refreshes_the_stale_others(): void
    {
        // Stored serial = provider serial; KIT and UT are old; the new ones
        // are unused. The serial is the positive match: same dish.
        $account = $this->account('1300', [
            'serial_number' => self::SERIAL,
            'kit_number' => 'KIT000000001OLD',
            'ut_number' => 'ut11111111-11111111-11111111',
        ]);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $fresh = $account->fresh();
        $this->assertSame(self::SERIAL, $fresh->serial_number);
        $this->assertSame(self::KIT, $fresh->kit_number);
        $this->assertSame(UserTerminalId::canonical(self::UT), $fresh->ut_number);
    }

    public function test_a_matching_kit_is_a_positive_match_too(): void
    {
        // Any one physical identifier will do — here the KIT — and the stale
        // serial beside it is refreshed.
        $account = $this->account('1300', ['serial_number' => '4PBA011111111AA', 'kit_number' => self::KIT]);

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $this->sync($this->actor, $this->snapshot())->outcome);
        $this->assertSame(self::SERIAL, $account->fresh()->serial_number);
    }

    public function test_an_account_with_no_physical_identity_is_populated(): void
    {
        $account = $this->account('1300', ['acc_number' => 'ACC-OLD-1-1-1']);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $fresh = $account->fresh();
        $this->assertSame(self::SERIAL, $fresh->serial_number);
        $this->assertSame(self::KIT, $fresh->kit_number);
        $this->assertSame(UserTerminalId::canonical(self::UT), $fresh->ut_number);
        // ACC is not physical identity; its presence does not make the
        // account's device "known".
        $this->assertSame(self::ACC, $fresh->acc_number);
    }

    public function test_an_unmatched_partial_device_on_a_known_account_fails_closed(): void
    {
        /*
         * Starlink reports only a KIT, unused anywhere, and the account's KIT
         * is blank — but the account already has a serial. Filling the KIT
         * would overwrite nothing, yet nothing proves this is the same dish,
         * so it is refused like a full replacement rather than attached.
         */
        $account = $this->account('1300', ['serial_number' => '4PBA011111111AA']);
        $before = $account->fresh()->getAttributes();

        $result = $this->sync($this->actor, $this->snapshot([
            'service_line' => $this->terminal(['kit_number' => 'KIT000000009NEW']),
        ]));

        $this->assertSame(ProviderSyncOutcome::PHYSICAL_DEVICE_MISMATCH, $result->outcome);
        $this->assertSame($before, $account->fresh()->getAttributes());
    }

    // ---- device type ----------------------------------------------------------

    public function test_a_mini_serial_on_a_standard_account_is_a_type_conflict_and_nothing_moves(): void
    {
        $account = $this->account('1300', ['device_type' => DeviceType::Standard, 'account_name' => 'OLD']);

        $result = $this->sync($this->actor, $this->snapshot([
            'service_line' => $this->terminal(['dish_serial_number' => 'M1HT12345678ABC']),
        ]));

        $this->assertSame(ProviderSyncOutcome::DEVICE_TYPE_CONFLICT, $result->outcome);
        $this->assertSame('mini', $result->conflict['detected_device_type']);
        $this->assertSame('standard', $result->conflict['stored_device_type']);
        $fresh = $account->fresh();
        $this->assertSame(DeviceType::Standard, $fresh->device_type);
        $this->assertSame('OLD', $fresh->account_name);
        $this->assertNull($fresh->serial_number);
    }

    public function test_a_standard_serial_on_a_mini_account_is_a_type_conflict(): void
    {
        $account = $this->account('M271', ['device_type' => DeviceType::Mini]);

        $result = $this->sync($this->actor, $this->snapshot([
            'alias_evidence' => $this->aliases('ahmadsham271@shamstar.site'),
        ]));

        $this->assertSame(ProviderSyncOutcome::DEVICE_TYPE_CONFLICT, $result->outcome);
        $this->assertSame(DeviceType::Mini, $account->fresh()->device_type);
    }

    public function test_an_unrecognised_serial_prefix_reads_as_standard(): void
    {
        $this->account('1300', ['device_type' => DeviceType::Standard]);

        $result = $this->sync($this->actor, $this->snapshot([
            'service_line' => $this->terminal(['dish_serial_number' => 'ZZ0000000001']),
        ]));

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
    }

    public function test_the_alias_family_never_decides_the_device_type(): void
    {
        // ahmadsham names M271; the dish is a Standard one; the account says
        // Standard. The family says nothing about the device, so this agrees.
        $this->account('M271', ['device_type' => DeviceType::Standard]);

        $result = $this->sync($this->actor, $this->snapshot([
            'alias_evidence' => $this->aliases('ahmadsham271@shamstar.site'),
        ]));

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
    }

    // ---- service status: Starlink is authoritative --------------------------

    /** @return array<string,array{?string,bool,string}> */
    public static function statusMatrix(): array
    {
        $previous = [
            'فعال', 'إيقاف مؤقت', 'محجوز للنقل', 'محظور', 'مفعل من قبل الجهة', 'جاهز للتفعيل',
            'غير مفعل بعد', 'محجوز', 'غير فعال', 'موقوف', null, '',
        ];

        $cases = [];
        foreach ($previous as $status) {
            $label = $status === null ? 'null' : ($status === '' ? 'empty' : $status);
            $cases[$label.' / active'] = [$status, true, ServiceStatus::Active->value];
            $cases[$label.' / non-active'] = [$status, false, ServiceStatus::Suspended->value];
        }

        return $cases;
    }

    #[DataProvider('statusMatrix')]
    public function test_the_provider_reading_overwrites_any_previous_status_and_nothing_else(?string $previous, bool $active, string $expected): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $account = $this->account('1300', [
            'service_status' => $previous,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'financial_status' => 'مجاني',
            'billing_account' => 'bg.13',
            'notes' => 'NOTE',
            'row_color' => '#FF0000',
            'allocation_status' => 'reserved',
            'availability_status' => 'unavailable',
            'allocation_order' => 7,
        ]);
        $before = $account->fresh()->only([
            'account_number', 'device_type', 'classification_id', 'entity_id', 'distribution_place_id',
            'financial_status', 'billing_account', 'notes', 'row_color', 'allocation_status',
            'availability_status', 'allocation_order', 'reserved_at', 'activated_at', 'activated_by_user_id',
        ]);

        $this->sync($this->actor, $this->snapshot([
            'service_line' => ['subscription' => [
                'product_id' => self::UNLIMITED, 'product_description' => null,
                'active' => $active, 'is_suspended' => false, 'is_paused' => false,
            ]],
        ]));

        $fresh = $account->fresh();
        $this->assertSame($expected, $fresh->service_status);
        $this->assertEquals($before, $fresh->only(array_keys($before)));
    }

    public function test_a_paused_line_reporting_active_is_suspended(): void
    {
        $account = $this->account('1300', ['service_status' => ServiceStatus::Active->value]);

        $this->sync($this->actor, $this->snapshot([
            'service_line' => ['subscription' => [
                'product_id' => self::UNLIMITED, 'product_description' => null,
                'active' => true, 'is_suspended' => false, 'is_paused' => true,
            ]],
        ]));

        $this->assertSame(ServiceStatus::Suspended->value, $account->fresh()->service_status);
    }

    public function test_an_unreadable_state_is_never_read_as_suspended(): void
    {
        $account = $this->account('1300', ['service_status' => ServiceStatus::Active->value, 'account_name' => 'OLD']);

        $result = $this->sync($this->actor, $this->snapshot([
            'service_line' => ['subscription' => [
                'product_id' => self::UNLIMITED, 'product_description' => null,
                'active' => null, 'is_suspended' => null, 'is_paused' => null,
            ]],
        ]));

        $this->assertContains(ProviderEvidenceInterpreter::WARN_SERVICE_STATE_UNREADABLE, $result->warnings);
        $this->assertSame(ServiceStatus::Active->value, $account->fresh()->service_status);
        // The rest of the evidence still lands.
        $this->assertSame('CUSTOMER NAME', $account->fresh()->account_name);
    }

    public function test_a_running_activation_refuses_the_whole_write(): void
    {
        $account = $this->account('1300', ['service_status' => 'جاهز للتفعيل', 'account_name' => 'OLD']);
        $this->activationJob($account, ActivationStatus::Pending);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::ACTIVATION_IN_PROGRESS, $result->outcome);
        $this->assertSame('wait_for_activation', $result->nextAction);
        $this->assertSame('جاهز للتفعيل', $account->fresh()->service_status);
        $this->assertSame('OLD', $account->fresh()->account_name);
    }

    public function test_a_finished_activation_holds_nothing(): void
    {
        $account = $this->account('1300', ['service_status' => ServiceStatus::Suspended->value]);
        $this->activationJob($account, ActivationStatus::Activated);

        $result = $this->sync($this->actor, $this->snapshot());

        $this->assertSame(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $result->outcome);
        $this->assertSame(ServiceStatus::Active->value, $account->fresh()->service_status);
    }

    // ---- plan value ---------------------------------------------------------

    /** @return array<string,array{?string,?string,string}> */
    public static function plans(): array
    {
        return [
            '100GB product id' => [self::ROAM_100, null, '65.00'],
            'unlimited product id' => [self::UNLIMITED, null, '130.00'],
            'unlimited, Arabic description' => [null, 'التجوال - غير محدود', '130.00'],
            '100GB, Arabic description' => [null, 'التجوال - 100 غيغابايت', '65.00'],
            '100GB, English description' => [null, 'Roam - 100 GB', '65.00'],
        ];
    }

    #[DataProvider('plans')]
    public function test_the_plan_value_is_levents_amount_for_the_plan(?string $productId, ?string $description, string $expected): void
    {
        $account = $this->account('1300', ['financial_value_amount' => '1.00']);

        $this->sync($this->actor, $this->snapshot([
            'service_line' => ['subscription' => [
                'product_id' => $productId, 'product_description' => $description,
                'active' => true, 'is_suspended' => false, 'is_paused' => false,
            ]],
        ]));

        $this->assertSame($expected, (string) $account->fresh()->financial_value_amount);
    }

    public function test_an_unknown_plan_leaves_the_amount_alone(): void
    {
        $account = $this->account('1300', ['financial_value_amount' => '65.00']);

        $result = $this->sync($this->actor, $this->snapshot([
            'service_line' => ['subscription' => [
                'product_id' => 'cy-consumer-something-new', 'product_description' => 'Roam - 95 EUR',
                'active' => true, 'is_suspended' => false, 'is_paused' => false,
            ]],
        ]));

        $this->assertContains(ProviderEvidenceInterpreter::WARN_PLAN_UNKNOWN, $result->warnings);
        $this->assertSame('65.00', (string) $account->fresh()->financial_value_amount);
    }

    // ---- due date -----------------------------------------------------------

    public function test_the_due_date_is_the_billing_day_in_the_current_month_clamped(): void
    {
        $account = $this->account('1300');

        $this->sync($this->actor, $this->snapshot(['billing' => ['billing_day_of_month' => 31]]));

        $this->assertStringStartsWith('2026-09-30', (string) $account->fresh()->getRawOriginal('payment_due_date'));
    }

    public function test_a_billing_document_about_another_account_sets_no_date(): void
    {
        $account = $this->account('1300');

        $result = $this->sync($this->actor, $this->snapshot(['billing' => ['account_reference' => 'ACC-OTHER-1-1-1']]));

        $this->assertContains(ProviderEvidenceInterpreter::WARN_BILLING_REFERENCE_MISMATCH, $result->warnings);
        $this->assertNull($account->fresh()->payment_due_date);
    }

    // ---- the reconciler is a pure decision ----------------------------------

    public function test_the_reconciler_itself_writes_nothing(): void
    {
        $account = $this->account('1300', ['account_name' => 'OLD']);
        $facts = app(ProviderEvidenceInterpreter::class)->interpret($this->snapshot(), CarbonImmutable::now());

        $verdict = app(ProviderReconciler::class)->decide($facts);

        $this->assertTrue($verdict->mayWrite());
        $this->assertSame([(int) $account->id], app(ProviderReconciler::class)->candidateIds($facts));
        $this->assertSame('OLD', $account->fresh()->account_name);
    }

    /**
     * The reconciler's own rules, without the writer behind them.
     *
     * The writer refuses a held ACC and a running activation too, so a sync
     * reaches the same outcome with either guard gone. These pin the
     * reconciler's half: it is what locks the ACC's holder and what keeps a
     * shadow run from planning over an activation.
     */
    public function test_the_reconciler_refuses_a_held_acc_and_a_running_activation_on_its_own(): void
    {
        $target = $this->account('1300');
        $holder = $this->account('1301', ['acc_number' => self::ACC]);
        $facts = app(ProviderEvidenceInterpreter::class)->interpret($this->snapshot(), CarbonImmutable::now());

        $verdict = app(ProviderReconciler::class)->decide($facts);
        $this->assertSame(ProviderSyncOutcome::IDENTIFIER_CONFLICT, $verdict->outcome);
        $this->assertSame([(int) $holder->id], $verdict->relatedAccountIds);
        $this->assertSame([(int) $target->id, (int) $holder->id], app(ProviderReconciler::class)->candidateIds($facts));

        $holder->forceFill(['acc_number' => null])->saveQuietly();
        $this->activationJob($target, ActivationStatus::Pending);

        $this->assertSame(ProviderSyncOutcome::ACTIVATION_IN_PROGRESS, app(ProviderReconciler::class)->decide($facts)->outcome);
    }

    public function test_the_signed_in_users_name_is_never_written_as_the_account_name(): void
    {
        $account = $this->account('1300', ['account_name' => 'CUSTOMER']);

        $result = $this->sync($this->actor, $this->snapshot([
            'account' => ['account_name' => 'Ahmad Employee', 'account_name_source' => 'signed_in_user'],
        ]));

        $this->assertContains(ProviderEvidenceInterpreter::WARN_ACCOUNT_NAME_UNVERIFIED, $result->warnings);
        $this->assertSame('CUSTOMER', $account->fresh()->account_name);
        $this->assertSame(self::SERIAL, $account->fresh()->serial_number);
    }

    /** @return array{Classification,Entity,DistributionPlace} */
    private function hierarchy(): array
    {
        $classification = Classification::create(['name' => 'تصنيف أ']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة أ'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان أ'])->save();

        return [$classification, $entity, $place];
    }

    private function activationJob(StarlinkAccount $account, ActivationStatus $status): void
    {
        $party = IntakeParty::firstOrCreate(['name' => 'مدارس']);
        $classificationId = $this->classificationFor($party);

        $submission = IntakeSubmission::create([
            'reference' => 'REQ8'.str_pad((string) $account->id, 4, '0', STR_PAD_LEFT), 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => '4PBA0000000'.$account->id,
            'holder_name' => 'CUSTOMER', 'entity' => 'فرع', 'distribution_place' => 'مكان',
            'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $classificationId, 'party_name_snapshot' => $party->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classificationId,
            'classification_name_snapshot' => 'مدارس', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'CUSTOMER',
            'entity' => 'فرع', 'distribution_place' => 'مكان',
            'status' => $status,
        ]);
    }
}
