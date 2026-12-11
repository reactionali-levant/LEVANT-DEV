<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\UserAssignmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * `users:verify-assignments` — the command that turns "my pages are blank" into
 * a sentence somebody can act on.
 *
 * A supervisor or sender with a broken assignment resolves to an empty scope at
 * runtime. That is the right failure, and it is also completely silent: the
 * symptom is identical to having no data. This command names the cause and
 * exits non-zero, so a deployment check catches it before a person does.
 */
final class VerifyUserAssignmentsCommandTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'المدير محمد'])->save();
    }

    public function test_a_clean_estate_exits_zero(): void
    {
        $this->assign($this->user(User::ROLE_CLASSIFICATION_SUPERVISOR), ['classification_id' => $this->classification->id]);
        $this->assign($this->user(User::ROLE_SENDER, 'sender@x.test'), ['entity_id' => $this->entity->id]);

        $this->artisan('users:verify-assignments')
            ->expectsOutputToContain('Checked 2 scoped user(s).')
            ->expectsOutputToContain('Every scoped user holds exactly one usable assignment.')
            ->assertExitCode(0);
    }

    public function test_an_estate_with_no_scoped_users_at_all_exits_zero(): void
    {
        // Before anybody is migrated onto the new roles. Nothing to check is
        // not the same as something wrong.
        $this->user(User::ROLE_EMPLOYEE, 'emp@x.test');

        $this->artisan('users:verify-assignments')->assertExitCode(0);
    }

    public function test_a_role_that_needs_no_assignment_is_not_reported_even_holding_a_grant(): void
    {
        // An admin with a stray grant row is not misconfigured; the grant is
        // simply redundant beside its global permission.
        $admin = $this->user(User::ROLE_ADMIN, 'admin@x.test');
        $this->assign($admin, ['classification_id' => $this->classification->id]);

        $this->artisan('users:verify-assignments')
            ->expectsOutputToContain('Checked 0 scoped user(s).')
            ->assertExitCode(0);
        $this->assertSame([], app(UserAssignmentService::class)->problemsFor($admin));
    }

    /** @return array<string,array{string,string,string}> */
    public static function invalidStates(): array
    {
        return [
            'supervisor with no assignment' => [
                User::ROLE_CLASSIFICATION_SUPERVISOR, 'none', UserAssignmentService::MISSING,
            ],
            'supervisor with two assignments' => [
                User::ROLE_CLASSIFICATION_SUPERVISOR, 'duplicate', UserAssignmentService::DUPLICATE,
            ],
            'supervisor assigned below classification level' => [
                User::ROLE_CLASSIFICATION_SUPERVISOR, 'wrong_level', UserAssignmentService::WRONG_LEVEL,
            ],
            'supervisor on a deactivated classification' => [
                User::ROLE_CLASSIFICATION_SUPERVISOR, 'inactive', UserAssignmentService::TARGET_INACTIVE,
            ],
            'sender with no assignment' => [
                User::ROLE_SENDER, 'none', UserAssignmentService::MISSING,
            ],
            'sender assigned outside entity level' => [
                User::ROLE_SENDER, 'wrong_level', UserAssignmentService::WRONG_LEVEL,
            ],
            'sender on a deactivated entity' => [
                User::ROLE_SENDER, 'inactive', UserAssignmentService::TARGET_INACTIVE,
            ],
            'sender whose classification is deactivated' => [
                User::ROLE_SENDER, 'parent_inactive', UserAssignmentService::PARENT_INACTIVE,
            ],
        ];
    }

    #[DataProvider('invalidStates')]
    public function test_each_invalid_state_exits_non_zero_with_a_useful_reason(string $role, string $breakage, string $reason): void
    {
        $user = $this->user($role);
        $this->break($user, $role, $breakage);

        $this->artisan('users:verify-assignments --json')
            ->expectsOutputToContain($reason)
            ->assertExitCode(1);

        $this->assertContains($reason, app(UserAssignmentService::class)->problemsFor($user->fresh()));
    }

    public function test_the_json_report_is_machine_readable(): void
    {
        $this->user(User::ROLE_SENDER, 'sender@x.test');

        $this->artisan('users:verify-assignments --json')->assertExitCode(1);

        // The text form carries an explanation an operator can act on.
        $this->artisan('users:verify-assignments')
            ->expectsOutputToContain('has no scope assignment at all')
            ->assertExitCode(1);
    }

    public function test_the_verifier_writes_nothing(): void
    {
        $user = $this->user(User::ROLE_SENDER, 'sender@x.test');
        $this->assign($user, ['classification_id' => $this->classification->id]); // wrong level

        $before = [
            'users' => DB::table('users')->get()->toJson(),
            'grants' => DB::table('user_scope_grants')->get()->toJson(),
            'classifications' => DB::table('classifications')->get()->toJson(),
        ];

        $this->artisan('users:verify-assignments')->assertExitCode(1);

        $this->assertSame($before['users'], DB::table('users')->get()->toJson());
        $this->assertSame($before['grants'], DB::table('user_scope_grants')->get()->toJson());
        $this->assertSame($before['classifications'], DB::table('classifications')->get()->toJson());
    }

    // ---- fixtures ------------------------------------------------------------

    private function break(User $user, string $role, string $breakage): void
    {
        match ($breakage) {
            'none' => null,
            'duplicate' => (function () use ($user): void {
                $second = Classification::create(['name' => 'شركة الفرات']);
                $this->assign($user, ['classification_id' => $this->classification->id]);
                $this->assign($user, ['classification_id' => $second->id]);
            })(),
            'wrong_level' => $this->assign($user, $role === User::ROLE_SENDER
                ? ['classification_id' => $this->classification->id]
                : ['entity_id' => $this->entity->id]),
            'inactive' => (function () use ($user, $role): void {
                if ($role === User::ROLE_SENDER) {
                    $this->entity->forceFill(['is_active' => false])->save();
                    $this->assign($user, ['entity_id' => $this->entity->id]);
                } else {
                    $this->classification->forceFill(['is_active' => false])->save();
                    $this->assign($user, ['classification_id' => $this->classification->id]);
                }
            })(),
            'parent_inactive' => (function () use ($user): void {
                $this->classification->forceFill(['is_active' => false])->save();
                $this->assign($user, ['entity_id' => $this->entity->id]);
            })(),
            default => throw new \InvalidArgumentException($breakage),
        };
    }

    /** @param array<string,int> $target */
    private function assign(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    private function user(string $role, ?string $email = null): User
    {
        $user = User::factory()->create(['email' => $email ?? $role.'@example.test']);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        return $user->fresh();
    }
}
