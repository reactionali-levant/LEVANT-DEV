<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\TelegramAccountLookup\Services\AccountLookupBotService;
use App\Platform\Auth\Models\PlatformRole;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The administration surface: who is linked, and what the trail shows.
 *
 * Linking is an identity change, so it sits behind admin + fresh 2FA, and one
 * Telegram chat can never belong to two users.
 */
final class LookupAdminApiTest extends LookupTestCase
{
    use RefreshDatabase;

    private const USERS = '/api/telegram-account-lookup/admin/users';

    private const AUDIT = '/api/telegram-account-lookup/admin/audit';

    public function test_the_user_list_reports_link_state_and_resolved_scope(): void
    {
        $this->freshAdmin();
        $employee = User::factory()->create(['email' => 'emp@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $employee->forceFill(['telegram_chat_id' => '700100'])->save();
        $this->grant($employee, ['entity_id' => $this->ahmad->id]);

        $response = $this->getJson(self::USERS.'?search=emp@example.test')->assertOk();

        $row = $response->json('items.0');
        $this->assertSame('700100', $row['telegram_chat_id']);
        $this->assertTrue($row['can_use_lookup']);
        $this->assertTrue($row['can_view_accounts']);
        $this->assertFalse($row['can_view_sensitive']);
        $this->assertSame('scoped', $row['scope']['kind']);
        $this->assertContains('المدير أحمد', $row['scope']['names']);
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function financialBadgeCases(): array
    {
        return [
            'custom role holding the key' => ['custom_with', true],
            'the same role without it' => ['custom_without', false],
            'custom role with a person-level deny' => ['custom_denied', false],
            'sender with an allow row' => ['sender_allowed', false],
            'classification supervisor with an allow row' => ['supervisor_allowed', false],
            'admin holding the key' => ['admin_with', true],
            'admin with the key removed from the role' => ['admin_removed', false],
        ];
    }

    /**
     * «يرى البيانات المالية» describes the bot, so it is checked against the
     * bot: the same person, the list's boolean and a real lookup, which must
     * agree. It used to report the raw field permission, which badged a
     * sender holding an allow row for money their restricted card never
     * carries.
     */
    #[DataProvider('financialBadgeCases')]
    public function test_the_financial_badge_says_exactly_what_the_bot_sends(string $case, bool $expected): void
    {
        $this->account('M700', $this->zuhur, ['billing_account' => 'BILL-700', 'financial_status' => 'مسدد-سري']);
        $subject = $this->badgeSubject($case);
        $this->freshAdmin();

        $row = $this->getJson(self::USERS.'?search='.urlencode($subject->email))->assertOk()->json('items.0');
        $this->app->make(AccountLookupBotService::class)->handle($this->update('700500', 'M700'));
        $card = $this->telegram->lastText();

        $this->assertSame($subject->id, $row['id'], 'control: the list found the subject');
        $this->assertStringContainsString('تم العثور', $card, 'control: the bot found the account');
        $this->assertSame($expected, $row['can_view_sensitive'], 'the list badge');
        $this->assertSame($expected, str_contains($card, 'BILL-700'), 'the bot');
    }

    public function test_the_list_never_sends_a_permission_name_to_the_client(): void
    {
        $this->freshAdmin();

        $body = $this->getJson(self::USERS)->assertOk()->content();

        // Capabilities are computed server-side and travel as booleans.
        $this->assertStringNotContainsString('telegram-account-lookup.use', $body);
        $this->assertStringNotContainsString('starlink-accounts.view', $body);
    }

    public function test_an_admin_can_link_and_unlink_a_chat(): void
    {
        $this->freshAdmin();
        $employee = User::factory()->create(['email' => 'emp@example.test', 'role' => User::ROLE_EMPLOYEE]);

        $this->postJson(self::USERS."/{$employee->id}/telegram", ['telegram_chat_id' => '700100'])
            ->assertOk()->assertJsonPath('user.telegram_chat_id', '700100');
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'telegram_chat_id' => '700100']);

        $this->deleteJson(self::USERS."/{$employee->id}/telegram")
            ->assertOk()->assertJsonPath('user.telegram_chat_id', null);
        $this->assertDatabaseHas('users', ['id' => $employee->id, 'telegram_chat_id' => null]);
    }

    public function test_one_chat_id_cannot_belong_to_two_users(): void
    {
        $this->freshAdmin();
        $first = User::factory()->create(['email' => 'a@example.test']);
        $first->forceFill(['telegram_chat_id' => '700100'])->save();
        $second = User::factory()->create(['email' => 'b@example.test']);

        // 422, as the Users page and the api-contract answer it; this page said
        // 409 for the same refusal from the same service (FE-10).
        $this->postJson(self::USERS."/{$second->id}/telegram", ['telegram_chat_id' => '700100'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'telegram_id_taken');

        $this->assertDatabaseHas('users', ['id' => $second->id, 'telegram_chat_id' => null]);
    }

    public function test_a_malformed_chat_id_is_refused(): void
    {
        $this->freshAdmin();
        $employee = User::factory()->create(['email' => 'emp@example.test']);

        $this->postJson(self::USERS."/{$employee->id}/telegram", ['telegram_chat_id' => 'not-a-number'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'invalid_telegram_id');
    }

    public function test_linking_requires_fresh_two_factor(): void
    {
        // Verified but not fresh: enough to read, not enough to change identity.
        $admin = $this->staleAdmin();
        $employee = User::factory()->create(['email' => 'emp@example.test']);

        $this->getJson(self::USERS)->assertOk();
        $this->postJson(self::USERS."/{$employee->id}/telegram", ['telegram_chat_id' => '700100'])
            ->assertStatus(403);

        $this->assertDatabaseHas('users', ['id' => $employee->id, 'telegram_chat_id' => null]);
    }

    public function test_a_non_admin_cannot_reach_the_admin_pages(): void
    {
        $this->freshEmployee();

        $this->getJson(self::USERS)->assertStatus(403);
        $this->getJson(self::AUDIT)->assertStatus(403);
    }

    public function test_the_audit_page_projects_only_the_fields_it_declares(): void
    {
        $employee = $this->linkedUser('700100');
        $this->grant($employee, ['classification_id' => $this->shams->id]);
        $account = $this->account('500', $this->zuhur);
        $this->app->make(AccountLookupBotService::class)->handle($this->update('700100', '500'));

        $this->freshAdmin();
        $response = $this->getJson(self::AUDIT.'?action=lookup.succeeded')->assertOk();

        $row = $response->json('items.0');
        $this->assertSame('lookup.succeeded', $row['action']);
        $this->assertSame('500', $row['account_number'], 'the business identity, not the row id');
        $this->assertSame(1, $row['result_count']);
        $this->assertIsInt($row['duration_ms']);
        // The chat id lives in the audit metadata but is not projected here.
        $this->assertArrayNotHasKey('chat_id', $row);
        $this->assertStringNotContainsString('700100', $response->content());
    }

    public function test_the_audit_page_shows_the_failure_category_for_a_denial(): void
    {
        $this->app->make(AccountLookupBotService::class)->handle($this->update('999999', '500'));

        $this->freshAdmin();
        $row = $this->getJson(self::AUDIT.'?action=lookup.denied')->assertOk()->json('items.0');

        $this->assertSame('denied', $row['result']);
        $this->assertSame('unknown_chat', $row['failure_category']);
        $this->assertNull($row['user_id']);
    }

    public function test_the_audit_page_needs_its_own_permission(): void
    {
        $admin = $this->freshAdmin();
        $id = DB::table('platform_permissions')
            ->where('key', PlatformPermissionService::TELEGRAM_LOOKUP_AUDIT_VIEW)->value('id');
        DB::table('platform_role_permissions')
            ->where('role', $admin->role)->where('permission_id', $id)->delete();

        $this->getJson(self::AUDIT)->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    public function test_the_audit_page_paginates_and_filters_by_date(): void
    {
        $employee = $this->linkedUser('700100');
        $this->grant($employee, ['classification_id' => $this->shams->id]);
        $this->account('500', $this->zuhur);
        $bot = $this->app->make(AccountLookupBotService::class);
        $bot->handle($this->update('700100', '500'));

        $this->freshAdmin();

        $today = $this->getJson(self::AUDIT.'?since='.now()->toDateString().'&per_page=1')->assertOk();
        $this->assertSame(1, $today->json('meta.per_page'));
        $this->assertGreaterThan(0, $today->json('meta.total'));

        $future = $this->getJson(self::AUDIT.'?since='.now()->addDay()->toDateString())->assertOk();
        $this->assertSame(0, $future->json('meta.total'));
    }

    /** A person linked to chat 700500 with M700 inside their scope. */
    private function badgeSubject(string $case): User
    {
        $sensitive = PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW;
        $base = [PlatformPermissionService::TELEGRAM_LOOKUP_USE, PlatformPermissionService::ACCOUNTS_VIEW];

        if (str_starts_with($case, 'custom_')) {
            $holds = $case !== 'custom_without';
            $this->customRole('field_team', $holds ? [...$base, $sensitive] : $base);
            $subject = $this->linkedUser('700500', 'subject@example.test', 'field_team');
            $subject->forceFill(['account_scope_mode' => 'restricted'])->save();
            $this->scopeRow($subject, ['classification_id' => $this->shams->id]);
            if ($case === 'custom_denied') {
                $this->personRow($subject, $sensitive, 'deny');
            }

            return $subject->fresh();
        }

        if ($case === 'sender_allowed' || $case === 'supervisor_allowed') {
            $sender = $case === 'sender_allowed';
            $subject = $this->linkedUser('700500', 'subject@example.test', $sender ? User::ROLE_SENDER : User::ROLE_CLASSIFICATION_SUPERVISOR);
            $this->scopeRow($subject, $sender ? ['entity_id' => $this->muhammad->id] : ['classification_id' => $this->shams->id]);
            $this->personRow($subject, $sensitive, 'allow');

            return $subject;
        }

        $subject = $this->linkedUser('700500', 'subject@example.test', User::ROLE_ADMIN);
        if ($case === 'admin_removed') {
            DB::table('platform_role_permissions')
                ->where('role', User::ROLE_ADMIN)
                ->where('permission_id', $this->permissionId($sensitive))
                ->delete();
        }

        return $subject;
    }

    /** @param list<string> $permissions */
    private function customRole(string $key, array $permissions): void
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

    private function freshAdmin(): User
    {
        return $this->loginWith(User::ROLE_ADMIN, true, fresh: true);
    }

    private function staleAdmin(): User
    {
        return $this->loginWith(User::ROLE_ADMIN, true, fresh: false);
    }

    private function freshEmployee(): User
    {
        return $this->loginWith(User::ROLE_EMPLOYEE, false, fresh: true);
    }

    private function loginWith(string $role, bool $isAdmin, bool $fresh): User
    {
        $user = User::factory()->create([
            'email' => $role.'-actor@example.test',
            'role' => $role,
            'is_admin' => $isAdmin,
            'password' => 'CorrectHorse99',
        ]);
        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        // A stale session is verified but old enough that 2fa.fresh:15 refuses it.
        $this->withSession(['2fa_verified_at' => $fresh ? time() : time() - 3600]);
        // Sanctum only treats a request as stateful when it carries an Origin or
        // Referer, which a browser always does and a bare test request does not.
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
