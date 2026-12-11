<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundReadinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The gate that decides whether the estate can route requests by place code.
 *
 * Each test breaks exactly one thing and asserts that the gate closes, because
 * a readiness check that only catches the obvious failure is worse than none:
 * it produces a green result somebody then trusts.
 */
final class EntityBoundReadinessTest extends TestCase
{
    use RefreshDatabase;

    private Classification $classification;

    private Entity $entity;

    private User $senderUser;

    private IntakeSender $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'المدير محمد',
        ])->save();

        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        // Entities need codes too now: the Telegram flow may have to ask which
        // one a request is for, and it may not use the name to do it.
        app(EntityPublicCodeService::class)->backfill(true);

        $this->senderUser = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => '700100',
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $this->senderUser->id, 'entity_id' => $this->entity->id, 'granted_at' => now(),
        ])->save();

        $this->sender = new IntakeSender;
        $this->sender->forceFill([
            'telegram_id' => '700100',
            'label' => 'مرسل الشام',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'user_id' => $this->senderUser->id,
            'is_active' => true,
        ])->save();
    }

    // -- the ready state -------------------------------------------------------

    public function test_a_fully_provisioned_estate_is_ready(): void
    {
        $report = $this->readiness()->report();

        $this->assertTrue($report['ready'], (string) json_encode($report, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $report['places']['failures']);
        $this->assertSame([], $report['senders']['failures']);
        $this->assertSame(1, $report['senders']['checked']);
    }

    public function test_the_command_exits_zero_when_ready(): void
    {
        $this->artisan('intake:verify-entity-bound-readiness --json')->assertExitCode(0);
    }

    public function test_the_command_writes_nothing(): void
    {
        $before = DB::table('audit_events')->count();

        $this->artisan('intake:verify-entity-bound-readiness --json')->assertExitCode(0);

        $this->assertSame($before, DB::table('audit_events')->count());
        $this->assertSame(1, IntakeSender::query()->count());
    }

    // -- an empty estate -------------------------------------------------------
    //
    // These exist because production reached exactly this state and the gate
    // opened. 66 unlinked senders had been failing the verifier; they were
    // deleted, and with nothing left to fail it announced "Ready. Every active
    // place has a code and every active sender resolves to one entity" and
    // exited 0 — about an estate containing neither.
    //
    // Deleting the broken data must never be what makes a gate pass.

    public function test_an_estate_with_no_places_and_no_senders_is_not_ready(): void
    {
        IntakeSender::query()->delete();
        // The relationship is RESTRICT: a Place still serving an Entity is
        // not a Place anybody may delete. Clearing an estate means clearing
        // the relationships too.
        EntityDistributionPlaceAssignment::query()->delete();
        DistributionPlace::query()->delete();

        $report = $this->readiness()->report();

        $this->assertSame(0, $report['places']['checked']);
        $this->assertSame(0, $report['senders']['checked']);
        // The distinguishing detail: nothing failed, and it is still not ready.
        $this->assertSame([], $report['places']['failures']);
        $this->assertSame([], $report['senders']['failures']);
        $this->assertFalse($report['ready'], 'an empty estate reported itself ready');
    }

    public function test_the_command_refuses_an_empty_estate(): void
    {
        IntakeSender::query()->delete();
        // The relationship is RESTRICT: a Place still serving an Entity is
        // not a Place anybody may delete. Clearing an estate means clearing
        // the relationships too.
        EntityDistributionPlaceAssignment::query()->delete();
        DistributionPlace::query()->delete();

        // Still refused — nobody can file. But no longer for having no Places:
        // a Place is optional (owner, 2026-10-20), and the line that sent an
        // operator off to create one is gone with that rule.
        $this->artisan('intake:verify-entity-bound-readiness')
            ->doesntExpectOutputToContain('There are no active Distribution Places')
            ->expectsOutputToContain('There are no active senders')
            ->assertExitCode(1);
    }

    /**
     * The new boundary, at the estate level: Places are not required to exist.
     *
     * An estate with Entities, the people who file for them and no Place at all
     * used to be "not ready" — the populated-estate guard counted Places. Every
     * request there is now filed against its Entity, so it is ready, and the
     * Entities without a Place are listed as notices, not failures.
     */
    public function test_an_estate_with_senders_but_no_places_is_ready(): void
    {
        EntityDistributionPlaceAssignment::query()->delete();
        DistributionPlace::query()->delete();

        $report = $this->readiness()->report();

        $this->assertTrue($report['ready'], (string) json_encode($report, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, $report['places']['checked']);
        $this->assertSame([], $report['entities']['failures']);
        $this->assertSame(
            [['entity_id' => (int) $this->entity->id, 'reason' => EntityBoundReadinessService::ENTITY_WITHOUT_PLACE]],
            $report['entities']['notices'],
        );
        $this->artisan('intake:verify-entity-bound-readiness')
            ->expectsOutputToContain('entity_without_selectable_place (notice — not blocking)')
            ->assertExitCode(0);
    }

    public function test_an_estate_with_places_but_no_senders_is_not_ready(): void
    {
        // Half-populated is still not populated. A place with a valid code and
        // nobody who can file against it is not a working intake path.
        IntakeSender::query()->delete();

        $report = $this->readiness()->report();

        $this->assertSame(0, $report['senders']['checked']);
        $this->assertSame([], $report['senders']['failures']);
        $this->assertFalse($report['ready']);
    }

    public function test_an_estate_with_no_places_still_routes_its_entities(): void
    {
        /*
         * The runtime half of the empty-estate rule, restated for the check
         * that enforces it — and its boundary moved twice.
         *
         * First this asserted `isReady()`, the cached estate-wide boolean the
         * submission service used to ask; that gate went, and a submission is
         * judged against the branch it names. Then it asserted that a branch
         * in an estate with no places was refused for having none. The owner
         * ruled on 2026-10-20 that a Place is optional metadata: the branch is
         * a destination by itself, so nothing about Places is a problem for
         * it. What still refuses a request here is authority — nobody left to
         * file it — which `RequestDestinationService` answers, not this.
         */
        IntakeSender::query()->delete();
        // The relationship is RESTRICT: a Place still serving an Entity is
        // not a Place anybody may delete. Clearing an estate means clearing
        // the relationships too.
        EntityDistributionPlaceAssignment::query()->delete();
        DistributionPlace::query()->delete();

        $this->assertSame([], $this->readiness()->problemsForEntity($this->entity->fresh()));
    }

    // -- public codes ----------------------------------------------------------

    public function test_an_active_place_without_a_code_blocks_readiness(): void
    {
        $orphan = new DistributionPlace;
        $orphan->forceFill(['entity_id' => $this->entity->id, 'name' => 'بدون رمز'])->save();

        $this->assertReasons([EntityBoundReadinessService::PLACE_WITHOUT_CODE], 'places');
    }

    public function test_an_invalid_stored_code_blocks_readiness(): void
    {
        DB::table('distribution_places')->where('name', 'مدرسة الزهور')->update(['public_code' => 'b29rht']);

        $this->assertReasons([EntityBoundReadinessService::PLACE_CODE_INVALID], 'places');
    }

    public function test_a_duplicated_code_blocks_readiness(): void
    {
        $second = new DistributionPlace;
        $second->forceFill(['entity_id' => $this->entity->id, 'name' => 'ثاني'])->save();
        DB::statement('DROP INDEX IF EXISTS distribution_places_public_code_unique');
        $code = (string) DistributionPlace::query()->where('name', 'مدرسة الزهور')->value('public_code');
        DB::table('distribution_places')->where('id', $second->id)->update(['public_code' => $code]);

        $this->assertReasons([EntityBoundReadinessService::PLACE_CODE_DUPLICATE], 'places');
    }

    public function test_a_missing_public_code_column_blocks_readiness(): void
    {
        Schema::table('distribution_places', function ($table): void {
            $table->dropUnique('distribution_places_public_code_unique');
            $table->dropColumn('public_code');
        });

        $report = $this->readiness()->report();

        $this->assertFalse($report['ready']);
        $this->assertSame(
            EntityBoundReadinessService::MIGRATION_MISSING,
            $report['places']['failures'][0]['reason'],
        );
    }

    // -- senders ---------------------------------------------------------------

    public function test_an_unlinked_sender_blocks_readiness(): void
    {
        DB::table('intake_senders')->where('id', $this->sender->id)->update(['user_id' => null]);

        $this->assertReasons([EntityBoundReadinessService::SENDER_NOT_LINKED], 'senders');
    }

    public function test_a_sender_without_an_entity_blocks_readiness(): void
    {
        DB::table('intake_senders')->where('id', $this->sender->id)->update(['entity_id' => null]);

        $this->assertReasons([EntityBoundReadinessService::SENDER_NO_ENTITY], 'senders');
    }

    public function test_a_disabled_sender_user_blocks_readiness(): void
    {
        $this->senderUser->forceFill(['disabled_at' => now()])->save();

        $this->assertReasons([EntityBoundReadinessService::SENDER_USER_DISABLED], 'senders');
    }

    public function test_the_wrong_platform_role_blocks_readiness(): void
    {
        $this->senderUser->forceFill(['role' => User::ROLE_EMPLOYEE])->save();

        // Employee needs no assignment, so the assignment resolves to nothing
        // usable too — both facts are reported, and both are true.
        $this->assertReasonsInclude(EntityBoundReadinessService::SENDER_WRONG_ROLE, 'senders');
    }

    public function test_a_missing_assignment_blocks_readiness(): void
    {
        UserScopeGrant::query()->where('user_id', $this->senderUser->id)->delete();

        $this->assertReasons([EntityBoundReadinessService::SENDER_ASSIGNMENT_UNUSABLE], 'senders');
    }

    public function test_a_second_entity_assignment_is_valid_and_keeps_the_gate_open(): void
    {
        /*
         * Inverted. This used to assert that a second grant made a sender
         * unusable, and that was the rule at the time — a sender belonged to
         * exactly one Entity.
         *
         * A sender may now cover several branches. The grant that used to be a
         * misconfiguration is the feature, so what must be checked is that
         * readiness accepts it rather than that it refuses.
         *
         * A *second Entity*, deliberately, not a repeat of the first: the
         * unique index cannot reject a repeat (an entity grant leaves two of
         * the four indexed columns NULL, and NULLs are distinct in SQL), so
         * writing the same row twice would have tested the deduplication rather
         * than the plurality.
         */
        $second = new Entity;
        $second->forceFill([
            'classification_id' => $this->classification->id,
            'name' => 'جهة ثانية',
        ])->save();
        (new DistributionPlace)->forceFill([
            'entity_id' => $second->id, 'name' => 'موقع الجهة الثانية',
        ])->save();
        // The new Place needs its code, exactly as setUp() gives the first one
        // its own — a Place without one fails readiness, and that failure would
        // have been read here as "two entities are rejected".
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        (new UserScopeGrant)->forceFill([
            'user_id' => $this->senderUser->id, 'entity_id' => $second->id, 'granted_at' => now(),
        ])->save();

        $this->assertTrue(
            $this->readiness()->report()['ready'],
            'a sender assigned to two entities was reported as misconfigured',
        );
    }

    public function test_a_duplicate_assignment_still_blocks_a_supervisor(): void
    {
        // Unchanged for supervisors, and the reason is not caution:
        // `intake_submissions.approved_by_supervisor_id` and the Request
        // Center's view resolution both assume one classification, so a
        // supervisor covering two branches could file for both and approve for
        // one.
        $supervisor = User::factory()->create(['email' => 'sup-dup@example.test']);
        $supervisor->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();

        (new UserScopeGrant)->forceFill([
            'user_id' => $supervisor->id, 'classification_id' => $this->classification->id, 'granted_at' => now(),
        ])->save();
        $other = Classification::create(['name' => 'تصنيف آخر']);
        (new UserScopeGrant)->forceFill([
            'user_id' => $supervisor->id, 'classification_id' => $other->id, 'granted_at' => now(),
        ])->save();

        $this->assertContains(
            UserAssignmentService::DUPLICATE,
            app(UserAssignmentService::class)->problemsFor($supervisor->fresh()),
        );
    }

    public function test_an_assignment_at_the_wrong_level_blocks_readiness(): void
    {
        // A sender granted a whole classification instead of one entity.
        UserScopeGrant::query()->where('user_id', $this->senderUser->id)->delete();
        (new UserScopeGrant)->forceFill([
            'user_id' => $this->senderUser->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        $this->assertReasons([EntityBoundReadinessService::SENDER_ASSIGNMENT_UNUSABLE], 'senders');
    }

    public function test_an_assignment_pointing_at_another_entity_blocks_readiness(): void
    {
        $other = new Entity;
        $other->forceFill(['classification_id' => $this->classification->id, 'name' => 'جهة أخرى'])->save();
        UserScopeGrant::query()->where('user_id', $this->senderUser->id)->update(['entity_id' => $other->id]);

        $this->assertReasonsInclude(EntityBoundReadinessService::SENDER_ASSIGNMENT_MISMATCH, 'senders');
    }

    public function test_an_inactive_entity_blocks_readiness(): void
    {
        $this->entity->forceFill(['is_active' => false])->save();

        // The assignment resolver refuses a deactivated target outright, which
        // is the same closed answer by a shorter route.
        $this->assertFalse($this->readiness()->report()['ready']);
    }

    public function test_an_inactive_classification_blocks_readiness(): void
    {
        $this->classification->forceFill(['is_active' => false])->save();

        $this->assertFalse($this->readiness()->report()['ready']);
    }

    public function test_a_telegram_mismatch_blocks_readiness(): void
    {
        // Two different chat ids for one person is a contradiction, not a
        // pending state.
        $this->senderUser->forceFill(['telegram_chat_id' => '999999'])->save();

        $this->assertReasons([EntityBoundReadinessService::SENDER_TELEGRAM_MISMATCH], 'senders');
    }

    public function test_a_sender_that_has_not_linked_telegram_yet_is_still_ready(): void
    {
        // One side missing is provisioning in progress, and the web surface
        // works without it. Only a *conflict* is a failure.
        $this->senderUser->forceFill(['telegram_chat_id' => null])->save();

        $this->assertTrue($this->readiness()->report()['ready']);
    }

    public function test_an_inactive_sender_row_is_not_checked(): void
    {
        // A second sender, inactive and deliberately broken: no platform user,
        // no entity. If inactive rows were checked, either fault would block.
        //
        // The earlier version of this test deactivated the *only* sender and
        // asserted the estate was still ready. That passed for the wrong reason
        // — an empty set has no failures — and it asserted the exact vacuous
        // pass that let production announce readiness with nothing in it. The
        // healthy sender stays, so what is proven is that the inactive row is
        // ignored rather than that nothing was looked at.
        IntakeSender::create([
            'telegram_id' => '700999',
            'label' => 'مرسل معطّل',
            'is_active' => false,
        ]);

        $report = $this->readiness()->report();

        $this->assertSame(1, $report['senders']['checked'], 'the inactive row was counted');
        $this->assertSame([], $report['senders']['failures']);
        $this->assertTrue($report['ready']);
    }

    // -- the scoped answer, which is what a request is judged by ---------------
    //
    // These replace the caching tests. There was a cached estate-wide boolean —
    // `isReady()` — and a TTL to bound it, because it stood in front of every
    // submission and a full scan per Telegram update was too expensive. A
    // submission now asks about the one Entity it is for, so both the cost and
    // the cache are gone, and with them the window in which a repaired branch
    // stayed refused for as long as the TTL.

    public function test_a_healthy_entity_has_no_problems(): void
    {
        // The control for every test below. Without it, a predicate that
        // returned a problem for everything would look like a working gate.
        $this->assertSame([], $this->readiness()->problemsForEntity($this->entity->fresh()));
    }

    /**
     * An Entity with no selectable Place is routable, and reported as a notice.
     *
     * This was "refused as a destination": the Place step had nothing to offer
     * and the request stopped there. A Place is optional metadata now (owner,
     * 2026-10-20) — the request is filed against the Entity — so the Entity
     * has no problem, the audit stays ready, and the report still names the
     * branch so an administrator who means to assign Places can find it.
     */
    public function test_an_entity_with_no_selectable_place_is_routable_and_a_notice(): void
    {
        EntityDistributionPlaceAssignment::query()->delete();

        $this->assertSame([], $this->readiness()->problemsForEntity($this->entity->fresh()));

        $report = $this->readiness()->report();
        $this->assertSame([], $report['entities']['failures']);
        $this->assertSame(
            [['entity_id' => (int) $this->entity->id, 'reason' => EntityBoundReadinessService::ENTITY_WITHOUT_PLACE]],
            $report['entities']['notices'],
        );
        // Ready is not "the Place rule is off": the healthy estate it stands
        // on is the control in `test_a_fully_provisioned_estate_is_ready()`.
        $this->assertTrue($report['ready'], (string) json_encode($report, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_place_with_no_code_is_not_a_selectable_place(): void
    {
        // The Telegram prompt drops a place it cannot name, so an Entity whose
        // only place has no code has nothing to offer. That no longer makes
        // the Entity a dead end (owner, 2026-10-20: it routes with no Place) —
        // it is a notice for the Entity. The code-less Place itself is still
        // an integrity failure of the places section: a Place that exists is
        // named by code.
        DB::table('distribution_places')->update(['public_code' => null]);

        $this->assertSame([], $this->readiness()->problemsForEntity($this->entity->fresh()));
        $report = $this->readiness()->report();
        $this->assertSame(EntityBoundReadinessService::ENTITY_WITHOUT_PLACE, $report['entities']['notices'][0]['reason'] ?? null);
        $this->assertReasons([EntityBoundReadinessService::PLACE_WITHOUT_CODE], 'places');
    }

    public function test_an_entity_with_no_code_is_refused_as_a_destination(): void
    {
        DB::table('entities')->where('id', $this->entity->id)->update(['public_code' => null]);

        $this->assertSame(
            [EntityBoundReadinessService::ENTITY_WITHOUT_CODE],
            $this->readiness()->problemsForEntity($this->entity->fresh()),
        );
    }

    public function test_the_scoped_answer_is_read_live_and_never_cached(): void
    {
        $this->assertSame([], $this->readiness()->problemsForEntity($this->entity->fresh()));

        // Broken through the one fact still judged per branch — its code. It
        // used to be its Places, which no longer break a branch.
        DB::table('entities')->where('id', $this->entity->id)->update(['public_code' => null]);

        // No TTL to wait out, and no cache to forget. The next request sees the
        // estate as it is now, which is the whole reason the cache went.
        $this->assertSame(
            [EntityBoundReadinessService::ENTITY_WITHOUT_CODE],
            $this->readiness()->problemsForEntity($this->entity->fresh()),
        );
    }

    public function test_a_broken_sender_row_says_nothing_about_an_entity(): void
    {
        // The production defect, at the level of the predicate: an unrelated
        // half-provisioned sender row fails the estate audit and must not make
        // a healthy branch unusable.
        DB::table('intake_senders')->where('id', $this->sender->id)->update(['user_id' => null]);

        $this->assertFalse($this->readiness()->report()['ready'], 'the audit was meant to fail');
        $this->assertSame([], $this->readiness()->problemsForEntity($this->entity->fresh()));
    }

    public function test_a_broken_entity_says_nothing_about_another_entity(): void
    {
        $healthy = $this->entity->fresh();

        // Broken by its code: a branch with no Place is no longer broken at
        // all (owner, 2026-10-20).
        $broken = new Entity;
        $broken->forceFill([
            'classification_id' => $this->classification->id, 'name' => 'فرع بلا رمز',
        ])->save();
        DB::table('entities')->where('id', $broken->id)->update(['public_code' => null]);

        $this->assertSame(
            [EntityBoundReadinessService::ENTITY_WITHOUT_CODE],
            $this->readiness()->problemsForEntity($broken->fresh()),
        );
        $this->assertSame([], $this->readiness()->problemsForEntity($healthy));
    }

    public function test_a_missing_migration_refuses_every_entity(): void
    {
        // Fails closed, and says so rather than dying on a column that is not
        // there. A request must not reach a QueryException.
        Schema::table('entities', function ($table): void {
            $table->dropUnique('entities_public_code_unique');
            $table->dropColumn('public_code');
        });

        $this->assertSame(
            [EntityBoundReadinessService::MIGRATION_MISSING],
            $this->readiness()->problemsForEntity($this->entity),
        );
    }

    // -- helpers ---------------------------------------------------------------

    private function readiness(): EntityBoundReadinessService
    {
        return app(EntityBoundReadinessService::class);
    }

    /** @param list<string> $expected */
    private function assertReasons(array $expected, string $section): void
    {
        $report = $this->readiness()->report();
        $reasons = array_values(array_unique(array_column($report[$section]['failures'], 'reason')));

        $this->assertFalse($report['ready'], 'the gate stayed open');
        $this->assertSame($expected, $reasons);
        $this->artisan('intake:verify-entity-bound-readiness')->assertExitCode(1);
    }

    private function assertReasonsInclude(string $expected, string $section): void
    {
        $report = $this->readiness()->report();
        $reasons = array_column($report[$section]['failures'], 'reason');

        $this->assertFalse($report['ready']);
        $this->assertContains($expected, $reasons);
    }

    public function test_the_report_carries_no_names_or_telegram_ids(): void
    {
        DB::table('intake_senders')->where('id', $this->sender->id)->update(['user_id' => null]);

        $encoded = (string) json_encode($this->readiness()->report(), JSON_UNESCAPED_UNICODE);

        foreach (['مرسل الشام', 'المدير محمد', 'شركة الشام', 'مدرسة الزهور', '700100'] as $leak) {
            $this->assertStringNotContainsString($leak, $encoded, "[{$leak}] leaked into the readiness report");
        }
    }
}
