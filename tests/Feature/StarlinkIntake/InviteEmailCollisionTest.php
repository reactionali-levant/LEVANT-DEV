<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeIdentityProvisioning;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\Identity\SenderIdentityService;
use App\Platform\Auth\Models\UserInvite;
use App\Platform\Auth\Services\InviteCollisionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * One email address is one person.
 *
 * ## The incident
 *
 * An administrator used one address for two different people while adding
 * senders. Nothing refused it. The second acceptance did not create a second
 * account, it took over the first: the name was overwritten, the password
 * became whatever the second person typed, and the grant sync deleted every
 * entity the first person had before inserting the second person's. One
 * account, two people's data, and the first person locked out of a branch they
 * still worked in.
 *
 * The address IS the identity here, so the system could not tell the two humans
 * apart. What it could do, and did not, was refuse.
 *
 * ## What these hold down
 *
 * Refusal, and the shape of it: an established account keeps its password, its
 * name, its allow-list row and every grant it had. And the legitimate case, the
 * SAME person needing another branch, keeps working through the operations that
 * already existed for it rather than through a new-user invitation.
 */
final class InviteEmailCollisionTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private Classification $classification;

    private Entity $first;

    private Entity $second;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);
        $this->first = $this->entity('جهة أ١');
        $this->second = $this->entity('جهة أ٢');
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    // ---- 1. the ordinary case still works -----------------------------------

    public function test_a_new_address_for_a_new_person_is_invited_and_accepted(): void
    {
        $token = $this->invite('newcomer@example.test', [$this->first->id]);

        $this->accept($token)->assertOk();

        $user = User::where('email', 'newcomer@example.test')->firstOrFail();
        $this->assertSame(User::ROLE_SENDER, $user->role);
        $this->assertNotNull($user->password_set_at);
        $this->assertSame(1, IntakeSender::where('user_id', $user->id)->count());
    }

    // ---- 2, 6, 11. an established account is never taken over ---------------

    public function test_inviting_a_second_person_on_an_established_address_is_refused(): void
    {
        $established = $this->establishedSender('shared@example.test', 'الشخص الأول');

        try {
            $this->invite('shared@example.test', [$this->second->id], 'الشخص الثاني');
            $this->fail('a second person was invited onto an established account');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(InviteCollisionGuard::ERR_ESTABLISHED, $e->getMessage());
        }

        $this->assertUntouched($established, 'الشخص الأول');
    }

    public function test_the_endpoint_refuses_it_too_and_names_the_reason(): void
    {
        // Server-side, not merely hidden in the page: the refusal has to hold
        // for a client that never rendered the warning.
        $established = $this->establishedSender('shared@example.test', 'الشخص الأول');
        // A real session: auth + verified + fresh 2FA, which is what this route
        // demands. Reaching it any other way would prove nothing about the
        // guard, only about the middleware.
        $this->freshAdmin('gatekeeper@example.test');

        $this->postJson('/api/platform/intake/senders/invite', [
            'email' => 'shared@example.test',
            'name' => 'الشخص الثاني',
            'entity_ids' => [$this->second->id],
        ])->assertStatus(409)->assertJsonPath('code', InviteCollisionGuard::ERR_ESTABLISHED);

        $this->assertUntouched($established, 'الشخص الأول');
    }

    public function test_an_invitation_link_minted_before_the_guard_cannot_reset_a_password(): void
    {
        /*
         * The security boundary itself. A link issued for an address that is
         * now established must not set that account's password, rename it, or
         * clear its disabled_at: whoever holds the link has not proved they own
         * the address.
         */
        $established = $this->establishedSender('shared@example.test', 'الشخص الأول');
        $before = $established->fresh();

        $token = $this->rawInviteFor('shared@example.test', 'الشخص الثاني');

        $this->accept($token)
            ->assertStatus(409)
            ->assertJsonPath('code', InviteCollisionGuard::ERR_ESTABLISHED)
            ->assertJsonPath('retryable', false);

        $after = $established->fresh();
        $this->assertSame($before->password, $after->password, 'the password was replaced');
        $this->assertSame('الشخص الأول', $after->name, 'the name was overwritten');
        $this->assertUntouched($established, 'الشخص الأول');
    }

    public function test_a_disabled_established_account_is_not_silently_reactivated(): void
    {
        $established = $this->establishedSender('shared@example.test', 'الشخص الأول');
        $established->forceFill(['disabled_at' => now()])->save();
        $token = $this->rawInviteFor('shared@example.test', 'الشخص الثاني');

        $this->accept($token)->assertStatus(409);

        $this->assertNotNull($established->fresh()->disabled_at, 'acceptance re-enabled a disabled account');
    }

    // ---- 3, 7, 8. the legitimate case: more access for the same person ------

    public function test_the_same_person_gains_a_branch_without_losing_the_others(): void
    {
        $established = $this->establishedSender('keeper@example.test', 'صاحب الحساب');
        $sender = IntakeSender::where('user_id', $established->id)->firstOrFail();
        $before = $established->fresh();

        app(SenderIdentityService::class)->addEntityAssignment($this->admin, $sender->id, $this->second->id);

        $this->assertSame(
            [$this->first->id, $this->second->id],
            $this->grantedEntityIds($established),
            'extending access dropped a branch the person already had',
        );
        $this->assertSame($before->password, $established->fresh()->password, 'extending access changed the password');
        $this->assertSame('صاحب الحساب', $established->fresh()->name);
    }

    public function test_extending_access_leaves_another_persons_grants_alone(): void
    {
        $keeper = $this->establishedSender('keeper@example.test', 'صاحب الحساب');
        $bystander = $this->establishedSender('bystander@example.test', 'شخص آخر');
        $sender = IntakeSender::where('user_id', $keeper->id)->firstOrFail();

        app(SenderIdentityService::class)->addEntityAssignment($this->admin, $sender->id, $this->second->id);

        $this->assertSame([$this->first->id], $this->grantedEntityIds($bystander));
    }

    public function test_a_deliberate_replacement_still_replaces(): void
    {
        // The other half of the pair: add preserves, the explicit sync is
        // allowed to remove, because an administrator asked for exactly that.
        $keeper = $this->establishedSender('keeper@example.test', 'صاحب الحساب');
        $sender = IntakeSender::where('user_id', $keeper->id)->firstOrFail();

        app(SenderIdentityService::class)->syncEntityAssignments($this->admin, $sender->id, [$this->second->id]);

        $this->assertSame([$this->second->id], $this->grantedEntityIds($keeper));
    }

    // ---- 4, 5. a pending invitation is not somebody else's to rewrite -------

    public function test_reissuing_the_same_pending_invitation_is_idempotent(): void
    {
        $first = $this->invite('pending@example.test', [$this->first->id], 'مدعو');
        $inviteId = UserInvite::where('email', 'pending@example.test')->firstOrFail()->id;

        $second = $this->invite('pending@example.test', [$this->first->id], 'مدعو');

        $this->assertNotSame($first, $second, 'the token was not rotated');
        $this->assertSame(1, UserInvite::where('email', 'pending@example.test')->count());
        $this->assertSame($inviteId, UserInvite::where('email', 'pending@example.test')->firstOrFail()->id);

        $this->accept($second)->assertOk();
    }

    public function test_a_materially_different_invitation_cannot_silently_replace_a_pending_one(): void
    {
        /*
         * Person A is invited to one branch. Person B is then invited on the
         * same address to a different one. updateOrCreate keyed on the address
         * used to rewrite A's invitation into B's: A's link stopped working and
         * no record said it had ever existed.
         */
        $this->invite('pending@example.test', [$this->first->id], 'الشخص الأول');

        try {
            $this->invite('pending@example.test', [$this->second->id], 'الشخص الثاني');
            $this->fail('person B silently took over the pending invitation of person A');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(InviteCollisionGuard::ERR_PENDING, $e->getMessage());
        }

        $provisioning = IntakeIdentityProvisioning::firstOrFail();
        $this->assertSame($this->first->id, (int) $provisioning->entity_id, 'the branch of the first invitee moved');
        $this->assertSame('الشخص الأول', UserInvite::firstOrFail()->name);
    }

    public function test_replacing_a_pending_invitation_works_when_asked_for_explicitly(): void
    {
        $this->invite('pending@example.test', [$this->first->id], 'الشخص الأول');

        $token = $this->invite('pending@example.test', [$this->second->id], 'الشخص الثاني', replacePending: true);

        $this->accept($token)->assertOk();
        $this->assertSame(
            [$this->second->id],
            $this->grantedEntityIds(User::where('email', 'pending@example.test')->firstOrFail()),
        );
    }

    // ---- 10. spelling variants of one address -------------------------------

    /** @return array<string,array{0:string}> */
    public static function sameAddressSpelledDifferently(): array
    {
        return [
            'upper case' => ['SHARED@Example.TEST'],
            'leading space' => ['  shared@example.test'],
            'trailing space' => ['shared@example.test  '],
            'both' => ['  SHARED@EXAMPLE.TEST '],
        ];
    }

    #[DataProvider('sameAddressSpelledDifferently')]
    public function test_a_spelling_variant_cannot_walk_around_the_collision_guard(string $spelling): void
    {
        $established = $this->establishedSender('shared@example.test', 'الشخص الأول');

        try {
            $this->invite($spelling, [$this->second->id], 'الشخص الثاني');
            $this->fail('the guard was bypassed by spelling the address as '.$spelling);
        } catch (InvalidArgumentException $e) {
            $this->assertSame(InviteCollisionGuard::ERR_ESTABLISHED, $e->getMessage());
        }

        $this->assertUntouched($established, 'الشخص الأول');
    }

    // ---- helpers -------------------------------------------------------------

    /** @return list<int> every entity this person may file for, ascending */
    private function grantedEntityIds(User $user): array
    {
        return UserScopeGrant::where('user_id', $user->id)->whereNotNull('entity_id')
            ->pluck('entity_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
    }

    /** Nothing about this account moved. */
    private function assertUntouched(User $user, string $name): void
    {
        $fresh = $user->fresh();
        $this->assertSame($name, $fresh->name, 'the name changed');
        $this->assertSame([$this->first->id], $this->grantedEntityIds($fresh), 'the grants changed');
        $this->assertSame(1, IntakeSender::where('user_id', $fresh->id)->count(), 'a second allow-list row appeared');
        $this->assertSame(
            $name,
            IntakeSender::where('user_id', $fresh->id)->firstOrFail()->label,
            'the allow-list label changed',
        );
    }

    /** Somebody who finished onboarding: an account with a real password. */
    private function establishedSender(string $email, string $name): User
    {
        $token = $this->invite($email, [$this->first->id], $name);
        $this->accept($token)->assertOk();

        $user = User::where('email', $email)->firstOrFail();
        $this->assertNotNull($user->password_set_at, 'the fixture is not an established account');

        return $user;
    }

    /** @param list<int> $entityIds */
    private function invite(string $email, array $entityIds, ?string $name = null, bool $replacePending = false): string
    {
        $payload = [
            'email' => $email,
            'entity_ids' => $entityIds,
            'classification_id' => $this->classification->id,
            'replace_pending' => $replacePending,
        ];
        if ($name !== null) {
            $payload['name'] = $name;
        }

        return app(SenderIdentityService::class)->invite($this->admin, $payload)['token'];
    }

    /** A link for an address the guard would now refuse, as an older one would be. */
    private function rawInviteFor(string $email, string $name): string
    {
        // Reopened rather than inserted: `user_invites.email` is unique, so an
        // address that has already been invited has exactly one row. This is
        // the shape a link minted before the guard leaves behind.
        $token = bin2hex(random_bytes(24));
        UserInvite::updateOrCreate(
            ['email' => InviteCollisionGuard::normalizeEmail($email)],
            [
                'name' => $name,
                'role' => User::ROLE_SENDER,
                'token_hash' => UserInvite::hashToken($token),
                'invited_by_user_id' => $this->admin->id,
                'expires_at' => now()->addDay(),
                'accepted_at' => null,
                'accepted_user_id' => null,
            ],
        );

        return $token;
    }

    private function accept(string $token): TestResponse
    {
        return $this->postJson('/api/platform/invite/accept', [
            'token' => $token,
            'password' => 'CorrectHorse99',
            'password_confirmation' => 'CorrectHorse99',
        ]);
    }

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => $name])->save();

        return $entity;
    }
}
