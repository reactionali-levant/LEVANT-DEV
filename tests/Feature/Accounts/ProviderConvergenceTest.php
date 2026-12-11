<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\ProviderReconciliationCase;
use App\Modules\Accounts\Models\ProviderServiceSchedule;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Modules\Accounts\Services\ProviderSync\ProviderConvergence;
use App\Modules\Accounts\Services\ProviderSync\ProviderConvergenceResult;
use App\Modules\Accounts\Services\ProviderSync\ProviderEvidenceInterpreter;
use App\Modules\Accounts\Services\ProviderSync\ProviderSnapshot;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncOutcome;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * The Extension's «متزامن» is Provider Sync's own verdict, taken without
 * writing (`ProviderConvergence`).
 *
 * The defect it replaces: the panel compared the plan and the device and
 * nothing else, so a line Starlink showed Active against LEVANT's
 * `إيقاف مؤقت` read as synchronized. Every provider-backed column now decides,
 * each one alone can keep the account from «متزامن», and the column lists are
 * held against the table and the writer's allow-list so a column cannot be
 * forgotten again.
 */
final class ProviderConvergenceTest extends TestCase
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

    // ---- agreement ------------------------------------------------------------------

    public function test_every_provider_backed_field_agreeing_is_synced(): void
    {
        $result = $this->evaluate($this->matching());

        $this->assertSame(ProviderConvergence::SYNCED, $result->state);
        foreach ([...ProviderConvergence::SYNCED_COLUMNS, 'account_number', 'device_type'] as $column) {
            $this->assertSame(ProviderConvergence::SAME, $result->fields[$column]['state'], $column);
        }
        // The default snapshot read no billing contact: nothing to compare.
        $this->assertSame(ProviderConvergence::NOT_REPORTED, $result->fields['billing_account']['state']);
    }

    public function test_nothing_compared_is_never_synced(): void
    {
        // A snapshot whose every reading is absent proves nothing.
        $this->assertNotSame(ProviderConvergence::SYNCED, ProviderConvergenceResult::of([], false)->state);
    }

    // ---- each field alone -----------------------------------------------------------

    /** @return array<string,array{0:array<string,mixed>,1:string}> LEVANT's value changed, and the column it is */
    public static function safeMismatches(): array
    {
        return [
            'the account name' => [['account_name' => 'OLD CUSTOMER NAME'], 'account_name'],
            'the ACC' => [['acc_number' => 'ACC-DF-10000000-00000-01'], 'acc_number'],
            'a stale KIT on the same dish' => [['kit_number' => 'KIT000000000OLD'], 'kit_number'],
            'a stale UT on the same dish' => [['ut_number' => '00000000-00000000-00000000'], 'ut_number'],
            'a stale serial, the dish proved by KIT and UT' => [['serial_number' => '4PBA000000000XX'], 'serial_number'],
            'the plan' => [['financial_value_amount' => '65'], 'financial_value_amount'],
            'the service status — the production case' => [['service_status' => 'إيقاف مؤقت'], 'service_status'],
            'the due date' => [['payment_due_date' => '2026-08-13'], 'payment_due_date'],
            'the billing day' => [['payment_date' => '12'], 'payment_date'],
            'a billing day the workbook wrote as the due date\'s day' => [['payment_date' => '2026-09-13'], 'payment_date'],
            'the provider alias LEVANT never stored' => [['provider_alias' => null], 'provider_alias'],
        ];
    }

    /** @param array<string,mixed> $levant */
    #[DataProvider('safeMismatches')]
    public function test_each_provider_owned_field_alone_keeps_the_account_from_synced(array $levant, string $column): void
    {
        $result = $this->evaluate($this->matching($levant));

        $this->assertSame(ProviderConvergence::MISMATCH, $result->state);
        $this->assertSame(ProviderConvergence::DIFFERENT, $result->fields[$column]['state']);
        foreach (ProviderConvergence::SYNCED_COLUMNS as $other) {
            if ($other !== $column) {
                $this->assertSame(ProviderConvergence::SAME, $result->fields[$other]['state'], "{$other} beside {$column}");
            }
        }
    }

    /**
     * Was: read suspended. A suspension is not a stop anybody made and writes
     * no status (owner, 2026-11-15; the next test); a pause is, and still asks
     * for a sync — even reported beside `active`, as a paused line can be.
     */
    public function test_a_line_starlink_reads_stopped_against_an_active_levant_needs_a_sync(): void
    {
        $result = $this->evaluate($this->matching(), [
            'service_line' => ['subscription' => ['product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited', 'active' => true, 'is_suspended' => false, 'is_paused' => true]],
        ]);

        $this->assertSame(ProviderConvergence::MISMATCH, $result->state);
        $this->assertSame(ProviderConvergence::DIFFERENT, $result->fields['service_status']['state']);
    }

    /**
     * A suspended line, not paused: LEVANT keeps its status (team lead,
     * 2026-11-14, for a billing hold; owner, 2026-11-15, for any other), so
     * the status is not compared — never "needs sync" toward a pause nobody
     * made — and the reason names which. Was: without the billing category a
     * suspended line asked for a sync to «إيقاف مؤقت». The test above is the
     * control: a pause still does.
     */
    public function test_a_suspension_leaves_the_status_uncompared_rather_than_needing_a_sync(): void
    {
        $suspended = ['service_line' => ['subscription' => ['product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited', 'active' => false, 'is_suspended' => true, 'is_paused' => false]]];

        $account = $this->matching();
        $held = $this->evaluate($account, $suspended + ['suspensions' => ['categories' => [1], 'read_error' => null]]);
        $this->assertSame(ProviderConvergence::UNKNOWN, $held->fields['service_status']['state']);
        $this->assertSame(ProviderEvidenceInterpreter::WARN_BILLING_SUSPENDED, $held->fields['service_status']['reason']);
        $this->assertNotSame(ProviderConvergence::MISMATCH, $held->state);

        $sections = [
            'nothing held' => ['suspensions' => ['categories' => [], 'read_error' => null]],
            'a manual hold' => ['suspensions' => ['categories' => [3], 'read_error' => null]],
            'a failed read' => ['suspensions' => ['categories' => null, 'read_error' => 'http_503']],
            'an older extension' => [],
        ];
        foreach ($sections as $name => $section) {
            $other = $this->evaluate($account, $suspended + $section);
            $this->assertSame(ProviderConvergence::UNKNOWN, $other->fields['service_status']['state'], $name);
            // The reason is the suspension, not the fallback code beside it.
            $this->assertSame(ProviderEvidenceInterpreter::WARN_SUSPENSION_UNCONFIRMED, $other->fields['service_status']['reason'], $name);
            $this->assertNotSame(ProviderConvergence::MISMATCH, $other->state, $name);
        }
    }

    // ---- what a sync may not repair -------------------------------------------------

    public function test_another_dish_than_the_recorded_one_is_review_never_a_sync(): void
    {
        $result = $this->evaluate($this->matching([
            'serial_number' => '4PBA000000000ZZ', 'kit_number' => 'KIT00000000ZZZZ', 'ut_number' => 'ffffffff-ffffffff-ffffffff',
        ]));

        $this->assertSame(ProviderConvergence::REVIEW, $result->state);
        foreach (['serial_number', 'kit_number', 'ut_number'] as $column) {
            $this->assertSame(ProviderConvergence::REVIEW, $result->fields[$column]['state'], $column);
            $this->assertSame(ProviderSyncOutcome::PHYSICAL_DEVICE_MISMATCH, $result->fields[$column]['reason']);
        }
    }

    public function test_an_acc_another_account_holds_is_review_and_the_rest_is_still_compared(): void
    {
        $this->account('1400', ['acc_number' => self::ACC]);
        $account = $this->matching(['acc_number' => null, 'account_name' => 'OLD CUSTOMER NAME']);

        $result = $this->evaluate($account);

        $this->assertSame(ProviderConvergence::REVIEW, $result->state);
        $this->assertSame(ProviderConvergence::REVIEW, $result->fields['acc_number']['state']);
        $this->assertSame(ProviderConvergence::REASON_IDENTIFIER_CONFLICT, $result->fields['acc_number']['reason']);
        $this->assertSame(ProviderConvergence::DIFFERENT, $result->fields['account_name']['state']);
    }

    public function test_a_device_type_a_sync_never_writes_is_review(): void
    {
        $account = $this->matching(['device_type' => DeviceType::Mini]);
        $this->assertSame(ProviderConvergence::REVIEW, $this->evaluate($account)->fields['device_type']['state']);

        // LEVANT holding none, where the dish says Standard, is a difference too
        // (owner ruling, 2026-10-11) — and stays one: no sync writes the type.
        $account->forceFill(['device_type' => null])->saveQuietly();
        $result = $this->evaluate($account);
        $this->assertSame(ProviderConvergence::REVIEW, $result->state);
        $this->assertSame(ProviderConvergence::REVIEW, $result->fields['device_type']['state']);
        $this->assertSame(['standard', null], [$result->fields['device_type']['provider'], $result->fields['device_type']['levant']]);
        $this->sync($this->actor, $this->snapshot(), ProviderSyncMode::LIVE);
        $this->assertNull($account->fresh()->device_type);
        $this->assertSame(ProviderConvergence::REVIEW, $this->evaluate($account->fresh())->fields['device_type']['state']);
    }

    /**
     * @return array<string,array{0:?string,1:array<string,mixed>,2:string,3:?string}>
     *                                                                                 LEVANT's mailbox, the snapshot, the field state, the sync's warning
     */
    public static function billingMailboxes(): array
    {
        $read = static fn (array $mailboxes): array => ['billing_contacts' => ['mailboxes' => $mailboxes]];

        return [
            'neither holds one' => [null, $read([]), ProviderConvergence::SAME, null],
            'LEVANT holds one, Starlink lists none' => ['bg.13', $read([]), ProviderConvergence::REVIEW, ProviderSyncService::WARN_BILLING_MAILBOX_NOT_IN_STARLINK],
            'LEVANT holds one, Starlink lists only another kind of mailbox' => ['bg.13', $read(['billing@example.com']), ProviderConvergence::REVIEW, ProviderSyncService::WARN_BILLING_MAILBOX_NOT_IN_STARLINK],
            // The snapshot bills on the 13th: these mailboxes are its family, so
            // the NAMES decide (they used `bg-14` before the billing-day rule).
            'Starlink lists one, LEVANT holds none' => [null, $read(['bg-13-01@shamstar.site']), ProviderConvergence::REVIEW, ProviderSyncService::WARN_BILLING_MAILBOX_NOT_IN_LEVENT],
            'both, and they differ' => ['bg.13', $read(['bg-13-01@shamstar.site']), ProviderConvergence::REVIEW, ProviderSyncService::WARN_BILLING_MAILBOX_MISMATCH],
            'both, LEVANT\'s among Starlink\'s' => ['bg.13', $read(['bg-14@shamstar.site', 'bg-13@shamstar.site']), ProviderConvergence::SAME, null],
            // Owner, 2026-11-16: a contact from another day is wrong whatever
            // LEVANT holds — even the same name — and «متزامن» says so.
            'both name bg-10, the line bills on the 13th' => ['bg.10', $read(['bg-10@shamstar.site']), ProviderConvergence::REVIEW, ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY],
            'Starlink\'s is another day\'s, LEVANT holds none' => [null, $read(['bg-14@shamstar.site']), ProviderConvergence::REVIEW, ProviderSyncService::WARN_BILLING_MAILBOX_WRONG_DAY],
            // The names agree, the day was not read: unknown, never «متزامن»
            // on the names alone (review, 2026-11-17). The sync's own warning
            // is the interpreter's «تعذّرت قراءة يوم الفوترة», not a mailbox one.
            'names agree, the billing read failed' => ['bg.10', ['billing' => null, 'read_errors' => [['source' => 'billing', 'reason' => 'http_500']], ...$read(['bg-10@shamstar.site'])], ProviderConvergence::UNKNOWN, null],
            'names agree, the billing document is another account\'s' => ['bg.13', ['billing' => ['account_reference' => 'ACC-DF-99999999-99999-99'], ...$read(['bg-13@shamstar.site'])], ProviderConvergence::UNKNOWN, null],
            'the contacts read failed' => ['bg.13', ['billing_contacts' => null, 'read_errors' => [['source' => 'billing_contacts', 'reason' => 'http_500']]], ProviderConvergence::UNKNOWN, null],
            'the contacts were never read' => ['bg.13', ['billing_contacts' => null], ProviderConvergence::NOT_REPORTED, null],
        ];
    }

    /**
     * A read that proves Starlink lists no mailbox is evidence; a read that
     * failed is not. The sync's warning and the panel's verdict come from one
     * comparison, so they cannot disagree — and neither ever writes.
     *
     * @param  array<string,mixed>  $snapshot
     */
    #[DataProvider('billingMailboxes')]
    public function test_the_billing_mailbox_is_compared_both_ways_and_left_to_the_allocator(?string $levant, array $snapshot, string $state, ?string $warning): void
    {
        $account = $this->matching(['billing_account' => $levant]);

        $result = $this->evaluate($account, $snapshot);
        $this->assertSame($state, $result->fields['billing_account']['state']);
        $this->assertSame($warning, $state === ProviderConvergence::REVIEW ? $result->fields['billing_account']['reason'] : null);
        $this->assertSame(match ($state) {
            ProviderConvergence::REVIEW => ProviderConvergence::REVIEW,
            ProviderConvergence::UNKNOWN => ProviderConvergence::UNKNOWN,
            default => ProviderConvergence::SYNCED,
        }, $result->state);

        // The manual sync says the same, and the mailbox stays the allocator's.
        $sync = $this->sync($this->actor, $this->snapshot($snapshot), ProviderSyncMode::LIVE);
        $billingWarnings = array_values(array_filter($sync->warnings, static fn (string $w): bool => str_starts_with($w, 'billing_mailbox_')));
        $this->assertSame($warning === null ? [] : [$warning], $billingWarnings);
        $this->assertSame($levant, $account->fresh()->billing_account);
    }

    public function test_a_mailbox_starlink_does_not_list_is_a_case_named_for_what_it_is(): void
    {
        $this->matching(['billing_account' => 'bg.13']);

        $this->sync($this->actor, $this->snapshot(['billing_contacts' => ['mailboxes' => []]]), ProviderSyncMode::LIVE);

        $case = ProviderReconciliationCase::query()->where('outcome', ProviderReconciliationCase::BILLING_MAILBOX_MISMATCH)->sole();
        $this->assertSame('not_in_starlink', $case->evidence['kind']);
        $this->assertSame('bg.13', $case->evidence['levent_mailbox']);
        $this->assertSame([], $case->evidence['starlink_mailboxes']);
    }

    // ---- what cannot be read --------------------------------------------------------

    /** @return array<string,array{0:array<string,mixed>,1:string}> */
    public static function unreadable(): array
    {
        return [
            'the account name' => [['account' => ['account_name' => null], 'read_errors' => [['source' => 'account_contact', 'reason' => 'http_500']]], 'account_name'],
            'a name read only from the signed-in user' => [['account' => ['account_name_source' => ProviderSnapshot::NAME_FROM_SIGNED_IN_USER]], 'account_name'],
            'the service state' => [['service_line' => ['subscription' => ['product_id' => self::UNLIMITED, 'active' => null, 'is_suspended' => null, 'is_paused' => null]]], 'service_status'],
            'the plan' => [['service_line' => ['subscription' => ['product_id' => 'cy-unknown-product', 'product_description' => 'Something Else', 'active' => true, 'is_suspended' => false, 'is_paused' => false]]], 'financial_value_amount'],
            'the due date from an unreadable billing read' => [['billing' => null, 'read_errors' => [['source' => 'billing', 'reason' => 'http_500']]], 'payment_due_date'],
            'the billing day from an unreadable billing read' => [['billing' => null, 'read_errors' => [['source' => 'billing', 'reason' => 'http_500']]], 'payment_date'],
            'the billing day from another account\'s billing document' => [['billing' => ['account_reference' => 'ACC-DF-99999999-99999-99']], 'payment_date'],
            'an ACC the two reads disagree about' => [['account' => ['provider_account_reference' => 'ACC-DF-99999999-99999-99']], 'acc_number'],
        ];
    }

    /** @param array<string,mixed> $snapshot */
    #[DataProvider('unreadable')]
    public function test_an_essential_fact_that_cannot_be_read_is_never_synced(array $snapshot, string $column): void
    {
        $result = $this->evaluate($this->matching(), $snapshot);

        $this->assertSame(ProviderConvergence::UNKNOWN, $result->fields[$column]['state']);
        $this->assertSame(ProviderConvergence::UNKNOWN, $result->state);
    }

    public function test_standby_is_transitional_for_the_status_and_the_plan(): void
    {
        // LEVANT's old status stays as it was — and the account is not called
        // synchronized because of it.
        $result = $this->evaluate($this->matching(['service_status' => 'إيقاف مؤقت']), [
            'service_line' => ['subscription' => ['product_id' => 'gr-standby-mode', 'active' => true, 'is_suspended' => false, 'is_paused' => false, 'is_standby' => true, 'is_standby_pending' => false]],
        ]);

        $this->assertSame(ProviderConvergence::UNKNOWN, $result->state);
        foreach (['service_status', 'financial_value_amount'] as $column) {
            $this->assertSame(ProviderConvergence::UNKNOWN, $result->fields[$column]['state']);
            $this->assertSame(ProviderEvidenceInterpreter::WARN_STANDBY_TRANSITIONAL, $result->fields[$column]['reason']);
        }
    }

    public function test_a_read_the_sync_cannot_decide_without_is_undecided(): void
    {
        $result = $this->evaluate($this->matching(), ['read_errors' => [['source' => 'service_line', 'reason' => 'http_500']]]);

        $this->assertSame(ProviderConvergence::UNKNOWN, $result->state);
        $this->assertSame('service_line', $result->reason);
        $this->assertSame([], $result->fields);
    }

    public function test_a_value_starlink_does_not_report_is_not_compared(): void
    {
        // A terminal that reports no KIT: nothing contradicts LEVANT's, and a
        // sync would not touch it.
        $result = $this->evaluate($this->matching(), ['service_line' => $this->terminal(['dish_serial_number' => self::SERIAL, 'user_terminal_id' => self::UT])]);

        $this->assertSame(ProviderConvergence::NOT_REPORTED, $result->fields['kit_number']['state']);
        $this->assertSame(ProviderConvergence::SYNCED, $result->state);
    }

    public function test_a_running_activation_is_not_a_sync_away(): void
    {
        // The due date is not the activation's — and still not "a sync away":
        // the reconciler refuses the whole sync while the job runs.
        $account = $this->matching(['account_name' => 'OLD CUSTOMER NAME', 'payment_due_date' => '2026-08-13']);
        $this->activationJob($account);

        $result = $this->evaluate($account);

        $this->assertSame(ProviderConvergence::UNKNOWN, $result->state);
        $this->assertSame(ProviderConvergence::REASON_ACTIVATION, $result->reason);
        $this->assertSame(ProviderConvergence::REASON_ACTIVATION, $result->fields['account_name']['reason']);
        $this->assertSame(ProviderConvergence::DIFFERENT, $result->fields['payment_due_date']['state']);
    }

    public function test_a_snapshot_naming_another_account_judges_nothing_about_this_one(): void
    {
        $this->matching();
        $other = $this->account('1400', ['account_name' => 'CUSTOMER NAME']);

        $result = $this->evaluate($other);

        $this->assertSame(ProviderConvergence::UNKNOWN, $result->state);
        $this->assertSame(ProviderConvergence::REASON_ACCOUNT_DIFFERS, $result->reason);
        $this->assertSame([], $result->fields);
    }

    // ---- the billing day (owner ruling, 2026-10-11) -----------------------------------

    public function test_a_sync_writes_starlinks_billing_day(): void
    {
        $account = $this->matching(['payment_date' => null]);

        $this->sync($this->actor, $this->snapshot(), ProviderSyncMode::LIVE);

        $this->assertSame('13', $account->fresh()->payment_date);
    }

    /**
     * The 31st in September: the due date is clamped to the 30th; the billing
     * day is not. `payment_date` is Starlink's day — never the day of the due
     * date — so a later `DAY(payment_due_date)` would bring the 30 back, and
     * this test is what says no.
     */
    public function test_billing_day_31_stays_31_in_a_30_day_month(): void
    {
        $account = $this->matching(['payment_date' => '30', 'payment_due_date' => '2026-09-30']);
        $billing31 = ['billing' => ['account_reference' => self::ACC, 'billing_day_of_month' => 31]];

        $before = $this->evaluate($account, $billing31);
        $this->assertSame(ProviderConvergence::SAME, $before->fields['payment_due_date']['state']);
        $this->assertSame(ProviderConvergence::DIFFERENT, $before->fields['payment_date']['state']);
        $this->assertSame(ProviderConvergence::MISMATCH, $before->state);
        $this->assertSame(['31', '30'], [$before->fields['payment_date']['provider'], $before->fields['payment_date']['levant']]);

        $this->sync($this->actor, $this->snapshot($billing31), ProviderSyncMode::LIVE);

        $fresh = $account->fresh();
        $this->assertSame('31', $fresh->payment_date);
        $this->assertSame('2026-09-30', $fresh->payment_due_date?->toDateString());
        $this->assertSame(ProviderConvergence::SYNCED, $this->evaluate($fresh, $billing31)->state);
    }

    // ---- the device type is the dish's ------------------------------------------------

    /**
     * Starlink's side of the device type is read from the PHYSICAL dish serial
     * and from nothing else — not the account number, the alias, the ACC, the
     * KIT or the UT. An M account (and an M login) on a Standard dish is told
     * Standard; a plain number on a Mini dish is told Mini (the next test).
     */
    public function test_the_providers_device_type_comes_from_the_dish_serial_alone(): void
    {
        $mini = $this->account('M1300', [
            'account_name' => 'CUSTOMER NAME', 'acc_number' => self::ACC, 'serial_number' => self::SERIAL,
            'kit_number' => self::KIT, 'ut_number' => self::UT, 'device_type' => DeviceType::Mini,
        ]);
        $result = $this->evaluate($mini, ['alias_evidence' => $this->aliases('ahmadsham1300@shamstar.site')]);
        $this->assertSame(['review', 'standard', 'mini'], [
            $result->fields['device_type']['state'], $result->fields['device_type']['provider'], $result->fields['device_type']['levant'],
        ]);
    }

    public function test_a_mini_dish_on_a_plain_number_is_told_mini(): void
    {
        $standard = $this->matching(['serial_number' => 'M1HT00000001', 'kit_number' => null, 'ut_number' => null]);
        $onMiniDish = $this->evaluate($standard, ['service_line' => $this->terminal(['dish_serial_number' => 'M1HT00000001'])]);
        $this->assertSame(['review', 'mini', 'standard'], [
            $onMiniDish->fields['device_type']['state'], $onMiniDish->fields['device_type']['provider'], $onMiniDish->fields['device_type']['levant'],
        ]);
    }

    // ---- after a sync ---------------------------------------------------------------

    public function test_a_live_sync_then_a_fresh_read_clears_every_mismatch_it_repaired(): void
    {
        $account = $this->matching([
            'account_name' => 'OLD CUSTOMER NAME',
            'service_status' => 'إيقاف مؤقت',
            'financial_value_amount' => '65',
            'payment_due_date' => '2026-08-13',
            'payment_date' => '12',
            'provider_alias' => null,
            'kit_number' => 'KIT000000000OLD',
        ]);
        $this->assertSame(ProviderConvergence::MISMATCH, $this->evaluate($account)->state);

        $this->sync($this->actor, $this->snapshot(), ProviderSyncMode::LIVE);

        $after = $this->evaluate($account->fresh());
        $this->assertSame(ProviderConvergence::SYNCED, $after->state);
        $this->assertSame('1300', $account->fresh()->account_number);
    }

    public function test_a_sync_leaves_what_it_does_not_own_and_the_answer_keeps_saying_so(): void
    {
        $account = $this->matching(['billing_account' => 'bg.13', 'account_name' => 'OLD CUSTOMER NAME']);
        $contacts = ['billing_contacts' => ['mailboxes' => ['bg-14@shamstar.site']]];

        $this->sync($this->actor, $this->snapshot($contacts), ProviderSyncMode::LIVE);

        $fresh = $account->fresh();
        // The name was the sync's to write; the mailbox is the allocator's.
        $this->assertSame('CUSTOMER NAME', $fresh->account_name);
        $this->assertSame('bg.13', $fresh->billing_account);
        $this->assertSame('1300', $fresh->account_number);
        $after = $this->evaluate($fresh, $contacts);
        $this->assertSame(ProviderConvergence::REVIEW, $after->state);
        $this->assertSame(ProviderConvergence::SAME, $after->fields['account_name']['state']);
    }

    public function test_it_writes_nothing(): void
    {
        $account = $this->matching(['account_name' => 'OLD CUSTOMER NAME', 'service_status' => 'إيقاف مؤقت']);
        $this->account('1400', ['acc_number' => 'ACC-DF-77777777-77777-77']);
        $tables = ['starlink_accounts', 'provider_sync_runs', 'provider_reconciliation_cases', 'audit_events', 'starlink_operation_events', 'activation_data_entry_tasks'];
        $before = array_map(static fn (string $t): int => DB::table($t)->count(), array_combine($tables, $tables));
        $rows = StarlinkAccount::query()->orderBy('id')->get()->map->getAttributes()->all();

        $this->evaluate($account);
        $this->evaluate($account, ['billing_contacts' => ['mailboxes' => ['bg-14@shamstar.site']]]);

        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->count(), "{$table} changed");
        }
        $this->assertSame($rows, StarlinkAccount::query()->orderBy('id')->get()->map->getAttributes()->all());
    }

    // ---- who is shown what ----------------------------------------------------------

    public function test_values_follow_the_readers_permissions(): void
    {
        $result = $this->evaluate($this->matching(['billing_account' => 'bg.13', 'service_status' => 'إيقاف مؤقت']), [
            'billing_contacts' => ['mailboxes' => ['bg-14@shamstar.site']],
        ]);

        $plain = $result->toArray(false)['fields'];
        $this->assertTrue($plain['billing_account']['values_hidden']);
        $this->assertNull($plain['billing_account']['levant']);
        $this->assertNull($plain['billing_account']['provider']);
        $this->assertSame(ProviderConvergence::REVIEW, $plain['billing_account']['state']);
        // The status is on every projection that reaches this answer.
        $this->assertSame(['فعال', 'إيقاف مؤقت'], [$plain['service_status']['provider'], $plain['service_status']['levant']]);
        // The plan as LEVANT's package, never the amount.
        $this->assertSame('unlimited', $plain['plan']['provider']);

        $sensitive = $result->toArray(true)['fields'];
        $this->assertSame(['bg.14', 'bg.13'], [$sensitive['billing_account']['provider'], $sensitive['billing_account']['levant']]);

        // The stored alias is on no website projection: compared, never shown.
        foreach ([$plain, $sensitive] as $fields) {
            $this->assertTrue($fields['provider_alias']['values_hidden']);
            $this->assertNull($fields['provider_alias']['levant']);
        }
        $this->assertStringNotContainsString('ahmadsyria1300', (string) json_encode($result->toArray(true)));
    }

    // ---- the scheduled end of service (2026-11-20) -----------------------------------
    //
    // The owner's first goal for the extension is no gap between LEVANT and
    // Starlink, a scheduled stop LEVANT does not know of first of all. So the
    // gap must read as one, and only where a live sync closes it.

    public function test_a_scheduled_stop_levant_does_not_hold_needs_a_sync_and_a_live_sync_closes_it(): void
    {
        $account = $this->matching();
        $before = $this->evaluate($account, $this->ending('2026-10-13T00:00:00Z'));
        $this->assertSame(ProviderConvergence::MISMATCH, $before->state);
        $this->assertSame(ProviderConvergence::DIFFERENT, $before->fields['service_end']['state']);
        $shown = $before->toArray(false)['fields']['service_end'];
        $this->assertSame(['2026-10-13', null], [$shown['provider'], $shown['levant']]);

        $this->sync($this->actor, $this->snapshot($this->ending('2026-10-13T00:00:00Z')), ProviderSyncMode::LIVE);

        $after = $this->evaluate($account->fresh(), $this->ending('2026-10-13T00:00:00Z'));
        $this->assertSame(ProviderConvergence::SAME, $after->fields['service_end']['state']);
        $this->assertSame(ProviderConvergence::SYNCED, $after->state);
        $this->assertSame('2026-10-13', $after->toArray(false)['fields']['service_end']['levant']);
    }

    public function test_a_stop_starlink_cancelled_or_moved_needs_a_sync_and_a_completed_one_does_not(): void
    {
        $account = $this->matching();
        $this->sync($this->actor, $this->snapshot($this->ending('2026-10-13T00:00:00Z')), ProviderSyncMode::LIVE);

        // Resumed before the date: Starlink reports no end; LEVANT still holds it.
        $cancelled = $this->evaluate($account->fresh(), $this->ending(null));
        $this->assertSame(ProviderConvergence::DIFFERENT, $cancelled->fields['service_end']['state']);
        $this->assertSame(ProviderConvergence::MISMATCH, $cancelled->state);
        // Another date: a new schedule.
        $this->assertSame(ProviderConvergence::DIFFERENT, $this->evaluate($account->fresh(), $this->ending('2026-11-13T00:00:00Z'))->fields['service_end']['state']);
        // Milliseconds Starlink sends and the stored column rounds away agree.
        $this->assertSame(ProviderConvergence::SAME, $this->evaluate($account->fresh(), $this->ending('2026-10-13T00:00:00.600Z'))->fields['service_end']['state']);
        // The date reached, the stop not read yet (`due_unverified`): LEVANT still holds it.
        $row = ProviderServiceSchedule::where('starlink_account_id', $account->id)->firstOrFail();
        $row->forceFill(['state' => 'due_unverified'])->saveQuietly();
        $this->assertSame(ProviderConvergence::SAME, $this->evaluate($account->fresh(), $this->ending('2026-10-13T00:00:00Z'))->fields['service_end']['state']);
        $row->forceFill(['state' => 'scheduled'])->saveQuietly();

        // A later read (the service keeps only reads newer than the last).
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
        $this->sync($this->actor, $this->snapshot($this->ending(null)), ProviderSyncMode::LIVE);
        $this->assertSame(ProviderConvergence::SAME, $this->evaluate($account->fresh(), $this->ending(null))->fields['service_end']['state'], 'the cancellation was not recorded');

        // A stop that happened, whose date Starlink then cleared, is history — not a gap.
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
        $this->sync($this->actor, $this->snapshot($this->ending('2026-10-13T00:00:00Z')), ProviderSyncMode::LIVE);
        ProviderServiceSchedule::where('starlink_account_id', $account->id)->firstOrFail()->forceFill(['state' => 'fulfilled'])->saveQuietly();
        $this->assertSame(ProviderConvergence::SAME, $this->evaluate($account->fresh(), $this->ending(null))->fields['service_end']['state']);
    }

    public function test_no_end_date_reported_is_not_compared_and_one_a_sync_would_not_record_is_unknown(): void
    {
        $account = $this->matching();
        // An older Extension sends no end date at all: nothing compared, the account still synced.
        $old = $this->evaluate($account);
        $this->assertSame(ProviderConvergence::NOT_REPORTED, $old->fields['service_end']['state']);
        $this->assertSame(ProviderConvergence::SYNCED, $old->state);
        // Control: an explicit "none" with none held agrees.
        $this->assertSame(ProviderConvergence::SAME, $this->evaluate($account, $this->ending(null))->fields['service_end']['state']);

        // Standby's transition, and a line read naming another account: a sync
        // would not record the date, so it is never "a sync away".
        $standby = $this->ending('2026-10-13T00:00:00Z', ['product_id' => 'gr-standby-mode', 'is_standby' => true, 'is_standby_pending' => false]);
        $otherLine = ['service_line' => ['account_reference_id' => 'ACC-DF-99999999-99999-99'] + $this->ending('2026-10-13T00:00:00Z')['service_line']];
        $noAcc = ['account' => ['provider_account_reference' => null], 'service_line' => ['account_reference_id' => null] + $this->ending('2026-10-13T00:00:00Z')['service_line']] + $this->ending('2026-10-13T00:00:00Z');
        foreach (['standby' => $standby, 'another account\'s line' => $otherLine, 'no ACC read' => $noAcc] as $why => $snapshot) {
            $field = $this->evaluate($account, $snapshot)->fields['service_end'];
            $this->assertSame(ProviderConvergence::UNKNOWN, $field['state'], $why);
            $this->assertSame(ProviderConvergence::REASON_SCHEDULE_UNRECORDABLE, $field['reason'], $why);
        }

        // Agreement is decided before recordability (review, 2026-11-21): on the
        // same unrecordable reads, both sides saying "no end" is `same`, and the
        // account's state is the one it had before `service_end` existed.
        $none = fn (array $read): array => array_replace_recursive($read, ['service_line' => ['subscription' => ['end_date' => null]]]);
        $withoutKey = function (array $read): array {
            unset($read['service_line']['subscription']['end_date']);

            return $read;
        };
        foreach (['standby' => $standby, 'another account\'s line' => $otherLine, 'no ACC read' => $noAcc] as $why => $snapshot) {
            $agreed = $this->evaluate($account, $none($snapshot));
            $this->assertSame(ProviderConvergence::SAME, $agreed->fields['service_end']['state'], $why);
            $this->assertSame($this->evaluate($account, $withoutKey($snapshot))->state, $agreed->state, $why);
        }
    }

    // ---- nothing forgotten ----------------------------------------------------------

    public function test_every_column_of_the_account_table_is_classified_exactly_once(): void
    {
        $classified = [
            ...ProviderConvergence::SYNCED_COLUMNS,
            ...ProviderConvergence::REVIEW_COLUMNS,
            ...ProviderConvergence::UNRESOLVED_COLUMNS,
            ...ProviderConvergence::LEVANT_ONLY_COLUMNS,
        ];
        $this->assertSame(count($classified), count(array_unique($classified)), 'a column is classified twice');

        $columns = Schema::getColumnListing('starlink_accounts');
        sort($columns);
        sort($classified);
        $this->assertSame($columns, $classified, 'a column of starlink_accounts is not classified for Provider Sync convergence');
    }

    public function test_every_column_the_provider_may_write_is_compared_or_named_undecided(): void
    {
        $writable = ProviderDetailsWriter::WRITABLE;
        sort($writable);
        $compared = [...ProviderConvergence::SYNCED_COLUMNS, 'billing_account', ...ProviderConvergence::UNRESOLVED_COLUMNS];
        sort($compared);

        $this->assertSame($writable, $compared);
        $this->assertSame([], array_intersect(ProviderConvergence::REVIEW_COLUMNS, ProviderConvergence::SYNCED_COLUMNS));
    }

    public function test_every_column_the_interpreter_derives_is_a_synced_column_and_all_of_them_are_derived(): void
    {
        $facts = app(ProviderEvidenceInterpreter::class)->interpret($this->snapshot(), CarbonImmutable::now());

        $derived = array_keys($facts->fields);
        sort($derived);
        $synced = ProviderConvergence::SYNCED_COLUMNS;
        sort($synced);
        $this->assertSame($synced, $derived);
    }

    public function test_every_interpreter_warning_names_what_it_leaves_unproven(): void
    {
        $warnings = array_values(array_filter(
            (new ReflectionClass(ProviderEvidenceInterpreter::class))->getConstants(),
            static fn (string $name): bool => str_starts_with($name, 'WARN_'),
            ARRAY_FILTER_USE_KEY,
        ));
        sort($warnings);
        $mapped = array_keys(ProviderConvergence::UNKNOWN_WHEN);
        sort($mapped);

        $this->assertSame($warnings, $mapped);
    }

    public function test_every_compared_column_reaches_the_extension_under_a_key(): void
    {
        $this->assertSame(
            [...ProviderConvergence::SYNCED_COLUMNS, ...ProviderConvergence::REVIEW_COLUMNS],
            array_values(array_filter(
                [...ProviderConvergence::SYNCED_COLUMNS, ...ProviderConvergence::REVIEW_COLUMNS],
                static fn (string $column): bool => array_key_exists($column, ProviderConvergenceResult::KEYS),
            )),
        );
        // The linked commercial plan is an extra comparison with its OWN key: it
        // no longer shares 'plan' with the legacy money amount, which would hide
        // one under the other once both reach a linked account's panel (off mode).
        $this->assertSame('plan', ProviderConvergenceResult::KEYS['financial_value_amount']);
        $this->assertSame('commercial_plan', ProviderConvergenceResult::KEYS['commercial_plan_id']);
        $this->assertCount(count(ProviderConvergenceResult::KEYS), array_unique(ProviderConvergenceResult::KEYS), 'every column serializes under a distinct key — none hides another');
    }

    // ---- helpers --------------------------------------------------------------------

    /**
     * Account 1300 holding exactly what the default snapshot reads.
     *
     * @param  array<string,mixed>  $overrides
     */
    private function matching(array $overrides = []): StarlinkAccount
    {
        return $this->account('1300', $overrides + [
            'account_name' => 'CUSTOMER NAME',
            'acc_number' => self::ACC,
            'serial_number' => self::SERIAL,
            'kit_number' => self::KIT,
            'ut_number' => self::UT,
            'financial_value_amount' => '130',
            'service_status' => 'فعال',
            'payment_due_date' => '2026-09-13',
            'payment_date' => '13',
            'provider_alias' => 'ahmadsyria1300',
        ]);
    }

    /**
     * A fresh read (a live sync records a schedule only from one) of the
     * default line, with Starlink's end date — or its explicit none.
     *
     * @param  array<string,mixed>  $subscription
     * @return array<string,mixed>
     */
    private function ending(?string $end, array $subscription = []): array
    {
        return [
            'observed_at' => CarbonImmutable::now()->utc()->toIso8601ZuluString(),
            'service_line' => ['subscription' => $subscription + [
                'product_id' => self::UNLIMITED, 'product_description' => 'Roam - Unlimited',
                'active' => true, 'is_suspended' => false, 'is_paused' => false, 'end_date' => $end,
            ]],
        ];
    }

    /** @param array<string,mixed> $snapshot */
    private function evaluate(StarlinkAccount $account, array $snapshot = []): ProviderConvergenceResult
    {
        return app(ProviderConvergence::class)->evaluate($this->snapshot($snapshot), $account->fresh(), CarbonImmutable::now());
    }

    private function activationJob(StarlinkAccount $account): void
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
            'status' => ActivationStatus::Pending,
        ]);
    }
}
