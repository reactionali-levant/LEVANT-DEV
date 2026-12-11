<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * The workbook's write into the estate.
 *
 * ## What this file is really guarding
 *
 * A credential that lives on an employee's laptop, inside a workbook, is the
 * weakest thing that can reach account data — so the interesting assertions are
 * not "the happy path works" but "and it can do nothing else". A stolen Excel
 * token must not read master data, touch activation, export, delete, or write a
 * field the operator does not author.
 *
 * The endpoint is deliberately outside the session group every other account
 * write sits in: a workbook cannot hold a browser session with a fresh second
 * factor, and loosening those routes so it could would weaken the whole write
 * surface for one client.
 */
final class ExcelAccountSyncTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private const URL = '/api/accounts/excel-sync/rows';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'الجهة'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'المستودع'])->save();
    }

    // ---- the boundary ----------------------------------------------------------

    public function test_a_request_without_a_token_is_refused(): void
    {
        $this->postJson(self::URL, ['rows' => [['account_number' => '109']]])
            ->assertStatus(401)->assertJsonPath('code', 'token_missing');
    }

    public function test_a_token_without_the_excel_ability_is_refused(): void
    {
        // The extension's own token must not reach the estate. This is the
        // whole point of putting an ability on it.
        $this->asWorkbook($this->operator(), ['module.starlink.code.request']);

        $this->postJson(self::URL, ['rows' => [['account_number' => '109']]])
            ->assertStatus(403)->assertJsonPath('code', 'token_legacy');
    }

    public function test_the_excel_token_reaches_nothing_but_the_sync_endpoint(): void
    {
        /*
         * The stolen-token test, and the reason the ability is narrow.
         *
         * Everything else in the accounts module is session + 2FA, so a bearer
         * token — however valid for the sync — is refused by all of it.
         */
        $this->asWorkbook($this->operator());

        foreach ([
            '/api/accounts/starlink-accounts',
            '/api/accounts/master-data/admin/classifications',
            '/api/accounts/starlink-accounts-export',
            '/api/accounts/activation-data-entry',
        ] as $url) {
            $response = $this->getJson($url);
            $this->assertContains(
                $response->getStatusCode(),
                [401, 403],
                "an Excel token reached {$url}",
            );
        }
    }

    // ---- writing ---------------------------------------------------------------

    public function test_a_standard_row_updates_its_account(): void
    {
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'row' => 5, 'account_number' => '109', 'account_name' => 'اسم جديد', 'billing_account' => 'bg-7',
        ]]])->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('failed', 0)
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.row', 5);

        $account = $account->fresh();
        $this->assertSame('اسم جديد', $account->account_name);
        $this->assertSame('bg-7', $account->billing_account);
    }

    /**
     * An old workbook still open on somebody's computer must not start failing.
     *
     * The VBA that ships today stops sending `financial_value_currency`, but a
     * copy already open in Excel does not reload itself. If the server refused
     * a payload carrying the obsolete key, the rollout would become a big-bang:
     * every employee would need the rebuilt workbook at the exact moment the
     * backend deployed, and anyone who pressed the button before that would get
     * a sudden unexplained failure.
     *
     * So the key is accepted and DISCARDED at the HTTP boundary. That is
     * protocol compatibility, not a return of currency to the domain: it is not
     * stored, not returned, not displayed, and reaches no pricing, fingerprint
     * or validation path.
     */
    public function test_a_legacy_payload_carrying_a_currency_still_syncs_and_the_currency_is_discarded(): void
    {
        $account = $this->account('110');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'row' => 5,
            'account_number' => '110',
            'financial_value_amount' => '65',
            // The obsolete field the old VBA still sends.
            'financial_value_currency' => 'USD',
        ]]])->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('failed', 0)
            ->assertJsonPath('results.0.status', 'synced');

        $account = $account->fresh();
        $this->assertSame('65.00', (string) $account->financial_value_amount);

        // The column does not exist any more; the value must not have been
        // smuggled anywhere else either.
        $this->assertArrayNotHasKey('financial_value_currency', $account->getAttributes());
    }

    public function test_a_legacy_currency_alone_does_not_count_as_a_writable_field(): void
    {
        /*
         * The other half of the rule. A discarded field must not make a row
         * look like it carried an instruction: a payload whose ONLY content is
         * the obsolete key is a row that says nothing, and answering "synced"
         * would report work that did not happen.
         */
        $this->account('111');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'row' => 6,
            'account_number' => '111',
            'financial_value_currency' => 'USD',
        ]]])->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'no_writable_fields');
    }

    public function test_a_mini_row_updates_its_account(): void
    {
        $this->account('M74', DeviceType::Mini);
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => 'M74', 'account_name' => 'ميني']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('ميني', StarlinkAccount::query()->where('account_number', 'M74')->value('account_name'));
    }

    public function test_one_row_and_many_rows_take_the_same_path(): void
    {
        // A batch of one is not a special case. Every row is decided on its own
        // and reported in the order it was sent.
        $this->account('109');
        $this->account('283');
        $this->account('1491');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [
            ['account_number' => '109', 'account_name' => 'أ'],
            ['account_number' => '283', 'account_name' => 'ب'],
            ['account_number' => '1491', 'account_name' => 'ج'],
        ]])->assertOk()->assertJsonPath('synced', 3)->assertJsonPath('failed', 0);

        $this->assertSame('ب', StarlinkAccount::query()->where('account_number', '283')->value('account_name'));
    }

    public function test_a_failed_row_never_hides_the_rows_that_worked(): void
    {
        /*
         * The reason there is no client-side Preview screen: the server decides
         * every row separately and says so. A bad row in the middle of a
         * selection must not roll back its neighbours or mask them.
         */
        $this->account('109');
        $this->account('1491');
        $this->asWorkbook($this->operator());

        $response = $this->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '109', 'account_name' => 'أ'],
            ['row' => 4, 'account_number' => '999999', 'account_name' => 'مفقود'],
            ['row' => 5, 'account_number' => '1491', 'account_name' => 'ج'],
        ]])->assertOk();

        $response->assertJsonPath('synced', 2)->assertJsonPath('failed', 1);
        $response->assertJsonPath('results.1.status', 'failed')
            ->assertJsonPath('results.1.reason', 'account_not_found')
            ->assertJsonPath('results.1.row', 4);

        $this->assertSame('أ', StarlinkAccount::query()->where('account_number', '109')->value('account_name'));
        $this->assertSame('ج', StarlinkAccount::query()->where('account_number', '1491')->value('account_name'));
    }

    public function test_a_malformed_account_number_is_refused_before_any_lookup(): void
    {
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => 'X99', 'account_name' => 'أ']]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'invalid_account_number');
    }

    public function test_leading_zeros_are_part_of_the_identity(): void
    {
        // `000123` and `123` are two devices. A workbook row naming one must
        // never land on the other.
        $padded = $this->account('000123');
        $bare = $this->account('123');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '000123', 'account_name' => 'مصفّر']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('مصفّر', $padded->fresh()->account_name);
        $this->assertNotSame('مصفّر', $bare->fresh()->account_name);
    }

    public function test_an_emptied_cell_clears_the_column(): void
    {
        $account = $this->account('109');
        $account->forceFill(['billing_account' => 'bg-1'])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'billing_account' => '']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertNull($account->fresh()->billing_account);
    }

    // ---- the allow-list --------------------------------------------------------

    public function test_the_workbook_writes_serial_and_status_but_never_allocation_machinery(): void
    {
        /*
         * The boundary moved, deliberately — this test used to assert the
         * opposite. The first version of this endpoint treated the workbook as
         * a restricted client that may patch a few descriptive columns, and
         * silently ignored the serial and the status. That was the wrong
         * product assumption: for the Data Entry workflow the selected
         * workbook row IS the authoritative record for every mapped column —
         * the same authority Smart Import already grants the very same file.
         *
         * What stays out is the retired allocation machinery. No file column
         * moves it, exactly as Smart Import refuses it, and `row_color` stays
         * operator-authored on the web.
         */
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'account_name' => 'مسموح',
            'serial_number' => '4PBA99999999',
            'service_status' => 'غير مفعل بعد',
            'type' => 'جهاز جديد',
            'allocation_status' => 'available',
            'allocation_order' => 1,
            'availability_status' => 'unavailable',
            'row_color' => '#FF0000',
        ]]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $account = $account->fresh();
        $this->assertSame('مسموح', $account->account_name);
        $this->assertSame('4PBA99999999', $account->serial_number, 'the workbook serial did not land');
        $this->assertSame('غير مفعل بعد', $account->service_status, 'the workbook status did not land');
        $this->assertSame('جهاز جديد', $account->type);
        $this->assertNull($account->row_color, 'a file column wrote the operator-authored row colour');
        $this->assertNotSame(1, (int) $account->allocation_order, 'a file column moved retired allocation machinery');
    }

    public function test_a_row_carrying_only_unwritable_fields_is_reported_not_silently_ignored(): void
    {
        // `serial_number` moved into the writable set with the authoritative
        // contract, so the unwritable specimen is now the retired allocation
        // column — which no file may ever move.
        $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'allocation_status' => 'available']]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'no_writable_fields');
    }

    public function test_an_account_held_by_a_running_activation_refuses_the_whole_row(): void
    {
        /*
         * This test used to assert the opposite half: the owned columns were
         * withheld, the rest of the row was written, and the result came back
         * `synced` with a note. That was wrong under the authoritative-row
         * contract, and the boundary moved.
         *
         * The old rule produced an account that was half the workbook and half
         * something else, reported as a success. An operator who selects a row
         * and presses sync has declared that whole row true; there is no version
         * of that instruction which means "apply the parts you feel like". So a
         * row that would change a column an open job also writes is refused
         * entire — `activation_in_progress` — and NOTHING mutates, including the
         * billing account that the old rule let through.
         *
         * The trade is deliberate: the operator retries once the job finishes
         * and gets the complete row, instead of never learning that two of their
         * cells silently did not take.
         *
         * `ExcelSyncActivationOwnershipTest` carries the rest of this rule —
         * chiefly that a FINISHED activation holds nothing at all.
         */
        $account = $this->account('109');
        $this->activeJobFor($account);
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'account_name' => 'أثناء التفعيل',
            'billing_account' => 'bg-3',
        ]]])
            ->assertOk()
            ->assertJsonPath('synced', 0)
            ->assertJsonPath('failed', 1)
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'activation_in_progress');

        $account = $account->fresh();
        $this->assertNotSame('أثناء التفعيل', $account->account_name, 'the workbook raced the running job for the name');
        $this->assertNull($account->billing_account, 'the row half-applied: an unowned column landed from a refused row');
        $this->assertSame(1, IntakeActivationJob::query()->where('starlink_account_id', $account->id)->count());
    }

    // ---- identifier integrity ---------------------------------------------------

    public function test_the_workbook_cannot_take_an_identifier_another_account_holds(): void
    {
        /*
         * The same rule Smart Import enforces as `account_identifier_conflict`,
         * and the reason it has to exist here too: a narrower endpoint must not
         * become a cheaper way around a protection the bulk path applies.
         *
         * KIT, UT and ACC each identify one physical thing. A workbook row
         * claiming one that another account already holds is describing two
         * accounts at once, and no rule says which of the two is right — so the
         * row is refused rather than resolved by guessing.
         */
        $holder = $this->account('900');
        $holder->forceFill([
            'kit_number' => 'KIT900', 'ut_number' => 'UT900', 'acc_number' => 'ACC900',
        ])->saveQuietly();
        $this->account('901');

        $this->asWorkbook($this->operator());

        foreach ([
            ['kit_number' => 'KIT900'],
            ['ut_number' => 'UT900'],
            ['acc_number' => 'ACC900'],
        ] as $claim) {
            $this->postJson(self::URL, ['rows' => [['account_number' => '901'] + $claim]])
                ->assertOk()
                ->assertJsonPath('results.0.status', 'failed')
                ->assertJsonPath('results.0.reason', 'account_identifier_conflict');
        }

        $other = StarlinkAccount::query()->where('account_number', '901')->first();
        $this->assertNull($other->kit_number, 'a contested KIT was written anyway');
        $this->assertNull($other->ut_number);
        $this->assertNull($other->acc_number);
        // And the account that legitimately holds them keeps them.
        $holder = $holder->fresh();
        $this->assertSame('KIT900', $holder->kit_number);
    }

    public function test_an_account_may_keep_and_clear_its_own_identifiers(): void
    {
        // The control. The conflict rule is about ANOTHER account's identifier;
        // re-sending your own is not a conflict, and emptying the cell clears
        // it like any other column.
        $account = $this->account('900');
        $account->forceFill(['kit_number' => 'KIT900'])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '900', 'kit_number' => 'KIT900']]])
            ->assertOk()->assertJsonPath('results.0.status', 'unchanged');

        $this->postJson(self::URL, ['rows' => [['account_number' => '900', 'kit_number' => 'KIT901']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');
        $this->assertSame('KIT901', $account->fresh()->kit_number);

        $this->postJson(self::URL, ['rows' => [['account_number' => '900', 'kit_number' => '']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');
        $this->assertNull($account->fresh()->kit_number);
    }

    public function test_the_account_number_itself_is_never_writable(): void
    {
        // It is the match key and the immutable business key. A row cannot
        // rename the account it selected.
        $account = $this->account('900');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '900', 'account_name' => 'مسموح', 'id' => 999,
        ]]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('900', $account->fresh()->account_number);
        $this->assertSame($account->id, (int) $account->fresh()->id);
    }

    // ---- the serial ------------------------------------------------------------

    public function test_a_serial_held_by_another_account_refuses_the_row(): void
    {
        // The serial is UNIQUE at the database and the activation identity.
        // A workbook claiming one that another account holds is refused with a
        // clear per-row conflict — never silently ignored, never resolved by
        // guessing which of the two accounts is right.
        $holder = $this->account('900');
        $holder->forceFill(['serial_number' => '4PBA11111111'])->saveQuietly();
        $claimer = $this->account('901');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '901', 'serial_number' => '4PBA11111111']]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'account_identifier_conflict');

        $this->assertNull($claimer->fresh()->serial_number);
        $this->assertSame('4PBA11111111', $holder->fresh()->serial_number);
    }

    public function test_a_blank_serial_cell_clears_the_serial(): void
    {
        // Full-row replacement: present-but-blank clears, exactly like every
        // other mapped column. NULL, never '', because '' is a value to the
        // unique index and two of them would collide.
        $account = $this->account('900');
        $account->forceFill(['serial_number' => '4PBA22222222'])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '900', 'serial_number' => '']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertNull($account->fresh()->serial_number);
    }

    // ---- the service status ----------------------------------------------------

    public function test_service_status_from_the_workbook_replaces_the_stored_status(): void
    {
        $account = $this->account('109');
        $account->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'service_status' => 'محظور']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('محظور', $account->fresh()->service_status);
    }

    public function test_a_status_alias_canonicalises_on_write(): void
    {
        // The same canonicaliser every other writer uses: the hamza-less
        // spelling stores as the canonical one, never as a seventh vocabulary
        // word.
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'service_status' => 'ايقاف مؤقت']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('إيقاف مؤقت', $account->fresh()->service_status);
    }

    public function test_ready_for_activation_lands_immediately_through_the_domain_transition(): void
    {
        /*
         * The explicit product rule: Excel says `جاهز للتفعيل`, the account IS
         * `جاهز للتفعيل` the moment the sync succeeds — global pool stock by
         * device type, reachable by the next unknown serial. Routed through
         * `ServiceStatusTransitionService`, the same door the web form uses,
         * so the pool rules still hold (see the refusal test below).
         */
        $account = $this->account('109');
        $account->forceFill(['service_status' => 'غير مفعل بعد'])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'service_status' => 'جاهز للتفعيل']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('جاهز للتفعيل', $account->fresh()->service_status);
    }

    public function test_the_workbook_can_move_a_device_out_of_the_pool_to_reserved_for_transfer(): void
    {
        /*
         * `محجوز للنقل` on the surface Data Entry actually works in.
         *
         * Leaving `جاهز للتفعيل` is a pool crossing, so the row goes through
         * `ServiceStatusTransitionService::applyLocked()` and the word has to be
         * APPROVED to get through — the same gate the account form uses. A row
         * moving between two non-pool statuses never reaches it and would prove
         * nothing about the vocabulary.
         *
         * The device stops being claimable stock in the same write, which is the
         * operational point: it is spoken for because it is being moved.
         */
        $account = $this->account('109');
        $account->forceFill(['service_status' => 'جاهز للتفعيل'])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'service_status' => 'محجوز للنقل']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('محجوز للنقل', $account->fresh()->service_status);
        $this->assertSame(
            0,
            StarlinkAccount::query()->where('service_status', 'جاهز للتفعيل')->count(),
            'the device stayed in the ready pool after the workbook reserved it for transfer',
        );
    }

    public function test_a_refused_pool_transition_fails_the_row_and_rolls_back_every_field(): void
    {
        /*
         * Per-row atomicity, proven on the hardest case: the ordinary columns
         * are written first (the transition must judge the values the row is
         * establishing), so a pool refusal AFTER them must take the whole row
         * back with it. A serial-bearing account claiming `جاهز للتفعيل` is
         * inventory that lies — refused, and the name edit in the same row
         * must not survive the refusal.
         */
        $account = $this->account('109');
        $account->forceFill([
            'account_name' => 'الاسم القديم',
            'serial_number' => '4PBA33333333',
            'service_status' => 'غير مفعل بعد',
        ])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'account_name' => 'اسم جديد',
            'serial_number' => '4PBA33333333',
            'service_status' => 'جاهز للتفعيل',
        ]]])->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'service_status_blocked_serial_present');

        $account = $account->fresh();
        $this->assertSame('الاسم القديم', $account->account_name, 'a refused row partially mutated the account');
        $this->assertSame('غير مفعل بعد', $account->service_status);
    }

    public function test_a_blank_status_cell_clears_the_status_through_the_domain(): void
    {
        // `applyLocked(null)` is the domain's own defined clear — audited,
        // active-job-guarded — so the workbook's blank cell routes there
        // rather than around it.
        $account = $this->account('109');
        $account->forceFill(['service_status' => 'فعال'])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'service_status' => '']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertNull($account->fresh()->service_status);
    }

    // ---- the hierarchy ---------------------------------------------------------

    public function test_named_hierarchy_cells_move_the_account(): void
    {
        // Resolved by `HierarchyResolutionService` — the same exact-match,
        // parent-first resolver Smart Import uses. Names, never ids, and the
        // site's old hierarchy is replaced when the workbook names another one.
        [$otherClassification, $otherEntity, $otherPlace] = $this->otherBranch();
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'source_classification' => 'شركة الفرات',
            'source_entity' => 'فرع الرقة',
            'source_distribution_place' => 'مستودع الرقة',
        ]]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $account = $account->fresh();
        $this->assertSame($otherClassification->id, (int) $account->classification_id);
        $this->assertSame($otherEntity->id, (int) $account->entity_id);
        $this->assertSame($otherPlace->id, (int) $account->distribution_place_id);
    }

    public function test_a_blank_hierarchy_cell_clears_and_says_so(): void
    {
        /*
         * The workbook carries all three hierarchy columns by contract, so a
         * blank cell is an instruction, not an omission — the same
         * workbook-authoritative rule Smart Import applies
         * (`WARN_CLEARED_BY_BLANK`), reported per row so the operator can see
         * the clear happened on purpose.
         */
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $response = $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'source_classification' => '',
            'source_entity' => '',
            'source_distribution_place' => '',
        ]]])->assertOk();

        $response->assertJsonPath('results.0.status', 'synced');
        $this->assertContains('hierarchy_cleared_by_blank', $response->json('results.0.warnings') ?? []);

        $account = $account->fresh();
        $this->assertNull($account->classification_id);
        $this->assertNull($account->entity_id);
        $this->assertNull($account->distribution_place_id);
    }

    public function test_a_contradictory_hierarchy_is_refused(): void
    {
        // Blank parent + named child asserts two things no row can be at once.
        // Same refusal, same reason string, as Smart Import.
        $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'source_classification' => '',
            'source_entity' => 'الجهة',
            'source_distribution_place' => '',
        ]]])->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'contradictory_hierarchy');
    }

    /**
     * The optional Place (2026-11) keeps the workbook's blank-cell rule: a
     * blank Place cell under a named Entity clears the Place alone and leaves
     * the account filed at its Entity, which is now a valid account.
     */
    public function test_a_blank_place_cell_clears_only_the_place(): void
    {
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'source_classification' => 'شركة الشام',
            'source_entity' => 'الجهة',
            'source_distribution_place' => '',
        ]]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $account = $account->fresh();
        $this->assertSame((int) $this->entity->id, (int) $account->entity_id);
        $this->assertNull($account->distribution_place_id);
    }

    public function test_a_named_place_under_a_blank_entity_is_refused(): void
    {
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'source_classification' => 'شركة الشام',
            'source_entity' => '',
            'source_distribution_place' => 'المستودع',
        ]]])->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'contradictory_hierarchy');

        $this->assertSame((int) $this->place->id, (int) $account->fresh()->distribution_place_id);
    }

    public function test_an_unknown_hierarchy_name_is_refused_never_created(): void
    {
        /*
         * Smart Import turns an unknown name into a creation plan; this
         * boundary deliberately does not. A workbook token is the weakest
         * credential that reaches account data, and minting master data from
         * it would let a cell typo invent an access-control boundary. The row
         * fails with a stable reason; the record is created on the platform
         * first, then the row syncs.
         */
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'source_classification' => 'شركة الشام',
            'source_entity' => 'فرع لم يُنشأ بعد',
            'source_distribution_place' => '',
        ]]])->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'hierarchy_not_found');

        $this->assertSame($this->entity->id, (int) $account->fresh()->entity_id);
    }

    public function test_a_shared_place_is_linked_not_duplicated(): void
    {
        /*
         * The many-to-many rule, on the write path this endpoint owns: one
         * depot serving many branches is ONE `distribution_places` row and one
         * assignment per branch. A workbook naming an existing place from a
         * branch not yet linked to it gains the link — never a duplicate
         * place, which is the ~47-duplicates production defect this estate
         * already lived through once.
         */
        // The fixture place is already linked to the first entity by its
        // creation; the second branch is not linked to it — that missing link
        // is what this row must create.
        $secondEntity = new Entity;
        $secondEntity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع ثانٍ'])->save();

        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'source_classification' => 'شركة الشام',
            'source_entity' => 'فرع ثانٍ',
            'source_distribution_place' => 'المستودع',
        ]]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $account = $account->fresh();
        $this->assertSame($secondEntity->id, (int) $account->entity_id);
        $this->assertSame($this->place->id, (int) $account->distribution_place_id);
        $this->assertSame(1, DistributionPlace::query()->where('name', 'المستودع')->count(), 'the place was duplicated');
        $this->assertTrue(
            EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $secondEntity->id)
                ->where('distribution_place_id', $this->place->id)
                ->where('is_active', true)
                ->exists(),
            'the shared-place assignment was not created',
        );
    }

    public function test_a_hierarchy_move_needs_real_import_authority(): void
    {
        // Moving an account between branches is Smart Import's authority, and
        // the ability alone must not stand in for it — otherwise the workbook
        // token is a cheaper way around the EXPLICIT_ONLY import keys.
        [$otherClassification] = $this->otherBranch();
        $account = $this->account('109');
        $this->asWorkbook($this->scopedOperator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'source_classification' => 'شركة الفرات',
            'source_entity' => 'فرع الرقة',
            'source_distribution_place' => '',
        ]]])->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'permission_denied');

        $this->assertSame($this->classification->id, (int) $account->fresh()->classification_id);
        $this->assertNotSame($otherClassification->id, (int) $account->fresh()->classification_id);
    }

    // ---- the dates -------------------------------------------------------------

    public function test_a_due_date_survives_exactly_as_written(): void
    {
        // The 2026-08-18 → 1970-01-01 regression. An ISO date stays that date;
        // the d/m/Y spelling the estate's files also carry normalises to the
        // same storage the CSV reader has always produced.
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'payment_due_date' => '2026-08-18']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');
        $this->assertSame('2026-08-18', $account->fresh()->payment_due_date?->format('Y-m-d'));

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'payment_due_date' => '19/08/2026']]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');
        $this->assertSame('2026-08-19', $account->fresh()->payment_due_date?->format('Y-m-d'));
    }

    public function test_an_excel_date_serial_is_refused_not_stored_as_epoch(): void
    {
        /*
         * The root cause of 1970-01-01: a client leaking Excel's internal date
         * serial (46252, not "2026-08-18") used to fall into the `date` cast,
         * which read it as a Unix timestamp. A number is never a calendar date
         * on this boundary — the row is refused by name, and nothing else on
         * it is applied.
         */
        $account = $this->account('109');
        $account->forceFill(['account_name' => 'قبل'])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109', 'account_name' => 'بعد', 'payment_due_date' => '46252',
        ]]])->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'invalid_payment_due_date');

        $account = $account->fresh();
        $this->assertNull($account->payment_due_date);
        $this->assertSame('قبل', $account->account_name, 'a refused row partially mutated the account');
    }

    public function test_the_payment_day_stores_the_evaluated_number_as_text(): void
    {
        // `تاريخ الدفع` is a day-of-month the workbook computes with =DAY(). The
        // payload carries the EVALUATED value — 18, never the formula source —
        // and the column stores it as the text Smart Import has always stored.
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'payment_date' => 18]]])
            ->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('18', (string) $account->fresh()->payment_date);
    }

    // ---- the account financial value -------------------------------------------

    public function test_the_financial_value_lands_and_clears(): void
    {
        $account = $this->account('109');
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'financial_value_amount' => 130,
        ]]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $account = $account->fresh();
        $this->assertSame('130.00', (string) $account->financial_value_amount);

        $this->postJson(self::URL, ['rows' => [[
            'account_number' => '109',
            'financial_value_amount' => '',
        ]]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $account = $account->fresh();
        $this->assertNull($account->financial_value_amount);
    }

    // ---- scope -----------------------------------------------------------------

    public function test_a_scoped_token_cannot_reach_an_account_outside_its_grants(): void
    {
        /*
         * The token acts AS a person, so it sees exactly the rows they see.
         * A scoped operator with a grant on one classification cannot write a
         * row in another, and the refusal names no detail about it.
         */
        $mine = $this->account('109');
        $other = Classification::create(['name' => 'شركة الفرات']);
        $theirs = StarlinkAccount::createWithNumber(['account_number' => '777']);
        $theirs->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $other->id,
            'account_name' => 'ملك غيرنا',
        ])->saveQuietly();

        $this->asWorkbook($this->scopedOperator());

        $response = $this->postJson(self::URL, ['rows' => [
            ['account_number' => '109', 'account_name' => 'ضمن النطاق'],
            ['account_number' => '777', 'account_name' => 'خارج النطاق'],
        ]])->assertOk();

        $response->assertJsonPath('results.0.status', 'synced');
        $response->assertJsonPath('results.1.status', 'failed')
            ->assertJsonPath('results.1.reason', 'account_outside_scope');

        $this->assertSame('ضمن النطاق', $mine->fresh()->account_name);
        $this->assertSame('ملك غيرنا', $theirs->fresh()->account_name, 'a scoped token wrote another branch');
    }

    // ---- shape -----------------------------------------------------------------

    public function test_an_empty_batch_is_refused(): void
    {
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => []])->assertStatus(422);
    }

    public function test_a_batch_larger_than_the_limit_is_refused(): void
    {
        $this->asWorkbook($this->operator());

        $rows = array_fill(0, ExcelAccountSyncService::MAX_ROWS + 1, ['account_number' => '109']);

        $this->postJson(self::URL, ['rows' => $rows])->assertStatus(422);
    }

    public function test_an_unchanged_row_is_reported_as_unchanged(): void
    {
        // Not a failure, and not a write. An operator re-syncing a selection
        // they already synced should see that nothing needed doing.
        $account = $this->account('109');
        $account->forceFill(['account_name' => 'ثابت'])->saveQuietly();
        $this->asWorkbook($this->operator());

        $this->postJson(self::URL, ['rows' => [['account_number' => '109', 'account_name' => 'ثابت']]])
            ->assertOk()
            ->assertJsonPath('results.0.status', 'unchanged')
            ->assertJsonPath('synced', 1);
    }

    // ---- helpers ---------------------------------------------------------------

    /**
     * Authenticate the way the workbook does: a real token in a real header.
     *
     * Not `Sanctum::actingAs()`. That fabricates a TransientToken which answers
     * `can()` true to everything, so it cannot distinguish a workbook from a
     * signed-in browser — and the route is strict precisely because those two
     * must not be the same thing. `ExcelSyncTokenBoundaryTest` owns that
     * distinction; this file uses real tokens so it is testing the same door.
     *
     * @param  list<string>|null  $abilities
     */
    private function asWorkbook(User $user, ?array $abilities = null): void
    {
        $token = $user->createToken(
            'excel-sync',
            $abilities ?? [ExcelAccountSyncService::ABILITY],
            now()->addDay(),
        );

        $this->withToken($token->plainTextToken);
    }

    private function account(string $number, DeviceType $type = DeviceType::Standard): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => $type->value,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function activeJobFor(StarlinkAccount $account): void
    {
        $submission = IntakeSubmission::create([
            'reference' => 'REQX'.$account->id, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT88000001',
            'holder_name' => 'عميل', 'device_type' => 'standard', 'sender_telegram_id' => '500',
            'classification_id' => $this->classification->id,
            'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $this->classification->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => 'M1HT88000001',
            'customer_name' => 'عميل', 'entity' => 'الجهة', 'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
        ]);
    }

    /**
     * Somebody granted the classification these fixtures live in.
     *
     * The token acts as a person and inherits their scope. An actor with no
     * grant reaches zero rows — `starlink-accounts.view.all` is declared but
     * seeded to no role, so scope really does come from `user_scope_grants`
     * alone. That is the fail-closed rule, not a fixture accident, which is why
     * even an administrator is given a grant here.
     */
    private function operator(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        /*
         * The Data Entry operator's real shape: import authority is the ticket
         * that lets a row move an account between branches, and it is
         * EXPLICIT_ONLY — no role confers it, so the fixture grants it the way
         * an administrator would. The scoped operator below deliberately does
         * NOT hold it; that contrast is what the hierarchy-authority test is
         * about.
         */
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user, PlatformPermissionService::ACCOUNTS_IMPORT, new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    /** The second branch the hierarchy tests move accounts into. */
    private function otherBranch(): array
    {
        $classification = Classification::create(['name' => 'شركة الفرات']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'فرع الرقة'])->save();
        $place = new DistributionPlace;
        // Creating a place also creates its origin assignment row, so none is
        // inserted here — doing so collides on the pair's unique index.
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مستودع الرقة'])->save();

        return [$classification, $entity, $place];
    }

    /** Somebody whose grants cover one classification only. */
    private function scopedOperator(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        // The shipped `employee` role carries `starlink-accounts.view.all`, so
        // an ordinary employee sees the whole table and cannot stand in for a
        // grant-limited viewer. Withdrawing it is a configuration an
        // administrator can produce, and it is what puts the resolver on its
        // grant-union branch — the branch this test is about.
        $this->withdrawGlobalAccountVisibility($user);

        return $user->fresh();
    }
}
