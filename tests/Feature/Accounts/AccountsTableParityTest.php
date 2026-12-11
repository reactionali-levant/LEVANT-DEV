<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Http\Resources\StarlinkAccountResource;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * Levant Link table parity, asserted against the server contract.
 *
 * The column sequence is declared by AccountCapabilities and sent to the client,
 * so the order declared there cannot drift away from the order that ships. If someone reorders the constant, this
 * test says so.
 */
final class AccountsTableParityTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    /**
     * The Levant Link operational table, read from
     * frontend-platform/src/components/AccountsTable.jsx, positions 1-18.
     *
     * ## One column has left this list, and it is the only one
     *
     * Levant Link's position 12 was `مؤقت للحاجة` — a free-text placeholder it
     * carried and never gave a meaning. It is now `رمز الأمين`, the code
     * Finance's external accounting program uses for the account, and the
     * business asked for it beside the account number: reconciling with الأمين
     * means quoting our number and theirs together, and a column twelve places
     * away is one the reader scrolls to.
     *
     * Parity is therefore two claims now instead of one, and both are asserted
     * below. This constant stays as Levant Link's own table, verbatim, so the
     * divergence is a stated difference rather than a forgotten one.
     *
     * @var list<string>
     */
    private const LL_ORDER = [
        'account_number',      //  1  الرقم
        'device_type',         //  2  النوع
        'account_name',        //  3  اسم الحساب
        'serial_number',       //  4  S/N
        'kit_number',          //  5  KIT
        'ut_number',           //  6  UT
        'acc_number',          //  7  ACC
        'classification',      //  8  التصنيف
        'entity',              //  9  الجهة
        'distribution_place',  // 10  الجهة الفرعية
        'payment_due_date',    // 11  تاريخ الاستحقاق
        'temp_need',           // 12  RETIRED -- now رمز الأمين at position 2
        'financial_status',    // 13  الحالة
        'payment_date',        // 14  تاريخ الدفع
        'ownership_type',      // 15  الملكية
        'billing_account',     // 16  حساب الفوترة
        'notes',               // 17  ملاحظات
        'service_status',      // 18  حالة الخدمة
    ];

    /**
     * What actually ships: Levant Link's order with position 12 lifted out and
     * `ameen_code` inserted at position 2.
     *
     * @var list<string>
     */
    private const SHIPPED_ORDER = [
        'account_number',      //  1  الرقم
        'ameen_code',          //  2  رمز الأمين   <- the deliberate divergence
        'device_type',         //  3  النوع
        'account_name',        //  4  اسم الحساب
        'serial_number',       //  5  S/N
        'kit_number',          //  6  KIT
        'ut_number',           //  7  UT
        'acc_number',          //  8  ACC
        'classification',      //  9  التصنيف
        'entity',              // 10  الجهة
        'distribution_place',  // 11  الجهة الفرعية
        'payment_due_date',    // 12  تاريخ الاستحقاق
        'financial_status',    // 13  الحالة
        'payment_date',        // 14  تاريخ الدفع
        'ownership_type',      // 15  الملكية
        'billing_account',     // 16  حساب الفوترة
        'notes',               // 17  ملاحظات
        'service_status',      // 18  حالة الخدمة
    ];

    /** @var list<string> */
    private const HELPER_ONLY = [
        // القيمة المالية. Appended rather than placed beside `financial_status`
        // where it belongs by meaning: the eighteen above are Levant Link's own
        // table in its own order, and Levant Link had no such field.
        'financial_value',
        'intake_party',
        // `package` joins the activation pair it describes. Appended here like
        // everything else in this list rather than inserted into the eighteen
        // above — that block is Levant Link's own table in its own order, and
        // an employee reads it by position.
        'activated_at', 'package', 'active_activation',
        'origin', 'type', 'updated_at',
    ];

    /**
     * The FIFO-era columns, retired from the table with Activation V2.
     *
     * `inventory_service_status`, `allocation_status`, `allocation_order` and
     * `reserved_at` describe a queue that no longer decides anything: eligibility
     * is `service_status` alone. Nothing writes them any more — the import
     * discards the machine column, new accounts are force-set to
     * `allocation_status = Disabled`, and the only surviving writer clears
     * pre-V2 leftovers — so every account in the current flow renders «غير
     * متاح» in حالة الحجز while its حالة الخدمة reads جاهز للتفعيل. Two
     * columns contradicting each other, with the wrong one looking
     * authoritative.
     *
     * The COLUMNS stay in the database; this is the display contract only.
     *
     * @var list<string>
     */
    private const RETIRED_ALLOCATION_COLUMNS = [
        'inventory_service_status', 'allocation_status', 'allocation_order', 'reserved_at',

        /*
         * `availability_status` joins them, for a different reason worth
         * stating: it is not frozen — it is still written, by a live endpoint
         * with its own permission — but NOTHING READS IT.
         * `ActivationSerialResolver` selects stock on `service_status`, device
         * type, no serial, no activated_at and no active job; availability is
         * not in that predicate. So an operator marking a جاهز للتفعيل device
         * «موقوف» to keep it out of the activation pool changed nothing at all,
         * and the table gave them no way to know.
         *
         * The business rule is that it must NOT become an eligibility gate, so
         * the honest fix is to stop presenting it as one. Column, filter and
         * row action go; the enum, the column, the resource field, the export
         * and `PATCH /availability` all stay, so no API or integration breaks.
         */
        'availability_status',
    ];

    public function test_the_first_eighteen_columns_are_the_levant_link_table_with_ameen_at_position_two(): void
    {
        $admin = $this->userWithSensitiveView();

        $order = app(AccountCapabilities::class)->columnOrder($admin);

        $this->assertSame(self::SHIPPED_ORDER, array_slice($order, 0, 18));
    }

    /**
     * The divergence is one column, and stays one column.
     *
     * `رمز الأمين` sits at position 2 and `مؤقت للحاجة` is gone. Every other
     * Levant Link column keeps its Levant Link neighbour — so if a later change
     * moves a second column out of the parity block, this fails and somebody
     * has to say so out loud rather than discovering it in the table.
     */
    public function test_ameen_is_the_only_column_that_left_the_levant_link_order(): void
    {
        $order = app(AccountCapabilities::class)->columnOrder($this->userWithSensitiveView());
        $shipped = array_slice($order, 0, 18);

        $this->assertSame('ameen_code', $shipped[1]);
        $this->assertNotContains('temp_need', $order);
        $this->assertSame(
            array_values(array_diff(self::LL_ORDER, ['temp_need'])),
            array_values(array_diff($shipped, ['ameen_code'])),
        );
    }

    public function test_helper_only_columns_are_appended_after_the_levant_link_block(): void
    {
        $admin = $this->userWithSensitiveView();

        $order = app(AccountCapabilities::class)->columnOrder($admin);

        // Grouped and appended, never interleaved through the familiar columns.
        $this->assertSame(self::HELPER_ONLY, array_slice($order, 18));
    }

    public function test_the_retired_allocation_columns_are_not_offered(): void
    {
        // Offered to the most privileged viewer there is, so this cannot pass
        // merely because some role was filtered out of them.
        $order = app(AccountCapabilities::class)->columnOrder($this->userWithSensitiveView());

        foreach (self::RETIRED_ALLOCATION_COLUMNS as $column) {
            $this->assertNotContains($column, $order, "the retired column {$column} is still offered");
        }
    }

    public function test_the_retired_allocation_columns_are_not_sortable(): void
    {
        // A sort key outlives its column: the header disappears and the key
        // still orders the table, which is a working control for a workflow
        // that no longer exists.
        $sortable = app(AccountCapabilities::class)->sortableFor($this->userWithSensitiveView());

        foreach (self::RETIRED_ALLOCATION_COLUMNS as $column) {
            $this->assertNotContains($column, $sortable, "the retired column {$column} is still sortable");
        }
    }

    public function test_availability_stays_readable_through_the_api_it_was_retired_from_the_table(): void
    {
        // Retired from the TABLE, not from the product. The column, the
        // resource field and `PATCH /availability` are untouched, so anything
        // integrating against the API keeps working — this is a UI change.
        $account = StarlinkAccount::createWithNumber(['account_number' => '9100']);
        $account->forceFill(['device_type' => 'standard'])->saveQuietly();

        $payload = (new StarlinkAccountResource($account->fresh()))
            ->toArray(Request::create('/'));

        $this->assertArrayHasKey(
            'availability_status',
            $payload,
            'the availability field left the API payload; this was meant to be a table change only',
        );
    }

    public function test_the_live_activation_columns_survive_the_retirement(): void
    {
        /*
         * The control, and the reason this is a retirement rather than a purge.
         *
         * `activated_at` and `active_activation` read the live activation job
         * and `service_status` is the source of truth V2 replaced the queue
         * with — deleting those alongside the FIFO columns would remove the
         * answer along with the question.
         */
        $order = app(AccountCapabilities::class)->columnOrder($this->userWithSensitiveView());

        foreach (['service_status', 'activated_at', 'active_activation', 'serial_number'] as $column) {
            $this->assertContains($column, $order, "{$column} was retired with the queue by mistake");
        }
    }

    public function test_the_order_has_no_duplicates_and_no_operations_column(): void
    {
        $order = app(AccountCapabilities::class)->columnOrder($this->userWithSensitiveView());

        $this->assertSame(array_values(array_unique($order)), $order);
        // `operations` is not a data column; the table appends it itself so it
        // cannot be reordered or hidden by mistake.
        $this->assertNotContains('operations', $order);
    }

    public function test_a_viewer_without_sensitive_view_never_hears_about_the_sensitive_columns(): void
    {
        $employee = $this->employee();

        $order = app(AccountCapabilities::class)->columnOrder($employee);

        foreach (StarlinkAccount::SENSITIVE_FIELDS as $field) {
            $this->assertNotContains($field, $order, "{$field} must be absent, not empty");
        }
        /*
         * The rest of the Levant Link block keeps its relative order.
         *
         * The expected length comes from the diff rather than from
         * `18 - count(SENSITIVE_FIELDS)`, which was the same number only while
         * every sensitive column happened to sit inside the block. It stopped
         * being true when `financial_value` was appended to the HELPER-only
         * group, and the arithmetic then asked for four columns to disappear
         * from a block that lost three.
         */
        $expected = array_values(array_diff(self::SHIPPED_ORDER, StarlinkAccount::SENSITIVE_FIELDS));

        $this->assertSame($expected, array_slice($order, 0, count($expected)));
    }

    public function test_identity_and_operations_are_declared_unhideable(): void
    {
        $this->assertSame(
            ['account_number', 'operations'],
            app(AccountCapabilities::class)->mandatoryColumns(),
        );
    }

    /**
     * ARCH-04. The filters answer carried `intake_parties` — every pre-
     * consolidation party name, unscoped — to anyone holding
     * `starlink-accounts.view`, a Supervisor or Sender included. No client
     * read it. Gone, not filtered: dead output that crossed business lines.
     */
    public function test_the_filters_endpoint_names_no_intake_party(): void
    {
        IntakeParty::create(['name' => 'شركة منافسة قديمة']);
        $this->loginAs($this->userWithSensitiveView());

        $response = $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk();

        $this->assertArrayNotHasKey('intake_parties', (array) $response->json());
        $this->assertStringNotContainsString('شركة منافسة قديمة', (string) $response->getContent());
    }

    public function test_the_filters_endpoint_publishes_the_order_and_the_sortable_keys(): void
    {
        $this->loginAs($this->userWithSensitiveView());

        $response = $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk();

        $this->assertSame(self::SHIPPED_ORDER, array_slice($response->json('column_order'), 0, 18));
        $this->assertSame(['account_number', 'operations'], $response->json('mandatory_columns'));
        $this->assertContains('account_number', $response->json('sortable_columns'));
        $this->assertContains('classification', $response->json('sortable_columns'));
        // Filter picklists Levant Link also offered.
        $this->assertIsArray($response->json('ownership_types'));
        $this->assertIsArray($response->json('payment_due_dates'));
    }

    public function test_an_employee_is_not_offered_a_sensitive_sort_key(): void
    {
        $this->loginAs($this->employee());

        $sortable = $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk()->json('sortable_columns');

        // Ordering a table by a hidden column still tells you about that column.
        $this->assertNotContains('financial_status', $sortable);
    }

    public function test_a_sensitive_sort_key_is_rejected_for_an_employee(): void
    {
        $employee = $this->employee();
        $this->grantScope($employee);
        $this->loginAs($employee);

        $this->getJson('/api/accounts/starlink-accounts?sort=financial_status')->assertStatus(422);
    }

    public function test_a_sensitive_sort_key_is_accepted_for_a_privileged_viewer(): void
    {
        $this->loginAs($this->userWithSensitiveView());

        $this->getJson('/api/accounts/starlink-accounts?sort=financial_status&direction=desc')->assertOk();
    }

    public function test_an_unknown_sort_key_is_refused_rather_than_passed_to_sql(): void
    {
        $this->loginAs($this->userWithSensitiveView());

        $this->getJson('/api/accounts/starlink-accounts?sort=notes')->assertStatus(422);
        $this->getJson('/api/accounts/starlink-accounts?sort='.urlencode('id; DROP TABLE users'))->assertStatus(422);
    }

    public function test_the_default_order_reproduces_the_levant_link_reading_order(): void
    {
        $this->hierarchy();
        foreach (['9', '10', '100', 'M2', 'M11'] as $number) {
            $this->account($number);
        }
        $this->loginAs($this->userWithSensitiveView());

        $numbers = collect($this->getJson('/api/accounts/starlink-accounts')->assertOk()->json('items'))
            ->pluck('account_number')->all();

        // Standard accounts before mini, each in natural numeric order — not the
        // lexicographic order a plain string sort would give.
        $this->assertSame(['9', '10', '100', 'M2', 'M11'], $numbers);
    }

    public function test_sorting_by_classification_orders_by_the_name_the_cell_shows(): void
    {
        [$shams, $furat] = $this->hierarchy();
        $this->account('500', $shams);
        $this->account('501', $furat);
        $this->loginAs($this->userWithSensitiveView());

        $ascending = collect($this->getJson('/api/accounts/starlink-accounts?sort=classification&direction=asc')
            ->assertOk()->json('items'))->pluck('classification_name')->all();
        $descending = collect($this->getJson('/api/accounts/starlink-accounts?sort=classification&direction=desc')
            ->assertOk()->json('items'))->pluck('classification_name')->all();

        $this->assertSame(array_reverse($ascending), $descending);
        // Rows with no hierarchy must survive the join, not be filtered away.
        $this->account('900', null);
        $this->assertCount(3, $this->getJson('/api/accounts/starlink-accounts?sort=classification')
            ->assertOk()->json('items'));
    }

    public function test_every_authorized_column_has_a_field_in_the_payload(): void
    {
        [$shams] = $this->hierarchy();
        $this->account('500', $shams);
        $admin = $this->userWithSensitiveView();
        $this->loginAs($admin);

        $item = $this->getJson('/api/accounts/starlink-accounts')->assertOk()->json('items.0');

        // Each column key maps to at least one field present in the row payload.
        $payloadKeyFor = [
            'account_number' => 'account_number', 'device_type' => 'device_type',
            'account_name' => 'account_name', 'serial_number' => 'serial_number',
            'kit_number' => 'kit_number', 'ut_number' => 'ut_number', 'acc_number' => 'acc_number',
            'classification' => 'classification_name', 'entity' => 'entity_name',
            'distribution_place' => 'distribution_place_name',
            'payment_due_date' => 'payment_due_date', 'ameen_code' => 'ameen_code',
            'financial_status' => 'financial_status',
            // القيمة المالية — the SPA's table-column key, which kept its
            // shorter name when the currency half was dropped. One cell, one
            // column; the two spellings are not a pair.
            'financial_value' => 'financial_value_amount',
            'payment_date' => 'payment_date',
            'ownership_type' => 'ownership_type', 'billing_account' => 'billing_account',
            'notes' => 'notes', 'service_status' => 'service_status',
            'availability_status' => 'availability_status',
            'inventory_service_status' => 'inventory_service_status',
            'allocation_status' => 'allocation_status', 'allocation_order' => 'allocation_order',
            'intake_party' => 'intake_party_name', 'reserved_at' => 'reserved_at',
            'activated_at' => 'activated_at', 'package' => 'package',
            'active_activation' => 'active_activation',
            'origin' => 'origin', 'type' => 'type', 'updated_at' => 'updated_at',
        ];

        foreach (app(AccountCapabilities::class)->columnOrder($admin) as $column) {
            $this->assertArrayHasKey($column, $payloadKeyFor, "no payload mapping declared for column {$column}");
            $this->assertArrayHasKey(
                $payloadKeyFor[$column],
                $item,
                "column {$column} would render from a missing payload field",
            );
        }
    }

    public function test_sensitive_fields_stay_omitted_from_the_row_payload(): void
    {
        [$shams] = $this->hierarchy();
        $this->account('500', $shams, [
            'financial_status' => 'غير مسدد', 'billing_account' => 'BILL-1', 'ameen_code' => 'نعم',
        ]);
        $employee = $this->employee();
        $this->grantScope($employee, $shams);
        $this->loginAs($employee);

        $item = $this->getJson('/api/accounts/starlink-accounts')->assertOk()->json('items.0');

        foreach (StarlinkAccount::SENSITIVE_FIELDS as $field) {
            $this->assertArrayNotHasKey($field, $item);
        }
    }

    /**
     * The three-dot menu is built from these booleans, so this is the test that
     * governs which operations each role is offered. The menu is presentation;
     * these are the decision.
     */
    public function test_billing_receives_no_account_capabilities_at_all(): void
    {
        // Billing is requests-only. It used to be "read-only with the financial
        // columns", which is what let a billing session read the account table
        // and the hierarchy behind it. Every capability is now false, reads
        // included.
        $billing = $this->userWith(User::ROLE_BILLING);

        $capabilities = app(AccountCapabilities::class)->forUser($billing);

        foreach ($capabilities as $key => $granted) {
            $this->assertFalse($granted, "billing must not hold {$key}");
        }
    }

    public function test_an_employee_receives_write_capabilities_but_not_delete(): void
    {
        $capabilities = app(AccountCapabilities::class)->forUser($this->employee());

        $this->assertTrue($capabilities['can_update']);
        $this->assertTrue($capabilities['can_update_availability']);
        $this->assertTrue($capabilities['can_update_notes']);
        // Retired 2026-11-14: nobody sets a row's colour by hand any more.
        $this->assertArrayNotHasKey('can_update_row_color', $capabilities);
        // Deletion is explicit-only: no role confers it.
        $this->assertFalse($capabilities['can_delete']);
        $this->assertFalse($capabilities['can_view_sensitive']);
    }

    public function test_a_disabled_user_receives_no_capabilities_at_all(): void
    {
        $user = $this->employee();
        $user->forceFill(['disabled_at' => now()])->save();

        foreach (app(AccountCapabilities::class)->forUser($user->fresh()) as $key => $value) {
            $this->assertFalse($value, "{$key} must be false for a disabled user");
        }
    }

    public function test_hiding_a_menu_item_is_not_authorization(): void
    {
        [$shams] = $this->hierarchy();
        $account = $this->account('500', $shams);
        $employee = $this->employee();
        $this->grantScope($employee, $shams);
        $this->loginAs($employee);

        // The employee's menu has no delete item — and a hand-made request for it
        // is refused by the service, not by the absence of a button.
        $this->deleteJson("/api/accounts/starlink-accounts/{$account->id}")->assertStatus(403);
        $this->assertDatabaseHas('starlink_accounts', ['id' => $account->id]);
    }

    public function test_an_out_of_scope_row_cannot_be_acted_on_however_the_request_is_made(): void
    {
        [$shams, $furat] = $this->hierarchy();
        $outside = $this->account('M600', $furat);
        $employee = $this->employee();
        $this->grantScope($employee, $shams);
        $this->loginAs($employee);

        // 404, not 403: an out-of-scope row is indistinguishable from one that
        // does not exist, so the response cannot be used to confirm it exists.
        $this->patchJson("/api/accounts/starlink-accounts/{$outside->id}/notes", ['notes' => 'x'])
            ->assertStatus(404)->assertJsonPath('code', 'account_not_found');
        $this->patchJson("/api/accounts/starlink-accounts/{$outside->id}/availability", ['availability_status' => 'unavailable'])
            ->assertStatus(404);

        $this->assertNull($outside->fresh()->notes);
        $this->assertSame('available', $outside->fresh()->availability_status->value);
    }

    // ---- fixtures --------------------------------------------------------

    /** @return array{0:Classification,1:Classification} */
    private function hierarchy(): array
    {
        $shams = Classification::query()->firstWhere('name', 'شركة الشام') ?? Classification::create(['name' => 'شركة الشام']);
        $furat = Classification::query()->firstWhere('name', 'شركة الفرات') ?? Classification::create(['name' => 'شركة الفرات']);
        foreach ([$shams, $furat] as $classification) {
            if ($classification->entities()->exists()) {
                continue;
            }
            $entity = new Entity;
            $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة '.$classification->id])->save();
            $place = new DistributionPlace;
            $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان '.$entity->id])->save();
        }

        return [$shams->fresh(), $furat->fresh()];
    }

    /** @param array<string,mixed> $attributes */
    private function account(string $number, ?Classification $classification = null, array $attributes = []): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $place = $classification === null
            ? null
            : DistributionPlace::query()->whereHas('entity', fn ($q) => $q->where('classification_id', $classification->id))->first();

        $account->forceFill($attributes + [
            'device_type' => str_starts_with($number, 'M') ? 'mini' : 'standard',
            'classification_id' => $classification?->id,
            'entity_id' => $place?->entity_id,
            'distribution_place_id' => $place?->id,
            'service_status' => 'فعال',
        ])->save();

        return $account->fresh();
    }

    private function grantScope(User $user, ?Classification $classification = null): void
    {
        $this->withdrawGlobalAccountVisibility($user);

        $classification ??= $this->hierarchy()[0];
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $classification->id, 'granted_at' => now(),
        ])->save();
    }

    private function employee(): User
    {
        return $this->userWith(User::ROLE_EMPLOYEE);
    }

    /** An admin: holds view-all and, by role, sensitive-fields.view. */
    private function userWithSensitiveView(): User
    {
        return $this->userWith(User::ROLE_ADMIN);
    }

    private function userWith(string $role): User
    {
        $user = User::factory()->create([
            'email' => $role.'-parity@example.test',
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);

        return $user->fresh();
    }

    private function loginAs(User $user): void
    {
        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $this->actingAs($user->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = (int) floor(time() / 30);
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', $counter), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
