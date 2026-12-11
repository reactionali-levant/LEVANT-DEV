<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The import modes are separate keys, and holding one must not hold another.
 *
 * Written when there were three modes, and the pair it was written for is gone:
 * Replace All was removed rather than repaired, and its permission with it (see
 * `AccountImportBatch::MODE_REPLACE_ALL`). What remains is the same property over
 * the two modes that are left — holding insert-only must not reach upsert, and
 * the reverse.
 *
 * Narrowed rather than deleted, because the property never depended on the third
 * mode existing. It is the difference between adding data and changing it.
 *
 * ## It now guards a boundary that nearly disappeared
 *
 * This file drove the classic importer, whose `permissionFor()` mapped each mode
 * to its own key. Smart Import never had that mapping — it accepted any of the
 * three import keys as an entry ticket and then ran whichever mode the request
 * named. Harmless while both importers existed and the narrow keys were honoured
 * by one of them; not harmless once the classic importer was retired, because an
 * operator granted only `starlink-accounts.import.insert` could have overwritten
 * the estate through the only panel left.
 *
 * `SmartImportScope::allowsMode()` is that mapping now, checked at preview and
 * again at apply, and these cases are what hold it in place.
 *
 * ## Written as properties, not as a role list
 *
 * All three import keys are EXPLICIT_ONLY: granted per person, never by a role,
 * so *no* role — administrator included — can import without somebody having
 * decided about them individually. Asserting that directly is stronger than
 * enumerating which roles happen to be seeded with what, and it does not go
 * stale when the seed changes.
 */
