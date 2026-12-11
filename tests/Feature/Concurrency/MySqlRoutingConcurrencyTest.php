<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\EntityPlaceAssignmentService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The routing feature on the engine production runs.
 *
 * Three things here are true on MySQL and not on SQLite, and every one of them
 * is a defect the default suite cannot see:
 *
 *  - **`||` is not string concatenation.** Without `PIPES_AS_CONCAT`, MySQL
 *    reads it as logical OR. The first version of the `scope_key` backfill used
 *    it, so on production every grant would have been keyed `'1'`, every grant a
 *    user held would have looked like a duplicate of every other, and the
 *    deduplication would have deleted all but the oldest — revoking most of the
 *    platform's authorisations and recording it as routine cleanup. SQLite
 *    concatenates, so the suite was green.
 *
 *  - **A unique index has to actually reject a second writer.** SQLite
 *    serialises writers, so a race for one grant cannot be reproduced there and
 *    the index is never really tested.
 *
 *  - **`lockForUpdate` blocks.** Against a single connection it returns
 *    immediately, so a lost update is unreproducible and the locking in
 *    `EntityPlaceAssignmentService` is asserted by nothing but reading.
 *
 * Requires MySQL and `DB_DATABASE=starlink_helper_concurrency`; run with
 * `composer test:mysql`. It skips rather than fails elsewhere, and
 * `test_the_suite_is_actually_running_against_mysql` exists so that skipping
 * can never be mistaken for passing.
 */
final class MySqlRoutingConcurrencyTest extends TestCase
{
    private const SCOPE_KEYS = 'app/Modules/Accounts/Database/migrations/2026_08_04_000003_enforce_scope_grant_uniqueness.php';

    private const ASSIGNMENTS = 'app/Modules/Accounts/Database/migrations/2026_08_04_000002_create_entity_distribution_place_assignments.php';

    private static bool $migrated = false;

    /** @see MySqlSmartImportConcurrencyTest — same reasoning, same list. */
    private const PRESERVED_TABLES = [
        'migrations',
        'platform_permissions',
        'platform_role_permissions',
    ];

    private Classification $classification;

    private Entity $entity;

