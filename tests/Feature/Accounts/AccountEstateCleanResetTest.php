<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountEstateCleanResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Emptying the estate without destroying the company's financial history.
 *
 * ## The two halves
 *
 * Every account goes. The hierarchy is kept for exactly the classifications
 * named and deleted for every other. The point of the tests below is that the
 * second half cannot quietly widen: a typo, a missing id, or a dry run that
 * mutates would each be unrecoverable on a real estate.
 *
 * ## What must survive, and why it does
 *
 * Provider billing is the supplier's real payment history.
 * `provider_billing_entries.starlink_account_id` is `nullOnDelete()`, so
 * deleting an account releases the link and leaves the record — the ACC
 * snapshot, the amount and the invoice batches were always historical facts
 * rather than views onto the account row. The service never touches those
 * tables, and the tests assert the rows are still there afterwards with the
 * link released.
 */
final class AccountEstateCleanResetTest extends TestCase
{
    use RefreshDatabase;

    private AccountEstateCleanResetService $service;

    /** @var array<string,Classification> */
    private array $classifications = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(AccountEstateCleanResetService::class);

        // Three to keep, two to drop.
        foreach (['keep-a', 'keep-b', 'keep-c', 'drop-a', 'drop-b'] as $name) {
            $this->classifications[$name] = Classification::query()->create(['name' => $name]);
        }

