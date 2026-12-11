<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\SubmitAnywhere;

use App\Models\User;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Modules\TelegramAccountLookup\Services\AccountSearchService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Intake\SubmitAnywhereFixture;
use Tests\TestCase;

/**
 * `starlink-intake.requests.submit-anywhere` on the web: the request composer
 * offers and files every destination the permission reaches, through the same
 * `RequestDestinationService` the bot reads — and nothing the person could
 * SEE moves. Filing anywhere is not viewing anywhere: the account table, the
 * account detail, the lookup bot's scope and the Request Center are what
 * they were.
 */
final class SubmitAnywhereWebTest extends TestCase
{
    use EnrolsTwoFactor;
    use RefreshDatabase;
    use SubmitAnywhereFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubmitAnywhere();
    }

    // ---- the composer -----------------------------------------------------------------------

    public function test_the_composer_offers_every_destination_the_permission_reaches_and_no_more(): void
    {
        $this->signInVerified($this->sender);
        $this->assertSame([$this->ea->id], array_column($this->getJson('/api/platform/intake/my-entities')->assertOk()->json('entities'), 'id'));

        $this->grantAnywhere($this->sender);
        $entities = $this->getJson('/api/platform/intake/my-entities')->assertOk()->json('entities');

        $this->assertSame([$this->ea->id, $this->eb->id, $this->eb2->id], array_column($entities, 'id'));
        $eb = $entities[1];
        $this->assertSame([$this->pb1->id, $this->pb2->id], array_column($eb['places'], 'id'));
        // The composer's own shape, and nothing about accounts or people. The
        // Classification's id is there for an Operator's Classification
        // question (owner, 2026-10-21) — a key the form filters branches by.
        $this->assertSame(['id', 'name', 'public_code', 'is_active', 'classification', 'places'], array_keys($eb));
        $this->assertSame(['id', 'name', 'asks_book_number'], array_keys($eb['classification']));
        $this->assertSame($this->b->id, $eb['classification']['id']);
    }

    public function test_a_sender_filing_anywhere_is_not_asked_the_classification(): void
    {
        // The permission reaches two Classifications, and the Sender is still
        // offered the branches of both in one list — their semantics did not
        // change (owner, 2026-10-21). Only an Operator is asked.
        $this->grantAnywhere($this->sender);
        $this->signInVerified($this->sender);

        $this->assertSame([], $this->getJson('/api/platform/intake/my-entities')->assertOk()->json('classifications'));
    }

    public function test_an_operator_filing_anywhere_is_asked_every_classification_it_reaches_their_own_first(): void
    {
        // Operator A serves A alone. With the permission their authority spans
        // A and B — never the inactive C — and the question offers exactly
        // that, theirs first. Without it there is nothing to ask: A alone,
        // which the form selects rather than asks.
        $this->signInVerified($this->operatorA);
        $this->assertSame([$this->a->id], array_column($this->getJson('/api/platform/intake/my-entities')->assertOk()->json('classifications'), 'id'));

        $this->grantAnywhere($this->operatorA);
        $this->assertSame(
            [['id' => $this->a->id, 'name' => $this->a->name], ['id' => $this->b->id, 'name' => $this->b->name]],
            $this->getJson('/api/platform/intake/my-entities')->assertOk()->json('classifications'),
        );

        // Their own first, not the lowest id: Operator B serves B.
        $this->signInVerified($this->operatorB);
        $this->grantAnywhere($this->operatorB);
        $this->assertSame([$this->b->id, $this->a->id], array_column($this->getJson('/api/platform/intake/my-entities')->assertOk()->json('classifications'), 'id'));
        $this->signInVerified($this->operatorA);

        // Chosen B, filed in B — under the named exception, as before, and
        // audited as such: the scope and the Classification it was filed in.
        $filed = $this->postJson('/api/platform/intake/my-requests', [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation',
            'classification_id' => $this->b->id,
            'entity_id' => $this->eb->id,
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ])->assertCreated();
        $request = IntakeSubmission::query()->findOrFail($filed->json('request.id'));
        $this->assertSame([$this->b->id, $this->eb->id], [(int) $request->classification_id, (int) $request->entity_id]);
        $created = AuditEvent::query()->where('action', 'intake.request.created')->latest('id')->firstOrFail()->metadata;
        $this->assertSame(['explicit_anywhere', $this->b->id], [$created['submission_scope'] ?? null, $created['classification_id'] ?? null]);
    }

    public function test_the_web_files_into_the_destination_classification(): void
    {
        $this->grantAnywhere($this->sender);
        $this->signInVerified($this->sender);

        $routed = $this->postJson('/api/platform/intake/my-requests', [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation',
            'entity_id' => $this->eb->id,
            'distribution_place_id' => $this->pb1->id,
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ])->assertCreated();
        $existing = $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'fault',
            'identifier_value' => '2400',
            'priority' => 'normal',
            'problem' => 'لا يوجد اتصال',
        ])->assertCreated();

        foreach ([$routed->json('request.id'), $existing->json('request.id')] as $id) {
            $request = IntakeSubmission::query()->findOrFail($id);
            $this->assertSame([$this->b->id, $this->sender->id], [(int) $request->classification_id, (int) $request->created_by_user_id]);
        }

        // Another Entity's Place is not this Entity's, on the web either.
        $this->postJson('/api/platform/intake/my-requests', [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation',
            'entity_id' => $this->eb->id,
            'distribution_place_id' => $this->pb3->id,
            'identifier_value' => 'M1HT87654321',
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ])->assertStatus(422)->assertJson(['code' => 'place_unavailable']);
    }

    public function test_without_the_permission_the_web_refuses_the_other_classification_alike(): void
    {
        $this->signInVerified($this->sender);

        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'fault', 'identifier_value' => '2400', 'priority' => 'normal', 'problem' => 'لا يوجد اتصال',
        ])->assertStatus(422)->assertJson(['code' => 'account_unavailable']);
        // Exactly the answer for a device that does not exist.
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'fault', 'identifier_value' => '9999', 'priority' => 'normal', 'problem' => 'لا يوجد اتصال',
        ])->assertStatus(422)->assertJson(['code' => 'account_unavailable']);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // ---- D. the Supervisor's package, on the web --------------------------------------------

    public function test_a_supervisors_new_activation_elsewhere_waits_for_that_supervisor(): void
    {
        $this->grantAnywhere($this->supervisorA);
        $this->signInVerified($this->supervisorA);

        $response = $this->postJson('/api/platform/intake/my-requests', [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation',
            'entity_id' => $this->eb->id,
            'distribution_place_id' => $this->pb1->id,
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ])->assertCreated();
        $this->assertFalse($response->json('request.awaits_package_decision'));
        $id = (int) $response->json('request.id');
        $this->assertNotSame([], array_filter($this->callbacksTo(self::SUPERVISOR_B), fn (string $data): bool => str_contains($data, ':'.$id.':')));

        // Committing it themselves is refused like a request that is not theirs.
        $this->postJson("/api/platform/intake/my-requests/{$id}/activation-package", ['package' => 'unlimited', 'revision' => 0])
            ->assertNotFound()->assertJson(['code' => 'request_not_found']);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, IntakeSubmission::query()->findOrFail($id)->approval_status);

        // The control: their own Classification's waits for THEIR choice.
        $own = $this->postJson('/api/platform/intake/my-requests', [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation',
            'entity_id' => $this->ea->id,
            'distribution_place_id' => $this->pa->id,
            'identifier_value' => 'M1HT87654321',
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ])->assertCreated();
        $this->assertTrue($own->json('request.awaits_package_decision'));
    }

    public function test_a_supervisor_cannot_approve_on_the_web_what_they_filed_elsewhere(): void
    {
        $this->grantAnywhere($this->supervisorA);
        $request = $this->fileForAccount(self::SUPERVISOR_A, 'menu:stop', '2400');
        $this->signInAs($this->supervisorA);
        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()]);

        // The same answer as a request that does not exist.
        $this->postJson("/api/platform/requests/{$request->id}/approve", ['revision' => 0])->assertNotFound();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $request->fresh()->approval_status);

        // The control: B's Supervisor can.
        $this->signInAs($this->supervisorB);
        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()]);
        $this->postJson("/api/platform/requests/{$request->id}/approve", ['revision' => 0])->assertOk();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $request->fresh()->approval_status);
    }

    // ---- K. what anybody may SEE does not move ----------------------------------------------

    public function test_the_account_scope_the_table_and_the_lookup_are_unchanged(): void
    {
        foreach ([$this->sender, $this->supervisorA] as $holder) {
            $before = $this->seenBy($holder);

            $this->grantAnywhere($holder);

            $this->assertSame($before, $this->seenBy($holder->fresh()), "{$holder->role}: filing anywhere changed what they see");
            $this->assertNotContains($this->accountB->id, $before['table']);
            $this->assertNotContains($this->accountB->id, $before['lookup']);
        }
    }

    public function test_the_request_center_keeps_its_own_rules(): void
    {
        $this->grantAnywhere($this->sender);
        $this->grantAnywhere($this->supervisorA);
        $this->account('2500', $this->b, $this->eb, $this->pb2);
        // Stops, which wait for a Supervisor: the Supervisor view lists those.
        $filedBySender = $this->fileForAccount(self::SENDER, 'menu:stop', '2400');
        $filedBySupervisor = $this->fileForAccount(self::SUPERVISOR_A, 'menu:stop', '2500');

        // «طلباتي»: the requester keeps sight of what they filed.
        $this->signInAs($this->sender);
        $this->assertContains($filedBySender->id, $this->requestCenterIds('sender'));

        // A's Supervisor's view is A's requests: neither B request is in it.
        $this->signInAs($this->supervisorA);
        $supervised = $this->requestCenterIds('supervisor');
        $this->assertNotContains($filedBySender->id, $supervised);
        $this->assertNotContains($filedBySupervisor->id, $supervised);

        // B's Supervisor's view has both — B decides them.
        $this->signInAs($this->supervisorB);
        $this->assertEqualsCanonicalizing([$filedBySender->id, $filedBySupervisor->id], $this->requestCenterIds('supervisor'));
    }

    /** @return array{scope:array<string,mixed>,table:list<int>,detail:int,lookup:list<int>} */
    private function seenBy(User $user): array
    {
        app(AccountScopeResolver::class)->forget($user);
        app(AccountSearchService::class)->forgetScope($user);
        $scope = app(AccountScopeResolver::class)->resolve($user);
        $this->signInAs($user);

        return [
            'scope' => [$scope->seesEverything, $scope->classificationIds, $scope->entityIds, $scope->placeIds, $scope->accountIds],
            'table' => array_map('intval', array_column((array) $this->getJson('/api/accounts/starlink-accounts')->assertOk()->json('items'), 'id')),
            'detail' => $this->getJson('/api/accounts/starlink-accounts/'.$this->accountB->id)->status(),
            'lookup' => app(AccountSearchService::class)->visibleIds($user),
        ];
    }

    /**
     * Signed in as this person, from a clean session: one test switches
     * people, and a session still carrying the previous person's password
     * hash is logged out on the next request.
     */
    private function signInAs(User $user): void
    {
        $this->flushSession();
        $this->signInVerified($user);
    }

    /** @return list<int> */
    private function requestCenterIds(string $view): array
    {
        return array_map('intval', array_column((array) $this->getJson('/api/platform/requests?view='.$view)->assertOk()->json('items'), 'id'));
    }
}
