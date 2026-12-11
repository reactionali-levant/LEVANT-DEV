<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every operator assignment survives, and keeps meaning the same thing.
 *
 * `intake_operator_party` predates `classification_id`: the column was added
 * nullable, backfilled from the party, and the (operator, classification)
 * unique index went on afterwards. A row whose party could not be resolved at
 * that moment still carries a NULL classification today.
 *
 * Such a row is INERT — every query in the platform joins on the classification
 * — so it authorises nothing. What it does is look like an assignment on an
 * admin screen while granting nothing in the bot, which is the shape of a
 * report nobody can act on: "the operator is assigned but requests do not reach
 * them".
 *
 * The repair resolves what can be proven from the party it names, and leaves
 * the rest alone rather than deleting them. It is the last legacy step; the
 * carry of `intake_parties.operator_id` itself already ran in 2026_07_29_000006
 * and is not repeated here.
 */
final class OperatorAssignmentBackfillMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require base_path(
            'app/Modules/StarlinkIntake/Database/migrations/'
            .'2026_09_08_000003_resolve_unlinked_operator_classification_assignments.php'
        );
    }

    private function operator(string $chatId): IntakeOperator
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => $chatId])->save();

        return IntakeOperator::create([
            'user_id' => $user->id, 'telegram_id' => $chatId, 'is_active' => true,
        ]);
    }

    private function party(string $name, ?Classification $classification): int
    {
        return (int) DB::table('intake_parties')->insertGetId([
            'name' => $name,
            'classification_id' => $classification?->id,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_a_row_whose_party_names_a_classification_is_resolved(): void
    {
        $classification = Classification::create(['name' => 'ألفا']);
        $operator = $this->operator('440100');
        $partyId = $this->party('جهة قديمة', $classification);

        DB::table('intake_operator_party')->insert([
            'intake_operator_id' => $operator->id,
            'intake_party_id' => $partyId,
            'classification_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Before: the row exists and authorises nothing.
        $this->assertSame([], app(OperatorHierarchyScopeResolver::class)
            ->classificationIdsFor($operator->user));

        $this->migration()->up();

        $this->assertSame([$classification->id], app(OperatorHierarchyScopeResolver::class)
            ->classificationIdsFor($operator->user->refresh()));
    }

    public function test_running_it_twice_changes_nothing_further(): void
    {
        $classification = Classification::create(['name' => 'ألفا']);
        $operator = $this->operator('440200');
        $partyId = $this->party('جهة قديمة', $classification);

        DB::table('intake_operator_party')->insert([
            'intake_operator_id' => $operator->id,
            'intake_party_id' => $partyId,
            'classification_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->migration()->up();
        $after = DB::table('intake_operator_party')->orderBy('id')->get()->toArray();

        $this->migration()->up();

        $this->assertEquals($after, DB::table('intake_operator_party')->orderBy('id')->get()->toArray());
    }

    public function test_an_existing_assignment_is_never_disturbed(): void
    {
        $alpha = Classification::create(['name' => 'ألفا']);
        $beta = Classification::create(['name' => 'بيتا']);
        $operator = $this->operator('440300');
        $operator->assignedClassifications()->attach([$alpha->id, $beta->id]);

        $before = DB::table('intake_operator_party')->orderBy('id')->get()->toArray();

        $this->migration()->up();

        $this->assertEquals($before, DB::table('intake_operator_party')->orderBy('id')->get()->toArray());
    }

    public function test_a_row_that_would_duplicate_an_existing_assignment_is_dropped_not_duplicated(): void
    {
        $classification = Classification::create(['name' => 'ألفا']);
        $operator = $this->operator('440400');
        $partyId = $this->party('جهة قديمة', $classification);

        // The operator already holds the classification explicitly, AND carries
        // an unresolved legacy row pointing at the same branch. Resolving the
        // second one naively would violate the unique index and abort the
        // migration mid-deploy.
        $operator->assignedClassifications()->attach($classification->id);
        DB::table('intake_operator_party')->insert([
            'intake_operator_id' => $operator->id,
            'intake_party_id' => $partyId,
            'classification_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->migration()->up();

        $this->assertSame(1, DB::table('intake_operator_party')
            ->where('intake_operator_id', $operator->id)->count());
        $this->assertSame([$classification->id], app(OperatorHierarchyScopeResolver::class)
            ->classificationIdsFor($operator->user));
    }

    public function test_a_row_whose_party_resolves_to_nothing_is_left_alone(): void
    {
        $operator = $this->operator('440500');
        $partyId = $this->party('جهة بلا تصنيف', null);

        DB::table('intake_operator_party')->insert([
            'intake_operator_id' => $operator->id,
            'intake_party_id' => $partyId,
            'classification_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->migration()->up();

        // Nothing can be proven about it, and deleting an assignment row to
        // tidy a migration is not a thing this platform does.
        $this->assertSame(1, DB::table('intake_operator_party')
            ->where('intake_operator_id', $operator->id)
            ->whereNull('classification_id')->count());
    }

    public function test_a_row_with_no_party_at_all_is_left_alone(): void
    {
        $operator = $this->operator('440600');

        DB::table('intake_operator_party')->insert([
            'intake_operator_id' => $operator->id,
            'intake_party_id' => null,
            'classification_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->migration()->up();

        $this->assertSame(1, DB::table('intake_operator_party')
            ->where('intake_operator_id', $operator->id)
            ->whereNull('classification_id')->count());
    }
}