final class ImportModeEscalationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('account_imports');
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function modes(): array
    {
        return [
            'insert only' => [AccountImportBatch::MODE_INSERT_ONLY, PlatformPermissionService::ACCOUNTS_IMPORT_INSERT],
            'upsert' => [AccountImportBatch::MODE_UPSERT, PlatformPermissionService::ACCOUNTS_IMPORT_UPSERT],
        ];
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function roles(): array
    {
        return [
            'admin' => [User::ROLE_ADMIN],
            'employee' => [User::ROLE_EMPLOYEE],
            'billing' => [User::ROLE_BILLING],
            'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR],
            'sender' => [User::ROLE_SENDER],
            'operator' => ['operator'],
        ];
    }

    /**
     * @return array<string,array{0:string,1:string,2:string}>
     */
    public static function roleModeMatrix(): array
    {
        $cases = [];
        foreach (self::roles() as $roleName => [$role]) {
            foreach (self::modes() as $modeName => [$mode, $permission]) {
                $cases[$roleName.' — '.$modeName] = [$role, $mode, $permission];
            }
        }

        return $cases;
    }

    #[DataProvider('roleModeMatrix')]
    public function test_no_role_alone_can_import_in_any_mode(string $role, string $mode, string $permission): void
    {
        // Including admin. These keys are granted to a person, not to a job
        // title, so a fresh administrator cannot import anything on day one —
        // which is the intended cost of a capability that can rewrite the
        // account table.
        $this->login($role);

        $this->preview($mode)->assertStatus(403);
    }

    #[DataProvider('modes')]
    public function test_the_matching_grant_opens_its_own_mode(string $mode, string $permission): void
    {
        // The positive control. Without it every assertion in this file would
        // pass against an importer that refuses everybody.
        $user = $this->login(User::ROLE_ADMIN);
        $this->grant($user, $permission);

        $this->assertNotSame(403, $this->preview($mode)->status(), 'the matching grant did not open the mode');
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function crossModePairs(): array
    {
        $pairs = [];
        foreach (self::modes() as $heldName => [, $held]) {
            foreach (self::modes() as $wantedName => [$wantedMode, $wantedPermission]) {
                if ($held === $wantedPermission) {
                    continue;
                }
                $pairs['holding '.$heldName.', attempting '.$wantedName] = [$held, $wantedMode];
            }
        }

        return $pairs;
    }

    #[DataProvider('crossModePairs')]
    public function test_one_import_grant_never_reaches_another_mode(string $held, string $attemptedMode): void
    {
        // The escalation this file exists for. Two pairs now rather than six —
        // the four involving Replace All went with the mode — and the one that
        // matters is "holding insert-only, attempting upsert": permission to add
        // rows is not permission to overwrite the ones already there.
        $user = $this->login(User::ROLE_ADMIN);
        $this->grant($user, $held);

        $this->preview($attemptedMode)->assertStatus(403);
    }

    public function test_holding_every_import_key_still_grants_nothing_else(): void
    {
        // Import is not export, and neither is permission management. An
        // operator trusted to rewrite the account table has not thereby been
        // trusted to take a copy of it away.
        $user = $this->login(User::ROLE_ADMIN);
        foreach (self::modes() as [, $permission]) {
            $this->grant($user, $permission);
        }

        $permissions = app(PlatformPermissionService::class);
        $fresh = $user->fresh();

        $this->assertFalse($permissions->allows($fresh, PlatformPermissionService::ACCOUNTS_EXPORT));
        $this->assertFalse($permissions->allows($fresh, PlatformPermissionService::PERMISSIONS_MANAGE));
        $this->assertFalse($permissions->allows($fresh, PlatformPermissionService::ACCOUNTS_DELETE));
    }

    public function test_a_disabled_holder_loses_the_grant(): void
    {
        // `allows()` refuses a disabled user before it reads any table, so a
        // revoked account cannot import on the strength of a grant it still
        // technically holds.
        // Retargeted from the removed mode. Left alone it granted a permission
        // that no longer exists and previewed a mode that no longer parses, so
        // the refusal would have come from mode validation and the disabled check
        // — the thing under test — would never have been reached.
        $user = $this->login(User::ROLE_ADMIN);
        $this->grant($user, PlatformPermissionService::ACCOUNTS_IMPORT_UPSERT);
        $user->forceFill(['disabled_at' => now()])->save();

        $this->assertContains($this->preview(AccountImportBatch::MODE_UPSERT)->status(), [401, 403]);
    }

    public function test_a_forged_mode_is_rejected_rather_than_defaulted(): void
    {
        // The premise changed with Replace All. `permissionFor()` used to end in
        // `default => ACCOUNTS_IMPORT_REPLACE`, so an unrecognised mode resolved
        // to the most restrictive key rather than the least; it is now exhaustive
        // with no default at all, and the mode is refused by validation before it
        // reaches a permission.
        //
        // Either way the assertion is the same and is the one that matters: a
        // typo in the mode is a rejection, never an escalation.
        $user = $this->login(User::ROLE_ADMIN);
        $this->grant($user, PlatformPermissionService::ACCOUNTS_IMPORT_INSERT);

        $this->preview('not_a_real_mode')->assertStatus(422);
    }

    // -- helpers ---------------------------------------------------------------

    private function preview(string $mode): TestResponse
    {
        return $this->post('/api/accounts/smart-imports/preview', [
            'mode' => $mode,
            'file' => UploadedFile::fake()->createWithContent(
                'accounts.csv',
                "الرقم,التصنيف,الجهة,مكان التوزيع\n700,شركة الشام,جهة,مكان\n",
            ),
        ]);
    }

    private function grant(User $user, string $permission): void
    {
        // Seeded directly: grantExplicitPermission() requires the granter to
        // hold PERMISSIONS_MANAGE, and there is no first holder to bootstrap
        // from inside the API. `granted_at` is NOT NULL, and insertOrIgnore
        // would swallow that quietly and leave the fixture lying.
        $id = DB::table('platform_permissions')->where('key', $permission)->value('id')
            ?? DB::table('platform_permissions')->insertGetId([
                'key' => $permission, 'created_at' => now(), 'updated_at' => now(),
            ]);

        DB::table('platform_user_permissions')->insert([
            'user_id' => $user->id, 'permission_id' => $id,
            'granted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function login(string $role): User
    {
        $user = User::factory()->create([
            'email' => $role.'@import.test',
            'password' => 'CorrectHorse99',
        ]);
        $user->forceFill([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
        ])->save();

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession([
            '2fa_verified_at' => time(),
            '2fa_fresh_at' => time(),
        ]);
        // Without a Referer these module routes are treated as token-based and
        // never enter the session middleware, so the session above is ignored and
        // every case fails on "Session store not set" rather than on authorization.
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
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
