<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use ReflectionClass;
use Tests\TestCase;

/**
 * The four migrations that carry this feature, and what they do to data that
 * already exists.
 *
 * A migration is the one piece of code that runs once, against rows nobody
 * wrote for it, on a machine where a mistake is not revertible by editing a
 * file. The schema half is easy to check by reading; the **backfill** half is
 * not, and it is where the damage lives — a key computed with the wrong
 * operator, a relationship written twice, a deduplication that keeps the wrong
 * row.
 *
 * Each test here drives the real migration object: `down()` to return the
 * database to its pre-migration shape, legacy rows written the way they would
 * actually exist, then `up()`. Nothing re-implements the migration's logic,
 * because a test that re-implements what it checks agrees with itself.
 *
 * ## What this file cannot check
 *
 * The default suite is SQLite. Two of these behaviours are engine-specific —
 * the string concatenation used to build `scope_key`, and whether a unique
 * index actually rejects a concurrent second writer — and both are covered in
 * `Tests\Feature\Concurrency\MySqlRoutingConcurrencyTest`, which runs on the
 * engine production uses. The concat bug in particular could not have been
 * caught here: `||` means concatenation on SQLite and logical OR on MySQL.
 */
final class RoutingMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private const ASSIGNMENTS = 'app/Modules/Accounts/Database/migrations/2026_08_04_000002_create_entity_distribution_place_assignments.php';

    private const SCOPE_KEYS = 'app/Modules/Accounts/Database/migrations/2026_08_04_000003_enforce_scope_grant_uniqueness.php';

    private Classification $classification;

    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = $this->entityNamed('المدير محمد');
    }

    // -- entity public codes ---------------------------------------------------

    public function test_the_entity_code_backfill_gives_every_entity_a_usable_code(): void
    {
        $second = $this->entityNamed('المدير أحمد');
        $third = $this->entityNamed('المدير سامي');
        // Pre-migration state. New Entities get a code from a model hook, so
        // the rows the backfill exists for are the ones that predate it — and
        // clearing the column is the only way to have any.
        $this->clearEntityCodes();

        $result = app(EntityPublicCodeService::class)->backfill(true);

        $this->assertSame(3, $result['assigned'], 'not every entity was given a code');

        $codes = Entity::query()->pluck('public_code', 'id');

        foreach ([$this->entity->id, $second->id, $third->id] as $id) {
            $this->assertMatchesRegularExpression(
                '/^[A-HJ-NP-Z2-9]{6}$/',
                (string) $codes[$id],
                'a backfilled code is not one the resolver would accept',
            );
        }

        // Distinct, which the unique index also enforces — asserted here too
        // because a backfill that produced a collision would fail on the index
        // with an error naming the column rather than the cause.
        $this->assertCount(3, array_unique($codes->all()));
    }

    public function test_codes_are_stable_across_repeated_deploys(): void
    {
        /*
         * The property that matters operationally.
         *
         * A code is printed on a Telegram prompt and copied off the workspace
         * page. If a redeploy re-issued them, every code anybody had written
         * down would silently start naming a different branch — and the failure
         * would be a request filed at the wrong place, not an error.
         */
        $this->clearEntityCodes();
        app(EntityPublicCodeService::class)->backfill(true);
        $before = Entity::query()->pluck('public_code', 'id')->all();

        // Twice more, as a redeploy would.
        app(EntityPublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->assertSame($before, Entity::query()->pluck('public_code', 'id')->all());
    }

    public function test_a_second_run_assigns_nothing(): void
    {
        $this->clearEntityCodes();
        app(EntityPublicCodeService::class)->backfill(true);

        $again = app(EntityPublicCodeService::class)->backfill(true);

        $this->assertSame(0, $again['assigned'], 'a redeploy re-issued codes');
    }

    // -- the entity/place relationship ------------------------------------------

    public function test_every_existing_place_becomes_exactly_one_relationship(): void
    {
        $migration = $this->migration(self::ASSIGNMENTS);
        $migration->down();

        // Legacy rows: places that exist only as a column pointing at an
        // entity, which is every place that predates this feature.
        $first = $this->legacyPlace($this->entity, 'مدرسة الزهور');
        $second = $this->legacyPlace($this->entity, 'مدرسة النور');

        $migration->up();

        $this->assertSame(2, DB::table('entity_distribution_place_assignments')->count());
        foreach ([$first, $second] as $placeId) {
            $this->assertSame(1, DB::table('entity_distribution_place_assignments')
                ->where('entity_id', $this->entity->id)
                ->where('distribution_place_id', $placeId)
                ->count());
        }
    }

    public function test_the_backfill_run_twice_writes_nothing_twice(): void
    {
        /*
         * The migration's own claim, driven rather than restated.
         *
         * `insertOrIgnore` against the pair index is what makes a replay — or a
         * migration arriving on a database where somebody has already recorded
         * a relationship by hand — safe. Two rows for one pair would let one be
         * active and the other not, with no reader able to say which is true.
         */
        $migration = $this->migration(self::ASSIGNMENTS);
        $migration->down();
        $placeId = $this->legacyPlace($this->entity, 'مدرسة الزهور');
        $migration->up();

        $this->invoke($migration, 'backfill');
        $this->invoke($migration, 'backfill');

        $this->assertSame(1, DB::table('entity_distribution_place_assignments')
            ->where('distribution_place_id', $placeId)
            ->count());
    }

    public function test_a_deactivated_place_does_not_come_back_active(): void
    {
        // The state is copied from the Place, not defaulted. A retired location
        // that migrated as selectable would start being offered again.
        $migration = $this->migration(self::ASSIGNMENTS);
        $migration->down();

        $placeId = $this->legacyPlace($this->entity, 'مدرسة مغلقة');
        DB::table('distribution_places')->where('id', $placeId)->update(['is_active' => false]);

        $migration->up();

        $this->assertFalse((bool) DB::table('entity_distribution_place_assignments')
            ->where('distribution_place_id', $placeId)
            ->value('is_active'));
    }

    public function test_rolling_the_relationship_back_loses_every_share(): void
    {
        /*
         * The documented rollback limitation, asserted so nobody discovers it
         * during an incident.
         *
         * `down()` drops the table, and the table is the *only* record of a
         * Place serving a second Entity — `distribution_places.entity_id` holds
         * one Entity and cannot hold two. Rolling back is therefore safe for
         * data that came from the backfill and lossy for anything an
         * administrator recorded afterwards.
         *
         * Rolling forward again restores the backfilled relationships and not
         * the shared ones. If a rollback is ever needed after shares exist,
         * they have to be exported first and re-linked by hand.
         */
        $migration = $this->migration(self::ASSIGNMENTS);
        $other = $this->entityNamed('المدير أحمد');
        $place = $this->placeNamed($this->entity, 'مستودع مشترك');

        EntityDistributionPlaceAssignment::query()->firstOrCreate(
            ['entity_id' => $other->id, 'distribution_place_id' => $place->id],
            ['is_active' => true],
        );

        $migration->down();
        $migration->up();

        // The originating relationship is back, from the column.
        $this->assertSame(1, DB::table('entity_distribution_place_assignments')
            ->where('entity_id', $this->entity->id)
            ->where('distribution_place_id', $place->id)
            ->count());

        // The share is not, and cannot be: nothing recorded it but the table.
        $this->assertSame(0, DB::table('entity_distribution_place_assignments')
            ->where('entity_id', $other->id)
            ->where('distribution_place_id', $place->id)
            ->count());
    }

    // -- scope keys and duplicates ------------------------------------------------

    public function test_the_scope_key_backfill_produces_the_documented_prefixes(): void
    {
        /*
         * `c:`, `e:`, `p:` and the id — not `1`, which is what `'e:' || id`
         * evaluates to on MySQL, where `||` is logical OR rather than
         * concatenation. That version of this migration would have given every
         * grant the same key and deduplicated all but the oldest, revoking most
         * of the platform's authorisations and recording it as cleanup.
         *
         * SQLite cannot catch that — `||` concatenates here — so the engine
         * check lives in the MySQL suite. What this asserts is the shape the
         * rest of the system reads.
         */
        $place = $this->placeNamed($this->entity, 'مدرسة الزهور');
        $migration = $this->migration(self::SCOPE_KEYS);
        $migration->down();

        $user = $this->userRow();
        $this->legacyGrant($user, ['classification_id' => $this->classification->id]);
        $this->legacyGrant($user, ['entity_id' => $this->entity->id]);
        $this->legacyGrant($user, ['distribution_place_id' => $place->id]);

        $migration->up();

        $keys = DB::table('user_scope_grants')->where('user_id', $user)->pluck('scope_key')->sort()->values()->all();

        $this->assertSame([
            'c:'.$this->classification->id,
            'e:'.$this->entity->id,
            'p:'.$place->id,
        ], $keys);
    }

    public function test_duplicates_are_removed_oldest_wins(): void
    {
        $migration = $this->migration(self::SCOPE_KEYS);
        $migration->down();

        $user = $this->userRow();
        $keep = $this->legacyGrant($user, ['entity_id' => $this->entity->id], '2020-01-01 00:00:00');
        $this->legacyGrant($user, ['entity_id' => $this->entity->id], '2024-06-01 00:00:00');
        $this->legacyGrant($user, ['entity_id' => $this->entity->id], '2025-06-01 00:00:00');

        $migration->up();

        $rows = DB::table('user_scope_grants')->where('user_id', $user)->get();

        $this->assertCount(1, $rows);
        // The original row, not a survivor chosen at random: anything
        // referencing the grant still resolves, and the history reads as one
        // act rather than a deletion and a re-grant.
        $this->assertSame($keep, (int) $rows[0]->id);
        $this->assertStringStartsWith('2020-01-01', (string) $rows[0]->granted_at);
    }

    public function test_every_removal_is_written_to_the_audit_trail(): void
    {
        // A migration that silently deletes rows from an authorisation table is
        // not something anybody should have to reconstruct from a diff.
        $migration = $this->migration(self::SCOPE_KEYS);
        $migration->down();

        $user = $this->userRow();
        $this->legacyGrant($user, ['entity_id' => $this->entity->id]);
        $this->legacyGrant($user, ['entity_id' => $this->entity->id]);

        $migration->up();

        $event = DB::table('audit_events')
            ->where('action', 'scope_grant.duplicate_removed')
            ->latest('id')
            ->first();

        $this->assertNotNull($event, 'a grant was deleted with no record of it');

        $metadata = json_decode((string) $event->metadata, true);
        $this->assertSame('duplicate_scope_grant_cleanup', $metadata['reason']);
        $this->assertSame('e:'.$this->entity->id, $metadata['scope_key']);
        $this->assertCount(1, $metadata['removed_grant_ids']);
    }

    public function test_distinct_grants_for_one_user_all_survive(): void
    {
        /*
         * The control, and the assertion that would have caught the MySQL
         * concat bug in spirit.
         *
         * Three grants on three different targets are not duplicates. A key
         * built wrongly would make them look identical, and this is the test
         * that says so — the dedup ones above would still pass, because
         * collapsing everything to one row is exactly what they ask for.
         */
        $place = $this->placeNamed($this->entity, 'مدرسة الزهور');
        $other = $this->entityNamed('المدير أحمد');
        $migration = $this->migration(self::SCOPE_KEYS);
        $migration->down();

        $user = $this->userRow();
        $this->legacyGrant($user, ['entity_id' => $this->entity->id]);
        $this->legacyGrant($user, ['entity_id' => $other->id]);
        $this->legacyGrant($user, ['distribution_place_id' => $place->id]);

        $migration->up();

        $this->assertSame(3, DB::table('user_scope_grants')->where('user_id', $user)->count());
    }

    public function test_a_grant_naming_nothing_stops_the_migration(): void
    {
        // A row with none of the three set grants nothing and cannot be given a
        // key. Failing loudly beats a NOT NULL error naming the column rather
        // than the cause — and beats deleting it unasked.
        $migration = $this->migration(self::SCOPE_KEYS);
        $migration->down();

        $user = $this->userRow();
        DB::table('user_scope_grants')->insert([
            'user_id' => $user,
            'granted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->expectExceptionMessageMatches('/name no classification, entity or distribution place/');

        $migration->up();
    }

    public function test_the_scope_key_migration_rolls_back_and_forward_again(): void
    {
        // Reversible in both directions, unlike the relationship table: the
        // column it adds is derived from data that is still there, so a
        // rollback loses nothing a re-run cannot rebuild.
        $migration = $this->migration(self::SCOPE_KEYS);
        $user = $this->userRow();

        $migration->down();
        $this->legacyGrant($user, ['entity_id' => $this->entity->id]);
        $migration->up();

        $migration->down();
        $migration->up();

        $this->assertSame(
            'e:'.$this->entity->id,
            DB::table('user_scope_grants')->where('user_id', $user)->value('scope_key'),
        );
    }

    // -- helpers -------------------------------------------------------------------

    private function migration(string $path): Migration
    {
        /** @var Migration $migration */
        $migration = require base_path($path);

        return $migration;
    }

    private function invoke(object $target, string $method): void
    {
        $reflection = new ReflectionClass($target);
        $reflection->getMethod($method)->invoke($target);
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

    /**
     * A Place written straight to the table, the way one existed before the
     * relationship table did.
     *
     * The model has a `saved` hook that records the relationship, which is
     * correct in the application and fatal here — these tests run with the
     * table dropped, and the hook would fail on a table that does not exist
     * yet. It would also defeat the point: the backfill exists for rows nobody
     * wrote through the model.
     */
    private function legacyPlace(Entity $entity, string $name): int
    {
        return (int) DB::table('distribution_places')->insertGetId([
            'entity_id' => $entity->id,
            'name' => $name,
            'name_normalized' => $name,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Pre-migration Entities: the column exists and is empty. */
    private function clearEntityCodes(): void
    {
        DB::table('entities')->update(['public_code' => null]);
    }

    private function userRow(): int
    {
        return (int) User::factory()->create(['role' => User::ROLE_SENDER])->id;
    }

    /**
     * A grant written the way one existed before `scope_key`: straight to the
     * table, with two of the three targets null.
     *
     * @param  array<string,int>  $target
     */
    private function legacyGrant(int $userId, array $target, ?string $grantedAt = null): int
    {
        return (int) DB::table('user_scope_grants')->insertGetId($target + [
            'user_id' => $userId,
            'granted_at' => $grantedAt ?? now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
