<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Repairing the supervisors who were provisioned before the compatibility row
 * was mandatory.
 *
 * They hold the role, a valid assignment and a queue they can read, and every
 * decision is refused. Provisioning no longer produces this; these accounts
 * already exist, and until this command they could only be fixed by editing the
 * database by hand.
 */
final class RepairSupervisorRecordsCommandTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    protected function setUp(): void
    {
        parent::setUp();
        $this->classification = Classification::create(['name' => 'تصنيف أ']);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->stranded();

        $this->artisan('intake:repair-supervisor-records')->assertSuccessful();

        $this->assertSame(0, IntakePartySupervisor::count());
    }

    public function test_apply_gives_the_supervisor_a_record_they_can_decide_with(): void
    {
        $user = $this->stranded();

        $this->artisan('intake:repair-supervisor-records --apply')->assertSuccessful();

        $record = IntakePartySupervisor::firstOrFail();
        $this->assertSame($user->id, (int) $record->user_id);
        $this->assertSame($this->classification->id, (int) $record->classification_id);
        $this->assertTrue((bool) $record->is_active);
        $this->assertSame('pending:'.$user->id, $record->telegram_id);
        $this->assertSame(
            1,
            DB::table('audit_events')->where('action', 'supervisor.record.repaired')->count(),
        );
    }

    public function test_it_is_idempotent(): void
    {
        $this->stranded();

        $this->artisan('intake:repair-supervisor-records --apply')->assertSuccessful();
        $this->artisan('intake:repair-supervisor-records --apply')->assertSuccessful();

        $this->assertSame(1, IntakePartySupervisor::count());
        // And the second run has nothing left to report.
        $this->artisan('intake:repair-supervisor-records')
            ->expectsOutputToContain('Every active supervisor holds a record')
            ->assertSuccessful();
    }

    public function test_a_users_own_chat_id_is_used_when_they_have_one(): void
    {
        $user = $this->stranded();
        $user->forceFill(['telegram_chat_id' => '881122'])->save();

        $this->artisan('intake:repair-supervisor-records --apply')->assertSuccessful();

        $this->assertSame('881122', IntakePartySupervisor::firstOrFail()->telegram_id);
    }

    public function test_it_never_adopts_an_unlinked_record(): void
    {
        // The record may carry approvals granted by somebody else entirely, and
        // nothing stored says whether this is the same person. Matching them is
        // `linkExistingUser`, a deliberate act by an administrator who knows.
        $user = $this->stranded();
        $orphan = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'من عهد تلغرام', 'telegram_id' => '770077', 'is_active' => true,
        ]);

        $this->artisan('intake:repair-supervisor-records --apply')->assertSuccessful();

        $this->assertNull($orphan->fresh()->user_id);
        $this->assertSame(2, IntakePartySupervisor::count());
        $this->assertNotSame($orphan->id, IntakePartySupervisor::where('user_id', $user->id)->firstOrFail()->id);
    }

    public function test_a_supervisor_whose_chat_already_names_a_record_is_reported_not_forced(): void
    {
        $user = $this->stranded();
        $user->forceFill(['telegram_chat_id' => '660066'])->save();
        IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'نفس الدردشة', 'telegram_id' => '660066', 'is_active' => true,
        ]);

        $this->artisan('intake:repair-supervisor-records --apply')->assertFailed();

        $this->assertSame(1, IntakePartySupervisor::count());
    }

    /** @return array<string,array{callable,string}> */
    public static function unrepairable(): array
    {
        return [
            'no assignment' => [
                fn (User $u) => UserScopeGrant::query()->where('user_id', $u->id)->delete(),
                'assignment_missing',
            ],
            'two assignments' => [
                fn (User $u) => (new UserScopeGrant)->forceFill([
                    'user_id' => $u->id,
                    'classification_id' => Classification::create(['name' => 'تصنيف ب'])->id,
                    'granted_at' => now(),
                ])->save(),
                'assignment_duplicate',
            ],
        ];
    }

    /**
     * @param  callable(User):mixed  $break
     */
    #[DataProvider('unrepairable')]
    public function test_a_broken_assignment_is_named_rather_than_papered_over(callable $break, string $reason): void
    {
        $break($this->stranded());

        $this->artisan('intake:repair-supervisor-records --apply --json')
            ->expectsOutputToContain($reason)
            ->assertFailed();

        $this->assertSame(0, IntakePartySupervisor::count());
    }

    public function test_a_disabled_supervisor_is_left_alone(): void
    {
        $this->stranded()->forceFill(['disabled_at' => now()])->save();

        $this->artisan('intake:repair-supervisor-records --apply')->assertSuccessful();

        // Reactivating the account is a decision, and it is not this command's.
        $this->assertSame(0, IntakePartySupervisor::count());
    }

    /** A supervisor with the role and the assignment, and no record. */
    private function stranded(): User
    {
        $user = User::factory()->create(['email' => 'sup@example.test']);
        $user->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }
}
