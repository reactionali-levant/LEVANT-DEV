<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Modules\TelegramAccountLookup\Services\LookupAudit;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * The full lookup card's financial block follows the effective
 * `starlink-accounts.sensitive-fields.view`, not the admin role.
 *
 * Until RBAC v2 the bot required the admin ROLE as well as the permission, so
 * a custom role granted sensitive-field visibility on the roles page saw the
 * money on the web and not in the bot, and a role name was deciding what the
 * permission system said it decided. The permission now answers WHAT is shown
 * on the full card; scope still answers WHICH account, independently; and the
 * restricted sender / supervisor card never carries money whatever rows exist.
 *
 * Every refusal here has a control on the same fixture that succeeds, so a bot
 * that refused everybody could not pass.
 */
final class FinancialBlockPermissionTest extends LookupTestCase
{
    use RefreshDatabase;

    private StarlinkAccount $inScope;

    protected function setUp(): void
    {
        parent::setUp();

        $this->inScope = $this->account('M700', $this->zuhur, [
            'billing_account' => 'BILL-700',
            'financial_status' => 'مسدد-سري',
        ]);
        $this->account('M900', $this->center, [
            'billing_account' => 'BILL-900',
            'financial_status' => 'مسدد-أجنبي',
        ]);
    }

    // ---- internal readers: the permission decides ------------------------------------

    public function test_a_custom_role_holding_the_permission_sees_the_block(): void
    {
        $this->role('field_finance', [P::TELEGRAM_LOOKUP_USE, P::ACCOUNTS_VIEW, P::ACCOUNTS_SENSITIVE_VIEW]);
        $this->restrictedMember('700500', 'field_finance');

        $card = $this->ask('700500', 'M700');

        $this->assertMoney($card);
        $this->assertTrue($this->lastAudit()['financial_included']);
    }

    public function test_the_same_custom_role_without_the_permission_does_not(): void
    {
        $this->role('field_plain', [P::TELEGRAM_LOOKUP_USE, P::ACCOUNTS_VIEW]);
        $this->restrictedMember('700500', 'field_plain');

        $card = $this->ask('700500', 'M700');

        $this->assertStringContainsString('تم العثور', $card, 'control: the lookup itself succeeded');
        $this->assertNoMoney($card);
        $this->assertFalse($this->lastAudit()['financial_included']);
    }

    public function test_an_explicit_deny_wins_over_the_role_grant(): void
    {
        $this->role('field_finance', [P::TELEGRAM_LOOKUP_USE, P::ACCOUNTS_VIEW, P::ACCOUNTS_SENSITIVE_VIEW]);
        $member = $this->restrictedMember('700500', 'field_finance');
        $this->assertMoney($this->ask('700500', 'M700'));

        $this->personRow($member, P::ACCOUNTS_SENSITIVE_VIEW, 'deny');

        $card = $this->ask('700500', 'M700');
        $this->assertStringContainsString('تم العثور', $card);
        $this->assertNoMoney($card);
    }

    public function test_a_person_level_allow_grants_it_without_any_role_change(): void
    {
        $this->role('field_plain', [P::TELEGRAM_LOOKUP_USE, P::ACCOUNTS_VIEW]);
        $member = $this->restrictedMember('700500', 'field_plain');
        $this->assertNoMoney($this->ask('700500', 'M700'));

        $this->personRow($member, P::ACCOUNTS_SENSITIVE_VIEW, 'allow');

        $this->assertMoney($this->ask('700500', 'M700'));
    }

    // ---- the admin role is not the authority --------------------------------------------

    public function test_an_administrator_with_the_permission_sees_it(): void
    {
        $this->linkedUser('700400', 'admin@example.test', User::ROLE_ADMIN);

        $this->assertMoney($this->ask('700400', 'M700'));
    }

    public function test_an_administrator_without_the_effective_permission_does_not(): void
    {
        $admin = $this->linkedUser('700400', 'admin@example.test', User::ROLE_ADMIN);
        $this->assertMoney($this->ask('700400', 'M700'));

        DB::table('platform_role_permissions')
            ->where('role', User::ROLE_ADMIN)
            ->where('permission_id', $this->permissionId(P::ACCOUNTS_SENSITIVE_VIEW))
            ->delete();

        $card = $this->ask('700400', 'M700');
        $this->assertTrue($admin->fresh()->isAdmin(), 'control: still an administrator');
        $this->assertStringContainsString('تم العثور', $card);
        $this->assertNoMoney($card);
    }

    // ---- the restricted projection is the stronger boundary ---------------------------------

