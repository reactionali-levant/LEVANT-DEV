<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The schema change on its own: what it adds, what it leaves alone, and what
 * rolling it back does and does not destroy.
 *
 * Runs the real migration file rather than asserting on a fixture, because the
 * property under test is that this migration is safe to run on a live table
 * that already has rows in it.
 */
final class DistributionPlacePublicCodeMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'app/Modules/Accounts/Database/migrations/2026_08_02_000001_add_public_code_to_distribution_places.php';

    public function test_the_column_exists_after_migrating_up(): void
    {
        $this->assertTrue(Schema::hasColumn('distribution_places', 'public_code'));
    }

    public function test_existing_rows_receive_null_rather_than_a_generated_value(): void
    {
        // The migration must not write. This is what makes the rollout
        // reviewable: codes appear only when somebody runs the backfill.
        //
        // Set up the real situation — a row that existed before the column did.
        $this->rollbackMigration();
        $place = $this->place('مدرسة الزهور');
        $other = $this->place('مدرسة النور');

        $this->rerunMigration();

        $this->assertNull($place->fresh()->public_code);
        $this->assertNull($other->fresh()->public_code);
        $this->assertSame(2, DistributionPlace::query()->whereNull('public_code')->count());
    }

    public function test_the_unique_index_is_enforced(): void
    {
        $a = $this->place('أول');
        $b = $this->place('ثاني');
        DB::table('distribution_places')->where('id', $a->id)->update(['public_code' => 'B29RHT']);

        $this->expectException(QueryException::class);
        DB::table('distribution_places')->where('id', $b->id)->update(['public_code' => 'B29RHT']);
    }

    public function test_many_nulls_coexist_under_the_unique_index(): void
    {
        // Without this the migration could not be run at all: on the day it
        // lands, every existing row is null.
        foreach (range(1, 10) as $i) {
            $this->place('مكان '.$i);
        }

        $this->assertSame(10, DistributionPlace::query()->whereNull('public_code')->count());
    }

    public function test_down_then_up_leaves_ids_names_and_relations_untouched(): void
    {
        $place = $this->place('مدرسة الزهور');
        $place->forceFill(['short_name' => 'زهور', 'code' => 'LEGACY-1'])->save();
        $account = StarlinkAccount::createWithNumber(['account_number' => '700']);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
        ])->save();

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $before = DB::table('distribution_places')->where('id', $place->id)
            ->first(['id', 'entity_id', 'name', 'name_normalized', 'short_name', 'code', 'is_active']);

        $this->rollbackMigration();
        $this->assertFalse(Schema::hasColumn('distribution_places', 'public_code'), 'rollback left the column behind');

        // Everything the rollback must NOT have taken with it.
        $this->assertDatabaseHas('distribution_places', ['id' => $place->id, 'name' => 'مدرسة الزهور']);
        $this->assertDatabaseHas('entities', ['id' => $place->entity_id]);
        $this->assertDatabaseHas('starlink_accounts', [
            'id' => $account->id, 'distribution_place_id' => $place->id,
        ]);

        $this->rerunMigration();

        $this->assertTrue(Schema::hasColumn('distribution_places', 'public_code'));
        $after = DB::table('distribution_places')->where('id', $place->id)
            ->first(['id', 'entity_id', 'name', 'name_normalized', 'short_name', 'code', 'is_active']);
        $this->assertEquals($before, $after);
    }

    public function test_rollback_drops_only_the_public_code_column(): void
    {
        $this->place('مدرسة الزهور');

        $this->rollbackMigration();

        foreach (['id', 'entity_id', 'name', 'name_normalized', 'short_name', 'code', 'is_active', 'created_by_user_id'] as $column) {
            $this->assertTrue(Schema::hasColumn('distribution_places', $column), "[{$column}] was dropped");
        }
        $this->assertFalse(Schema::hasColumn('distribution_places', 'public_code'));

        $this->rerunMigration();
    }

    public function test_rollback_discards_the_codes_and_a_rerun_can_reissue_them(): void
    {
        // The honest statement of what a rollback costs: the identifiers are
        // gone, and re-running the backfill issues different ones. Anything
        // printed before the rollback stops resolving.
        $place = $this->place('مدرسة الزهور');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $issued = (string) $place->fresh()->public_code;

        $this->rollbackMigration();
        $this->rerunMigration();

        $this->assertNull($place->fresh()->public_code);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->assertNotNull($place->fresh()->public_code);
        $this->assertNotSame('', $issued);
    }

    public function test_the_commands_fail_clearly_when_run_before_the_migration(): void
    {
        // A deployment script can easily order its preflights wrongly. When it
        // does, these must say what is wrong rather than die on
        // "Unknown column 'public_code'" with a stack trace.
        $this->place('مدرسة الزهور');
        $this->rollbackMigration();

        try {
            $this->artisan('places:verify-public-codes --json')->assertExitCode(1);
            $this->artisan('places:backfill-public-codes --apply')->assertExitCode(1);
            // The report never fails — it reports, it does not judge.
            $this->artisan('places:report-public-codes')->assertExitCode(0);

            $report = app(DistributionPlacePublicCodeService::class)->report();
            $this->assertTrue($report['migration_pending']);
            $this->assertFalse($report['ready']);
        } finally {
            $this->rerunMigration();
        }
    }

    public function test_a_backfill_before_the_migration_writes_nothing(): void
    {
        $place = $this->place('مدرسة الزهور');
        $this->rollbackMigration();

        try {
            $result = app(DistributionPlacePublicCodeService::class)->backfill(true);

            $this->assertTrue($result['blocked']);
            $this->assertFalse($result['applied']);
            $this->assertSame(0, $result['candidates']);
        } finally {
            $this->rerunMigration();
        }

        $this->assertNull($place->fresh()->public_code);
        $this->assertDatabaseMissing('audit_events', ['action' => 'place.public_codes.backfilled']);
    }

    public function test_up_down_up_is_repeatable(): void
    {
        foreach (range(1, 3) as $_) {
            $this->rollbackMigration();
            $this->assertFalse(Schema::hasColumn('distribution_places', 'public_code'));
            $this->rerunMigration();
            $this->assertTrue(Schema::hasColumn('distribution_places', 'public_code'));
        }
    }

    // -- helpers --------------------------------------------------------------

    private function rollbackMigration(): void
    {
        require_once base_path(self::MIGRATION);
        $migration = require base_path(self::MIGRATION);
        $migration->down();
    }

    private function rerunMigration(): void
    {
        $migration = require base_path(self::MIGRATION);
        $migration->up();
    }

    private function place(string $name): DistributionPlace
    {
        $classification = Classification::query()->first()
            ?? Classification::create(['name' => 'شركة الشام']);
        $entity = Entity::query()->first();
        if ($entity === null) {
            $entity = new Entity;
            $entity->forceFill(['classification_id' => $classification->id, 'name' => 'المدير محمد'])->save();
        }

        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }
}
