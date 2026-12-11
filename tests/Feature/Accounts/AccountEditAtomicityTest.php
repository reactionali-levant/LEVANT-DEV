<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * One account edit is one transaction.
 *
 * ## The defect this closes
 *
 * An edit from the Accounts table can touch three domains at once — where the
 * account is filed, its service status, and its ordinary columns — and each is a
 * separate act with its own permission, validation and audit action. They used
 * to run as three separate transactions, orchestrated by the controller, in
 * that order. So a request that moved an account, changed its status, and then
 * failed on a duplicate serial committed the first two and refused the third.
 * The operator was told the edit failed; the account had already moved.
 *
 * Worse than the data was the log. `account.location_changed` and
 * `account.service_status_transitioned` were both written and both survived, so
 * the audit trail recorded a move that the operator never got and would deny
 * making.
 *
 * ## What must NOT change to fix it
 *
 * Atomicity is not a licence to skip anything. Every test below that asserts a
 * refusal is asserting that the refusal still happens at the same layer, for the
 * same reason, with the same code — the outer transaction only decides what
 * survives it. In particular a DENIAL is still audited, because it is taken
 * before the transaction opens: a refusal that rolls itself away is a refusal
 * nobody can investigate.
 */
final class AccountEditAtomicityTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    private Entity $secondEntity;

    private DistributionPlace $secondPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
        $this->entity = $this->entity($this->classification, 'جهة أ١');
        $this->place = $this->place($this->entity, 'مكان أ١');
        $this->secondEntity = $this->entity($this->classification, 'جهة أ٢');
        $this->secondPlace = $this->place($this->secondEntity, 'مكان أ٢');
    }

    /**
     * The regression: a column failure unwinds the whole edit.
     *
     * The serial collides with an account that already holds it. Originally
     * identity columns ran last, after separately committed location and
     * status changes. The current transaction keeps every domain atomic;
     * status now runs last so its pool guard sees the final identifiers.
     */
    public function test_a_column_failure_leaves_the_location_and_the_status_unchanged(): void
    {
        $holder = $this->account('860');
        $holder->forceFill(['serial_number' => '4PBA00000860'])->save();

        $account = $this->accountAt($this->place, '861');
        $account->forceFill(['service_status' => 'إيقاف مؤقت', 'ameen_code' => '00011'])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->secondEntity->id,
            'distribution_place_id' => $this->secondPlace->id,
            'service_status' => 'فعال',
            'ameen_code' => '00099',
            'serial_number' => '4PBA00000860',
        ])->assertStatus(422)->assertJsonPath('code', 'account_identifier_conflict');

        $account->refresh();
        $this->assertSame($this->entity->id, $account->entity_id, 'the move must not have survived');
        $this->assertSame($this->place->id, $account->distribution_place_id);
        $this->assertSame('إيقاف مؤقت', $account->service_status, 'the status must not have survived');
        $this->assertSame('00011', $account->ameen_code);
        $this->assertNull($account->serial_number);
    }

    /**
     * And the log must not remember it either.
     *
     * A success audit for a change that did not survive the request is a lie the
     * log keeps telling, and it is the half of this defect an investigator would
     * actually have tripped over.
     */
    public function test_no_success_audit_survives_a_rolled_back_edit(): void
    {
        $holder = $this->account('862');
        $holder->forceFill(['serial_number' => '4PBA00000862'])->save();

        $account = $this->accountAt($this->place, '863');
        $account->forceFill(['service_status' => 'إيقاف مؤقت'])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->secondEntity->id,
            'distribution_place_id' => $this->secondPlace->id,
            'service_status' => 'فعال',
            'serial_number' => '4PBA00000862',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('audit_events', ['action' => 'account.location_changed']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.updated']);
    }

    /** The control: the same three-domain edit, all of it valid, all of it commits. */
    public function test_a_valid_multi_domain_edit_commits_every_part(): void
    {
        $account = $this->accountAt($this->place, '864');
        $account->forceFill(['service_status' => 'إيقاف مؤقت', 'ameen_code' => '00011'])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->secondEntity->id,
            'distribution_place_id' => $this->secondPlace->id,
            'service_status' => 'فعال',
            'ameen_code' => '00099',
            'serial_number' => '4PBA00000864',
        ])->assertOk();

        $account->refresh();
        $this->assertSame($this->secondEntity->id, $account->entity_id);
        $this->assertSame($this->secondPlace->id, $account->distribution_place_id);
        $this->assertSame('فعال', $account->service_status);
        $this->assertSame('00099', $account->ameen_code);
        $this->assertSame('4PBA00000864', $account->serial_number);

        $this->assertDatabaseHas('audit_events', ['action' => 'account.location_changed']);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.service_status_transitioned']);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.updated']);
    }

    /**
     * A refusal from the status step unwinds the preceding move too.
     *
     * `جاهز للتفعيل` on a row that already carries a serial is inventory that
     * lies, and the transition service refuses it. The move that was requested
     * in the same breath must not be left behind.
     */
    public function test_a_refused_status_transition_rolls_back_the_move_that_preceded_it(): void
    {
        $account = $this->accountAt($this->place, '865');
        $account->forceFill(['serial_number' => '4PBA00000865', 'service_status' => 'فعال'])->save();

        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->secondEntity->id,
            'distribution_place_id' => $this->secondPlace->id,
            'service_status' => 'جاهز للتفعيل',
        ])->assertStatus(422)->assertJsonPath('code', 'service_status_blocked_serial_present');

        $account->refresh();
        $this->assertSame($this->entity->id, $account->entity_id);
        $this->assertSame('فعال', $account->service_status);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.location_changed']);
    }

    /** The status is judged against the account this whole edit will leave. */
    public function test_clearing_a_serial_and_entering_ready_stock_in_one_edit_uses_the_new_serial(): void
    {
        $account = $this->accountAt($this->place, '869');
        $account->forceFill(['serial_number' => '4PBA00000869', 'service_status' => 'غير مفعل بعد'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'serial_number' => '',
            'service_status' => 'جاهز للتفعيل',
        ])->assertOk();

        $account->refresh();
        $this->assertNull($account->serial_number);
        $this->assertSame('جاهز للتفعيل', $account->service_status);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.updated']);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    /** A new serial cannot slip in AFTER an otherwise valid pool transition. */
    public function test_a_serial_added_with_a_ready_transition_refuses_the_whole_edit(): void
    {
        $account = $this->accountAt($this->place, '870');
        $account->forceFill(['service_status' => 'غير مفعل بعد', 'account_name' => 'قبل'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->secondEntity->id,
            'distribution_place_id' => $this->secondPlace->id,
            'serial_number' => '4PBA00000870',
            'service_status' => 'جاهز للتفعيل',
            'account_name' => 'بعد',
        ])->assertStatus(422)->assertJsonPath('code', 'service_status_blocked_serial_present');

        $account->refresh();
        $this->assertNull($account->serial_number);
        $this->assertSame('غير مفعل بعد', $account->service_status);
        $this->assertSame('قبل', $account->account_name);
        $this->assertSame($this->entity->id, $account->entity_id);
        $this->assertSame($this->place->id, $account->distribution_place_id);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.updated']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.location_changed']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    /** Clearing the serial does not erase the separate activation-history guard. */
    public function test_clearing_a_serial_does_not_let_a_previously_activated_account_enter_ready_stock(): void
    {
        $account = $this->accountAt($this->place, '871');
        $account->forceFill([
            'serial_number' => '4PBA00000871',
            'service_status' => 'إيقاف مؤقت',
            'activated_at' => now()->subDay(),
        ])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'serial_number' => null,
            'service_status' => 'جاهز للتفعيل',
        ])->assertStatus(422)->assertJsonPath('code', 'service_status_blocked_activated');

        $account->refresh();
        $this->assertSame('4PBA00000871', $account->serial_number);
        $this->assertSame('إيقاف مؤقت', $account->service_status);
        $this->assertNotNull($account->activated_at);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.updated']);
    }

    /** Leaving ready stock and assigning a serial remains an ordinary valid edit. */
    public function test_leaving_ready_stock_and_assigning_a_serial_together_still_succeeds(): void
    {
        $account = $this->accountAt($this->place, '872');
        $account->forceFill(['service_status' => 'جاهز للتفعيل'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'serial_number' => '4PBA00000872',
            'service_status' => 'غير مفعل بعد',
        ])->assertOk();

        $account->refresh();
        $this->assertSame('4PBA00000872', $account->serial_number);
        $this->assertSame('غير مفعل بعد', $account->service_status);
    }

    /** Omitting status cannot turn free stock into a serial-bearing ready row. */
    public function test_adding_a_serial_without_a_status_change_refuses_the_whole_ready_stock_edit(): void
    {
        $account = $this->accountAt($this->place, '873');
        $account->forceFill(['service_status' => 'جاهز للتفعيل', 'account_name' => 'قبل'])->save();
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_SERVICE_STATUS_UPDATE);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->secondEntity->id,
            'distribution_place_id' => $this->secondPlace->id,
            'serial_number' => '4PBA00000873',
            'account_name' => 'بعد',
        ])->assertStatus(422)->assertJsonPath('code', 'service_status_blocked_serial_present');

        $account->refresh();
        $this->assertNull($account->serial_number);
        $this->assertSame('جاهز للتفعيل', $account->service_status);
        $this->assertSame('قبل', $account->account_name);
        $this->assertSame($this->entity->id, $account->entity_id);
        $this->assertSame($this->place->id, $account->distribution_place_id);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.updated']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.location_changed']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    /** A whole-record form echoing ready has the same boundary as omitting it. */
    public function test_adding_a_serial_with_an_identical_ready_status_is_refused(): void
    {
        $account = $this->accountAt($this->place, '874');
        $account->forceFill(['service_status' => 'جاهز للتفعيل'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'serial_number' => '4PBA00000874',
            'service_status' => 'جاهز للتفعيل',
        ])->assertStatus(422)->assertJsonPath('code', 'service_status_blocked_serial_present');

        $this->assertNull($account->refresh()->serial_number);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.updated']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    /**
     * The guard judges what changed, not what a whole-record form echoed.
     * Legacy inconsistent rows remain editable without a status permission.
     */
    public function test_an_unchanged_legacy_serial_echo_does_not_block_an_unrelated_ready_stock_edit(): void
    {
        $account = $this->accountAt($this->place, '875');
        $account->forceFill([
            'service_status' => 'جاهز للتفعيل',
            'serial_number' => '4PBA00000875',
        ])->saveQuietly();
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_SERVICE_STATUS_UPDATE);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'serial_number' => '4pba00000875',
            'service_status' => 'جاهز للتفعيل',
            'ownership_type' => 'ملكية',
        ])->assertOk();

        $account->refresh();
        $this->assertSame('4PBA00000875', $account->serial_number);
        $this->assertSame('جاهز للتفعيل', $account->service_status);
        $this->assertSame('ملكية', $account->ownership_type);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    /** Clearing a legacy serial is an ordinary correction, not a new pool claim. */
    public function test_clearing_a_serial_from_ready_stock_needs_no_status_transition(): void
    {
        $account = $this->accountAt($this->place, '876');
        $account->forceFill([
            'service_status' => 'جاهز للتفعيل',
            'serial_number' => '4PBA00000876',
        ])->saveQuietly();
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_SERVICE_STATUS_UPDATE);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'serial_number' => '',
            'service_status' => 'جاهز للتفعيل',
        ])->assertOk();

        $account->refresh();
        $this->assertNull($account->serial_number);
        $this->assertSame('جاهز للتفعيل', $account->service_status);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.service_status_transitioned']);
    }

    /**
     * A permission the edit lacks refuses the WHOLE edit and writes nothing —
     * and the denial is still on the record.
     *
     * Authorization is taken before the transaction opens precisely so this
     * audit row is not rolled away with the writes it refused.
     */
    public function test_a_missing_permission_refuses_everything_and_still_audits_the_denial(): void
    {
        $account = $this->accountAt($this->place, '866');
        $this->loginAs(User::ROLE_ADMIN);
        $this->revokeFromRole(User::ROLE_ADMIN, PlatformPermissionService::ACCOUNTS_UPDATE_LOCATION);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->secondEntity->id,
            'distribution_place_id' => $this->secondPlace->id,
            'account_name' => 'اسم',
        ])->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        $account->refresh();
        $this->assertNull($account->account_name, 'the ordinary column must not have been written either');
        $this->assertSame($this->entity->id, $account->entity_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.change_denied', 'result' => 'denied']);
    }

    public function test_an_out_of_scope_account_is_refused_before_anything_is_attempted(): void
    {
        $other = Classification::create(['name' => 'تصنيف ب']);
        $outside = $this->accountAt($this->place, '867');

        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->withdrawGlobalAccountVisibility($user);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $other->id, 'granted_at' => now(),
        ])->save();

        $this->patchJson("/api/accounts/starlink-accounts/{$outside->id}", [
            'account_name' => 'اسم',
            'service_status' => 'فعال',
        ])->assertStatus(404)->assertJsonPath('code', 'account_not_found');

        $outside->refresh();
        $this->assertNull($outside->account_name);
        $this->assertNull($outside->service_status);
    }

    /** An edit that asks for nothing writes nothing — not even an audit row. */
    public function test_an_edit_with_nothing_to_do_writes_nothing(): void
    {
        $account = $this->accountAt($this->place, '868');
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson("/api/accounts/starlink-accounts/{$account->id}", [
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->assertOk();

        $this->assertDatabaseMissing('audit_events', ['action' => 'account.location_changed']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'account.updated']);
    }

    // -- helpers --------------------------------------------------------------

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    private function account(string $number): StarlinkAccount
    {
        return StarlinkAccount::createWithNumber(['account_number' => $number]);
    }

    private function accountAt(DistributionPlace $place, string $number): StarlinkAccount
    {
        $account = $this->account($number);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
        ])->save();

        return $account;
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