        foreach ($this->classifications as $name => $classification) {
            // forceFill: the parent keys are guarded on these models, because
            // moving a branch is a deliberate service-layer act rather than a
            // mass-assignable field.
            $entity = new Entity;
            $entity->forceFill([
                'classification_id' => $classification->id,
                'name' => $name.'-entity',
                'name_normalized' => $name.'-entity',
            ])->save();

            $place = new DistributionPlace;
            $place->forceFill([
                'entity_id' => $entity->id,
                'name' => $name.'-place',
                'name_normalized' => $name.'-place',
            ])->save();
        }
    }

    /** @return list<int> */
    private function keepIds(): array
    {
        return [
            (int) $this->classifications['keep-a']->id,
            (int) $this->classifications['keep-b']->id,
            (int) $this->classifications['keep-c']->id,
        ];
    }

    private function account(string $number, ?Classification $classification = null): StarlinkAccount
    {
        $account = new StarlinkAccount;
        $account->forceFill([
            'account_number' => $number,
            'device_type' => 'standard',
            'classification_id' => $classification?->id,
        ])->save();

        return $account->fresh();
    }

    private function entry(?StarlinkAccount $account): ProviderBillingEntry
    {
        $entry = new ProviderBillingEntry;
        $entry->forceFill([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'starlink_account_id' => $account?->id,
            'acc_snapshot' => 'ACC-'.Str::random(6),
            'billing_account' => 'bg.6',
            'amount_usd' => '55.00',
            'billing_month' => '2026-09',
            'due_date' => '2026-09-06',
            'paid_on' => '2026-09-08',
            'match_state' => ProviderBillingEntry::MATCHED,
            'recorded_by_user_id' => User::factory()->create()->id,
            'recorded_at' => now(),
        ])->save();

        return $entry->fresh();
    }

    // ---- the dry run changes nothing -------------------------------------------

    public function test_a_plan_mutates_nothing_at_all(): void
    {
        $this->account('100', $this->classifications['drop-a']);
        $this->entry(null);

        $before = [
            'accounts' => DB::table('starlink_accounts')->count(),
            'classifications' => DB::table('classifications')->count(),
            'entities' => DB::table('entities')->count(),
            'places' => DB::table('distribution_places')->count(),
            'entries' => DB::table('provider_billing_entries')->count(),
        ];

        $plan = $this->service->plan($this->keepIds());

        $this->assertSame(1, $plan['accounts_to_delete']);
        $this->assertCount(3, $plan['classifications_to_keep']);
        $this->assertCount(2, $plan['classifications_to_delete']);

        foreach ($before as $table => $count) {
            $this->assertSame($count, match ($table) {
                'accounts' => DB::table('starlink_accounts')->count(),
                'classifications' => DB::table('classifications')->count(),
                'entities' => DB::table('entities')->count(),
                'places' => DB::table('distribution_places')->count(),
                'entries' => DB::table('provider_billing_entries')->count(),
            }, "the dry run changed {$table}");
        }
    }

    // ---- the guard against a typo ----------------------------------------------

    /**
     * Exactly three, because the destructive half is "delete every
     * classification you did NOT name".
     *
     * Dropping one id from the list silently widens the deletion and there is
     * no undo, so the count the owner stated is required rather than assumed.
     */
    public function test_it_refuses_any_count_other_than_three(): void
    {
        $keep = $this->keepIds();

        foreach ([[], [$keep[0]], [$keep[0], $keep[1]], [...$keep, (int) $this->classifications['drop-a']->id]] as $bad) {
            try {
                $this->service->plan($bad);
                $this->fail('accepted '.count($bad).' ids');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('exactly 3', $e->getMessage());
            }
        }
    }

    public function test_duplicates_do_not_pad_the_count(): void
    {
        // Three arguments, one classification. Counting the raw list would let
        // `--keep-classification=5` three times wipe everything else.
        $id = (int) $this->classifications['keep-a']->id;

        $this->expectException(InvalidArgumentException::class);
        $this->service->plan([$id, $id, $id]);
    }

    public function test_it_refuses_an_id_that_does_not_exist(): void
    {
        $keep = $this->keepIds();
        $keep[2] = 999999;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('999999');

        $this->service->plan($keep);
    }

    // ---- the reset itself -------------------------------------------------------

    public function test_every_account_is_deleted_whatever_its_classification(): void
    {
        $this->account('100', $this->classifications['keep-a']);
        $this->account('200', $this->classifications['drop-a']);
        $this->account('300');   // no classification at all

        $this->service->execute($this->keepIds());

        $this->assertSame(0, DB::table('starlink_accounts')->count());
    }

    public function test_the_kept_hierarchy_survives_whole(): void
    {
        $this->service->execute($this->keepIds());

        foreach (['keep-a', 'keep-b', 'keep-c'] as $name) {
            $classification = $this->classifications[$name];

            $this->assertDatabaseHas('classifications', ['id' => $classification->id]);
            $this->assertSame(
                1,
                DB::table('entities')->where('classification_id', $classification->id)->count(),
                "{$name} lost its entity",
            );
        }

        // One Place per kept branch here: each survives because its own Entity
        // is kept. Origin is not what decides it — a Place assigned to a kept
        // Entity survives too, which the shared-Place tests below cover.
        $this->assertSame(3, DB::table('distribution_places')->count());
    }

    public function test_the_obsolete_hierarchy_is_gone(): void
    {
        $dropA = $this->classifications['drop-a'];
        $dropB = $this->classifications['drop-b'];

        $this->service->execute($this->keepIds());

        $this->assertDatabaseMissing('classifications', ['id' => $dropA->id]);
        $this->assertDatabaseMissing('classifications', ['id' => $dropB->id]);
        $this->assertSame(3, DB::table('classifications')->count());
        $this->assertSame(3, DB::table('entities')->count());
    }

    // ---- what must survive ------------------------------------------------------

    /**
     * The single most important assertion in this file.
     *
     * The supplier was really paid. Those records are the company's financial
     * history and they must outlive an account reset — which they do because
     * the foreign key is `nullOnDelete()`, not because anything here is careful
     * about them.
     */
    // ---- a Place is kept by its ASSIGNMENTS, not by where it was created ----

    /*
     * `distribution_places.entity_id` is the Entity a Place was CREATED under.
     * The Entities it may actually serve live in
     * `entity_distribution_place_assignments`, and a GLOBAL master-data manager
     * may link across Classifications (`EntityPlaceAssignmentService` guards
     * that refusal with `! $global`).
     *
     * So a Place created under a doomed Classification can be in daily use by
     * one of the three being kept. The first version of this command read the
     * origin column as ownership and deleted it, together with the kept
     * branch's assignment — removing part of a hierarchy the owner explicitly
     * asked to preserve, with no undo.
     */

    public function test_a_place_shared_into_a_kept_classification_survives_whole(): void
    {
        $droppedEntity = $this->entityOf('drop-a');
        $keptEntity = $this->entityOf('keep-a');

        $shared = $this->placeUnder($droppedEntity, 'المستودع المشترك', 'SHARED');
        $this->assign($keptEntity, $shared);

        $this->service->execute($this->keepIds());

        // The Place itself: same row, not a copy.
        $fresh = DistributionPlace::query()->find($shared->id);
        $this->assertNotNull($fresh, 'a Place a kept branch still uses was deleted');
        $this->assertSame('SHARED', $fresh->public_code, 'the Place was re-created rather than kept');
        $this->assertSame('المستودع المشترك', $fresh->name);

        // Its origin moved to the kept Entity, because the column is NOT NULL
        // and restricts — it could not simply be released.
        $this->assertSame((int) $keptEntity->id, (int) $fresh->entity_id);

        // The relationship the kept branch depends on is still there.
        $this->assertDatabaseHas('entity_distribution_place_assignments', [
            'entity_id' => $keptEntity->id,
            'distribution_place_id' => $shared->id,
        ]);

        // The dead branch's own relationship to it is gone, with the branch.
        $this->assertDatabaseMissing('entity_distribution_place_assignments', [
            'entity_id' => $droppedEntity->id,
        ]);
        $this->assertDatabaseMissing('entities', ['id' => $droppedEntity->id]);
        $this->assertDatabaseMissing('classifications', ['id' => $this->classifications['drop-a']->id]);
    }

    public function test_a_kept_place_loses_only_its_dropped_assignment(): void
    {
        // Origin is already safe; it is the extra relationship that has to go.
        $keptEntity = $this->entityOf('keep-b');
        $droppedEntity = $this->entityOf('drop-b');

        $place = $this->placeUnder($keptEntity, 'مستودع الشمال', 'NORTH1');
        $this->assign($droppedEntity, $place);

        $this->service->execute($this->keepIds());

        $fresh = DistributionPlace::query()->find($place->id);
        $this->assertNotNull($fresh);
        $this->assertSame(
            (int) $keptEntity->id,
            (int) $fresh->entity_id,
            'a Place whose origin was never in danger should not have been re-anchored',
        );

        $this->assertDatabaseHas('entity_distribution_place_assignments', [
            'entity_id' => $keptEntity->id,
            'distribution_place_id' => $place->id,
        ]);
        $this->assertDatabaseMissing('entity_distribution_place_assignments', [
            'entity_id' => $droppedEntity->id,
            'distribution_place_id' => $place->id,
        ]);
    }

    public function test_a_place_no_kept_branch_uses_is_deleted(): void
    {
        // The control. Without it, "keep everything" would pass the two above
        // while quietly abandoning the command's actual job.
        $droppedEntity = $this->entityOf('drop-a');
        $orphan = $this->placeUnder($droppedEntity, 'مستودع مهجور', 'ORPHAN');

        $this->service->execute($this->keepIds());

        $this->assertDatabaseMissing('distribution_places', ['id' => $orphan->id]);
        $this->assertDatabaseMissing('entity_distribution_place_assignments', [
            'distribution_place_id' => $orphan->id,
        ]);
    }

    public function test_the_dry_run_counts_shared_places_the_way_the_execute_treats_them(): void
    {
        /*
         * The dry run is the production safety barrier. If it says "3 places
         * kept" while the execute keeps a different set, reading it before
         * pressing --execute proves nothing.
         *
         * Fixture: five classifications each with one Entity and one Place
         * (each Place gets an origin assignment from `DistributionPlace::booted`),
         * plus the three cases above.
         */
        $shared = $this->placeUnder($this->entityOf('drop-a'), 'المستودع المشترك', 'SHARED');
        $this->assign($this->entityOf('keep-a'), $shared);

        $keptOrigin = $this->placeUnder($this->entityOf('keep-b'), 'مستودع الشمال', 'NORTH1');
        $this->assign($this->entityOf('drop-b'), $keptOrigin);

        $orphan = $this->placeUnder($this->entityOf('drop-a'), 'مستودع مهجور', 'ORPHAN');

        $before = [
            'places' => DB::table('distribution_places')->count(),
            'assignments' => DB::table('entity_distribution_place_assignments')->count(),
        ];
        $this->assertSame(8, $before['places']);
        $this->assertSame(10, $before['assignments']);

        $plan = $this->service->plan($this->keepIds());

        // 3 fixture places under kept entities + the kept-origin one + the shared one.
        $this->assertSame(5, $plan['places_to_keep']);
        // 2 fixture places under dropped entities + the orphan.
        $this->assertSame(3, $plan['places_to_delete']);
        // Only the shared Place: kept by an assignment, origin dying.
        $this->assertSame(1, $plan['places_to_reanchor']);
        // Every assignment with a dying end: 3 origin rows under dropped
        // entities, plus drop-a -> shared and drop-b -> kept-origin.
        $this->assertSame(5, $plan['place_assignments_to_delete']);

        // And the plan changed nothing.
        $this->assertSame($before['places'], DB::table('distribution_places')->count());
        $this->assertSame($before['assignments'], DB::table('entity_distribution_place_assignments')->count());
        $this->assertSame(
            (int) $this->entityOf('drop-a')->id,
            (int) DistributionPlace::query()->find($shared->id)->entity_id,
            'the dry run re-anchored a Place',
        );
        $this->assertDatabaseHas('distribution_places', ['id' => $orphan->id]);

        // The execute then carries out exactly that plan.
        $applied = $this->service->execute($this->keepIds());
        $this->assertSame($plan['places_to_keep'], $applied['places_to_keep']);
        $this->assertSame($plan['places_to_delete'], $applied['places_to_delete']);
        $this->assertSame($plan['places_to_reanchor'], $applied['places_to_reanchor']);
        $this->assertSame(5, DB::table('distribution_places')->count());
        $this->assertSame(5, DB::table('entity_distribution_place_assignments')->count());
    }

    private function entityOf(string $classificationName): Entity
    {
        return Entity::query()
            ->where('classification_id', $this->classifications[$classificationName]->id)
            ->firstOrFail();
    }

    private function placeUnder(Entity $entity, string $name, string $publicCode): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill([
            'entity_id' => $entity->id,
            'name' => $name,
            'name_normalized' => $name,
            'public_code' => $publicCode,
        ])->save();

        return $place->fresh();
    }

    private function assign(Entity $entity, DistributionPlace $place): void
    {
        EntityDistributionPlaceAssignment::query()->create([
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ]);
    }

    public function test_provider_billing_history_survives_with_its_link_released(): void
    {
        $account = $this->account('100', $this->classifications['drop-a']);
        $linked = $this->entry($account);
        $unlinked = $this->entry(null);

        $this->service->execute($this->keepIds());

        $this->assertSame(2, DB::table('provider_billing_entries')->count(), 'financial history was deleted');

        $row = ProviderBillingEntry::query()->find($linked->id);
        $this->assertNotNull($row, 'the linked payment was deleted with its account');
        $this->assertNull($row->starlink_account_id, 'the released link was not nulled');

        // The historical facts that never referenced the account row.
        $this->assertSame($linked->acc_snapshot, $row->acc_snapshot);
        $this->assertSame('55.00', (string) $row->amount_usd);

        $this->assertNotNull(ProviderBillingEntry::query()->find($unlinked->id));
    }

    public function test_users_and_their_permissions_survive(): void
    {
        $user = User::factory()->create();
        $before = DB::table('users')->count();

        $this->service->execute($this->keepIds());

        $this->assertSame($before, DB::table('users')->count());
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    /**
     * The Telegram configuration is not estate data and must outlive the reset.
     *
     * The owner named it beside provider billing history and users, and it is
     * the item on that list with no obvious protection: `intake_bot_admins` and
     * `intake_groups` reference only `users` (`nullOnDelete`), so nothing about
     * them is reachable from a classification and nothing here deletes them.
     *
     * That is a property of the CURRENT delete list rather than a guarantee, and
     * the delete list is the thing this workstream edits. Asserted here so that
     * widening it to "clear the intake tables too" fails instead of silently
     * unregistering every bot administrator and every group route — a state the
     * bot reports by going quiet, which reads exactly like an outage.
     */
    public function test_the_telegram_configuration_survives(): void
    {
        $admin = DB::table('intake_bot_admins')->insertGetId([
            'telegram_id' => '90210',
            'name' => 'مشرف البوت',
            'is_active' => true,
            'can_manage_senders' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $group = DB::table('intake_groups')->insertGetId([
            'name' => 'مجموعة التفعيل',
            'telegram_chat_id' => '-1001234567890',
            'thread_new_activation' => 42,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->service->execute($this->keepIds());

        $this->assertDatabaseHas('intake_bot_admins', ['id' => $admin, 'telegram_id' => '90210']);
        $this->assertDatabaseHas('intake_groups', [
            'id' => $group,
            'telegram_chat_id' => '-1001234567890',
            'thread_new_activation' => 42,
        ]);
    }

    public function test_a_scope_grant_into_a_deleted_branch_goes_with_it(): void
    {
        /*
         * `user_scope_grants` cascades, and that is the safe direction: a grant
         * into a classification that no longer exists authorises nothing, and
         * leaving it behind is the one outcome that could widen permissions
         * later if an id were ever reused.
         */
        $user = User::factory()->create();

        // Through the model, not a raw insert: `scope_key` is derived in
        // booted() and is the column the uniqueness index is built on.
        $keptGrant = $this->grant($user, (int) $this->classifications['keep-a']->id);
        $droppedGrant = $this->grant($user, (int) $this->classifications['drop-a']->id);

        $this->service->execute($this->keepIds());

        $this->assertDatabaseHas('user_scope_grants', ['id' => $keptGrant]);
        $this->assertDatabaseMissing('user_scope_grants', ['id' => $droppedGrant]);
    }

    // ---- the two foreign keys that RESTRICT account deletion ---------------------

    /**
     * The FK path that actually blocks a reset, exercised rather than reasoned about.
     *
     * `activation_data_entry_tasks.starlink_account_id` and
     * `intake_activation_jobs.starlink_account_id` both `restrictOnDelete`, so
     * an estate carrying either would refuse `DELETE FROM starlink_accounts`
     * outright. Everything else about this command could be correct and the
     * reset would still fail on a real estate at the last step.
     *
     * The two are handled differently on purpose, and the difference is the
     * nullability of the column rather than a preference:
     *
     *   - the task's column is NOT NULL, so the row cannot outlive its account
     *     and is deleted;
     *   - the job's column IS nullable, so the link is released and the job
     *     survives — an activation job records that somebody requested a device
     *     and what happened, which stays true after the account row is gone.
     */
    public function test_a_restricting_data_entry_task_does_not_block_the_reset(): void
    {
        $account = $this->account('700', $this->classifications['drop-a']);
        $job = $this->activationJob($account);

        $taskId = DB::table('activation_data_entry_tasks')->insertGetId([
            'activation_job_id' => $job,
            'starlink_account_id' => $account->id,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->service->execute($this->keepIds());

        $this->assertSame(0, DB::table('starlink_accounts')->count(), 'the restricting task blocked the delete');
        $this->assertDatabaseMissing('activation_data_entry_tasks', ['id' => $taskId]);
    }

    public function test_an_activation_job_survives_with_its_account_link_released(): void
    {
        $account = $this->account('701', $this->classifications['drop-a']);
        $job = $this->activationJob($account);

        $plan = $this->service->execute($this->keepIds());

        $this->assertSame(1, $plan['activation_jobs_to_unlink'], 'the plan did not see the linked job');

        $row = DB::table('intake_activation_jobs')->find($job);
        $this->assertNotNull($row, 'the activation job was deleted with its account');
        $this->assertNull($row->starlink_account_id, 'the link was not released');

        // The history the row exists to carry is untouched.
        $this->assertSame('4PBA000000701CT', $row->identifier_value);
    }

    public function test_a_conversation_narrowed_to_a_dropped_classification_is_released_and_ended(): void
    {
        /*
         * An Operator chose `drop-a` before its branch (owner, 2026-10-21), and
         * the column RESTRICTs. Released alone it would read as "nothing
         * chosen" and offer every branch the Operator still holds, so the
         * conversation is also expired — it restarts rather than continuing
         * into a Classification nobody chose. The control is a conversation
         * narrowed to a kept Classification, untouched.
         */
        $dropped = $this->conversationNarrowedTo('9001', $this->classifications['drop-a']);
        $kept = $this->conversationNarrowedTo('9002', $this->classifications['keep-a']);

        $this->service->execute($this->keepIds());

        $released = DB::table('intake_conversations')->find($dropped);
        $this->assertNull($released->selected_classification_id);
        $this->assertTrue(now()->greaterThanOrEqualTo($released->expires_at), 'the released conversation can still be answered');

        $untouched = DB::table('intake_conversations')->find($kept);
        $this->assertSame((int) $this->classifications['keep-a']->id, (int) $untouched->selected_classification_id);
        $this->assertTrue(now()->lessThan($untouched->expires_at));
    }

    private function conversationNarrowedTo(string $chat, Classification $classification): int
    {
        return DB::table('intake_conversations')->insertGetId([
            'telegram_id' => $chat,
            'command' => 'new_activation',
            'step' => 'routing_entity',
            'collected' => '[]',
            'expires_at' => now()->addMinutes(30),
            'selected_classification_id' => $classification->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Minimal rows, built by hand.
     *
     * The workflow that normally produces these needs Telegram deliveries and
     * action tokens; none of that is what this file is testing. What matters is
     * that a row exists holding the restricting foreign key.
     */
    private function activationJob(StarlinkAccount $account): int
    {
        $party = DB::table('intake_parties')->insertGetId([
            'name' => 'party',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $submission = DB::table('intake_submissions')->insertGetId([
            'command' => 'new',
            'identifier_type' => 'serial',
            'identifier_value' => '4PBA000000'.$account->account_number.'CT',
            'holder_name' => 'holder',
            'device_type' => 'standard',
            'sender_telegram_id' => '12345',
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('intake_activation_jobs')->insertGetId([
            'submission_id' => $submission,
            'attempt_number' => 1,
            'starlink_account_id' => $account->id,
            'intake_party_id' => $party,
            'classification_name_snapshot' => 'snapshot',
            'device_type' => 'standard',
            'package' => 'standard',
            'identifier_type' => 'serial',
            'identifier_value' => '4PBA000000'.$account->account_number.'CT',
            'customer_name' => 'customer',
            'entity' => 'entity',
            'distribution_place' => 'place',
            'status' => 'activated',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function grant(User $user, int $classificationId): int
    {
        $grant = new UserScopeGrant;
        $grant->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classificationId,
            'granted_at' => now(),
        ])->save();

        return (int) $grant->id;
    }

    // ---- the command surface ----------------------------------------------------

    public function test_the_dry_run_refuses_a_place_it_could_not_re_anchor(): void
    {
        /*
         * The preflight, and the reason target resolution runs during `plan()`
         * rather than only inside the transaction.
         *
         * A Place kept by an assignment needs a kept Entity to hang off, and
         * `places_parent_name_unique` is `(entity_id, name_normalized)` — so a
         * kept Entity that already has its own Place of that name is not a
         * usable target. If resolution happened only at execute time, this
         * estate would produce a dry run that reads perfectly and then an
         * execute that stops partway through the operator's one destructive
         * run, with no undo and no warning.
         */
        $keptEntity = $this->entityOf('keep-a');
        $droppedEntity = $this->entityOf('drop-a');

        // The kept branch already has its own "المستودع".
        $this->placeUnder($keptEntity, 'المستودع', 'KEPTWH');

        // And a different Place of the same name, created under the dying
        // branch, is assigned to that same kept Entity.
        $shared = $this->placeUnder($droppedEntity, 'المستودع', 'DROPWH');
        $this->assign($keptEntity, $shared);

        try {
            $this->service->plan($this->keepIds());
            $this->fail('the dry run accepted a plan the execute could not carry out');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString((string) $shared->id, $e->getMessage());
            $this->assertStringContainsString('resolve the duplicate', $e->getMessage());
        }

        // And it refused without touching anything.
        $this->assertDatabaseHas('distribution_places', [
            'id' => $shared->id,
            'entity_id' => $droppedEntity->id,
        ]);
    }

    public function test_two_places_of_one_name_competing_for_one_target_are_refused(): void
    {
        /*
         * The hole a per-Place database check cannot see.
         *
         * Nothing is written until the execute, so when two orphaned Places
         * share a `name_normalized` and are both assigned to ONE kept Entity,
         * each candidate query finds that Entity free and both resolve to it.
         * The execute writes the first and the second violates
         * `places_parent_name_unique`. The transaction keeps the data safe —
         * but the dry run told the operator the plan would run, which is the
         * one promise it exists to make.
         */
        $keptEntity = $this->entityOf('keep-a');

        $first = $this->placeUnder($this->entityOf('drop-a'), 'المستودع', 'WH1');
        $this->assign($keptEntity, $first);

        $second = $this->placeUnder($this->entityOf('drop-b'), 'المستودع', 'WH2');
        $this->assign($keptEntity, $second);

        try {
            $this->service->plan($this->keepIds());
            $this->fail('the dry run promised a plan whose second write would be rejected');
        } catch (InvalidArgumentException $e) {
            // The SECOND one is the one with nowhere to go; the first took the
            // only target.
            $this->assertStringContainsString((string) $second->id, $e->getMessage());
            $this->assertStringContainsString('resolve the duplicate', $e->getMessage());
        }

        // Refused without touching anything.
        $this->assertDatabaseHas('distribution_places', [
            'id' => $first->id, 'entity_id' => $this->entityOf('drop-a')->id,
        ]);
        $this->assertDatabaseHas('distribution_places', [
            'id' => $second->id, 'entity_id' => $this->entityOf('drop-b')->id,
        ]);
        $this->assertSame(7, DB::table('distribution_places')->count());
    }

    public function test_two_places_of_one_name_take_different_targets_and_the_preview_holds(): void
    {
        // Same competition, but both Places are assigned to TWO kept branches,
        // so there is a valid answer — and it has to be the same answer the
        // operator read.
        $keptA = $this->entityOf('keep-a');
        $keptB = $this->entityOf('keep-b');

        $first = $this->placeUnder($this->entityOf('drop-a'), 'المستودع', 'WH1');
        $this->assign($keptA, $first);
        $this->assign($keptB, $first);

        $second = $this->placeUnder($this->entityOf('drop-b'), 'المستودع', 'WH2');
        $this->assign($keptA, $second);
        $this->assign($keptB, $second);

        $plan = $this->service->plan($this->keepIds());
        $this->assertSame(2, $plan['places_to_reanchor']);

        // Deterministic: Places by id, candidate Entities by id. The first
        // Place takes the lowest kept Entity; the second finds that pair
        // reserved and moves to the next one it is actually assigned to.
        $preview = collect($plan['reanchor_places'])->keyBy('place_id');
        $this->assertSame((int) $keptA->id, $preview[$first->id]['to_entity_id']);
        $this->assertSame((int) $keptB->id, $preview[$second->id]['to_entity_id']);

        $this->service->execute($this->keepIds());

        $firstFresh = DistributionPlace::query()->find($first->id);
        $secondFresh = DistributionPlace::query()->find($second->id);

        // Both survive as the same rows.
        $this->assertNotNull($firstFresh);
        $this->assertNotNull($secondFresh);
        $this->assertSame('WH1', $firstFresh->public_code);
        $this->assertSame('WH2', $secondFresh->public_code);

        // They landed apart, and exactly where the preview said.
        $this->assertNotSame((int) $firstFresh->entity_id, (int) $secondFresh->entity_id);
        $this->assertSame($preview[$first->id]['to_entity_id'], (int) $firstFresh->entity_id);
        $this->assertSame($preview[$second->id]['to_entity_id'], (int) $secondFresh->entity_id);

        // And every kept relationship is still there.
        foreach ([[$keptA, $first], [$keptB, $first], [$keptA, $second], [$keptB, $second]] as [$entity, $place]) {
            $this->assertDatabaseHas('entity_distribution_place_assignments', [
                'entity_id' => $entity->id,
                'distribution_place_id' => $place->id,
            ]);
        }
    }

    public function test_the_dry_run_names_every_place_it_would_re_anchor(): void
    {
        // A re-anchor is invisible in the counts: the Place stays, its id and
        // public code stay, and only the branch it hangs off moves. The
        // operator approving the run has to be able to see which branch.
        $shared = $this->placeUnder($this->entityOf('drop-a'), 'المستودع المشترك', 'SHARED');
        $this->assign($this->entityOf('keep-a'), $shared);

        $this->artisan('accounts:clean-reset', [
            '--keep-classification' => array_map('strval', $this->keepIds()),
        ])
            ->expectsOutputToContain('places re-anchored:')
            ->expectsOutputToContain('Places that WILL be re-anchored (kept)')
            ->expectsOutputToContain('المستودع المشترك')
            ->expectsOutputToContain('keep-a-entity')
            ->assertSuccessful();

        // Still a dry run.
        $this->assertDatabaseHas('distribution_places', [
            'id' => $shared->id,
            'entity_id' => $this->entityOf('drop-a')->id,
        ]);
    }

    public function test_the_command_is_a_dry_run_by_default(): void
    {
        $this->account('100', $this->classifications['drop-a']);
        $keep = $this->keepIds();

        $this->artisan('accounts:clean-reset', [
            '--keep-classification' => array_map('strval', $keep),
        ])->assertSuccessful();

        $this->assertSame(1, DB::table('starlink_accounts')->count(), 'the default run deleted data');
        $this->assertSame(5, DB::table('classifications')->count());
    }

    public function test_the_command_deletes_only_with_the_explicit_flag(): void
    {
        $this->account('100', $this->classifications['drop-a']);

        $this->artisan('accounts:clean-reset', [
            '--keep-classification' => array_map('strval', $this->keepIds()),
            '--execute' => true,
        ])->assertSuccessful();

        $this->assertSame(0, DB::table('starlink_accounts')->count());
        $this->assertSame(3, DB::table('classifications')->count());
    }

    public function test_the_command_fails_on_a_bad_keep_set_without_touching_anything(): void
    {
        $this->account('100', $this->classifications['drop-a']);

        $this->artisan('accounts:clean-reset', [
            '--keep-classification' => ['999999', '888888', '777777'],
            '--execute' => true,
        ])->assertFailed();

        $this->assertSame(1, DB::table('starlink_accounts')->count());
        $this->assertSame(5, DB::table('classifications')->count());
    }
}