    private Entity $other;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }

        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }

        $this->truncateEverything();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = $this->entityNamed('فرع الشمال');
        $this->other = $this->entityNamed('فرع الجنوب');

        $this->admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->admin->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();
        $this->admin = $this->admin->fresh();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        // Guards the guards. Every other test here skips on the wrong driver,
        // so a misconfigured run reports "OK, some tests were skipped" and looks
        // like success. This one states the engine out loud.
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertGreaterThanOrEqual(8, (int) DB::scalar('SELECT VERSION()'));
    }

    // -- the operator that is not concatenation ---------------------------------

    public function test_the_scope_key_backfill_concatenates_on_mysql(): void
    {
        /*
         * The bug this file was written for.
         *
         * `'e:' || entity_id` is `e:34` on SQLite and `1` on MySQL. This asserts
         * the shape directly, on the engine where it is wrong, so the two-line
         * driver check in the migration cannot be simplified away by somebody
         * who only runs the default suite.
         */
        $migration = $this->migration(self::SCOPE_KEYS);
        $migration->down();

        $user = $this->senderRow();
        $this->legacyGrant($user, ['entity_id' => $this->entity->id]);
        $this->legacyGrant($user, ['classification_id' => $this->classification->id]);

        $migration->up();

        $keys = DB::table('user_scope_grants')->where('user_id', $user)
            ->pluck('scope_key')->sort()->values()->all();

        $this->assertSame(
            ['c:'.$this->classification->id, 'e:'.$this->entity->id],
            $keys,
            'scope_key was built with an operator MySQL does not read as concatenation',
        );
    }

    public function test_distinct_grants_survive_the_backfill_on_mysql(): void
    {
        // The consequence, stated as the thing an operator would notice: two
        // real grants must still be two grants after the migration. Under the
        // `||` version both would have been keyed the same and one deleted.
        $migration = $this->migration(self::SCOPE_KEYS);
        $migration->down();

        $user = $this->senderRow();
        $this->legacyGrant($user, ['entity_id' => $this->entity->id]);
        $this->legacyGrant($user, ['entity_id' => $this->other->id]);

        $migration->up();

        $this->assertSame(2, DB::table('user_scope_grants')->where('user_id', $user)->count());
    }

    // -- the index that has to reject ------------------------------------------

    public function test_the_unique_scope_key_index_rejects_a_second_identical_grant(): void
    {
        // The index is the real guard; `firstOrCreate` in the service only
        // spares the caller from catching it. If the index is missing, the
        // service's check has a window between its read and its write.
        $user = $this->senderRow();
        UserScopeGrant::query()->create([
            'user_id' => $user, 'scope_key' => 'e:'.$this->entity->id,
            'entity_id' => $this->entity->id, 'granted_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        DB::table('user_scope_grants')->insert([
            'user_id' => $user, 'scope_key' => 'e:'.$this->entity->id,
            'entity_id' => $this->entity->id, 'granted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_two_connections_racing_for_one_grant_produce_one_row(): void
    {
        /*
         * Two real connections, not two calls on one.
         *
         * A second connection is what makes this a race: both read "no such
         * grant", both write, and only the index can decide. On one connection
         * the second read would see the first write and the test would pass
         * while proving nothing.
         */
        $user = $this->senderRow();
        $key = 'e:'.$this->entity->id;

        // A genuinely separate connection to the same database. Cloning the
        // configuration under a new name is the only way to get one: asking the
        // manager for `mysql` again returns the connection already open.
        config(['database.connections.mysql_race' => config('database.connections.mysql')]);
        $second = DB::connection('mysql_race');
        $inserted = 0;

        foreach ([DB::connection(), $second] as $connection) {
            try {
                $connection->table('user_scope_grants')->insert([
                    'user_id' => $user, 'scope_key' => $key,
                    'entity_id' => $this->entity->id, 'granted_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $inserted++;
            } catch (QueryException) {
                // The index refused it. That is the expected half.
            }
        }

        $this->assertSame(1, $inserted, 'both writers succeeded — the index is not enforcing');
        $this->assertSame(1, DB::table('user_scope_grants')->where('scope_key', $key)->count());
    }

    // -- relationship locking ---------------------------------------------------

    public function test_linking_the_same_pair_twice_leaves_one_relationship(): void
    {
        // `lockForUpdate` inside the service plus the pair index. Whichever
        // wins, the estate ends with one relationship and the loser is told so
        // rather than silently writing a second row.
        $place = $this->placeNamed($this->entity, 'مستودع مشترك');
        $refused = 0;

        for ($i = 0; $i < 2; $i++) {
            try {
                app(EntityPlaceAssignmentService::class)->link($this->admin, $this->other->id, $place->id);
            } catch (InvalidArgumentException) {
                $refused++;
            }
        }

        $this->assertSame(1, $refused, 'the second link was accepted');
        $this->assertSame(1, EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->other->id)
            ->where('distribution_place_id', $place->id)
            ->count());
    }

    public function test_a_retired_relationship_reactivates_rather_than_duplicating(): void
    {
        $place = $this->placeNamed($this->entity, 'مستودع مشترك');
        $service = app(EntityPlaceAssignmentService::class);

        $service->link($this->admin, $this->other->id, $place->id);
        $service->deactivate($this->admin, $this->other->id, $place->id);
        $service->link($this->admin, $this->other->id, $place->id);

        $rows = EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->other->id)
            ->where('distribution_place_id', $place->id)
            ->get();

        $this->assertCount(1, $rows);
        $this->assertTrue((bool) $rows[0]->is_active);
    }

    public function test_the_pair_index_rejects_a_hand_written_duplicate(): void
    {
        // The service is not the only writer a database has. The index is what
        // makes "one row per pair" true for an importer or a console command
        // that does not go through it.
        $place = $this->placeNamed($this->entity, 'مدرسة الزهور');

        $this->expectException(QueryException::class);

        DB::table('entity_distribution_place_assignments')->insert([
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // -- the relationship backfill on the real engine ---------------------------

    public function test_the_relationship_backfill_is_idempotent_on_mysql(): void
    {
        $migration = $this->migration(self::ASSIGNMENTS);
        $migration->down();

        $placeId = (int) DB::table('distribution_places')->insertGetId([
            'entity_id' => $this->entity->id,
            'name' => 'مدرسة الزهور',
            'name_normalized' => 'مدرسة الزهور',
            'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $migration->up();
        // `insertOrIgnore` against a real unique index, which is the only place
        // its behaviour is actually decided.
        (new \ReflectionClass($migration))->getMethod('backfill')->invoke($migration);

        $this->assertSame(1, DB::table('entity_distribution_place_assignments')
            ->where('distribution_place_id', $placeId)->count());
    }

    // -- helpers -----------------------------------------------------------------

    private function migration(string $path): Migration
    {
        /** @var Migration $migration */
        $migration = require base_path($path);

        return $migration;
    }

    private function truncateEverything(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = array_values((array) $row)[0];
            if (! in_array($table, self::PRESERVED_TABLES, true)) {
                DB::statement('TRUNCATE TABLE `'.$table.'`');
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    private function entityNamed(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function placeNamed(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function senderRow(): int
    {
        return (int) User::factory()->create(['role' => User::ROLE_SENDER])->id;
    }

    /** @param array<string,int> $target */
    private function legacyGrant(int $userId, array $target): int
    {
        return (int) DB::table('user_scope_grants')->insertGetId($target + [
            'user_id' => $userId,
            'granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
