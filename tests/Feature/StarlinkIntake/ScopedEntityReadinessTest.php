<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundReadinessService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * One incomplete branch stops that branch, and nothing else.
 *
 * ## The production failure
 *
 * `intake:verify-entity-bound-readiness` reported 900 places clean, 26 senders
 * clean and twelve Entities with `active_assignments = 0`. A sender then filed a
 * New Activation for a branch that was not one of the twelve — active, with an
 * active assignment to an active Distribution Place that had a public code — and
 * the bot answered that the service was unavailable for technical reasons, with
 * `entity_without_selectable_place` in the reason list.
 *
 * The refusal was true about the estate and false about the request. The gate
 * asked `report()['ready']`, which is a single boolean over every Entity anybody
 * may submit for, so twelve unrelated branches refused all of them. And an
 * Entity is created active and placeless — `MasterDataService::createEntity()`
 * writes no place and cannot — so adding a branch through the admin UI turned
 * New Activation off for the whole estate until somebody assigned it a place.
 *
 * ## The rule now
 *
 * A request is judged against the branch it names: live, uncached, and only
 * that branch. The estate-wide audit is unchanged and still fails on all twelve
 * — an Entity nobody can file for is a real fault an operator has to repair,
 * whether or not anybody tried to file for it today. What changed is that the
 * audit no longer answers a question about one request.
 *
 * Each test here breaks exactly one branch and asserts both halves: the broken
 * one is refused, and a healthy one beside it is not. A test that only asserted
 * the refusal would pass just as well if everything were refused, which is the
 * defect it is supposed to catch.
 *
 * ## What "broken" means since 2026-10-20
 *
 * A branch with no selectable Place is no longer broken: the owner ruled that
 * the Entity is the lowest mandatory level of a destination and a Place is
 * optional metadata, so such a branch files with no Place and the audit lists
 * it as a notice (`EntityBoundReadinessService::ENTITY_WITHOUT_PLACE`). The
 * branch fault that remains is a missing public code, so the branch this file
 * breaks loses its code — and its Places are retired as well, because the
 * per-branch answer explains a REFUSED destination, and a request for a branch
 * with no Place named is not refused any more.
 */
