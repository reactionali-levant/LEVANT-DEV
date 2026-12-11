<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Console\Commands\VerifyDistributionPlacePublicCodesCommand;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\MasterDataService;
use App\Modules\Accounts\ValueObjects\PublicCode;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Generation, assignment, uniqueness, the backfill and the verifier.
 *
 * The API surface and its scoping live in
 * DistributionPlacePublicCodeApiTest; this is the engine underneath.
 */
final class DistributionPlacePublicCodeTest extends TestCase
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

    // -- schema ---------------------------------------------------------------

    public function test_an_existing_row_created_outside_the_service_has_no_code(): void
    {
        // This is what every pre-migration row looks like. The column is
        // nullable precisely so the migration does not have to invent one.
        $place = $this->rawPlace('مدرسة الزهور');

        $this->assertNull($place->public_code);
    }

    public function test_many_rows_may_hold_null_at_once(): void
    {
        // A unique index that rejected a second null would make the rollout
        // impossible: every existing place is null on the day of the migration.
        foreach (range(1, 5) as $i) {
            $this->rawPlace('مكان '.$i);
        }

        $this->assertSame(5, DistributionPlace::query()->whereNull('public_code')->count());
    }

    public function test_the_database_refuses_a_duplicate_code(): void
    {
        $first = $this->rawPlace('أول');
        $this->codes()->assign($first);

        $second = $this->rawPlace('ثاني');

        // The unique index is the authority. Everything above it — the
        // pre-check, the retry loop — is optimisation.
        $this->expectException(QueryException::class);
        DB::table('distribution_places')->where('id', $second->id)
            ->update(['public_code' => $first->fresh()->public_code]);
    }

    // -- assignment -----------------------------------------------------------

    public function test_assignment_produces_a_valid_code(): void
    {
        $place = $this->rawPlace('مدرسة الزهور');

        $code = $this->codes()->assign($place);

        $this->assertTrue(PublicCode::isValid($code));
        $this->assertSame($code, $place->fresh()->public_code, 'the code was not persisted');
        $this->assertSame($code, $place->public_code, 'the in-memory model was not updated');
    }

    public function test_assignment_is_idempotent_and_never_replaces_a_valid_code(): void
    {
        $place = $this->rawPlace('مدرسة الزهور');
        $first = $this->codes()->assign($place);

        $second = $this->codes()->assign($place->fresh());

        $this->assertSame($first, $second);
        $this->assertSame($first, $place->fresh()->public_code);
    }

    public function test_assignment_refuses_a_row_carrying_an_invalid_code(): void
    {
        // Overwriting would destroy the evidence of however it got there.
        $place = $this->rawPlace('مدرسة الزهور');
        DB::table('distribution_places')->where('id', $place->id)->update(['public_code' => 'abc']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(DistributionPlacePublicCodeService::ERR_INVALID_PRESENT);

        $this->codes()->assign($place->fresh());
    }

    public function test_a_collision_is_retried_and_the_next_draw_is_stored(): void
    {
        $taken = $this->rawPlace('محجوز');
        $this->codes()->assign($taken);
        $takenCode = (string) $taken->fresh()->public_code;

        // First draw collides with the code already stored; second is free.
        $draws = [$takenCode, 'B29RHT'];
        $service = $this->serviceWith(static function () use (&$draws): string {
            return array_shift($draws) ?? 'ZZZZZZ';
        });

        $place = $this->rawPlace('جديد');
        $this->assertSame('B29RHT', $service->assign($place));
        $this->assertSame('B29RHT', $place->fresh()->public_code);
        $this->assertSame([], $draws, 'the generator should have been called exactly twice');
    }

    public function test_collisions_fail_clearly_once_the_attempt_bound_is_reached(): void
    {
        $taken = $this->rawPlace('محجوز');
        $this->codes()->assign($taken);
        $takenCode = (string) $taken->fresh()->public_code;

        $calls = 0;
        // A generator that only ever returns a code already in use.
        $service = $this->serviceWith(static function () use ($takenCode, &$calls): string {
            $calls++;

            return $takenCode;
        });

        $place = $this->rawPlace('جديد');

        try {
            $service->assign($place);
            $this->fail('exhausted generation should throw');
        } catch (RuntimeException $e) {
            $this->assertSame(DistributionPlacePublicCodeService::ERR_EXHAUSTED, $e->getMessage());
        }

        $this->assertSame(DistributionPlacePublicCodeService::MAX_ATTEMPTS, $calls, 'the retry loop is not bounded');
        $this->assertNull($place->fresh()->public_code, 'a failed assignment must leave the row untouched');
    }

    public function test_two_concurrent_generations_cannot_both_store_the_same_code(): void
    {
        // Both "connections" draw the identical candidate — the exact race the
        // unique index exists for. One stores it; the other must retry rather
        // than overwrite, and both places must end up with different codes.
        $sequence = ['7KM4QX', '7KM4QX', 'B29RHT'];
        $service = $this->serviceWith(static function () use (&$sequence): string {
            return array_shift($sequence) ?? 'ZZZZZZ';
        });

        $first = $this->rawPlace('أول');
        $second = $this->rawPlace('ثاني');

        $codeA = $service->assign($first);
        $codeB = $service->assign($second);

        $this->assertSame('7KM4QX', $codeA);
        $this->assertSame('B29RHT', $codeB);
        $this->assertNotSame($codeA, $codeB);
        $this->assertSame(2, DistributionPlace::query()->whereNotNull('public_code')->distinct()->count('public_code'));
    }

    public function test_a_lost_race_adopts_the_winners_code_rather_than_overwriting_it(): void
    {
        $place = $this->rawPlace('مدرسة الزهور');

        // Somebody else assigns a code between our read and our write. The
        // whereNull guard turns that into zero affected rows.
        $service = $this->serviceWith(function () use ($place): string {
            DB::table('distribution_places')->where('id', $place->id)->update(['public_code' => 'B29RHT']);

            return '7KM4QX';
        });

        $this->assertSame('B29RHT', $service->assign($place));
        $this->assertSame('B29RHT', $place->fresh()->public_code);
    }

    // -- creation through the service -----------------------------------------

    public function test_a_newly_created_place_receives_a_code_automatically(): void
    {
        $place = app(MasterDataService::class)->createDistributionPlace(
            $this->admin(), $this->entity->id, 'مدرسة الزهور',
        );

        $this->assertTrue(PublicCode::isValid($place->public_code));
        $this->assertSame($place->public_code, $place->fresh()->public_code);
    }

    public function test_the_legacy_code_and_the_public_code_are_different_columns(): void
    {
        $place = app(MasterDataService::class)->createDistributionPlace(
            $this->admin(), $this->entity->id, 'مدرسة الزهور', 'زهور', 'LEGACY-1',
        );

        $this->assertSame('LEGACY-1', $place->code);
        $this->assertNotSame('LEGACY-1', $place->public_code);
        $this->assertTrue(PublicCode::isValid($place->public_code));
    }

    public function test_a_failed_code_assignment_rolls_the_whole_creation_back(): void
    {
        $taken = $this->rawPlace('محجوز');
        $this->codes()->assign($taken);
        $takenCode = (string) $taken->fresh()->public_code;

        // Bind a service that can only ever collide, so creation must fail.
        $this->app->bind(
            DistributionPlacePublicCodeService::class,
            fn () => $this->serviceWith(static fn (): string => $takenCode),
        );

        $before = DistributionPlace::query()->count();

        try {
            app(MasterDataService::class)->createDistributionPlace($this->admin(), $this->entity->id, 'لن تُنشأ');
            $this->fail('creation should not succeed when no code can be issued');
        } catch (RuntimeException) {
            // expected
        }

        $this->assertSame($before, DistributionPlace::query()->count(), 'a place was left behind without a code');
        $this->assertDatabaseMissing('distribution_places', ['name' => 'لن تُنشأ']);
    }

    public function test_creation_audits_the_assignment_by_id_and_never_records_the_code(): void
    {
        $place = app(MasterDataService::class)->createDistributionPlace(
            $this->admin(), $this->entity->id, 'مدرسة الزهور',
        );

        $row = DB::table('audit_events')->where('action', 'place.public_code.assigned')->first();
        $this->assertNotNull($row);

        $metadata = (string) $row->metadata;
        $this->assertStringContainsString((string) $place->id, $metadata);
        $this->assertStringNotContainsString((string) $place->public_code, $metadata, 'the code reached the audit trail');
    }

    // -- stability ------------------------------------------------------------

    public function test_renaming_deactivating_and_reactivating_leave_the_code_alone(): void
    {
        $admin = $this->admin();
        $service = app(MasterDataService::class);
        $place = $service->createDistributionPlace($admin, $this->entity->id, 'مدرسة الزهور');
        $issued = (string) $place->public_code;

        $service->update($admin, 'distribution_place', $place->id, [
            'name' => 'مدرسة النور', 'short_name' => 'نور', 'code' => 'NEW-LEGACY',
        ]);
        $service->setActive($admin, 'distribution_place', $place->id, false);
        $service->setActive($admin, 'distribution_place', $place->id, true);

        $fresh = $place->fresh();
        $this->assertSame($issued, $fresh->public_code);
        $this->assertSame('مدرسة النور', $fresh->name);
        $this->assertSame('NEW-LEGACY', $fresh->code);
    }

    public function test_an_update_payload_cannot_carry_a_public_code(): void
    {
        // MasterDataService::update reads an explicit allow-list; a key outside
        // it is not a validation error, it simply has no effect.
        $admin = $this->admin();
        $service = app(MasterDataService::class);
        $place = $service->createDistributionPlace($admin, $this->entity->id, 'مدرسة الزهور');
        $issued = (string) $place->public_code;

        $service->update($admin, 'distribution_place', $place->id, [
            'name' => 'مدرسة النور', 'public_code' => 'AAAAAA',
        ]);

        $this->assertSame($issued, $place->fresh()->public_code);
    }

    public function test_mass_assignment_does_not_accept_a_public_code(): void
    {
        $place = new DistributionPlace;
        $place->fill([
            'name' => 'مدرسة الزهور',
            'code' => 'LEGACY',
            'public_code' => 'AAAAAA',
        ]);
        $place->forceFill(['entity_id' => $this->entity->id])->save();

        $this->assertNull($place->public_code, 'public_code is fillable and should not be');
        $this->assertNull($place->fresh()->public_code);
        $this->assertSame('LEGACY', $place->code, 'the legacy label is still fillable, as it was');
    }

    public function test_a_code_is_not_reused_after_a_place_is_deactivated(): void
    {
        $admin = $this->admin();
        $service = app(MasterDataService::class);
        $retired = $service->createDistributionPlace($admin, $this->entity->id, 'مكان قديم');
        $retiredCode = (string) $retired->public_code;
        $service->setActive($admin, 'distribution_place', $retired->id, false);

        // Nothing releases the code: the row keeps it, so the unique index
        // keeps refusing it to everybody else, forever.
        $this->assertSame($retiredCode, $retired->fresh()->public_code);

        $fresh = $service->createDistributionPlace($admin, $this->entity->id, 'مكان جديد');
        $this->assertNotSame($retiredCode, $fresh->public_code);
    }

    // -- resolution -----------------------------------------------------------

    public function test_resolution_finds_a_place_by_its_canonical_code(): void
    {
        $place = app(MasterDataService::class)->createDistributionPlace(
            $this->admin(), $this->entity->id, 'مدرسة الزهور',
        );

        $resolved = $this->codes()->resolve((string) $place->public_code);

        $this->assertNotNull($resolved);
        $this->assertSame($place->id, $resolved->id);
    }

    public function test_resolution_normalizes_case_and_surrounding_whitespace(): void
    {
        $place = app(MasterDataService::class)->createDistributionPlace(
            $this->admin(), $this->entity->id, 'مدرسة الزهور',
        );
        $code = (string) $place->public_code;

        $this->assertSame($place->id, $this->codes()->resolve(strtolower($code))?->id);
        $this->assertSame($place->id, $this->codes()->resolve('  '.$code."\n")?->id);
    }

    public function test_resolution_returns_null_for_malformed_input_and_for_an_unassigned_code(): void
    {
        // Deliberately the same answer, so nothing can be probed by comparing
        // "invalid" against "not found".
        foreach ([null, '', '   ', 'abc', '7KM 4QX', '7KM4Q0', 'ZZZZZZZ', "' OR 1=1"] as $bad) {
            $this->assertNull($this->codes()->resolve($bad), 'malformed input resolved to something');
        }

        $this->assertNull($this->codes()->resolve('B29RHT'), 'an unassigned code resolved');
    }

    public function test_a_stored_lowercase_code_does_not_resolve(): void
    {
        // MySQL's default collation is case-insensitive, so without the strict
        // re-check a corrupted row would start answering to a canonical code.
        $place = $this->rawPlace('مدرسة الزهور');
        DB::table('distribution_places')->where('id', $place->id)->update(['public_code' => 'b29rht']);

        $this->assertNull($this->codes()->resolve('B29RHT'));
        $this->assertNull($this->codes()->resolve('b29rht'));
    }

    public function test_a_code_two_places_share_resolves_to_neither(): void
    {
        /*
         * The unique index makes this state impossible, and the check exists
         * because "impossible" is a property of today's schema.
         *
         * It used to be covered from a distance: the estate-wide readiness gate
         * refused every code-routed request while any duplicate existed
         * anywhere. That gate is now scoped to the branch a request names, so
         * the guarantee has to live where the ambiguity is — here, in the
         * lookup, refusing rather than letting `first()` choose one of two
         * places for somebody.
         */
        $first = $this->rawPlace('مدرسة الزهور');
        $second = $this->rawPlace('مدرسة النور');
        $this->codes()->backfill(true);
        $code = (string) DistributionPlace::query()->whereKey($first->id)->value('public_code');

        DB::statement('DROP INDEX IF EXISTS distribution_places_public_code_unique');
        DB::table('distribution_places')->where('id', $second->id)->update(['public_code' => $code]);

        $this->assertNull($this->codes()->resolve($code), 'an ambiguous code chose a place');
    }

    public function test_an_unambiguous_code_still_resolves(): void
    {
        // The control for the test above. A refusal rule with no positive case
        // beside it reads as working whether or not anything resolves at all.
        $place = $this->rawPlace('مدرسة الزهور');
        $this->codes()->backfill(true);
        $code = (string) DistributionPlace::query()->whereKey($place->id)->value('public_code');

        $this->assertSame($place->id, $this->codes()->resolve($code)?->id);
    }

    public function test_resolution_grants_nothing(): void
    {
        // The contract, asserted rather than only documented: resolve returns a
        // record. It does not consult the actor, and it cannot — it is not
        // given one. Every caller authorises afterwards.
        $place = app(MasterDataService::class)->createDistributionPlace(
            $this->admin(), $this->entity->id, 'مدرسة الزهور',
        );

        $method = new \ReflectionMethod(DistributionPlacePublicCodeService::class, 'resolve');
        $this->assertCount(1, $method->getParameters());
        $this->assertSame('rawCode', $method->getParameters()[0]->getName());

        // And the object it hands back is inert: reading it changes nothing and
        // confers nothing. The caller still has to ask who is asking.
        $this->assertSame($place->id, $this->codes()->resolve((string) $place->public_code)?->id);
    }

    // -- report ---------------------------------------------------------------

    public function test_the_report_separates_active_and_inactive_missing_codes(): void
    {
        $active = $this->rawPlace('نشط');
        $inactive = $this->rawPlace('معطل', false);
        $coded = $this->rawPlace('له رمز');
        $this->codes()->assign($coded);

        $report = $this->codes()->report();

        $this->assertSame(3, $report['total']);
        $this->assertSame([$active->id], $report['active_missing']);
        $this->assertSame([$inactive->id], $report['inactive_missing']);
        $this->assertSame(1, $report['valid']);
        $this->assertFalse($report['ready']);
    }

    public function test_the_report_names_each_kind_of_invalid_code(): void
    {
        $cases = [
            'lower1' => 'b29rht',
            'short1' => 'B29RH',
            'ambig' => 'B29RH0',
            'space' => 'B29 RH',
        ];
        $ids = [];
        foreach ($cases as $label => $stored) {
            $place = $this->rawPlace('مكان '.$label);
            DB::table('distribution_places')->where('id', $place->id)->update(['public_code' => $stored]);
            $ids[$label] = $place->id;
        }

        $report = $this->codes()->report();
        $reasons = [];
        foreach ($report['invalid'] as $row) {
            $reasons[$row['id']] = $row['reason'];
        }

        $this->assertSame('lowercase', $reasons[$ids['lower1']]);
        $this->assertSame('wrong_length', $reasons[$ids['short1']]);
        $this->assertSame('ambiguous_character', $reasons[$ids['ambig']]);
        $this->assertSame('internal_whitespace', $reasons[$ids['space']]);
        $this->assertFalse($report['ready']);
    }

    public function test_the_report_carries_no_name_or_hierarchy_data(): void
    {
        $this->rawPlace('مدرسة الزهور');
        $this->rawPlace('مركز التوزيع', false);

        $encoded = (string) json_encode($this->codes()->report(), JSON_UNESCAPED_UNICODE);

        foreach (['مدرسة الزهور', 'مركز التوزيع', 'المدير محمد', 'شركة الشام'] as $leak) {
            $this->assertStringNotContainsString($leak, $encoded, "[{$leak}] leaked into the report");
        }
    }

    // -- backfill -------------------------------------------------------------

    public function test_the_dry_run_writes_nothing(): void
    {
        $this->rawPlace('أول');
        $this->rawPlace('ثاني', false);

        $result = $this->codes()->backfill(false);

        $this->assertFalse($result['applied']);
        $this->assertSame(2, $result['candidates']);
        $this->assertSame(0, $result['assigned']);
        $this->assertSame(2, DistributionPlace::query()->whereNull('public_code')->count());
        $this->assertDatabaseMissing('audit_events', ['action' => 'place.public_codes.backfilled']);
    }

    public function test_apply_assigns_a_unique_code_to_every_code_less_row(): void
    {
        foreach (range(1, 6) as $i) {
            $this->rawPlace('مكان '.$i, $i % 2 === 0);
        }

        $result = $this->codes()->backfill(true);

        $this->assertTrue($result['applied']);
        $this->assertSame(6, $result['assigned']);
        $codes = DistributionPlace::query()->pluck('public_code')->all();
        $this->assertCount(6, array_filter($codes));
        $this->assertCount(6, array_unique($codes), 'the backfill issued a duplicate');
        foreach ($codes as $code) {
            $this->assertTrue(PublicCode::isValid($code));
        }
    }

    public function test_apply_covers_inactive_places_too(): void
    {
        // A place that is reactivated later must not need a second backfill.
        $inactive = $this->rawPlace('معطل', false);

        $this->codes()->backfill(true);

        $this->assertTrue(PublicCode::isValid($inactive->fresh()->public_code));
    }

    public function test_apply_is_idempotent_and_preserves_existing_codes(): void
    {
        $existing = $this->rawPlace('قديم');
        $this->codes()->assign($existing);
        $kept = (string) $existing->fresh()->public_code;
        $this->rawPlace('جديد');

        $first = $this->codes()->backfill(true);
        $snapshot = DistributionPlace::query()->orderBy('id')->pluck('public_code', 'id')->all();

        $second = $this->codes()->backfill(true);

        $this->assertSame(1, $first['assigned']);
        $this->assertSame(0, $second['assigned']);
        $this->assertSame(0, $second['candidates']);
        $this->assertSame($snapshot, DistributionPlace::query()->orderBy('id')->pluck('public_code', 'id')->all());
        $this->assertSame($kept, $existing->fresh()->public_code);
    }

    public function test_apply_refuses_to_run_while_an_invalid_code_exists(): void
    {
        $broken = $this->rawPlace('مكسور');
        DB::table('distribution_places')->where('id', $broken->id)->update(['public_code' => 'b29rht']);
        $waiting = $this->rawPlace('ينتظر');

        $result = $this->codes()->backfill(true);

        $this->assertTrue($result['blocked']);
        $this->assertFalse($result['applied']);
        $this->assertNull($waiting->fresh()->public_code, 'it filled in around a conflict');
    }

    public function test_apply_refuses_to_run_while_a_duplicate_code_exists(): void
    {
        $a = $this->rawPlace('أ');
        $b = $this->rawPlace('ب');
        // Forced past the index, the way a restored backup or a
        // FOREIGN_KEY_CHECKS=0 import could produce it.
        DB::table('distribution_places')->where('id', $a->id)->update(['public_code' => 'B29RHT']);
        $duplicated = $this->forceDuplicate($b->id, 'B29RHT');
        $waiting = $this->rawPlace('ينتظر');

        if (! $duplicated) {
            $this->markTestSkipped('this engine cannot be made to hold a duplicate, which is the desired behaviour');
        }

        $result = $this->codes()->backfill(true);

        $this->assertTrue($result['blocked']);
        $this->assertNull($waiting->fresh()->public_code);
    }

    public function test_the_backfill_touches_no_hierarchy_or_account_row(): void
    {
        $place = $this->rawPlace('مدرسة الزهور');
        $before = [
            'place' => DB::table('distribution_places')->where('id', $place->id)
                ->first(['id', 'entity_id', 'name', 'name_normalized', 'short_name', 'code', 'is_active']),
            'entities' => DB::table('entities')->orderBy('id')->get()->toArray(),
            'classifications' => DB::table('classifications')->orderBy('id')->get()->toArray(),
        ];

        $this->codes()->backfill(true);

        $after = DB::table('distribution_places')->where('id', $place->id)
            ->first(['id', 'entity_id', 'name', 'name_normalized', 'short_name', 'code', 'is_active']);

        $this->assertEquals($before['place'], $after, 'the backfill changed something other than the code');
        $this->assertEquals($before['entities'], DB::table('entities')->orderBy('id')->get()->toArray());
        $this->assertEquals($before['classifications'], DB::table('classifications')->orderBy('id')->get()->toArray());
    }

    public function test_the_backfill_audits_counts_and_ids_but_no_code(): void
    {
        $place = $this->rawPlace('مدرسة الزهور');

        $this->codes()->backfill(true);

        $row = DB::table('audit_events')->where('action', 'place.public_codes.backfilled')->first();
        $this->assertNotNull($row);
        $metadata = (string) $row->metadata;

        $this->assertStringContainsString((string) $place->id, $metadata);
        $this->assertStringNotContainsString((string) $place->fresh()->public_code, $metadata);
        $this->assertStringNotContainsString('مدرسة الزهور', $metadata);
    }

    public function test_exactly_one_audit_row_is_written_for_a_whole_backfill_run(): void
    {
        foreach (range(1, 8) as $i) {
            $this->rawPlace('مكان '.$i);
        }

        $this->codes()->backfill(true);

        $this->assertSame(1, DB::table('audit_events')->where('action', 'place.public_codes.backfilled')->count());
        $this->assertSame(0, DB::table('audit_events')->where('action', 'place.public_code.assigned')->count());
    }

    // -- commands -------------------------------------------------------------

    public function test_the_report_command_emits_json_and_always_exits_zero(): void
    {
        $this->rawPlace('بدون رمز');

        $this->artisan('places:report-public-codes --json')->assertExitCode(0);
    }

    public function test_the_backfill_command_is_a_dry_run_without_apply(): void
    {
        $place = $this->rawPlace('بدون رمز');

        $this->artisan('places:backfill-public-codes')->assertExitCode(0);

        $this->assertNull($place->fresh()->public_code);
    }

    public function test_the_backfill_command_writes_only_with_apply(): void
    {
        $place = $this->rawPlace('بدون رمز');

        $this->artisan('places:backfill-public-codes --apply')->assertExitCode(0);

        $this->assertTrue(PublicCode::isValid($place->fresh()->public_code));
    }

    public function test_the_backfill_command_exits_non_zero_when_blocked(): void
    {
        $broken = $this->rawPlace('مكسور');
        DB::table('distribution_places')->where('id', $broken->id)->update(['public_code' => 'b29rht']);

        $this->artisan('places:backfill-public-codes --apply')->assertExitCode(1);
    }

    // -- verifier -------------------------------------------------------------

    public function test_the_verifier_passes_on_an_empty_estate(): void
    {
        $this->artisan('places:verify-public-codes --json')->assertExitCode(0);
    }

    public function test_the_verifier_passes_once_every_active_place_has_a_code(): void
    {
        $this->rawPlace('نشط');
        $this->rawPlace('آخر');
        $this->codes()->backfill(true);

        $this->artisan('places:verify-public-codes --json')->assertExitCode(0);
    }

    public function test_the_verifier_fails_on_an_active_place_without_a_code(): void
    {
        $this->rawPlace('بدون رمز');

        $this->artisan('places:verify-public-codes')->assertExitCode(1);
    }

    public function test_the_verifier_reports_an_inactive_place_without_failing(): void
    {
        $this->rawPlace('معطل', false);

        $this->artisan('places:verify-public-codes --json')->assertExitCode(0);
    }

    public function test_the_verifier_fails_on_a_stored_lowercase_code(): void
    {
        $place = $this->rawPlace('مكسور');
        DB::table('distribution_places')->where('id', $place->id)->update(['public_code' => 'b29rht']);

        $this->artisan('places:verify-public-codes')->assertExitCode(1);
    }

    public function test_the_verifier_output_carries_ids_and_reasons_and_no_names(): void
    {
        $place = $this->rawPlace('مدرسة الزهور');

        $exit = Artisan::call('places:verify-public-codes', ['--json' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('"distribution_place_id": '.$place->id, $output);
        $this->assertStringContainsString(
            VerifyDistributionPlacePublicCodesCommand::REASON_MISSING,
            $output,
        );
        foreach (['مدرسة الزهور', 'المدير محمد', 'شركة الشام'] as $leak) {
            $this->assertStringNotContainsString($leak, $output, "[{$leak}] leaked into verifier output");
        }
    }

    public function test_the_verifier_writes_nothing(): void
    {
        $place = $this->rawPlace('بدون رمز');
        $auditsBefore = DB::table('audit_events')->count();

        $this->artisan('places:verify-public-codes --json')->assertExitCode(1);

        $this->assertNull($place->fresh()->public_code);
        $this->assertSame($auditsBefore, DB::table('audit_events')->count());
    }

    public function test_a_full_repair_cycle_turns_a_failing_verifier_into_a_passing_one(): void
    {
        $this->rawPlace('نشط');
        $this->rawPlace('آخر');

        $this->artisan('places:verify-public-codes')->assertExitCode(1);
        $this->artisan('places:backfill-public-codes --apply')->assertExitCode(0);
        $this->artisan('places:verify-public-codes')->assertExitCode(0);
    }

    // -- helpers --------------------------------------------------------------

    /** A place created the way every pre-migration row exists: with no code. */
    private function rawPlace(string $name, bool $active = true): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill([
            'entity_id' => $this->entity->id,
            'name' => $name,
            'is_active' => $active,
        ])->save();

        return $place;
    }

    private function codes(): DistributionPlacePublicCodeService
    {
        return app(DistributionPlacePublicCodeService::class);
    }

    private function serviceWith(callable $generator): DistributionPlacePublicCodeService
    {
        return new DistributionPlacePublicCodeService(
            app(AuditLogger::class),
            \Closure::fromCallable($generator),
        );
    }

    /** True when the engine could be made to hold a duplicate, which it should not. */
    private function forceDuplicate(int $id, string $code): bool
    {
        try {
            DB::statement('DROP INDEX IF EXISTS distribution_places_public_code_unique');
            DB::table('distribution_places')->where('id', $id)->update(['public_code' => $code]);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Hierarchy administration is a role-granted permission; admin already holds it. */
    private function admin(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->assertTrue(app(PlatformPermissionService::class)
            ->allows($user, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE));

        return $user->fresh();
    }
}
