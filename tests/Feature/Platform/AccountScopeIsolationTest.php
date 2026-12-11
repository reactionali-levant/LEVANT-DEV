<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A scoped reader sees their own branch and nothing else, through every door.
 *
 * Phase B item five. `AccountScopeResolver::apply()` is the single filter every
 * account read passes through — the list, the detail, the search, the export and
 * the Telegram bot — which is what makes "the supervisor cannot see it" one
 * statement rather than five.
 *
 * Two properties, and they fail in opposite directions.
 *
 * **Fail-closed.** A user with no usable grant resolves to `whereRaw('0 = 1')`
 * and reads nothing. The dangerous version of this bug is not an error: it is a
 * user who quietly sees everything because the scope came back empty and empty
 * was treated as unrestricted.
 *
 * **Branch isolation.** A grant is an `orWhereIn` over classification, entity and
 * place ids. Two branches must not leak into each other, and a request parameter
 * must not be able to widen the set.
 *
 * ## Asserted against the query, not against a controller
 *
 * The cases below apply the resolver to a query directly. That is deliberate:
 * routing this through one endpoint would prove the endpoint, and the guarantee
 * is about the filter that all of them share.
 */
final class AccountScopeIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Classification $mine;

    private Classification $theirs;

    private Entity $myEntity;

    private Entity $theirEntity;

    private DistributionPlace $myPlace;

    private DistributionPlace $theirPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->theirs = Classification::create(['name' => 'شركة أخرى']);

        $this->myEntity = $this->entity($this->mine, 'جهتي');
        $this->theirEntity = $this->entity($this->theirs, 'جهتهم');

        $this->myPlace = $this->place($this->myEntity, 'مكاني');
        $this->theirPlace = $this->place($this->theirEntity, 'مكانهم');

        $this->account('700', $this->mine, $this->myEntity, $this->myPlace);
        $this->account('800', $this->theirs, $this->theirEntity, $this->theirPlace);
    }

    // -- fail-closed ------------------------------------------------------------

    /**
     * @return array<string,array{0:string}>
     */
    public static function scopedRoles(): array
    {
        return [
            'employee' => [User::ROLE_EMPLOYEE],
            'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR],
            'sender' => [User::ROLE_SENDER],
            'billing' => [User::ROLE_BILLING],
            'operator' => ['operator'],
        ];
    }

    #[DataProvider('scopedRoles')]
    public function test_a_user_with_no_grant_reads_nothing(string $role): void
    {
        // The failure that matters is the silent one: an empty scope treated as
        // "no restriction" rather than "no rows". Zero is the correct answer and
        // two would be the catastrophe.
        //
        // Which roles this applies to is asked of the permission service rather
        // than listed here. `employee` holds ACCOUNTS_VIEW_ALL and sees the whole
        // table by permission with no grant to issue or forget — I had it in the
        // scoped list and the test failed, correctly. Deriving the expectation
        // keeps this true when the seed changes.
        $user = $this->user($role);

        if (app(PlatformPermissionService::class)->allows($user, PlatformPermissionService::ACCOUNTS_VIEW_ALL)) {
            $this->assertSame(2, $this->visibleTo($user),
                "{$role} holds ACCOUNTS_VIEW_ALL but cannot see the estate");

            return;
        }

        $this->assertSame(0, $this->visibleTo($user), "{$role} with no grant could read accounts");
    }

    public function test_an_administrator_needs_no_grant(): void
    {
        // The control. Without it every fail-closed assertion above would pass
        // against a resolver that hides everything from everybody.
        $admin = $this->user(User::ROLE_ADMIN);

        $this->assertSame(2, $this->visibleTo($admin), 'an administrator cannot see the estate');
    }

    // -- branch isolation -------------------------------------------------------

    public function test_a_classification_grant_reaches_only_that_branch(): void
    {
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->mine->id]);

        $numbers = $this->numbersVisibleTo($user);

        $this->assertSame(['700'], $numbers, 'the grant did not isolate the branch');
    }

    public function test_a_sender_is_scoped_to_its_assigned_entity(): void
    {
        // A sender's assignment level is `entity_id`; a supervisor's is
        // `classification_id`. `User::ROLE_ASSIGNMENT_COLUMN` says so, and each
        // role is scoped by its own level and no other.
        $user = $this->user(User::ROLE_SENDER);
        $this->grant($user, ['entity_id' => $this->theirEntity->id]);

        $this->assertSame(['800'], $this->numbersVisibleTo($user));
    }

    public function test_an_assignment_at_the_wrong_level_reads_nothing(): void
    {
        // Fail-closed on a real misconfiguration, and the reason two of my first
        // attempts at this file failed: I granted a supervisor a place, then an
        // entity, and expected narrowing. `problemsFor()` returns WRONG_LEVEL and
        // the scope resolves empty.
        //
        // Silently widening it to the branch containing that place, or narrowing
        // the supervisor to it, would both be inventing an assignment nobody
        // made. Reading nothing is the only honest answer.
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($supervisor, ['distribution_place_id' => $this->myPlace->id]);
        $this->assertSame(0, $this->visibleTo($supervisor), 'a wrong-level assignment granted rows');

        $sender = $this->user(User::ROLE_SENDER);
        $this->grant($sender, ['classification_id' => $this->mine->id]);
        $this->assertSame(0, $this->visibleTo($sender), 'a wrong-level assignment granted rows');
    }

    public function test_two_assignments_read_nothing_rather_than_both(): void
    {
        // Duplicate rows are ambiguous, and the tempting reading — the union —
        // is the one that hands somebody more than anybody granted them.
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->mine->id]);
        $this->grant($user, ['classification_id' => $this->theirs->id]);

        $this->assertSame(0, $this->visibleTo($user), 'a duplicated assignment resolved to a wider scope');
    }

    public function test_a_grant_does_not_narrow_a_role_that_sees_everything(): void
    {
        // Worth pinning because it looks like a bug and is not. An employee holds
        // ACCOUNTS_VIEW_ALL, so `resolve()` returns everything before it ever
        // reads a grant row. Issuing one to an employee is a no-op, and somebody
        // will eventually issue one expecting it to restrict them.
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->grant($employee, ['classification_id' => $this->mine->id]);

        $this->assertSame(['700', '800'], $this->numbersVisibleTo($employee),
            'a grant narrowed a role that sees everything — the design changed');
    }

    public function test_an_account_with_no_hierarchy_is_invisible_to_every_scoped_reader(): void
    {
        // A consequence worth pinning rather than discovering. The filter is
        // `orWhereIn`, and NULL matches no list — so a row imported without an
        // entity is visible only to somebody who sees everything.
        //
        // This is exactly what would happen to rows imported with a blank
        // hierarchy column, and it is the reason "import it now and fix it
        // later" only works if an administrator does the fixing.
        $this->account('900', null, null, null);

        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->mine->id]);

        $this->assertNotContains('900', $this->numbersVisibleTo($user));
        $this->assertContains('900', $this->numbersVisibleTo($this->user(User::ROLE_ADMIN)));
    }

    public function test_a_revoked_grant_takes_the_rows_with_it(): void
    {
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->mine->id]);
        $this->assertSame(1, $this->visibleTo($user));

        UserScopeGrant::query()->where('user_id', $user->id)->delete();
        app(AccountScopeResolver::class)->forget($user);

        $this->assertSame(0, $this->visibleTo($user->fresh()), 'the rows outlived the grant');
    }

    public function test_a_disabled_user_reads_nothing_despite_a_valid_grant(): void
    {
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->mine->id]);
        $user->forceFill(['disabled_at' => now()])->save();
        app(AccountScopeResolver::class)->forget($user);

        $this->assertSame(0, $this->visibleTo($user->fresh()));
    }

    // -- the API, where a caller can send parameters -----------------------------

    public function test_a_forged_classification_filter_cannot_widen_the_scope(): void
    {
        // The filter parameters are real — the endpoint accepts them — so the
        // question is whether they narrow within the scope or replace it. They
        // must only ever narrow.
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->mine->id]);

        $body = (string) $this->actingAs($user->fresh())
            ->withSession(['2fa_verified_at' => time()])
            ->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/accounts/starlink-accounts?classification_id='.$this->theirs->id)
            ->getContent();

        $this->assertStringNotContainsString('800', $body, 'a request parameter reached another branch');
    }

    public function test_a_scoped_reader_cannot_fetch_another_branchs_account_by_id(): void
    {
        // Guessing an id is the other way in, and it must answer 404 rather than
        // 403 — a distinct code would confirm the row exists.
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($user, ['classification_id' => $this->mine->id]);

        $theirs = StarlinkAccount::query()->where('account_number', '800')->firstOrFail();

        $this->actingAs($user->fresh())
            ->withSession(['2fa_verified_at' => time()])
            ->withHeaders(['Referer' => 'http://localhost/'])
            ->getJson('/api/accounts/starlink-accounts/'.$theirs->id)
            ->assertStatus(404);
    }

    // -- helpers ---------------------------------------------------------------

    private function visibleTo(User $user): int
    {
        return app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query()->withoutGlobalScopes(), $user)
            ->count();
    }

    /** @return list<string> */
    private function numbersVisibleTo(User $user): array
    {
        return app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query()->withoutGlobalScopes(), $user)
            ->orderBy('account_number')
            ->pluck('account_number')
            ->all();
    }

    /** @param array<string,int> $target */
    private function grant(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + [
            'user_id' => $user->id, 'granted_at' => now(),
        ])->save();

        app(AccountScopeResolver::class)->forget($user);
    }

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

    private function account(
        string $number,
        ?Classification $classification,
        ?Entity $entity,
        ?DistributionPlace $place,
    ): StarlinkAccount {
        $account = new StarlinkAccount;
        $account->forceFill([
            'account_number' => $number,
            'classification_id' => $classification?->id,
            'entity_id' => $entity?->id,
            'distribution_place_id' => $place?->id,
        ])->save();

        return $account;
    }

    private function user(string $role): User
    {
        $user = User::factory()->create([
            'email' => $role.'-'.uniqid().'@scope.test',
            'password' => 'CorrectHorse99',
        ]);
        $user->forceFill([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
        ])->save();

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        return $user->fresh();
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
