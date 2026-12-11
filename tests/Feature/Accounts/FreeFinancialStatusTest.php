<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\Accounts\Services\SmartImport\AccountRowDiff;
use App\Modules\Accounts\Services\SmartImport\Workbook\WorkbookContract;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * «مجاني» — the one free-account signal, as the accounts surface handles it.
 *
 * The free-account determination has a single home: `financial_status`, free
 * text, is free when it normalizes to «مجاني» (`InvoicePopulation::isFree()`).
 * The UI now makes choosing «مجاني» a one-click toggle, but it adds no second
 * field and no second rule — it writes exactly this value, and every other
 * status stays the free text it always was. These tests cover that the value
 * saves and reads back, that existing non-free values survive, that a legacy
 * workbook column still lands in `financial_status` and is preserved on a blank,
 * and that the sensitive permission gates the write.
 *
 * The invoice side — a «مجاني» account is billed 0.00 and an issued invoice
 * does not change when an account is marked free afterwards — is proven where
 * the pricing lives, in `SupplierRatioInvoiceTest`.
 */
final class FreeFinancialStatusTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private const FREE = 'مجاني';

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

    public function test_the_field_is_the_single_declared_financial_signal(): void
    {
        // No new column for the same meaning: free is read off financial_status.
        $this->assertContains('financial_status', StarlinkAccount::CATEGORY_FINANCIAL);
        $this->assertContains('financial_status', StarlinkAccount::SENSITIVE_FIELDS);
    }

    public function test_choosing_free_on_create_persists_and_reads_back(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/starlink-accounts', [
            'account_number' => '900',
            'device_type' => 'standard',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'financial_status' => self::FREE,
        ])->assertCreated()->assertJsonPath('account.financial_status', self::FREE);

        $this->assertSame(self::FREE, StarlinkAccount::query()->where('account_number', '900')->value('financial_status'));
    }

    public function test_choosing_free_on_edit_persists_and_reads_back(): void
    {
        $account = $this->account('901');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['financial_status' => self::FREE])
            ->assertOk()->assertJsonPath('account.financial_status', self::FREE);

        $this->assertSame(self::FREE, $account->refresh()->financial_status);
    }

    public function test_an_existing_non_free_status_is_preserved_on_an_unrelated_edit(): void
    {
        // The toggle and its UI must never convert or drop another status: an
        // account on «مسدد» keeps it when something unrelated is edited.
        $account = $this->account('902');
        $account->forceFill(['financial_status' => 'مسدد'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['account_name' => 'اسم'])->assertOk();

        $account->refresh();
        $this->assertSame('اسم', $account->account_name);
        $this->assertSame('مسدد', $account->financial_status, 'an unrelated edit must not touch the financial status');
    }

    public function test_another_status_can_still_be_set_and_read_back(): void
    {
        // The free toggle does not take away the ability to record any other
        // status as free text.
        $account = $this->account('903');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['financial_status' => 'غير مسدد'])
            ->assertOk()->assertJsonPath('account.financial_status', 'غير مسدد');

        $this->assertSame('غير مسدد', $account->refresh()->financial_status);
    }

    public function test_writing_the_financial_status_requires_the_sensitive_permission(): void
    {
        $account = $this->account('904');
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", ['financial_status' => self::FREE])
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        $this->assertNull($account->refresh()->financial_status);
    }

    // -- legacy import: the Arabic column still lands in financial_status ------

    public function test_the_legacy_import_maps_the_arabic_column_to_the_field(): void
    {
        // A workbook authored before this change carries «الحالة المالية»; it
        // must still map to financial_status, and stay in the import allow-list.
        $this->assertSame('financial_status', WorkbookContract::FIELD_HEADERS['الحالة المالية']);
        $this->assertContains('financial_status', AccountRowDiff::IMPORTABLE);

        // Smart Import leaves it alone on a blank cell — a legacy row that omits
        // it never erases a value, so no «مجاني» (or any status) is lost.
        $this->assertNotContains('financial_status', AccountRowDiff::CLEARED_BY_BLANK);
    }

    public function test_a_legacy_import_row_stores_the_free_value_verbatim(): void
    {
        $account = $this->account('905');
        $this->asWorkbook();

        $this->postJson('/api/accounts/excel-sync/rows', [
            'rows' => [['row' => 3, 'account_number' => '905', 'financial_status' => self::FREE]],
        ])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame(self::FREE, $account->refresh()->financial_status);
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