    public function test_a_sender_never_gets_the_block_even_with_a_manual_allow_row(): void
    {
        $sender = $this->linkedUser('700100', 'sender@example.test', User::ROLE_SENDER);
        $this->scopeRow($sender, ['entity_id' => $this->muhammad->id]);
        $this->personRow($sender, P::ACCOUNTS_SENSITIVE_VIEW, 'allow');

        $card = $this->ask('700100', 'M700');

        $this->assertStringContainsString('تم العثور', $card, 'control: the sender reached their card');
        $this->assertNoMoney($card);
        $this->assertFalse($this->lastAudit()['financial_included'], 'the audit claimed money went to a sender');
    }

    public function test_a_supervisor_never_gets_the_block_even_with_a_manual_allow_row(): void
    {
        $supervisor = $this->linkedUser('700200', 'sup@example.test', User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->scopeRow($supervisor, ['classification_id' => $this->shams->id]);
        $this->personRow($supervisor, P::ACCOUNTS_SENSITIVE_VIEW, 'allow');

        $card = $this->ask('700200', 'M700');

        $this->assertStringContainsString('تم العثور', $card);
        $this->assertNoMoney($card);
        $this->assertFalse($this->lastAudit()['financial_included']);
    }

    // ---- scope is decided independently -------------------------------------------------

    public function test_the_permission_never_reaches_an_account_outside_scope(): void
    {
        $this->role('field_finance', [P::TELEGRAM_LOOKUP_USE, P::ACCOUNTS_VIEW, P::ACCOUNTS_SENSITIVE_VIEW]);
        $member = $this->restrictedMember('700500', 'field_finance');
        UserScopeGrant::query()->where('user_id', $member->id)->delete();
        $this->scopeRow($member, ['starlink_account_id' => $this->inScope->id]);
        $this->assertMoney($this->ask('700500', 'M700'));

        $outside = $this->ask('700500', 'M900');
        $missing = $this->ask('700500', 'M999999');

        $this->assertSame($missing, $outside, 'out of scope must read exactly like a number that does not exist');
        $this->assertStringNotContainsString('BILL-900', $outside);
        $this->assertStringNotContainsString('أجنبي', $outside);
    }

    // ---- helpers ------------------------------------------------------------------------

    private function assertMoney(string $card): void
    {
        $this->assertStringContainsString('البيانات المالية', $card);
        $this->assertStringContainsString('BILL-700', $card);
        $this->assertStringContainsString('سري', $card);
    }

    private function assertNoMoney(string $card): void
    {
        foreach (['البيانات المالية', 'حساب الفوترة', 'الحالة المالية', 'BILL-', 'سري'] as $money) {
            $this->assertStringNotContainsString($money, $card, "[{$money}] reached a card it was not cleared for");
        }
    }

    /** @param list<string> $permissions */
    private function role(string $key, array $permissions): void
    {
        $role = new PlatformRole;
        $role->forceFill(['key' => $key, 'name' => 'دور '.$key, 'is_system' => false, 'is_active' => true, 'lock_version' => 1])->save();
        foreach ($permissions as $permission) {
            DB::table('platform_role_permissions')->insert([
                'role' => $key,
                'permission_id' => $this->permissionId($permission),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** A custom-role member restricted to the Shams classification, where M700 lives. */
    private function restrictedMember(string $chatId, string $role): User
    {
        $member = $this->linkedUser($chatId, $role.'@example.test', $role);
        $member->forceFill(['account_scope_mode' => 'restricted'])->save();
        $this->scopeRow($member, ['classification_id' => $this->shams->id]);

        return $member->fresh();
    }

    /** @param array<string,int> $columns */
    private function scopeRow(User $user, array $columns): void
    {
        (new UserScopeGrant)->forceFill($columns + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    private function personRow(User $user, string $permission, string $effect): void
    {
        DB::table('platform_user_permissions')->updateOrInsert(
            ['user_id' => $user->id, 'permission_id' => $this->permissionId($permission)],
            ['effect' => $effect, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function permissionId(string $key): int
    {
        return (int) DB::table('platform_permissions')->where('key', $key)->value('id');
    }

    private function ask(string $chatId, string $text): string
    {
        $this->app->make(AccountLookupBotService::class)->handle($this->update($chatId, $text));

        return $this->telegram->lastText();
    }

    /** @return array<string,mixed> */
    private function lastAudit(): array
    {
        $event = AuditEvent::query()
            ->where('module', LookupAudit::MODULE)
            ->where('action', LookupAudit::SUCCEEDED)
            ->latest('id')->first();
        $this->assertNotNull($event, 'no successful lookup was audited');

        return $event->metadata ?? [];
    }
}
