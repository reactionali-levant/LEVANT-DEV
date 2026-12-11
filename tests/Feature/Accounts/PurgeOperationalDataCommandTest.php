<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * `accounts:purge-operational-data` — emptying the estate before a real import.
 *
 * The command deletes on a production box with no staging behind it, so what
 * these check is mostly what it refuses to do: not classifications, not a
 * sender who is a person, and not an account some activation job still names.
 */
final class PurgeOperationalDataCommandTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف أ']);

        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'جهة أ١',
        ])->save();

        $this->place = new DistributionPlace;
        $this->place->forceFill([
            'entity_id' => $this->entity->id, 'name' => 'جهة فرعية',
        ])->save();

        $this->account('ACC-1');
        $this->account('ACC-2');
    }

    public function test_a_dry_run_counts_everything_and_writes_nothing(): void
    {
        [$code, $output] = $this->purge('accounts:purge-operational-data --json');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('"applied": false', $output);
        $this->assertStringContainsString('"accounts": 2', $output);
        $this->assertSame(2, StarlinkAccount::count());
        $this->assertSame(1, Entity::count());
        $this->assertSame(1, DistributionPlace::count());
    }

    public function test_force_empties_accounts_places_and_entities(): void
    {
        [$code] = $this->purge('accounts:purge-operational-data --force --no-interaction');

        $this->assertSame(0, $code);
        $this->assertSame(0, StarlinkAccount::count());
        $this->assertSame(0, DistributionPlace::count());
        $this->assertSame(0, Entity::count());
    }

    public function test_classifications_survive(): void
    {
        // Not asked for, and every supervisor's approval authority is scoped to
        // one. Taking them would take the supervisors' assignments with them.
        $this->purge('accounts:purge-operational-data --force --no-interaction');

        $this->assertSame(1, Classification::count());
    }

    public function test_an_unlinked_sender_goes_and_a_linked_one_is_detached_instead(): void
    {
        $unlinked = IntakeSender::create([
            'classification_id' => $this->classification->id,
            'label' => 'قائمة قديمة', 'telegram_id' => '4001', 'is_active' => true,
        ]);
        $unlinked->forceFill(['entity_id' => $this->entity->id])->save();

        $user = User::factory()->create(['email' => 'sender@example.test']);
        $user->forceFill(['role' => User::ROLE_SENDER])->save();
        $linked = IntakeSender::create([
            'classification_id' => $this->classification->id,
            'label' => 'شخص', 'telegram_id' => '4002', 'is_active' => true,
        ]);
        $linked->forceFill(['user_id' => $user->id, 'entity_id' => $this->entity->id])->save();

        $this->purge('accounts:purge-operational-data --force --no-interaction');

        // The allow-list line is gone.
        $this->assertNull(IntakeSender::find($unlinked->id));

        // The person is not. Their row keeps the id the identity link hangs
        // off; it is simply detached and off the rota.
        $surviving = IntakeSender::find($linked->id);
        $this->assertNotNull($surviving, 'a sender linked to a platform user was deleted');
        $this->assertNull($surviving->entity_id);
        $this->assertFalse((bool) $surviving->is_active);
        $this->assertSame($user->id, (int) $surviving->user_id);
    }

    public function test_an_account_named_by_an_activation_job_stops_the_whole_run(): void
    {
        // RESTRICT, and rightly: the job is a record of work that happened to
        // that account. Deleting what it points at is not clearing test data.
        $account = StarlinkAccount::firstOrFail();
        $submission = IntakeSubmission::create([
            'reference' => 'PURGE0001',
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'sender_telegram_id' => '5000001',
            'sender_label' => 'مرسل',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'classification_id' => $this->classification->id,
        ]);

        IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id,
            'classification_id' => $this->classification->id,
            'classification_name_snapshot' => 'تصنيف أ', 'device_type' => 'standard',
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'عميل',
            'entity' => 'جهة أ١', 'distribution_place' => 'جهة فرعية',
            'status' => 'waiting_for_account',
        ]);

        [$code, $output] = $this->purge('accounts:purge-operational-data --force --no-interaction');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('activation job', $output);
        // And nothing at all was taken, not even the tables that had no blocker.
        $this->assertSame(2, StarlinkAccount::count());
        $this->assertSame(1, Entity::count());
        $this->assertSame(1, DistributionPlace::count());
    }

    public function test_it_warns_that_scope_grants_will_cascade_away(): void
    {
        // Not deleted by this command — deleted by the database. A user who
        // silently loses their scope sees an empty screen and no reason.
        $user = User::factory()->create(['email' => 'scoped@example.test']);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'entity_id' => $this->entity->id, 'granted_at' => now(),
        ])->save();

        [, $output] = $this->purge('accounts:purge-operational-data');

        $this->assertStringContainsString('scope grant', $output);

        $this->purge('accounts:purge-operational-data --force --no-interaction');
        $this->assertSame(0, UserScopeGrant::where('user_id', $user->id)->count());
    }

    public function test_running_it_twice_is_harmless(): void
    {
        $this->purge('accounts:purge-operational-data --force --no-interaction');
        [$code] = $this->purge('accounts:purge-operational-data --force --no-interaction');

        $this->assertSame(0, $code);
    }

    private function account(string $number): StarlinkAccount
    {
        $account = new StarlinkAccount;
        $account->forceFill([
            'account_number' => $number,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
        ])->save();

        return $account;
    }

    /** @return array{int,string} */
    private function purge(string $command): array
    {
        $code = Artisan::call($command);

        return [$code, Artisan::output()];
    }
}
