<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\Accounts\Services\SmartImport\AccountRowDiff;
use App\Modules\Accounts\Services\SmartImport\Workbook\WorkbookContract;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * رمز الأمين — the account's code in Finance's external accounting program.
 *
 * ## It is an identifier, not a number
 *
 * The values usually look numeric and are not numbers. `00012345` is not
 * `12345`; a code past fifteen digits does not survive a float; and there is no
 * grammar, no uniqueness, no range and no generation — Finance says what the
 * code is and LEVANT stores exactly that. Every test below that looks pedantic
 * about a leading zero is guarding that one sentence, because the moment any
 * layer treats the column as a quantity the value silently becomes a different
 * value that still looks plausible.
 *
 * ## It replaced a placeholder rather than joining one
 *
 * The column was `temp_need` (مؤقت للحاجة), which Levant Link carried and never
 * gave a meaning: at 1c9aa54 every reference to it was list membership, and
 * nothing read its value to decide anything. It was renamed rather than
 * dropped, so whatever an operator had already typed into it survives.
 */
final class AmeenCodeTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    /** A code Excel would ruin: leading zeros AND more digits than a double holds. */
    private const LONG_CODE = '001234567890123456789';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'جهة أ'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مكان أ'])->save();
    }

    // -- the column itself ----------------------------------------------------

    public function test_the_column_is_ameen_code_and_the_placeholder_is_gone(): void
    {
        $this->assertTrue(Schema::hasColumn('starlink_accounts', 'ameen_code'));
        $this->assertFalse(Schema::hasColumn('starlink_accounts', 'temp_need'));
    }

    /**
     * The rename carries values across; it does not recreate an empty column.
     *
     * Asserted by rolling the migration back, writing through the OLD name, and
     * rolling forward again — which is the only way to exercise what a deploy
     * will actually do to the estate's existing data.
     */
    public function test_a_value_written_under_the_old_name_survives_the_rename(): void
    {
        $account = $this->account('800');

        /*
         * THIS migration, by name — not `migrate:rollback --step=1`.
         *
         * That was the original spelling and it silently meant "whatever
         * migration happens to be last", which stopped being the rename the
         * moment another one was added after it. The test then rolled back an
         * unrelated migration, found no `temp_need`, and failed for a reason
         * that had nothing to do with Ameen codes.
         */
        $migration = require base_path(
            'app/Modules/Accounts/Database/migrations/2026_09_01_000001_rename_temp_need_to_ameen_code.php',
        );

        $migration->down();
        $this->assertTrue(Schema::hasColumn('starlink_accounts', 'temp_need'));

        DB::table('starlink_accounts')->where('id', $account->id)->update(['temp_need' => '00099']);

        $migration->up();

        $this->assertSame('00099', DB::table('starlink_accounts')->where('id', $account->id)->value('ameen_code'));
    }

    public function test_it_is_declared_financial_and_sensitive(): void
    {
        $this->assertContains('ameen_code', StarlinkAccount::CATEGORY_FINANCIAL);
        $this->assertContains('ameen_code', StarlinkAccount::SENSITIVE_FIELDS);
    }

    // -- the web API ----------------------------------------------------------

    public function test_the_table_shows_it_directly_after_the_account_number(): void
    {
        $order = app(AccountCapabilities::class)->columnOrder($this->loginAs(User::ROLE_ADMIN));

        $this->assertSame('account_number', $order[0]);
        $this->assertSame('ameen_code', $order[1]);
    }

    public function test_a_viewer_without_the_sensitive_permission_is_not_offered_the_column(): void
    {
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);

        $order = app(AccountCapabilities::class)->columnOrder($this->actingUser());

        $this->assertNotContains('ameen_code', $order);
    }

    public function test_the_payload_omits_it_rather_than_nulling_it_without_permission(): void
    {
        $account = $this->account('801');
        $account->forceFill(['ameen_code' => '00042'])->save();

        $this->loginAs(User::ROLE_ADMIN);
        $this->assertSame(
            '00042',
            $this->getJson("/api/accounts/starlink-accounts/{$account->id}")->json('account.ameen_code'),
        );

        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);
        $payload = $this->getJson("/api/accounts/starlink-accounts/{$account->id}")->json('account');

        // Absent, not null: a null would confirm the account has no code, which
        // is itself a fact about finance data this viewer may not have.
        $this->assertArrayNotHasKey('ameen_code', $payload);
    }

    public function test_a_leading_zero_survives_a_create(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/starlink-accounts', [
            'account_number' => '802',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'ameen_code' => '001234',
        ])->assertCreated()->assertJsonPath('account.ameen_code', '001234');

        $this->assertSame('001234', StarlinkAccount::query()->where('account_number', '802')->value('ameen_code'));
    }

    public function test_a_leading_zero_survives_an_edit(): void
    {
        $account = $this->account('803');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['ameen_code' => '001234'])
            ->assertOk()->assertJsonPath('account.ameen_code', '001234');

        $this->assertSame('001234', $account->refresh()->ameen_code);
    }

    /**
     * Twenty-one digits, leading zeros included. A double holds fifteen, so any
     * layer that briefly treats this as a number returns a different string.
     */
    public function test_a_code_longer_than_a_double_can_hold_round_trips_unchanged(): void
    {
        $account = $this->account('804');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['ameen_code' => self::LONG_CODE])
            ->assertOk()->assertJsonPath('account.ameen_code', self::LONG_CODE);

        $this->assertSame(self::LONG_CODE, $account->refresh()->ameen_code);
    }

    public function test_a_non_numeric_code_is_accepted_because_there_is_no_grammar(): void
    {
        $account = $this->account('805');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['ameen_code' => 'AM-2026/فرع-٧'])
            ->assertOk()->assertJsonPath('account.ameen_code', 'AM-2026/فرع-٧');
    }

    public function test_two_accounts_may_carry_the_same_code(): void
    {
        // No uniqueness: Finance's numbering is theirs, and LEVANT does not get
        // to tell them two accounts cannot share a code.
        $first = $this->account('806');
        $second = $this->account('807');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$first->id}", ['ameen_code' => '5150'])->assertOk();
        $this->patchJson("/api/accounts/starlink-accounts/{$second->id}", ['ameen_code' => '5150'])->assertOk();

        $this->assertSame('5150', $second->refresh()->ameen_code);
    }

    public function test_clearing_it_stores_null(): void
    {
        $account = $this->account('808');
        $account->forceFill(['ameen_code' => '77'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['ameen_code' => null])->assertOk();

        $this->assertNull($account->refresh()->ameen_code);
    }

    public function test_an_unrelated_edit_leaves_it_alone(): void
    {
        $account = $this->account('809');
        $account->forceFill(['ameen_code' => '00099'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['account_name' => 'اسم'])->assertOk();

        $account->refresh();
        $this->assertSame('اسم', $account->account_name);
        $this->assertSame('00099', $account->ameen_code);
    }

    /**
     * The rule 1c9aa54 established, applied to the new field: an account whose
     * hierarchy history left incomplete is still editable.
     */
    public function test_an_account_with_no_hierarchy_can_still_have_only_its_code_edited(): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => '810']);
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['ameen_code' => '00012345'])->assertOk();

        $account->refresh();
        $this->assertSame('00012345', $account->ameen_code);
        $this->assertNull($account->classification_id);
    }

    public function test_writing_it_requires_the_sensitive_permission(): void
    {
        $account = $this->account('811');
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['ameen_code' => '1'])
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        $this->assertNull($account->refresh()->ameen_code);
    }

    public function test_an_account_outside_scope_cannot_have_its_code_set(): void
    {
        $outside = $this->account('812');
        $other = Classification::create(['name' => 'تصنيف ب']);

        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->withdrawGlobalAccountVisibility($user);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $other->id, 'granted_at' => now(),
        ])->save();

        $this->patchJson("/api/accounts/starlink-accounts/{$outside->id}", ['ameen_code' => '1'])
            ->assertStatus(404)->assertJsonPath('code', 'account_not_found');

        $this->assertNull($outside->refresh()->ameen_code);
    }

    // -- projections that must not carry it ----------------------------------

    public function test_the_export_names_the_column_in_arabic_for_a_privileged_viewer(): void
    {
        $account = $this->account('813');
        $account->forceFill(['ameen_code' => '00042'])->save();
        $this->loginAs(User::ROLE_ADMIN);
        $this->grantExport();

        $csv = $this->export();

        $this->assertStringContainsString('رمز الأمين', $csv);
        $this->assertStringContainsString('00042', $csv);
        $this->assertStringNotContainsString('مؤقت للحاجة', $csv);
    }

    public function test_a_restricted_export_carries_neither_the_heading_nor_the_value(): void
    {
        $account = $this->account('814');
        $account->forceFill(['ameen_code' => 'AMEENSECRET'])->save();

        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->revokeFromRole(User::ROLE_EMPLOYEE, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);
        $this->withdrawGlobalAccountVisibility($user);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->classification->id, 'granted_at' => now(),
        ])->save();
        $this->grantExport();

        $csv = $this->export();

        $this->assertStringNotContainsString('رمز الأمين', $csv);
        $this->assertStringNotContainsString('AMEENSECRET', $csv);
    }

    // -- the Excel surfaces ---------------------------------------------------

    public function test_the_workbook_contract_carries_it_at_column_b(): void
    {
        $headers = WorkbookContract::headers();

        $this->assertSame('الرقم', $headers[0]);
        $this->assertSame('رمز الأمين', $headers[1]);
        $this->assertSame(19, WorkbookContract::COLUMN_COUNT);
        $this->assertCount(WorkbookContract::COLUMN_COUNT, $headers);
        $this->assertSame('ameen_code', WorkbookContract::FIELD_HEADERS['رمز الأمين']);
    }

    public function test_the_import_and_row_sync_allow_lists_both_carry_it(): void
    {
        $this->assertContains('ameen_code', AccountRowDiff::IMPORTABLE);
        $this->assertSame('ameen_code', ExcelAccountSyncService::WRITABLE['ameen_code']);

        // Smart Import's blank cell says nothing; only the account price and
        // notes clear on blank there, and this column never did.
        $this->assertNotContains('ameen_code', AccountRowDiff::CLEARED_BY_BLANK);
    }

    public function test_the_row_sync_stores_a_long_code_exactly_as_sent(): void
    {
        $account = $this->account('815');
        $this->asWorkbook();

        $this->postJson('/api/accounts/excel-sync/rows', [
            'rows' => [['row' => 3, 'account_number' => '815', 'ameen_code' => self::LONG_CODE]],
        ])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame(self::LONG_CODE, $account->refresh()->ameen_code);
    }

    /**
     * The row-sync surface is whole-row authoritative: a blank cell there means
     * "the account has no code now", unlike Smart Import where a blank says
     * nothing. Both contracts are pre-existing and this field follows each
     * surface's own rule rather than inventing a third.
     */
    public function test_a_blank_row_sync_cell_clears_it(): void
    {
        $account = $this->account('816');
        $account->forceFill(['ameen_code' => '00042'])->save();
        $this->asWorkbook();

        $this->postJson('/api/accounts/excel-sync/rows', [
            'rows' => [['row' => 3, 'account_number' => '816', 'ameen_code' => null]],
        ])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertNull($account->refresh()->ameen_code);
    }

    public function test_a_row_sync_that_does_not_mention_it_leaves_it_alone(): void
    {
        $account = $this->account('817');
        $account->forceFill(['ameen_code' => '00042'])->save();
        $this->asWorkbook();

        $this->postJson('/api/accounts/excel-sync/rows', [
            'rows' => [['row' => 3, 'account_number' => '817', 'account_name' => 'اسم']],
        ])->assertOk();

        $account->refresh();
        $this->assertSame('اسم', $account->account_name);
        $this->assertSame('00042', $account->ameen_code);
    }

    // -- helpers --------------------------------------------------------------

    private function account(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->save();

        return $account;
    }

    private function asWorkbook(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->classification->id, 'granted_at' => now(),
        ])->save();

        $token = $user->createToken('excel-sync', [ExcelAccountSyncService::ABILITY], now()->addDay());
        $this->withToken($token->plainTextToken);
    }

    private function export(): string
    {
        $response = $this->get('/api/accounts/starlink-accounts-export?format=csv', ['Referer' => 'http://localhost/']);
        $response->assertOk();

        return $response->streamedContent();
    }

    private function grantExport(): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->actingUser(),
            PlatformPermissionService::ACCOUNTS_EXPORT,
            new GrantExplicitPermissionCommand,
        );
    }

    private function actingUser(): User
    {
        return auth()->user()->fresh();
    }

    private function revokeFromRole(string $role, string $permission): void
    {
        $id = DB::table('platform_permissions')->where('key', $permission)->value('id');
        DB::table('platform_role_permissions')->where('role', $role)->where('permission_id', $id)->delete();
    }

    private function loginAs(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);

        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = (int) floor(time() / 30);
        $binary = pack('N*', 0).pack('N*', $counter);
        $hash = hash_hmac('sha1', $binary, $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }
}
