<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPlanProductMap;
use App\Modules\Accounts\Models\ProviderFixedPlanReadMap;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ProviderSync\ProviderFixedPlanBindingHolds;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Platform\Tokens\Services\PairingService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Platform\AccessControl\AccessControlTestCase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;

/**
 * A plan change LEVANT executed owns the line's binding only until it is done.
 *
 * `ProviderFixedPlanBinding` held an account as `plan_change_owned` whenever an
 * execution of it had `active_slot = 1`. Every execution state but a refusal
 * keeps that slot — a VERIFIED execution included (`intake_plan_exec_slot_chk`)
 * — so one completed automated plan change left the account unbound by every
 * later sync: a plan changed by hand on Starlink a day later never reached
 * LEVANT. These run the real lifecycle: the claim and result endpoints, the
 * request's completion and the provider-sync endpoint, against the database.
 *
 * `n1` starts on plan A; the request moves it to B; C is what somebody later
 * puts the line on by hand. Each plan has a reviewed read map, so a sync that
 * reads its SKU may bind it.
 */
final class FixedPlanBindingAfterPlanChangeTest extends AccessControlTestCase
{
    use InteractsWithIntakeTelegram;

    private const CLAIM = '/api/starlink/operations/plan-change/executions';

    private const SKU_A = 'cy-consumer-subscription-roam-100-0526';

    private const SKU_B = 'cy-consumer-subscription-mini-mobile-regional-increased-0526';

    private const SKU_C = 'cy-subscription-roam-200-test';

    private User $employee;

    private IntakeSubmission $request;

    /** @var array<string, array{0: CommercialPlan, 1: CommercialPlanPrice}> */
    private array $plans = [];

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('starlink-ops:1');
        Cache::flush();
        $this->travelTo(CarbonImmutable::parse('2026-11-02 09:00:00', 'UTC'));
        $this->fakeIntakeTelegram();
        config()->set('accounts.automated_plan_change_enabled', true);
        config()->set('accounts.dynamic_plans_enabled', true);
        config()->set('starlink_helper.provider_sync.mode', 'live');
        config()->set('accounts.provider_fixed_plan_sync_mode', 'live');

