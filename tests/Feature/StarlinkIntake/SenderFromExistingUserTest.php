<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Adding a Sender who already has an account.
 *
 * The platform already refuses to invite an address that belongs to somebody:
 * `email_belongs_to_existing_account` says so, and the contract tells the
 * administrator to "extend that person's access instead" — an instruction with
 * no button behind it. So an operator either hunted for the person in the list
 * or created a second account for one human.
 *
 * The rule that shapes everything here is that `users.role` is exclusive. There
 * is no neutral role to promote from — the column's default, `employee`, is a
 * real persona holding global account visibility — so this flow never writes a
 * role. It extends the access of somebody who is already a sender, and refuses
 * everybody else by name.
 */
final class SenderFromExistingUserTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $north;

    private Entity $south;

    private Classification $otherClassification;

    private Entity $foreignEntity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->north = $this->entity($this->classification, 'فرع الشمال');
        $this->south = $this->entity($this->classification, 'فرع الجنوب');

        $this->otherClassification = Classification::create(['name' => 'شركة الفرات']);
        $this->foreignEntity = $this->entity($this->otherClassification, 'فرع غريب');
    }

    // ---- the happy paths -----------------------------------------------------

    public function test_an_existing_sender_user_becomes_a_sender_without_a_second_account(): void
    {
        $person = $this->senderUser('person@example.test');
        $this->loginAs($this->admin());

        $before = User::count();
        $response = $this->postJson('/api/platform/intake/senders/from-user', [
            'user_id' => $person->id,
            'entity_ids' => [$this->north->id],
            'classification_id' => $this->classification->id,
        ])->assertOk();

        $this->assertSame($before, User::count(), 'a duplicate user row was created');
        $this->assertFalse($response->json('already_present'));
        $this->assertSame(1, IntakeSender::where('user_id', $person->id)->count());
        $this->assertSame(
            [$this->north->id],
            UserScopeGrant::where('user_id', $person->id)->pluck('entity_id')->map(fn ($id) => (int) $id)->all(),
        );
    }

    /**
     * The row this person already has is adopted — and takes their chat. An
     * adopted row kept the chat it was typed with while its user held another,
     * and that old phone went on answering as the Sender (2026-10-16).
     */
    public function test_an_adopted_row_takes_the_persons_chat_not_its_old_one(): void
    {
        $person = $this->senderUser('drifted@example.test');
        $person->forceFill(['telegram_chat_id' => '830200'])->save();
        $row = new IntakeSender;
        $row->forceFill([
            'telegram_id' => '830100', 'label' => 'قديم', 'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id, 'user_id' => $person->id, 'is_active' => false,
        ])->save();
        $this->loginAs($this->admin());

        $this->postJson('/api/platform/intake/senders/from-user', [
            'user_id' => $person->id,
            'entity_ids' => [$this->north->id],
            'classification_id' => $this->classification->id,
        ])->assertOk();

        $this->assertSame($row->id, IntakeSender::where('user_id', $person->id)->sole()->id, 'a second row was made');
        $this->assertSame('830200', $row->fresh()->telegram_id);
    }

    public function test_repeating_the_same_addition_changes_nothing(): void
    {
        $person = $this->senderUser('twice@example.test');
        $this->loginAs($this->admin());

        $payload = [
            'user_id' => $person->id,
            'entity_ids' => [$this->north->id],
            'classification_id' => $this->classification->id,
        ];
        $this->postJson('/api/platform/intake/senders/from-user', $payload)->assertOk();
        $second = $this->postJson('/api/platform/intake/senders/from-user', $payload)->assertOk();

        $this->assertTrue($second->json('already_present'));
        $this->assertSame(1, IntakeSender::where('user_id', $person->id)->count());
        $this->assertSame(1, UserScopeGrant::where('user_id', $person->id)->count());
    }

    public function test_a_second_branch_is_added_without_removing_the_first(): void
    {
        $person = $this->senderUser('two-branches@example.test');
        $this->loginAs($this->admin());

        $this->postJson('/api/platform/intake/senders/from-user', [
            'user_id' => $person->id,
            'entity_ids' => [$this->north->id],
            'classification_id' => $this->classification->id,
        ])->assertOk();

        $this->postJson('/api/platform/intake/senders/from-user', [
            'user_id' => $person->id,
            'entity_ids' => [$this->south->id],
            'classification_id' => $this->classification->id,
        ])->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->north->id, $this->south->id],
            UserScopeGrant::where('user_id', $person->id)->pluck('entity_id')->map(fn ($id) => (int) $id)->all(),
            'adding a branch removed the one they already had',
        );
    }

    // ---- the refusals --------------------------------------------------------

    public function test_a_user_with_another_role_is_refused_and_keeps_that_role(): void
    {
        foreach ([User::ROLE_EMPLOYEE, User::ROLE_ADMIN, User::ROLE_BILLING, User::ROLE_CLASSIFICATION_SUPERVISOR] as $role) {
            $person = User::factory()->create(['email' => $role.'@example.test', 'role' => $role]);
            $this->loginAs($this->admin());

            $this->postJson('/api/platform/intake/senders/from-user', [
                'user_id' => $person->id,
                'entity_ids' => [$this->north->id],
                'classification_id' => $this->classification->id,
            ])->assertStatus(409)->assertJsonPath('code', 'user_role_conflict');

            $this->assertSame($role, $person->fresh()->role, "a {$role} was quietly turned into a sender");
            $this->assertSame(0, IntakeSender::where('user_id', $person->id)->count());
        }
    }

    public function test_a_disabled_user_is_refused_the_way_a_missing_one_is(): void
    {
        $person = $this->senderUser('gone@example.test');
        $person->forceFill(['disabled_at' => now()])->save();
        $this->loginAs($this->admin());

        $this->postJson('/api/platform/intake/senders/from-user', [
            'user_id' => $person->id,
            'entity_ids' => [$this->north->id],
            'classification_id' => $this->classification->id,
        ])->assertStatus(404)->assertJsonPath('code', 'user_not_found');
    }

    public function test_a_supervisor_cannot_add_a_person_to_another_classification(): void
    {
        $person = $this->senderUser('outside@example.test');
        $this->loginAs($this->supervisor());

        $this->postJson('/api/platform/intake/senders/from-user', [
            'user_id' => $person->id,
            'entity_ids' => [$this->foreignEntity->id],
        ])->assertStatus(422);

        $this->assertSame(0, IntakeSender::where('user_id', $person->id)->count());
    }

    // ---- nothing about the account is touched --------------------------------

    public function test_no_credential_telegram_or_invitation_state_is_changed(): void
    {
        $person = $this->senderUser('untouched@example.test');
        $person->forceFill([
            'telegram_chat_id' => '4242',
            'telegram_linked_at' => now(),
            'password_set_at' => now()->subDay(),
        ])->save();
        $person = $person->fresh();

        $snapshot = [
            'password' => $person->password,
            'password_set_at' => (string) $person->password_set_at,
            'telegram_chat_id' => $person->telegram_chat_id,
            'telegram_linked_at' => (string) $person->telegram_linked_at,
            'email' => $person->email,
            'role' => $person->role,
        ];

        $this->loginAs($this->admin());
        $this->postJson('/api/platform/intake/senders/from-user', [
            'user_id' => $person->id,
            'entity_ids' => [$this->north->id],
            'classification_id' => $this->classification->id,
        ])->assertOk();

        $after = $person->fresh();
        foreach ($snapshot as $field => $value) {
            $this->assertSame($value, is_string($value) ? (string) $after->{$field} : $after->{$field}, "{$field} was modified");
        }
        // And no invitation was minted for somebody who already has an account.
        $this->assertSame(0, UserInvite::count());
        $this->assertSame(0, $after->twoFactor()->count());
    }

    // ---- the selector --------------------------------------------------------

    public function test_the_selector_offers_only_users_who_could_actually_become_senders(): void
    {
        $eligible = $this->senderUser('candidate@example.test', 'مرشح للإرسال');
        $employee = User::factory()->create(['email' => 'staff@example.test', 'name' => 'مرشح موظف', 'role' => User::ROLE_EMPLOYEE]);
        $disabled = $this->senderUser('off@example.test', 'مرشح موقوف');
        $disabled->forceFill(['disabled_at' => now()])->save();

        $this->loginAs($this->admin());
        $items = $this->getJson('/api/platform/intake/senders/eligible-users?search='.urlencode('مرشح'))
            ->assertOk()->json('users');

        $ids = array_column($items, 'id');
        $this->assertContains($eligible->id, $ids);
        $this->assertNotContains($employee->id, $ids, 'a user whose role would have to change was offered');
        $this->assertNotContains($disabled->id, $ids, 'a disabled user was offered');
    }

    public function test_the_selector_refuses_to_list_the_whole_table(): void
    {
        $this->senderUser('listed@example.test', 'شخص');
        $this->loginAs($this->admin());

        // A term short enough to match everything is not a search.
        $this->getJson('/api/platform/intake/senders/eligible-users?search=%D8%B4')
            ->assertStatus(422);
        $this->getJson('/api/platform/intake/senders/eligible-users')
            ->assertStatus(422);
    }

    public function test_a_supervisor_sees_no_sender_belonging_to_another_classification(): void
    {
        $foreign = $this->senderUser('foreign@example.test', 'مرشح غريب');
        $sender = new IntakeSender;
        $sender->forceFill([
            'user_id' => $foreign->id,
            'classification_id' => $this->otherClassification->id,
            'entity_id' => $this->foreignEntity->id,
            'telegram_id' => 'pending:'.$foreign->id,
            'label' => 'غريب',
            'is_active' => true,
        ])->save();

        $this->loginAs($this->supervisor());
        $items = $this->getJson('/api/platform/intake/senders/eligible-users?search='.urlencode('مرشح'))
            ->assertOk()->json('users');

        $this->assertNotContains($foreign->id, array_column($items, 'id'));
    }

    public function test_an_actor_without_sender_management_is_refused(): void
    {
        $person = $this->senderUser('target@example.test');
        $outsider = User::factory()->create(['email' => 'nobody@example.test', 'role' => User::ROLE_BILLING]);
        $this->loginAs($outsider);

        $this->postJson('/api/platform/intake/senders/from-user', [
            'user_id' => $person->id,
            'entity_ids' => [$this->north->id],
        ])->assertStatus(403);
        $this->getJson('/api/platform/intake/senders/eligible-users?search=target')->assertStatus(403);
    }

    // ---- fixtures ------------------------------------------------------------

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function senderUser(string $email, string $name = 'مرسل قائم'): User
    {
        return User::factory()->create(['email' => $email, 'name' => $name, 'role' => User::ROLE_SENDER])->fresh();
    }

    private function admin(): User
    {
        static $sequence = 0;

        return User::factory()->create([
            'email' => 'admin'.($sequence++).'@example.test',
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
        ])->fresh();
    }

    private function supervisor(): User
    {
        $user = User::factory()->create([
            'email' => 'supervisor@example.test',
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'c:'.$this->classification->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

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
        $buffer = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buffer = ($buffer << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 0xFF);
            }
        }
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