final class ScopedEntityReadinessTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private Classification $mine;

    private Entity $healthy;

    private Entity $broken;

    private DistributionPlace $healthyPlace;

    private DistributionPlace $brokenPlace;

    private DistributionPlace $foreignPlace;

    private Entity $foreignEntity;

    private User $healthySender;

    private User $brokenSender;

    private User $supervisor;

    private StarlinkAccount $accountInHealthy;

    private int $identifier = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002',
            'billing_group_topic_id' => 20,
        ])->save();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $foreign = Classification::create(['name' => 'شركة الفرات']);

        $this->healthy = $this->entityFor($this->mine, 'فرع الشمال');
        $this->broken = $this->entityFor($this->mine, 'فرع الجنوب');
        $this->foreignEntity = $this->entityFor($foreign, 'فرع غريب');

        $this->healthyPlace = $this->placeFor($this->healthy, 'مدرسة الزهور');
        $this->placeFor($this->healthy, 'مخزن الشمال');
        $this->brokenPlace = $this->placeFor($this->broken, 'مدرسة النور');
        $this->foreignPlace = $this->placeFor($this->foreignEntity, 'مركز الفرات');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->healthy = $this->healthy->fresh();
        $this->broken = $this->broken->fresh();
        $this->foreignEntity = $this->foreignEntity->fresh();
        $this->healthyPlace = $this->healthyPlace->fresh();
        $this->brokenPlace = $this->brokenPlace->fresh();
        $this->foreignPlace = $this->foreignPlace->fresh();

        $this->healthySender = $this->senderFor($this->healthy, '700100');
        $this->brokenSender = $this->senderFor($this->broken, '700200');
        $this->supervisor = $this->supervisorFor($this->mine, '700300');

        $this->accountInHealthy = $this->accountNumbered('M700', $this->healthy, $this->healthyPlace);

        // Nothing in this file asserts what Telegram received; the notifier runs
        // after a successful write and must not reach the network.
        $this->app->instance(
            IntakeTelegramClient::class,
            $this->fakeIntakeTelegram(),
        );
    }

    // -- 1, 2, 3, 4: a healthy branch beside a broken one ----------------------

    public function test_a_broken_branch_does_not_block_a_healthy_one(): void
    {
        $this->breakTheBrokenBranch();

        $result = $this->fileNewActivation($this->healthySender, $this->healthy, $this->healthyPlace);

        $this->assertNull($result['error'], 'a healthy branch was refused for another branch being incomplete');
        $this->assertNotNull($result['submission']);
        $this->assertSame($this->healthy->id, $result['submission']->entity_id);
        $this->assertSame($this->healthyPlace->id, $result['submission']->distribution_place_id);
    }

    // -- 5: the broken branch is refused, individually -------------------------

    public function test_the_broken_branch_refuses_its_own_sender(): void
    {
        $this->breakTheBrokenBranch();

        $result = $this->fileNewActivation($this->brokenSender, $this->broken, $this->brokenPlace);

        $this->assertSame(SenderRequestSubmissionService::ERR_NOT_READY, $result['error']);
        $this->assertNull($result['submission']);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_the_same_sender_files_again_once_the_branch_is_repaired(): void
    {
        // The control for the test above. A refusal that never lifts is not a
        // scoped gate, it is an outage with extra steps.
        $code = (string) $this->broken->public_code;
        $this->breakTheBrokenBranch();
        $this->assertSame(
            SenderRequestSubmissionService::ERR_NOT_READY,
            $this->fileNewActivation($this->brokenSender, $this->broken, $this->brokenPlace)['error'],
        );

        Entity::query()->whereKey($this->broken->id)->update(['public_code' => $code]);
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->broken->id)
            ->update(['is_active' => true]);

        $this->assertNull($this->fileNewActivation($this->brokenSender, $this->broken, $this->brokenPlace)['error']);
    }

    /**
     * The new boundary, from this file's side: a branch whose Places are all
     * retired is not broken (owner, 2026-10-20). A New Activation that names no
     * Place is filed against it, with no Place and nothing standing in for
     * one; naming the retired Place is still refused, as a Place they may not
     * use and not as an estate fault.
     */
    public function test_a_branch_with_every_place_retired_still_files_without_a_place(): void
    {
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->broken->id)
            ->update(['is_active' => false]);

        $filed = $this->file($this->brokenSender, 'new_activation', [], null, $this->broken->id);
        $named = $this->fileNewActivation($this->brokenSender, $this->broken, $this->brokenPlace);

        $this->assertNull($filed['error'], 'a branch with no Place was refused');
        $this->assertSame($this->broken->id, $filed['submission']->entity_id);
        $this->assertSame($this->mine->id, $filed['submission']->classification_id);
        $this->assertNull($filed['submission']->distribution_place_id);
        $this->assertNull($filed['submission']->distribution_place);
        $this->assertSame(SenderRequestSubmissionService::ERR_PLACE_UNAVAILABLE, $named['error']);
    }

    // -- 6: several authorised branches, one of them broken --------------------

    public function test_a_supervisor_keeps_every_healthy_branch_it_covers(): void
    {
        // One supervisor, two branches, one of them incomplete. The incomplete
        // one is refused and the other is filed — the estate-wide gate refused
        // both, which is what "one broken branch hides the healthy ones" means
        // for somebody who covers a whole classification.
        $this->breakTheBrokenBranch();

        $refused = $this->fileNewActivation($this->supervisor, $this->broken, $this->brokenPlace);
        $filed = $this->fileNewActivation($this->supervisor, $this->healthy, $this->healthyPlace);

        $this->assertSame(SenderRequestSubmissionService::ERR_NOT_READY, $refused['error']);
        $this->assertNull($filed['error'], 'the healthy branch was hidden by the broken one');
        $this->assertSame($this->healthy->id, $filed['submission']->entity_id);
    }

    // -- 7: existing-account requests are a different question -----------------

    public function test_an_existing_account_request_ignores_another_branch_being_broken(): void
    {
        $this->breakTheBrokenBranch();
        $this->assertEstateAuditFails();

        foreach (['fault', 'password_change', 'device_stop', 'device_temporary_stop', 'stopped_device_reactivation'] as $type) {
            $result = $this->fileExistingAccountRequest($this->healthySender, $type);

            $this->assertNull($result['error'], "{$type} was refused because an unrelated branch is incomplete");
            $this->assertSame($this->healthy->id, $result['submission']->entity_id);

            // Closed before the next type, because the duplicate guard is
            // cross-command and one open item per device is real behaviour
            // this test is not about.
            $result['submission']->forceFill(['status' => IntakeSubmission::STATUS_DONE])->save();
        }
    }

    // -- 8: the estate-wide audit is untouched ---------------------------------

    public function test_the_audit_still_reports_the_broken_branch(): void
    {
        $this->breakTheBrokenBranch();

        $report = app(EntityBoundReadinessService::class)->report();
        $failures = array_values(array_filter(
            $report['entities']['failures'],
            fn (array $row): bool => ($row['entity_id'] ?? null) === $this->broken->id,
        ));

        $this->assertFalse($report['ready'], 'the audit stopped reporting a branch nobody can file for');
        $this->assertSame(
            [['entity_id' => $this->broken->id, 'reason' => EntityBoundReadinessService::ENTITY_WITHOUT_CODE]],
            $failures,
        );
        // Its retired Places are a notice beside the failure, never a failure.
        $this->assertContains(
            ['entity_id' => $this->broken->id, 'reason' => EntityBoundReadinessService::ENTITY_WITHOUT_PLACE],
            $report['entities']['notices'],
        );
        // And the healthy branch is not swept up with it.
        $this->assertSame([], array_values(array_filter(
            $report['entities']['failures'],
            fn (array $row): bool => ($row['entity_id'] ?? null) === $this->healthy->id,
        )));

        $this->artisan('intake:verify-entity-bound-readiness')->assertExitCode(1);
    }

    public function test_the_audit_passes_a_whole_estate_that_is_actually_healthy(): void
    {
        // The control for the test above: the audit is still capable of
        // returning ready, so its failure there means something.
        $this->assertTrue(
            app(EntityBoundReadinessService::class)->report()['ready'],
            'the audit refuses an estate with nothing wrong with it',
        );
        $this->artisan('intake:verify-entity-bound-readiness')->assertExitCode(0);
    }

    // -- 9: nothing became selectable ------------------------------------------

    public function test_no_unauthorised_branch_or_place_becomes_selectable(): void
    {
        $this->breakTheBrokenBranch();

        foreach ([
            // A branch in their own classification that they hold no grant for,
            // broken — and the refusal must not say so. A different answer here
            // would confirm the branch exists and what is wrong with it.
            'unauthorised broken branch' => [$this->broken, $this->brokenPlace],
            // The same, healthy, and another classification's entirely.
            'another classification' => [$this->foreignEntity, $this->foreignPlace],
            // Their own branch, somebody else's place.
            'foreign place in my branch' => [$this->healthy, $this->foreignPlace],
        ] as $label => [$entity, $place]) {
            $result = $this->fileNewActivation($this->healthySender, $entity, $place);

            $this->assertSame(
                SenderRequestSubmissionService::ERR_PLACE_UNAVAILABLE,
                $result['error'],
                "[{$label}] answered with something other than the one refusal",
            );
        }

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // -- 10: the assignment table is the authority -----------------------------

    public function test_the_assignment_decides_and_the_place_column_does_not(): void
    {
        // Only the relationship is retired; the branch keeps its code.
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->broken->id)
            ->update(['is_active' => false]);

        // Nothing about the Place changed: it is active, and its own
        // `entity_id` still names the branch. Only the relationship was
        // retired, and that alone is what makes the Place unusable here —
        // read through the column, this request would have been filed with
        // it. It used to make the whole branch unrouteable (ERR_NOT_READY);
        // since 2026-10-20 a Place is optional, so it is the Place that is
        // refused, and the branch is not.
        $place = $this->brokenPlace->fresh();
        $this->assertTrue((bool) $place->is_active);
        $this->assertSame($this->broken->id, (int) $place->entity_id);

        $this->assertSame(
            SenderRequestSubmissionService::ERR_PLACE_UNAVAILABLE,
            $this->fileNewActivation($this->brokenSender, $this->broken, $this->brokenPlace)['error'],
        );
    }

    public function test_a_place_serving_two_branches_keeps_serving_the_other_one(): void
    {
        // The many-to-many, from the other side. One Place, two branches, one
        // relationship retired: the branch that lost it is refused and the
        // branch that kept it files against the very same Place.
        EntityDistributionPlaceAssignment::create([
            'entity_id' => $this->broken->id,
            'distribution_place_id' => $this->healthyPlace->id,
            'is_active' => true,
        ]);
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->broken->id)
            ->where('distribution_place_id', $this->brokenPlace->id)
            ->update(['is_active' => false]);

        $shared = $this->fileNewActivation($this->brokenSender, $this->broken, $this->healthyPlace);
        $retired = $this->fileNewActivation($this->brokenSender, $this->broken, $this->brokenPlace);

        $this->assertNull($shared['error'], 'a shared Place stopped serving a branch it is assigned to');
        $this->assertSame($this->broken->id, $shared['submission']->entity_id);
        $this->assertSame($this->healthyPlace->id, $shared['submission']->distribution_place_id);
        // The retired relationship is refused as a place they may not use —
        // the branch itself is fine, so this is not an estate fault.
        $this->assertSame(SenderRequestSubmissionService::ERR_PLACE_UNAVAILABLE, $retired['error']);
    }

    // -- helpers ---------------------------------------------------------------

    /**
     * The branch this file calls broken, made broken.
     *
     * Its public code is removed — the branch fault that survives the
     * 2026-10-20 ruling — and its Places are retired too, so a request naming
     * one is refused and the per-branch answer has a refusal to explain (see
     * the class note). The assignment is deactivated rather than the Place
     * deleted, because that is the production shape: `active_assignments = 0`
     * with the Places still sitting there.
     */
    private function breakTheBrokenBranch(): void
    {
        Entity::query()->whereKey($this->broken->id)->update(['public_code' => null]);
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->broken->id)
            ->update(['is_active' => false]);
    }

    private function assertEstateAuditFails(): void
    {
        $this->assertFalse(
            app(EntityBoundReadinessService::class)->report()['ready'],
            'the estate audit was meant to fail — otherwise the test proves nothing',
        );
    }

    /** @return array{submission:?IntakeSubmission,error:?string} */
    private function fileNewActivation(User $actor, Entity $entity, DistributionPlace $place): array
    {
        return $this->file($actor, 'new_activation', [], (string) $place->public_code, $entity->id);
    }

    /** @return array{submission:?IntakeSubmission,error:?string} */
    private function fileExistingAccountRequest(User $actor, string $type): array
    {
        return $this->file($actor, $type, [
            'identifier_type' => 'account',
            'identifier_value' => (string) $this->accountInHealthy->account_number,
            'payload' => ['stop_reason' => 'انتهى العقد'],
        ], null, null);
    }

    /**
     * @param  array<string,mixed>  $answers
     * @return array{submission:?IntakeSubmission,error:?string}
     */
    private function file(User $actor, string $type, array $answers, ?string $placeCode, ?int $entityId): array
    {
        $identity = app(RequestInitiatorResolver::class)->fromUser($actor)['identity'];
        $this->assertNotNull($identity, 'the fixture actor has no usable intake identity');

        return app(SenderRequestSubmissionService::class)->submit(
            $identity,
            $type,
            $answers + [
                'identifier_type' => 'device',
                // Distinct per call: the duplicate guard is real behaviour and
                // would refuse the second request in every test below.
                'identifier_value' => sprintf('M1HT%08d', ++$this->identifier),
                'holder_name' => 'Ahmad Ali',
                'device_type' => 'mini',
                'priority' => 'normal',
            ],
            $placeCode,
            null,
            SenderRequestSubmissionService::SOURCE_WEB,
            entityId: $entityId,
        );
    }

    private function entityFor(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function placeFor(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function senderFor(Entity $entity, string $chatId): User
    {
        $user = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => $chatId,
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'entity_id' => $entity->id, 'granted_at' => now(),
        ])->save();

        (new IntakeSender)->forceFill([
            'telegram_id' => $chatId,
            'label' => 'مرسل '.$chatId,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();

        return $user;
    }

    private function supervisorFor(Classification $classification, string $chatId): User
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'telegram_chat_id' => $chatId,
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $classification->id, 'granted_at' => now(),
        ])->save();

        $party = IntakeParty::create(['name' => $classification->name]);
        $party->forceFill(['classification_id' => $classification->id])->save();
        $row = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $classification->id,
            'name' => 'المشرف',
            'telegram_id' => $chatId,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();

        return $user;
    }

    private function accountNumbered(string $number, Entity $entity, DistributionPlace $place): StarlinkAccount
    {
        $account = new StarlinkAccount;
        $account->forceFill([
            'account_number' => $number,
            'device_type' => DeviceType::Mini->value,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ])->save();

        return $account->fresh();
    }
}