        $this->employee = $this->user(User::ROLE_EMPLOYEE);
        $this->employee->forceFill(['account_scope_mode' => 'restricted'])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $this->employee->id, 'classification_id' => $this->north->id, 'granted_at' => now()])->save();
        $this->employee = $this->employee->fresh();

        foreach (['A' => [100, self::SKU_A, 11500], 'B' => [null, self::SKU_B, 13000], 'C' => [200, self::SKU_C, 15000]] as $name => [$gb, $sku, $sell]) {
            $this->plans[$name] = $this->plan($name, $gb, $sku, $sell);
        }
        $this->n1->forceFill(['acc_number' => 'ACC-101-1', 'financial_value_amount' => '65',
            'commercial_plan_id' => $this->plans['A'][0]->id, 'commercial_plan_price_id' => $this->plans['A'][1]->id,
            // Linked well before any read here, or every sync would be held as
            // a read the account changed after.
            'updated_at' => now()->subHour()])->saveQuietly();

        // A sync before anything changed: the line reads A, and the binding
        // has nothing to do — the steady state every case starts from.
        $this->syncRead(self::SKU_A)->assertOk();
        $this->assertSame(['unchanged', 'existing_price_preserved'], $this->lastBinding());
        $this->travel(1)->minutes();
        $this->request = $this->planChange('PLN0101', 'A', 'B');
    }

    // ---- a finished change ---------------------------------------------------

    public function test_a_change_verified_by_its_claimant_does_not_hold_a_later_sync_for_ever(): void
    {
        $execution = $this->verifiedChange();
        app(SubmissionStatusService::class)->change($this->user(User::ROLE_ADMIN), $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->request->fresh()->status);
        $this->assertSame([$this->plans['B'][0]->id, $this->plans['B'][1]->id], $this->planOf());

        // A day later somebody moves the line to C by hand on Starlink. The
        // sync that reads it is the only way LEVANT learns it.
        $this->travel(1)->days();
        $this->syncRead(self::SKU_C)->assertOk();

        $this->assertSame(['applied', 'exact_reviewed_signature'], $this->lastBinding());
        $this->assertSame([$this->plans['C'][0]->id, $this->plans['C'][1]->id], $this->planOf());
        $bound = DB::table('audit_events')->where('action', 'account.fixed_plan_bound_from_provider_read')->latest('id')->first();
        $this->assertNotNull($bound);
        $this->assertSame($this->plans['B'][0]->id, json_decode((string) $bound->metadata, true)['previous']['commercial_plan_id']);
        // The finished execution is evidence and stays exactly as it was.
        $this->assertSame($execution, $this->executionState($execution['id']));
    }

    public function test_a_change_the_sync_itself_verifies_holds_that_sync_only(): void
    {
        $claimed = $this->claimToB();
        $this->report($claimed['id'], 'verification_unknown')->assertOk();
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        // A proof must be read after the claim.
        $this->travel(10)->seconds();

        // The binding is decided before the sync confirms the execution, so
        // the sync that proves it still sees it unresolved.
        $this->syncRead(self::SKU_B, $claimed['correlation_id'])->assertOk();
        $this->assertSame(['held', 'plan_change_owned'], $this->lastBinding());
        $this->assertSame(['verified', 1], [Execution::query()->findOrFail($claimed['row'])->state, (int) Execution::query()->findOrFail($claimed['row'])->active_slot]);
        $this->assertSame([$this->plans['B'][0]->id, $this->plans['B'][1]->id], $this->planOf());

        // The next sync of the same line finds the account already where it is.
        $this->travel(1)->minutes();
        $this->syncRead(self::SKU_B)->assertOk();
        $this->assertSame(['unchanged', 'existing_price_preserved'], $this->lastBinding());

        $this->travel(1)->days();
        $this->syncRead(self::SKU_C)->assertOk();
        $this->assertSame(['applied', 'exact_reviewed_signature'], $this->lastBinding());
        $this->assertSame([$this->plans['C'][0]->id, $this->plans['C'][1]->id], $this->planOf());
    }

    public function test_a_finished_change_still_holds_a_reading_taken_no_later_than_its_verification(): void
    {
        // A package-only (legacy) execution: verifying it does not touch the
        // account, so the account's own "changed after the read" gate cannot
        // stand in for this one. The read map then names B for the line.
        $id = $this->claimLegacy()->json('execution.id');
        $this->report($id, 'verified')->assertOk();
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        $verifiedAt = CarbonImmutable::instance(Execution::query()->where('public_id', $id)->sole()->verified_at);
        $this->assertSame([$this->plans['A'][0]->id, $this->plans['A'][1]->id], $this->planOf(), 'a legacy verification leaves the plan alone');

        // `verified_at` is stored to the second, so a read inside that second
        // may have preceded it.
        $this->travel(1)->seconds();
        foreach (['before' => $verifiedAt->subSeconds(20), 'the same second' => $verifiedAt->addMilliseconds(500)] as $label => $observedAt) {
            $this->syncRead(self::SKU_B, observedAt: $observedAt)->assertOk();
            $this->assertSame(['held', 'plan_change_owned'], $this->lastBinding(), $label);
            $this->assertSame([$this->plans['A'][0]->id, $this->plans['A'][1]->id], $this->planOf(), $label);
        }

        // Control: read the second after the verification, the line binds.
        $this->travel(5)->seconds();
        $this->syncRead(self::SKU_B, observedAt: $verifiedAt->addSecond())->assertOk();
        $this->assertSame(['applied', 'exact_reviewed_signature'], $this->lastBinding());
        $this->assertSame([$this->plans['B'][0]->id, $this->plans['B'][1]->id], $this->planOf());
    }

    public function test_a_verified_execution_without_its_verification_time_still_holds(): void
    {
        // Both verification paths stamp `verified_at`. A row without one has no
        // time to release a reading against, so it holds rather than guessing.
        $execution = $this->verifiedChange();
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        DB::table('intake_plan_change_executions')->where('id', $execution['id'])->update(['verified_at' => null]);

        $this->travel(1)->days();
        $this->syncRead(self::SKU_C)->assertOk();
        $this->assertSame(['held', 'plan_change_owned'], $this->lastBinding());
        $this->assertSame([$this->plans['B'][0]->id, $this->plans['B'][1]->id], $this->planOf());
    }

    public function test_a_refused_execution_never_held_the_line(): void
    {
        $claimed = $this->claimToB();
        $this->report($claimed['id'], 'refused')->assertOk();
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        $this->assertNull(Execution::query()->findOrFail($claimed['row'])->active_slot);

        $this->travel(1)->days();
        $this->syncRead(self::SKU_C)->assertOk();
        $this->assertSame(['applied', 'exact_reviewed_signature'], $this->lastBinding());
    }

    // ---- what still holds ----------------------------------------------------

    /** @return iterable<string, array{string}> */
    public static function unfinished(): iterable
    {
        yield 'granted, a write may be in flight' => ['claimed'];
        yield 'of unknown outcome' => ['verification_unknown'];
        yield 'scheduled for the next cycle' => ['scheduled'];
        // Fail closed: a state added later must not release the line by default.
        yield 'a state this code does not know' => ['superseded_by_a_future_state'];
    }

    #[DataProvider('unfinished')]
    public function test_an_unfinished_execution_holds_every_later_sync(string $state): void
    {
        $claimed = $state === 'scheduled' ? $this->claimToB('next_cycle') : $this->claimToB();
        if (in_array($state, ['verification_unknown', 'scheduled'], true)) {
            $this->report($claimed['id'], $state)->assertOk();
        } elseif ($state !== 'claimed') {
            if (DB::getDriverName() === 'mysql') {
                // `intake_plan_exec_state_chk` refuses a state it does not list;
                // this guards the day a migration widens it.
                $this->markTestSkipped('MySQL refuses an unlisted execution state (intake_plan_exec_state_chk).');
            }
            DB::table('intake_plan_change_executions')->where('id', $claimed['row'])->update(['state' => $state]);
        }
        // Only the execution may hold here: the request is marked done
        // directly, the way a completion racing the write could leave it.
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        // The state decides, not a time: even a stray verification time (a
        // hand repair) does not release an execution that is not verified.
        DB::table('intake_plan_change_executions')->where('id', $claimed['row'])->update(['verified_at' => now()->subHour()]);
        $before = $this->executionState($claimed['row']);
        $this->assertSame([$state, 1], [$before['state'], $before['active_slot']]);

        $this->travel(1)->days();
        $this->syncRead(self::SKU_C)->assertOk();

        $this->assertSame(['held', 'plan_change_owned'], $this->lastBinding());
        $this->assertSame([$this->plans['A'][0]->id, $this->plans['A'][1]->id], $this->planOf());
        $this->assertSame($before, $this->executionState($claimed['row']), 'a sync that is not the target proves nothing');
        $this->assertSame(0, DB::table('audit_events')->where('action', 'account.fixed_plan_bound_from_provider_read')->count());
    }

    public function test_an_older_finished_change_does_not_hide_a_newer_unfinished_one(): void
    {
        $this->verifiedChange();
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        // The sync after the change reads the line on B.
        $this->travel(1)->minutes();
        $this->syncRead(self::SKU_B)->assertOk();
        $this->assertSame(['unchanged', 'existing_price_preserved'], $this->lastBinding());
        $this->travel(1)->hours();
        $this->request = $this->planChange('PLN0102', 'B', 'C');
        $this->withToken($this->token())->postJson(self::CLAIM, $this->claimBody('B', 'C'))->assertCreated();
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();

        $this->travel(1)->days();
        $this->syncRead(self::SKU_A)->assertOk();
        $this->assertSame(['held', 'plan_change_owned'], $this->lastBinding());
        $this->assertSame([$this->plans['B'][0]->id, $this->plans['B'][1]->id], $this->planOf());
    }

    public function test_a_pending_request_still_holds_after_its_execution_is_verified(): void
    {
        $this->verifiedChange();
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $this->request->fresh()->status);

        $this->travel(1)->days();
        $this->syncRead(self::SKU_C)->assertOk();
        $this->assertSame(['held', 'plan_change_owned'], $this->lastBinding());
        $this->assertSame([$this->plans['B'][0]->id, $this->plans['B'][1]->id], $this->planOf());
    }

    // ---- the read-only diagnostic --------------------------------------------

    public function test_the_diagnostic_confirms_only_a_hold_nothing_but_the_finished_change_explains(): void
    {
        $this->verifiedChange();
        app(SubmissionStatusService::class)->change($this->user(User::ROLE_ADMIN), $this->request->fresh(), IntakeSubmission::STATUS_DONE, null, false);
        $verifiedAt = CarbonImmutable::parse(Execution::query()->sole()->verified_at);

        // A day later the line reads C. Shadow records the read without
        // binding it, which leaves LEVANT where the old rule left production.
        $this->travel(1)->days();
        config()->set('accounts.provider_fixed_plan_sync_mode', 'shadow');
        $this->syncRead(self::SKU_C)->assertOk();
        $this->assertSame(['shadow', 'would_bind_fixed_plan'], $this->lastBinding());
        config()->set('accounts.provider_fixed_plan_sync_mode', 'live');

        // A held run on a read inside the verification's second proves nothing:
        // the new rule would hold it too.
        $this->recordHeldRun($verifiedAt->addMilliseconds(400));
        $this->assertSame(ProviderFixedPlanBindingHolds::NOT_CONFIRMED, $this->holdsRow()['evidence']);

        // The old rule's answer to a read a day after the verification.
        $this->travel(1)->minutes();
        $this->recordHeldRun(CarbonImmutable::now()->subSeconds(5));
        $before = $this->tables();
        $report = app(ProviderFixedPlanBindingHolds::class)->build();
        $this->assertSame($before, $this->tables(), 'the diagnostic wrote nothing');
        $row = collect($report['rows'])->firstWhere('account_id', $this->n1->id);
        $this->assertSame(ProviderFixedPlanBindingHolds::RELEASED_BY_FIX, $row['hold']);
        $this->assertSame([], $row['held_now_by']);
        $this->assertSame(ProviderFixedPlanBindingHolds::CONFIRMED_HELD, $row['evidence']);
        $this->assertSame([true, 'bind-b', 'bind-c'], [$row['plan_difference'], $row['current_plan_key'], $row['mapped_plan_key']]);
        $this->assertSame([['verified', 'plan', 'client']], array_map(static fn (array $e): array => [$e['state'], $e['kind'], $e['verified_via']], $row['executions']));
        $this->assertSame(1, $report['counts']['released_confirmed_held_with_plan_difference']);
        // Ids, states, times and plan keys — nothing that names the account.
        $this->assertSame(['account_id', 'hold', 'held_now_by', 'executions', 'pending_requests', 'last_binding', 'evidence', 'plan_difference', 'current_plan_key', 'mapped_plan_key'], array_keys($row));

        // A later sync with the binding off evaluated nothing: its `disabled`
        // marker does not hide the last answer that was evaluated.
        $this->travel(1)->minutes();
        config()->set('accounts.provider_fixed_plan_sync_mode', 'off');
        $this->syncRead(self::SKU_C)->assertOk();
        $this->assertSame(['disabled', 'fixed_plan_sync_disabled'], $this->lastBinding());
        config()->set('accounts.provider_fixed_plan_sync_mode', 'live');
        $this->assertSame(ProviderFixedPlanBindingHolds::CONFIRMED_HELD, $this->holdsRow()['evidence']);

        // A request that moved after the run could have held it.
        $this->travel(1)->minutes();
        $this->request->forceFill(['updated_at' => now()])->save();
        $this->assertSame(ProviderFixedPlanBindingHolds::NOT_CONFIRMED, $this->holdsRow()['evidence']);

        // The command, both views, writes nothing either.
        $before = $this->tables();
        $this->assertSame(0, Artisan::call('accounts:fixed-plan-binding-holds', ['--json' => true]));
        $this->assertSame(1, json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['counts'][ProviderFixedPlanBindingHolds::RELEASED_BY_FIX]);
        $this->artisan('accounts:fixed-plan-binding-holds')->expectsOutputToContain('Read-only — nothing was written')->assertSuccessful();
        $this->assertSame($before, $this->tables());
    }

    public function test_a_held_run_a_since_deleted_request_may_have_caused_is_not_confirmed(): void
    {
        $this->finishedChangeReadOnB();
        // A second request is filed; a real sync is held by it while pending.
        $this->travel(1)->hours();
        $pending = $this->planChange('PLN0103', 'B', 'C');
        $this->travel(1)->minutes();
        $this->syncRead(self::SKU_C)->assertOk();
        $this->assertSame(['held', 'plan_change_owned'], $this->lastBinding());
        // Afterwards the request is soft-deleted.
        $this->travel(1)->minutes();
        $pending->delete();
        $this->assertSoftDeleted($pending);

        $row = $this->holdsRow();
        // Present: a deleted request owns nothing — the account is released.
        $this->assertSame([ProviderFixedPlanBindingHolds::RELEASED_BY_FIX, [], 0], [$row['hold'], $row['held_now_by'], $row['pending_requests']]);
        // History: it was pending while that run held, so the hold is unproven.
        $this->assertSame(ProviderFixedPlanBindingHolds::NOT_CONFIRMED, $row['evidence']);

        // Control: a run the old rule alone held, after the deletion, is confirmed…
        $this->travel(1)->minutes();
        $this->recordHeldRun(CarbonImmutable::now()->subSeconds(5));
        $this->assertSame(ProviderFixedPlanBindingHolds::CONFIRMED_HELD, $this->holdsRow()['evidence']);
        // …and a request filed after that run could not have held it.
        $this->travel(1)->minutes();
        $later = $this->planChange('PLN0104', 'B', 'C');
        $later->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        $this->assertSame(ProviderFixedPlanBindingHolds::CONFIRMED_HELD, $this->holdsRow()['evidence']);

        // A request that moved while a run was still in progress — after it
        // started, before it completed — may have held it.
        $this->travel(1)->minutes();
        // Written directly: Eloquent would stamp `updated_at` with the save's time.
        DB::table('intake_submissions')->where('id', $later->id)->update(['updated_at' => now()->subSeconds(5)]);
        $this->assertSame(now()->subSeconds(5)->format('Y-m-d H:i:s'), (string) DB::table('intake_submissions')->where('id', $later->id)->value('updated_at'));
        $this->recordHeldRun(CarbonImmutable::now()->subSeconds(20), CarbonImmutable::now()->subSeconds(10));
        $this->assertSame(ProviderFixedPlanBindingHolds::NOT_CONFIRMED, $this->holdsRow()['evidence']);
    }

    public function test_a_held_run_an_execution_then_in_flight_may_have_caused_is_not_confirmed(): void
    {
        $this->finishedChangeReadOnB();
        // A second change is granted; its request is closed; a real sync is
        // held by the execution in flight.
        $this->travel(1)->hours();
        $this->request = $this->planChange('PLN0102', 'B', 'C');
        $id = (string) $this->withToken($this->token())->postJson(self::CLAIM, $this->claimBody('B', 'C'))->assertCreated()->json('execution.id');
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        $this->travel(1)->minutes();
        $this->syncRead(self::SKU_B)->assertOk();
        $this->assertSame(['held', 'plan_change_owned'], $this->lastBinding());
        // Then Starlink refuses the write and the execution gives up its slot.
        $this->travel(1)->minutes();
        $this->report($id, 'refused')->assertOk();
        $this->assertSame(['refused', null], [Execution::query()->where('public_id', $id)->value('state'), Execution::query()->where('public_id', $id)->value('active_slot')]);

        $row = $this->holdsRow();
        $this->assertSame(ProviderFixedPlanBindingHolds::RELEASED_BY_FIX, $row['hold']);
        $this->assertSame(ProviderFixedPlanBindingHolds::NOT_CONFIRMED, $row['evidence']);

        // Control: a run the old rule alone held, after the refusal, is confirmed.
        $this->travel(1)->minutes();
        $this->recordHeldRun(CarbonImmutable::now()->subSeconds(5));
        $this->assertSame(ProviderFixedPlanBindingHolds::CONFIRMED_HELD, $this->holdsRow()['evidence']);

        // A row with no time to place it counts as possibly during the run.
        DB::table('intake_plan_change_executions')->where('public_id', $id)->update(['updated_at' => null]);
        $this->assertSame(ProviderFixedPlanBindingHolds::NOT_CONFIRMED, $this->holdsRow()['evidence']);
    }

    public function test_the_diagnostic_keeps_what_still_holds_apart_and_lists_no_refused_execution(): void
    {
        // n1: finished, and the sync after it already found the line on B.
        $this->verifiedChange();
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        $this->travel(1)->minutes();
        $this->syncRead(self::SKU_B)->assertOk();
        // n2: a write still in flight, its request done; s1: finished, but its
        // request still pending; s2: refused, which never held anything.
        $this->executionRow($this->n2, 'claimed', IntakeSubmission::STATUS_DONE);
        $this->executionRow($this->s1, 'verified', IntakeSubmission::STATUS_PENDING);
        $this->executionRow($this->s2, 'refused', IntakeSubmission::STATUS_DONE);
        // n3: verified, but its time is missing — the binding holds it, so the
        // diagnostic must not call it released.
        $n3 = $this->account('103', $this->northPlace);
        $this->executionRow($n3, 'verified', IntakeSubmission::STATUS_DONE, untimed: true);
        // A deleted pending request holds nothing: neither the binding nor the
        // diagnostic reads it (requests are soft-deleted).
        $deleted = $this->planChange('PLN0199', 'B', 'C');
        $deleted->delete();
        $this->assertSoftDeleted($deleted);

        $rows = collect(app(ProviderFixedPlanBindingHolds::class)->build()['rows'])->keyBy('account_id');

        $this->assertSame([$this->n1->id, $this->n2->id, $this->s1->id, $n3->id], $rows->keys()->sort()->values()->all());
        $this->assertSame([ProviderFixedPlanBindingHolds::STILL_OWNED, ['verification_time_missing']], [$rows[$n3->id]['hold'], $rows[$n3->id]['held_now_by']]);
        $this->assertSame(0, $rows[$this->n1->id]['pending_requests']);
        $this->assertSame([ProviderFixedPlanBindingHolds::RELEASED_BY_FIX, ProviderFixedPlanBindingHolds::NOT_CONFIRMED, false],
            [$rows[$this->n1->id]['hold'], $rows[$this->n1->id]['evidence'], $rows[$this->n1->id]['plan_difference']]);
        $this->assertSame([ProviderFixedPlanBindingHolds::STILL_OWNED, ['unfinished_execution'], null],
            [$rows[$this->n2->id]['hold'], $rows[$this->n2->id]['held_now_by'], $rows[$this->n2->id]['evidence']]);
        $this->assertSame([ProviderFixedPlanBindingHolds::STILL_OWNED, ['pending_request'], 1],
            [$rows[$this->s1->id]['hold'], $rows[$this->s1->id]['held_now_by'], $rows[$this->s1->id]['pending_requests']]);
    }

    // ---- helpers -------------------------------------------------------------

    /** A verified change, its request done, and the sync after it reading the line on B. */
    private function finishedChangeReadOnB(): void
    {
        $this->verifiedChange();
        $this->request->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        $this->travel(1)->minutes();
        $this->syncRead(self::SKU_B)->assertOk();
        $this->assertSame(['unchanged', 'existing_price_preserved'], $this->lastBinding());
    }

    /** The run a live sync recorded before the fix, now, for a read taken at `$observedAt`: held as plan_change_owned. */
    private function recordHeldRun(CarbonImmutable $observedAt, ?CarbonImmutable $startedAt = null): void
    {
        $run = (array) DB::table('provider_sync_runs')->where('starlink_account_id', $this->n1->id)->orderByDesc('id')->first();
        unset($run['id']);
        $result = json_decode((string) $run['result'], true);
        $result['fixed_plan_binding'] = ['state' => 'held', 'reason' => 'plan_change_owned', 'applied' => false];
        DB::table('provider_sync_runs')->insert(['client_operation_id' => (string) Str::uuid(), 'mode' => 'live', 'result' => json_encode($result),
            'observed_at' => $observedAt->utc()->format('Y-m-d H:i:s'), 'started_at' => ($startedAt ?? CarbonImmutable::now())->utc()->format('Y-m-d H:i:s'), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now()] + $run);
    }

    /** @return array<string,mixed> */
    private function holdsRow(): array
    {
        return collect(app(ProviderFixedPlanBindingHolds::class)->build()['rows'])->firstWhere('account_id', $this->n1->id);
    }

    /** @return array<string, string> every table the diagnostic reads, fingerprinted */
    private function tables(): array
    {
        $out = [];
        foreach (['starlink_accounts', 'intake_plan_change_executions', 'intake_submissions', 'provider_sync_runs', 'account_provider_plan_readings', 'audit_events'] as $table) {
            $out[$table] = md5(json_encode(DB::table($table)->orderBy(DB::raw('1'))->get()->all()));
        }

        return $out;
    }

    private function executionRow(StarlinkAccount $account, string $state, string $requestStatus, bool $untimed = false): void
    {
        $reference = 'PLN'.$account->account_number;
        $submission = IntakeSubmission::create(['reference' => $reference, 'command' => 'plan_change', 'identifier_type' => 'account_number',
            'identifier_value' => (string) $account->account_number, 'sender_telegram_id' => '880100', 'status' => $requestStatus,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED, 'priority' => 'normal', 'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited']]);
        DB::table('intake_plan_change_executions')->insert(['public_id' => (string) Str::uuid(), 'correlation_id' => (string) Str::uuid(),
            'submission_id' => $submission->id, 'submission_reference' => $reference, 'command_revision' => 0, 'current_package' => '100gb',
            'target_package' => 'unlimited', 'starlink_account_id' => $account->id, 'account_number' => (string) $account->account_number,
            'state' => $state, 'active_slot' => $state === 'refused' ? null : 1, 'claimed_at' => now(), 'lease_expires_at' => now()->addMinutes(5),
            'verified_at' => $state === 'verified' && ! $untimed ? now() : null, 'verified_via' => $state === 'verified' ? 'client' : null,
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return array{id: int, state: string, active_slot: ?int, verified_at: ?string, verified_via: ?string} */
    private function verifiedChange(): array
    {
        $claimed = $this->claimToB();
        $this->report($claimed['id'], 'verified')->assertOk();
        $state = $this->executionState($claimed['row']);
        $this->assertSame(['verified', 1, 'client'], [$state['state'], $state['active_slot'], $state['verified_via']]);
        $this->assertNotNull($state['verified_at']);

        return $state;
    }

    /** @return array{id: string, correlation_id: string, row: int} */
    private function claimToB(string $timing = 'immediate'): array
    {
        if ($timing === 'next_cycle') {
            config()->set('accounts.dynamic_plan_scheduled_writes_enabled', true);
            $this->plans['B'][0]->forceFill(['plan_change_next_cycle_enabled' => true])->save();
            $payload = $this->request->payload;
            $payload['commercial_selection']['plan_change_timing'] = 'next_cycle';
            $this->request->forceFill(['payload' => $payload])->save();
        }
        $response = $this->withToken($this->token())->postJson(self::CLAIM, $this->claimBody('A', 'B', $timing))->assertCreated();

        return ['id' => (string) $response->json('execution.id'), 'correlation_id' => (string) $response->json('execution.correlation_id'),
            'row' => (int) Execution::query()->where('public_id', $response->json('execution.id'))->value('id')];
    }

    private function claimLegacy(): TestResponse
    {
        $this->request->forceFill(['payload' => ['current_package' => '100gb', 'target_package' => 'unlimited']])->save();

        return $this->withToken($this->token())->postJson(self::CLAIM, $this->evidence() + [
            'request_reference' => $this->request->reference, 'command_revision' => 0,
            'current_package' => '100gb', 'target_package' => 'unlimited',
            'current_product_id' => self::SKU_A, 'target_product_id' => self::SKU_B,
            'service_line_id' => 'SL-101-1', 'subscription_reference_id' => 'SUB-101-1',
        ])->assertCreated();
    }

    /** @return array<string,mixed> */
    private function claimBody(string $from, string $to, string $timing = 'immediate'): array
    {
        [$current] = $this->plans[$from];
        [$target, $price] = $this->plans[$to];

        return $this->evidence() + [
            'request_reference' => $this->request->reference, 'command_revision' => 0,
            'current_plan_id' => $current->id, 'target_plan_id' => $target->id,
            'current_product_id' => $this->sku($from), 'target_product_id' => $this->sku($to),
            'service_line_id' => 'SL-101-1', 'subscription_reference_id' => 'SUB-101-1',
            'eligibility' => ['observed_at' => now()->toISOString(), 'timing' => $timing,
                'effective_at' => $timing === 'next_cycle' ? now()->addMonth()->toISOString() : null,
                'active' => true, 'is_paused' => false, 'is_suspended' => false,
                'pending_product_id' => null, 'delayed_product_id' => null],
        ];
    }

    private function planChange(string $reference, string $from, string $to): IntakeSubmission
    {
        [$current] = $this->plans[$from];
        [$target, $price] = $this->plans[$to];

        return IntakeSubmission::create([
            'reference' => $reference, 'command' => 'plan_change', 'identifier_type' => 'account_number', 'identifier_value' => '101',
            'sender_telegram_id' => '880100', 'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED, 'priority' => 'normal',
            'payload' => ['current_plan_id' => $current->id, 'target_plan_id' => $target->id,
                'current_plan_name' => $current->name_ar, 'target_plan_name' => $target->name_ar,
                'commercial_selection' => ['plan_id' => $target->id, 'price_id' => $price->id, 'currency' => 'USD',
                    'minor_unit_exponent' => 2, 'sell_price_minor' => $price->sell_price_minor,
                    'plan_name_ar' => $target->name_ar, 'plan_change_timing' => 'immediate']],
        ]);
    }

    private function report(string $id, string $outcome): TestResponse
    {
        return $this->withToken($this->token())->postJson(self::CLAIM.'/'.$id.'/result', ['outcome' => $outcome]);
    }

    /** A clean read of the line on `$sku`, with the explicit no-data-pool evidence a fixed SKU binds from. */
    private function syncRead(string $sku, ?string $correlation = null, ?CarbonImmutable $observedAt = null): TestResponse
    {
        $payload = [
            'snapshot_version' => 1,
            'client_operation_id' => (string) Str::uuid(),
            'extension_version' => '0.20.0',
            'observed_at' => ($observedAt ?? now()->subSeconds(5))->toISOString(),
            'account' => ['provider_account_reference' => 'ACC-101-1', 'account_name' => 'NORTH', 'account_name_source' => 'provider_account'],
            'alias_evidence' => $this->evidence()['alias_evidence'],
            'service_line' => [
                'service_line_id' => 'SL-101-1', 'account_reference_id' => 'ACC-101-1', 'terminal_status' => 'selected',
                'terminal' => ['dish_serial_number' => '4PBA00000101', 'kit_number' => null, 'user_terminal_id' => null],
                'subscription' => ['product_id' => $sku, 'product_description' => 'Provider subscription', 'subscription_reference_id' => 'SUB-101-1',
                    'active' => true, 'is_suspended' => false, 'is_paused' => false, 'is_standby' => false, 'is_standby_pending' => false,
                    'delayed_product_id' => null, 'data_pool_id' => null, 'delayed_data_pool_id' => null, 'consume_from_pool' => false],
            ],
            'data_pool' => null,
            'billing' => null,
            'billing_contacts' => null,
            'read_errors' => [],
        ] + ($correlation === null ? [] : ['correlation_id' => $correlation]);

        return $this->withToken($this->token())->postJson('/api/starlink/operations/provider-sync', $payload);
    }

    /** @return array{0: ?string, 1: ?string} the binding the latest completed sync of n1 recorded */
    private function lastBinding(): array
    {
        $run = ProviderSyncRun::query()->where('starlink_account_id', $this->n1->id)->where('status', ProviderSyncRun::STATUS_COMPLETED)->latest('id')->firstOrFail();
        $binding = $run->result['fixed_plan_binding'] ?? [];

        return [$binding['state'] ?? null, $binding['reason'] ?? null];
    }

    /** @return array{0: ?int, 1: ?int} */
    private function planOf(): array
    {
        $account = $this->n1->fresh();

        return [$account->commercial_plan_id === null ? null : (int) $account->commercial_plan_id,
            $account->commercial_plan_price_id === null ? null : (int) $account->commercial_plan_price_id];
    }

    /** @return array{id: int, state: string, active_slot: ?int, verified_at: ?string, verified_via: ?string} */
    private function executionState(int $id): array
    {
        $row = DB::table('intake_plan_change_executions')->where('id', $id)->first(['id', 'state', 'active_slot', 'verified_at', 'verified_via']);

        return ['id' => (int) $row->id, 'state' => (string) $row->state, 'active_slot' => $row->active_slot === null ? null : (int) $row->active_slot,
            'verified_at' => $row->verified_at === null ? null : (string) $row->verified_at, 'verified_via' => $row->verified_via];
    }

    /** @return array{0: CommercialPlan, 1: CommercialPlanPrice} */
    private function plan(string $name, ?int $gb, string $sku, int $sell): array
    {
        $plan = CommercialPlan::forceCreate(['key' => 'bind-'.strtolower($name), 'name_ar' => 'باقة '.$name, 'data_allowance_gb' => $gb, 'is_unlimited' => $gb === null,
            'status' => 'active', 'visible_in_plan_change' => true, 'plan_change_immediate_enabled' => true]);
        $product = ProviderProduct::forceCreate(['product_id' => $sku, 'region_code' => 'CY', 'product_type' => ProviderProduct::TYPE_SUBSCRIPTION_PLAN,
            'data_allowance_gb' => $gb, 'is_unlimited' => $gb === null, 'classified_by_user_id' => $this->employee->id, 'classified_at' => now()]);
        CommercialPlanProductMap::create(['commercial_plan_id' => $plan->id, 'provider_product_id' => $product->id, 'region_code' => 'CY', 'direction' => 'both']);
        $price = CommercialPlanPrice::create(['commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => $sell, 'billing_cycle' => 'monthly', 'effective_from' => now()->subDay()]);
        (new ProviderFixedPlanReadMap)->forceFill(['base_product_id' => $sku, 'family' => 'subscription', 'recurring_blocks' => [],
            'commercial_plan_id' => $plan->id, 'commercial_plan_price_id' => $price->id, 'approved_currency' => 'USD',
            'enabled' => true, 'reviewed_by_user_id' => $this->employee->id, 'reviewed_at' => now()->subDay(), 'valid_from' => now()->subDay()])->save();

        return [$plan, $price];
    }

    private function sku(string $plan): string
    {
        return ['A' => self::SKU_A, 'B' => self::SKU_B, 'C' => self::SKU_C][$plan];
    }

    /** @return array{alias_evidence: list<array{source: string, email: string}>} */
    private function evidence(): array
    {
        return ['alias_evidence' => [['source' => 'auth_user', 'email' => 'ahmadsyria101@shamstar.site']]];
    }

    private function token(): string
    {
        $this->app['auth']->forgetGuards();

        return $this->employee->createToken('ops', [PairingService::OPERATIONS_ABILITY], now()->addDay())->plainTextToken;
    }
}
