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
use App\Modules\Accounts\Services\MasterDataQueryService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The two assignments over HTTP.
 *
 * `AssignmentManagementTest` proves the services behave; this proves an
 * administrator can actually reach them. The engineer's rule is that the
 * feature is incomplete if a multi-branch sender or a shared Place can only be
 * expressed with direct SQL, so the endpoints are the deliverable, not a
 * convenience over one.
 *
 * Everything here sends what a tampered-with frontend could send: an Entity in
 * somebody else's branch, a Place under another company, a caller with no
 * authority at all. The server refuses on its own.
 */
final class AssignmentEndpointsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    private Classification $own;

    private Classification $foreign;

    private Entity $first;

    private Entity $second;

    private Entity $foreignEntity;

    private User $senderUser;

    private IntakeSender $sender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->own = Classification::create(['name' => 'شركة الشام']);
        $this->foreign = Classification::create(['name' => 'شركة الفرات']);

        $this->first = $this->entity($this->own, 'جهة أولى');
        $this->second = $this->entity($this->own, 'جهة ثانية');
        $this->foreignEntity = $this->entity($this->foreign, 'جهة غريبة');

        $this->place($this->first, 'موقع أول');
        $this->place($this->second, 'موقع ثانٍ');
        $this->place($this->foreignEntity, 'موقع غريب');

        $this->senderUser = User::factory()->create(['email' => 'sender@example.test']);
        $this->senderUser->forceFill(['role' => User::ROLE_SENDER])->save();

        (new UserScopeGrant)->forceFill([
            'user_id' => $this->senderUser->id, 'entity_id' => $this->first->id, 'granted_at' => now(),
        ])->save();

        $this->sender = new IntakeSender;
        $this->sender->forceFill([
            'telegram_id' => '700100',
            'label' => 'مرسل',
            'classification_id' => $this->own->id,
            'entity_id' => $this->first->id,
            'user_id' => $this->senderUser->id,
            'is_active' => true,
        ])->save();
    }

    // ---- a sender's branches ---------------------------------------------------------

    public function test_adding_a_branch_returns_a_sender_carrying_both(): void
    {
        $this->freshAdmin();

        $body = $this->postJson("/api/platform/intake/senders/{$this->sender->id}/entities", [
            'entity_id' => $this->second->id,
        ])->assertOk()->json();

        // The response itself has to show both, or an administrator who just
        // added one sees no change and adds it again.
        $this->assertEqualsCanonicalizing(
            [$this->first->id, $this->second->id],
            array_column($body['sender']['entities'], 'id'),
        );
    }

    public function test_adding_a_branch_does_not_revoke_the_other_one(): void
    {
        // The regression the separate verb exists to prevent. `/entity`
        // replaces; if the router or the controller ever pointed the plural
        // path at the singular method, this is what would break.
        $this->freshAdmin();

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/entities", [
            'entity_id' => $this->second->id,
        ])->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->first->id, $this->second->id],
            $this->authorizedEntityIds(),
        );
    }

    public function test_the_replacing_endpoint_still_replaces(): void
    {
        // The other half of the pair. Both verbs must keep their meaning: if
        // `/entity` quietly became additive, a move would leave the old branch
        // behind and nobody would notice until the bot offered it.
        $this->freshAdmin();

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/entity", [
            'entity_id' => $this->second->id,
        ])->assertOk();

        $this->assertSame([$this->second->id], $this->authorizedEntityIds());
    }

    public function test_removing_a_branch_takes_effect_on_the_next_message(): void
    {
        $this->freshAdmin();

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/entities", [
            'entity_id' => $this->second->id,
        ])->assertOk();

        $this->deleteJson("/api/platform/intake/senders/{$this->sender->id}/entities/{$this->first->id}")
            ->assertOk();

        $this->assertSame([$this->second->id], $this->authorizedEntityIds());
    }

    public function test_complete_assignment_sync_is_transactional_and_normalizes_duplicates(): void
    {
        $this->freshAdmin();

        $this->putJson("/api/platform/intake/senders/{$this->sender->id}/entities", [
            'entity_ids' => [$this->second->id, $this->first->id, $this->second->id],
        ])->assertOk();

        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], $this->authorizedEntityIds());
        $this->assertSame(2, UserScopeGrant::query()->where('user_id', $this->senderUser->id)->count());
        $this->assertSame($this->own->id, (int) $this->sender->fresh()->classification_id);
        $this->assertSame($this->first->id, (int) $this->sender->fresh()->entity_id);
    }

    public function test_complete_assignment_sync_rejects_mixed_classifications_and_rolls_back(): void
    {
        $this->freshAdmin();

        $this->putJson("/api/platform/intake/senders/{$this->sender->id}/entities", [
            'entity_ids' => [$this->second->id, $this->foreignEntity->id],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'entities_must_share_classification');

        $this->assertSame([$this->first->id], $this->authorizedEntityIds());
        $this->assertSame($this->first->id, (int) $this->sender->fresh()->entity_id);
        $this->assertSame($this->own->id, (int) $this->sender->fresh()->classification_id);
    }

    public function test_an_admin_cannot_add_an_entity_from_another_classification(): void
    {
        $this->freshAdmin();

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/entities", [
            'entity_id' => $this->foreignEntity->id,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'entities_must_share_classification');

        $this->assertSame([$this->first->id], $this->authorizedEntityIds());
    }

    public function test_an_active_sender_cannot_lose_the_final_assignment(): void
    {
        $this->freshAdmin();

        $this->deleteJson("/api/platform/intake/senders/{$this->sender->id}/entities/{$this->first->id}")
            ->assertStatus(409)
            ->assertJsonPath('code', 'active_sender_requires_entity');
        $this->putJson("/api/platform/intake/senders/{$this->sender->id}/entities", ['entity_ids' => []])
            ->assertStatus(409)
            ->assertJsonPath('code', 'active_sender_requires_entity');

        $this->assertSame([$this->first->id], $this->authorizedEntityIds());
    }

    public function test_removing_a_branch_the_sender_does_not_hold_is_not_found(): void
    {
        $this->freshAdmin();

        $this->deleteJson("/api/platform/intake/senders/{$this->sender->id}/entities/{$this->second->id}")
            ->assertStatus(404)
            ->assertJsonPath('code', 'assignment_not_found');
    }

    public function test_a_caller_without_sender_management_is_refused(): void
    {
        $this->loginFresh('billing@example.test', User::ROLE_BILLING, false);

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/entities", [
            'entity_id' => $this->second->id,
        ])->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        // And nothing happened. A refusal that still writes is worse than no
        // refusal, because it looks safe in the response.
        $this->assertSame([$this->first->id], $this->authorizedEntityIds());
    }

    public function test_a_supervisor_cannot_grant_a_branch_in_another_classification(): void
    {
        $this->supervisorOfOwnBranch('sup@example.test');

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/entities", [
            'entity_id' => $this->foreignEntity->id,
        ])->assertStatus(422);

        $this->assertSame([$this->first->id], $this->authorizedEntityIds());
    }

    // ---- an entity's places -----------------------------------------------------------

    public function test_an_admin_can_share_a_place_with_a_second_entity(): void
    {
        $shared = $this->placeNamed('موقع أول');
        $this->adminOnAccountsApi();

        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $shared->id,
        ])->assertOk()->assertJsonPath('assignment.is_active', true);

        // Asserted through the routing service, not the row: what changed has
        // to be what the bot would offer, or the endpoint wrote something with
        // no effect.
        $this->grant($this->senderUser, $this->second);

        $this->assertContains($shared->id, app(RequestDestinationService::class)
            ->authorizedPlacesFor($this->senderUser->fresh(), $this->second)
            ->pluck('id')->all());
    }

    public function test_the_entity_detail_page_lists_a_place_shared_into_it(): void
    {
        /*
         * The reader that would otherwise have been left on
         * `distribution_places.entity_id`. An administrator who has just shared
         * a Place and then cannot see it on the page has no way to tell whether
         * the share worked.
         */
        $shared = $this->placeNamed('موقع أول');
        $this->adminOnAccountsApi();

        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $shared->id,
        ])->assertOk();

        $children = $this->getJson("/api/accounts/master-data/admin/entities/{$this->second->id}")
            ->assertOk()->json('children');

        $row = collect($children)->firstWhere('id', $shared->id);

        $this->assertNotNull($row, 'the shared place is missing from the entity it was shared into');
        $this->assertTrue($row['is_shared'], 'a place two entities use is not marked as shared');
        $this->assertTrue($row['assignment_is_active']);
    }

    public function test_distribution_place_list_is_bounded_while_detail_reports_every_assigned_entity(): void
    {
        $shared = $this->placeNamed('موقع أول');
        $third = $this->entity($this->own, 'جهة ثالثة');
        $fourth = $this->entity($this->own, 'جهة رابعة');
        $fifth = $this->entity($this->own, 'جهة خامسة');
        $this->adminOnAccountsApi();

        foreach ([$this->second, $third, $fourth, $fifth] as $entity) {
            $this->postJson("/api/accounts/master-data/admin/entities/{$entity->id}/places", [
                'distribution_place_id' => $shared->id,
            ])->assertOk();
        }

        $listRow = collect(
            $this->getJson('/api/accounts/master-data/admin/distribution-places')->assertOk()->json('items'),
        )->firstWhere('id', $shared->id);

        $this->assertNotNull($listRow);
        $this->assertSame(5, $listRow['entities_count']);
        $this->assertCount(3, $listRow['assigned_entities'], 'the list serialized unbounded assignments');
        $this->assertEqualsCanonicalizing(
            [$this->first->id, $this->second->id, $third->id],
            array_column($listRow['assigned_entities'], 'id'),
        );
        $this->assertNotContains(false, array_column($listRow['assigned_entities'], 'assignment_is_active'));

        $detail = $this->getJson("/api/accounts/master-data/admin/distribution-places/{$shared->id}")
            ->assertOk()->json('record');

        $this->assertSame(5, $detail['entities_count']);
        $this->assertEqualsCanonicalizing(
            [$this->first->id, $this->second->id, $third->id, $fourth->id, $fifth->id],
            array_column($detail['assigned_entities'], 'id'),
        );
        $this->assertSame($this->first->id, $detail['entity_id'], 'the compatibility origin remains present');
    }

    public function test_distribution_place_entity_filter_uses_the_assignment_not_the_origin_column(): void
    {
        $shared = $this->placeNamed('موقع أول');
        $this->adminOnAccountsApi();
        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $shared->id,
        ])->assertOk();

        $ids = array_column(
            $this->getJson('/api/accounts/master-data/admin/distribution-places?entity_id='.$this->second->id)
                ->assertOk()->json('items'),
            'id',
        );

        $this->assertContains($shared->id, $ids, 'the legacy entity_id filter hid a valid shared assignment');
    }

    public function test_a_place_with_no_current_assignment_does_not_claim_its_legacy_origin(): void
    {
        $place = $this->placeNamed('موقع أول');
        EntityDistributionPlaceAssignment::query()
            ->where('distribution_place_id', $place->id)
            ->update(['is_active' => false]);
        $this->adminOnAccountsApi();

        $record = $this->getJson("/api/accounts/master-data/admin/distribution-places/{$place->id}")
            ->assertOk()->json('record');

        $this->assertSame(0, $record['entities_count']);
        $this->assertSame($this->first->id, $record['entity_id'], 'legacy origin remains compatibility data');
        $this->assertFalse($record['assigned_entities'][0]['assignment_is_active']);
    }

    public function test_editing_a_shared_place_does_not_change_its_assignments(): void
    {
        $shared = $this->placeNamed('موقع أول');
        $third = $this->entity($this->own, 'جهة ثالثة');
        $this->adminOnAccountsApi();
        foreach ([$this->second, $third] as $entity) {
            $this->postJson("/api/accounts/master-data/admin/entities/{$entity->id}/places", [
                'distribution_place_id' => $shared->id,
            ])->assertOk();
        }

        $this->patchJson("/api/accounts/master-data/admin/distribution-places/{$shared->id}", [
            'name' => 'موقع مشترك محدث',
        ], ['Referer' => 'http://localhost/'])->assertOk();

        $this->assertSame(3, EntityDistributionPlaceAssignment::query()
            ->where('distribution_place_id', $shared->id)
            ->where('is_active', true)
            ->count());
    }

    public function test_distribution_place_list_eager_loads_assignment_entities(): void
    {
        $this->adminOnAccountsApi();
        $page = app(MasterDataQueryService::class)->paginate('distribution-places', ['per_page' => 25]);

        foreach ($page->items() as $place) {
            $this->assertTrue($place->relationLoaded('entityAssignments'));
            $this->assertLessThanOrEqual(3, $place->entityAssignments->count());
            foreach ($place->entityAssignments as $assignment) {
                $this->assertTrue($assignment->is_active);
                $this->assertTrue($assignment->relationLoaded('entity'));
            }
        }
    }

    public function test_a_scoped_manager_can_open_a_place_shared_in_from_another_classification(): void
    {
        $foreignPlace = $this->placeNamed('موقع غريب');
        EntityDistributionPlaceAssignment::create([
            'entity_id' => $this->second->id,
            'distribution_place_id' => $foreignPlace->id,
            'is_active' => true,
        ]);

        $this->supervisorOfOwnBranch('scoped-place@example.test');
        $ids = array_column(
            $this->getJson('/api/accounts/master-data/admin/distribution-places')->assertOk()->json('items'),
            'id',
        );
        $this->assertContains($foreignPlace->id, $ids);
        /*
         * It opens — and shows only the supervisor's own side of it (changed
         * 2026-09-29). This asserted `entities_count: 2`, which counted the
         * other company's branch too, and the record carried that branch's name
         * and origin. A scoped Supervisor is confined to their Classification:
         * the depot being shared with them is not a reason to show them who
         * else uses it. See the confinement tests below.
         */
        $this->getJson("/api/accounts/master-data/admin/distribution-places/{$foreignPlace->id}")
            ->assertOk()
            ->assertJsonPath('record.entities_count', 1)
            ->assertJsonPath('record.assigned_entities.0.id', $this->second->id)
            ->assertJsonCount(1, 'record.assigned_entities');
    }

    // ---- the same relationship from the Place's page --------------------------------------

    public function test_the_place_page_offers_a_global_manager_every_entity_it_does_not_have(): void
    {
        $place = $this->placeNamed('موقع أول');
        $this->adminOnAccountsApi();

        $offered = $this->getJson("/api/accounts/master-data/admin/distribution-places/{$place->id}")
            ->assertOk()->json('linkable_entities');
        $ids = array_column($offered, 'id');

        $this->assertContains($this->second->id, $ids);
        $this->assertContains($this->foreignEntity->id, $ids, 'a global manager may cross Classifications');
        $this->assertNotContains($this->first->id, $ids, 'an entity already linked is offered');
        $this->assertSame('شركة الفرات', collect($offered)->firstWhere('id', $this->foreignEntity->id)['classification_name']);
    }

    public function test_from_the_place_page_an_entity_is_added_removed_and_restored(): void
    {
        // The Place page writes through the Entity routes — the one write path,
        // seen from the other end. Nothing about the Place or the Entity changes.
        $place = $this->placeNamed('موقع أول');
        $this->adminOnAccountsApi();

        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $place->id,
        ])->assertOk();
        $detail = $this->getJson("/api/accounts/master-data/admin/distribution-places/{$place->id}")->assertOk();
        $this->assertTrue(collect($detail->json('record.assigned_entities'))->firstWhere('id', $this->second->id)['assignment_is_active']);
        $this->assertNotContains($this->second->id, array_column($detail->json('linkable_entities'), 'id'));
        $this->assertSame(2, $detail->json('record.entities_count'));

        $this->deleteJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places/{$place->id}")->assertOk();
        $retired = collect($this->getJson("/api/accounts/master-data/admin/distribution-places/{$place->id}")
            ->assertOk()->json('record.assigned_entities'))->firstWhere('id', $this->second->id);
        $this->assertFalse($retired['assignment_is_active'], 'retired, still listed so it can be restored');

        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $place->id,
        ])->assertOk()->assertJsonPath('assignment.is_active', true);

        $this->assertSame(1, EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->second->id)->where('distribution_place_id', $place->id)->count(), 'restored, not duplicated');
        $this->assertTrue((bool) $place->fresh()->is_active);
        $this->assertTrue((bool) $this->second->fresh()->is_active);

        // And the Entity page agrees — one relationship, two ends.
        $children = $this->getJson("/api/accounts/master-data/admin/entities/{$this->second->id}")->assertOk()->json('children');
        $this->assertTrue(collect($children)->firstWhere('id', $place->id)['assignment_is_active']);
    }

    public function test_the_place_page_offers_a_scoped_supervisor_only_their_own_entities(): void
    {
        $place = $this->placeNamed('موقع أول');
        $this->supervisorOfOwnBranch('place-page-sup@example.test');

        $ids = array_column(
            $this->getJson("/api/accounts/master-data/admin/distribution-places/{$place->id}")->assertOk()->json('linkable_entities'),
            'id',
        );

        $this->assertSame([$this->second->id], $ids);
    }

    public function test_a_scoped_supervisor_cannot_add_another_companys_entity_from_the_place_page(): void
    {
        // The picker withholds it; the server refuses it anyway.
        $place = $this->placeNamed('موقع أول');
        $this->supervisorOfOwnBranch('place-page-sup2@example.test');

        $this->postJson("/api/accounts/master-data/admin/entities/{$this->foreignEntity->id}/places", [
            'distribution_place_id' => $place->id,
        ])->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        // Control: their own Entity is accepted by the same route.
        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $place->id,
        ])->assertOk();
        $this->assertSame(0, EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->foreignEntity->id)->where('distribution_place_id', $place->id)->count());
    }

    public function test_a_scoped_supervisor_cannot_remove_another_companys_entity_from_a_shared_place(): void
    {
        $foreignPlace = $this->placeNamed('موقع غريب');
        EntityDistributionPlaceAssignment::create([
            'entity_id' => $this->second->id, 'distribution_place_id' => $foreignPlace->id, 'is_active' => true,
        ]);
        $this->supervisorOfOwnBranch('place-page-sup3@example.test');

        $this->deleteJson("/api/accounts/master-data/admin/entities/{$this->foreignEntity->id}/places/{$foreignPlace->id}")
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->assertTrue((bool) EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->foreignEntity->id)->where('distribution_place_id', $foreignPlace->id)->value('is_active'));
    }

    public function test_a_place_from_another_company_offers_a_scoped_supervisor_nothing_to_add(): void
    {
        // `link()` refuses a scoped manager any crossing, so a Place created in
        // another Classification has no Entity they could add to it.
        $foreignPlace = $this->placeNamed('موقع غريب');
        EntityDistributionPlaceAssignment::create([
            'entity_id' => $this->second->id, 'distribution_place_id' => $foreignPlace->id, 'is_active' => true,
        ]);
        $this->supervisorOfOwnBranch('place-page-sup4@example.test');

        $this->getJson("/api/accounts/master-data/admin/distribution-places/{$foreignPlace->id}")
            ->assertOk()->assertJsonPath('linkable_entities', []);
    }

    public function test_a_scoped_supervisor_does_not_see_another_companys_side_of_a_shared_place(): void
    {
        $foreignPlace = $this->placeNamed('موقع غريب');
        EntityDistributionPlaceAssignment::create([
            'entity_id' => $this->second->id, 'distribution_place_id' => $foreignPlace->id, 'is_active' => true,
        ]);
        $this->supervisorOfOwnBranch('place-page-sup5@example.test');

        $detail = $this->getJson("/api/accounts/master-data/admin/distribution-places/{$foreignPlace->id}")->assertOk();
        $this->assertSame([$this->second->id], array_column($detail->json('record.assigned_entities'), 'id'));
        foreach (['entity_id', 'entity_name', 'classification_id', 'classification_name'] as $origin) {
            $this->assertNull($detail->json("record.{$origin}"), "the foreign origin leaked through {$origin}");
        }
        $this->assertStringNotContainsString('جهة غريبة', $detail->getContent());
        $this->assertStringNotContainsString('شركة الفرات', $detail->getContent());

        $row = collect($this->getJson('/api/accounts/master-data/admin/distribution-places')->assertOk()->json('items'))
            ->firstWhere('id', $foreignPlace->id);
        $this->assertSame(1, $row['entities_count']);
        $this->assertSame([$this->second->id], array_column($row['assigned_entities'], 'id'));
        $this->assertNull($row['entity_name']);
    }

    public function test_a_global_manager_still_sees_every_side_of_a_shared_place(): void
    {
        // Control for the confinement above: unconfined viewers are unchanged.
        $foreignPlace = $this->placeNamed('موقع غريب');
        EntityDistributionPlaceAssignment::create([
            'entity_id' => $this->second->id, 'distribution_place_id' => $foreignPlace->id, 'is_active' => true,
        ]);
        $this->adminOnAccountsApi();

        $this->getJson("/api/accounts/master-data/admin/distribution-places/{$foreignPlace->id}")
            ->assertOk()
            ->assertJsonPath('record.entities_count', 2)
            ->assertJsonPath('record.entity_name', 'جهة غريبة')
            ->assertJsonPath('record.classification_name', 'شركة الفرات');
    }

    public function test_the_place_page_offers_nothing_to_someone_who_may_not_link(): void
    {
        $place = $this->placeNamed('موقع أول');
        $this->loginFresh('place-viewer@example.test', User::ROLE_SENDER, false);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        $this->getJson("/api/accounts/master-data/admin/distribution-places/{$place->id}")
            ->assertOk()
            ->assertJsonPath('linkable_entities', [])
            ->assertJsonPath('capabilities.can_manage_place_assignments', false);
    }

    public function test_a_supervisor_whose_place_permission_was_withdrawn_is_offered_nothing(): void
    {
        // Still a Supervisor of the branch — still bound to it — but a named
        // deny took the place-management permission away. Being bound is not
        // the authority; the permission is.
        $place = $this->placeNamed('موقع أول');
        $supervisor = $this->supervisorOfOwnBranch('place-page-denied@example.test');
        $permissionId = DB::table('platform_permissions')
            ->where('key', PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN)->value('id');
        DB::table('platform_user_permissions')->updateOrInsert(
            ['user_id' => $supervisor->id, 'permission_id' => $permissionId],
            ['effect' => PlatformPermissionService::EFFECT_DENY, 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        );

        $this->getJson("/api/accounts/master-data/admin/distribution-places/{$place->id}")
            ->assertOk()->assertJsonPath('linkable_entities', []);
        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $place->id,
        ])->assertStatus(403);
    }

    public function test_a_retired_place_offers_nothing_to_add(): void
    {
        $place = $this->placeNamed('موقع أول');
        $place->forceFill(['is_active' => false])->save();
        $this->adminOnAccountsApi();

        $this->getJson("/api/accounts/master-data/admin/distribution-places/{$place->id}")
            ->assertOk()->assertJsonPath('linkable_entities', []);
    }

    public function test_inherited_user_grants_follow_every_current_place_assignment(): void
    {
        $place = $this->placeNamed('موقع أول');
        $this->adminOnAccountsApi();
        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $place->id,
        ])->assertOk();

        $secondViewer = User::factory()->create(['email' => 'second-viewer@example.test']);
        $this->grant($secondViewer, $this->second);
        $record = app(MasterDataQueryService::class)->find('distribution-places', $place->id);
        $inherited = app(MasterDataQueryService::class)->assignedUsers('distribution-places', $record)['inherited'];

        $this->assertContains($secondViewer->id, array_column($inherited, 'user_id'));
    }

    public function test_retiring_a_relationship_leaves_the_place_and_the_other_entity_alone(): void
    {
        $shared = $this->placeNamed('موقع أول');
        $this->adminOnAccountsApi();

        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $shared->id,
        ])->assertOk();

        $this->deleteJson("/api/accounts/master-data/admin/entities/{$this->first->id}/places/{$shared->id}")
            ->assertOk()->assertJsonPath('assignment.is_active', false);

        // The Place survives, and the branch that still uses it is untouched.
        $this->assertNotNull($shared->fresh());
        $this->assertTrue((bool) $shared->fresh()->is_active);

        $this->grant($this->senderUser, $this->second);
        $this->assertContains($shared->id, app(RequestDestinationService::class)
            ->authorizedPlacesFor($this->senderUser->fresh(), $this->second)
            ->pluck('id')->all());

        // And the branch that retired it can no longer route there.
        $this->assertNotContains($shared->id, app(RequestDestinationService::class)
            ->authorizedPlacesFor($this->senderUser->fresh(), $this->first)
            ->pluck('id')->all());
    }

    public function test_a_retired_relationship_is_still_listed_so_it_can_be_brought_back(): void
    {
        $place = $this->placeNamed('موقع أول');
        $this->adminOnAccountsApi();

        $this->deleteJson("/api/accounts/master-data/admin/entities/{$this->first->id}/places/{$place->id}")
            ->assertOk();

        $children = $this->getJson("/api/accounts/master-data/admin/entities/{$this->first->id}")
            ->assertOk()->json('children');
        $row = collect($children)->firstWhere('id', $place->id);

        // Flagged, not hidden. A Place that silently vanished from the page
        // looks like a Place that was deleted.
        $this->assertNotNull($row);
        $this->assertFalse($row['assignment_is_active']);
    }

    public function test_the_share_picker_offers_only_places_it_would_accept(): void
    {
        /*
         * The picker and the write have to agree. Offering a Place the service
         * would then refuse makes the refusal look like a bug, and the two
         * rules that could disagree are both asserted here: the Classification
         * boundary, and "already linked".
         */
        $this->adminOnAccountsApi();

        $offered = $this->getJson("/api/accounts/master-data/admin/entities/{$this->second->id}")
            ->assertOk()->json('shareable_places');
        $names = array_column($offered, 'name');

        $this->assertContains('موقع أول', $names, 'a place in the same branch is shareable');
        $this->assertNotContains('موقع ثانٍ', $names, 'a place this entity already uses is offered');
        // The foreign depot IS offered to an admin — see the two picker tests
        // below. What must never appear is a pair the write would refuse, and
        // for a global manager that is only the already-linked one.
    }

    public function test_the_share_picker_is_empty_for_someone_who_may_not_share(): void
    {
        // Options a caller cannot act on are a disclosure with no purpose: the
        // list names Places across the branch to somebody with no authority
        // over any of them.
        // A role that may read the hierarchy and may not administer places.
        // Billing cannot be used here: it fails `canView` and never reaches the
        // rule under test, which would have made this pass for the wrong
        // reason — a 403 on the whole page, not an empty picker on a page that
        // renders.
        $this->loginFresh('viewer@example.test', User::ROLE_SENDER, false);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        $this->getJson("/api/accounts/master-data/admin/entities/{$this->second->id}")
            ->assertOk()
            ->assertJsonPath('shareable_places', [])
            ->assertJsonPath('capabilities.can_manage_place_assignments', false);
    }

    public function test_a_global_manager_may_share_across_classifications_over_http(): void
    {
        $foreignPlace = $this->placeNamed('موقع غريب');
        $this->adminOnAccountsApi();

        $this->postJson("/api/accounts/master-data/admin/entities/{$this->first->id}/places", [
            'distribution_place_id' => $foreignPlace->id,
        ])->assertOk()->assertJsonPath('assignment.is_active', true);

        $this->assertSame(1, EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->first->id)
            ->where('distribution_place_id', $foreignPlace->id)
            ->where('is_active', true)
            ->count());
    }

    public function test_a_scoped_manager_is_refused_a_cross_classification_link(): void
    {
        $foreignPlace = $this->placeNamed('موقع غريب');
        $this->supervisorOfOwnBranch('sup3@example.test');

        // Their own Entity, another company's Place.
        $this->postJson("/api/accounts/master-data/admin/entities/{$this->first->id}/places", [
            'distribution_place_id' => $foreignPlace->id,
        ])->assertStatus(409)->assertJsonPath('code', 'relationship_crosses_classification');

        $this->assertSame(0, EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->first->id)
            ->where('distribution_place_id', $foreignPlace->id)
            ->count());
    }

    public function test_the_picker_offers_a_scoped_manager_exactly_what_it_would_accept(): void
    {
        /*
         * The screen and the write have to agree in both directions.
         *
         * A scoped manager sees only their own Classification, because that is
         * all they may link. Offering the foreign depot and then refusing it
         * would read as a bug; the write is not relaxed to match — the read is
         * tightened to it.
         */
        $this->supervisorOfOwnBranch('sup4@example.test');

        $names = array_column(
            $this->getJson("/api/accounts/master-data/admin/entities/{$this->second->id}")
                ->assertOk()->json('shareable_places'),
            'name',
        );

        $this->assertContains('موقع أول', $names);
        $this->assertNotContains('موقع غريب', $names, 'a scoped manager was offered another company\'s place');
    }

    public function test_the_picker_offers_a_global_manager_the_whole_estate(): void
    {
        // The same agreement, the other way: an admin may cross, so hiding the
        // foreign depot would hide a link they are entitled to make.
        $this->adminOnAccountsApi();

        $names = array_column(
            $this->getJson("/api/accounts/master-data/admin/entities/{$this->second->id}")
                ->assertOk()->json('shareable_places'),
            'name',
        );

        $this->assertContains('موقع غريب', $names);
    }

    public function test_linking_a_pair_that_already_exists_is_a_conflict(): void
    {
        $place = $this->placeNamed('موقع أول');
        $this->adminOnAccountsApi();

        $this->postJson("/api/accounts/master-data/admin/entities/{$this->first->id}/places", [
            'distribution_place_id' => $place->id,
        ])->assertStatus(409)->assertJsonPath('code', 'relationship_already_exists');
    }

    public function test_a_supervisor_cannot_link_a_place_into_another_branch(): void
    {
        $this->supervisorOfOwnBranch('sup2@example.test');

        $foreignPlace = $this->placeNamed('موقع غريب');

        // Its own branch is not the one in the URL, and the service resolves
        // the branch from the supervisor's own assignment rather than from
        // anything it sent.
        $this->postJson("/api/accounts/master-data/admin/entities/{$this->foreignEntity->id}/places", [
            'distribution_place_id' => $foreignPlace->id,
        ])->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    public function test_an_anonymous_caller_reaches_neither_endpoint(): void
    {
        $place = $this->placeNamed('موقع أول');

        $this->postJson("/api/platform/intake/senders/{$this->sender->id}/entities", [
            'entity_id' => $this->second->id,
        ])->assertStatus(401);

        $this->postJson("/api/accounts/master-data/admin/entities/{$this->second->id}/places", [
            'distribution_place_id' => $place->id,
        ])->assertStatus(401);
    }

    // ---- helpers --------------------------------------------------------------------------

    /**
     * The trait logs in; this adds the same-origin header.
     *
     * The `/api/accounts` routes are session-stateful, and Sanctum only starts
     * a session for a request it recognises as coming from the frontend. Without
     * the header the middleware reaches for a session that was never started and
     * the request dies before any of these rules are reached — a failure that
     * says nothing about the rule under test.
     */
    private function adminOnAccountsApi(): User
    {
        $user = $this->freshAdmin();
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function supervisorOfOwnBranch(string $email): User
    {
        $user = $this->loginFresh($email, User::ROLE_CLASSIFICATION_SUPERVISOR, false);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $this->own->id, 'granted_at' => now(),
        ])->save();
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    /** @return list<int> */
    private function authorizedEntityIds(): array
    {
        return app(RequestDestinationService::class)
            ->authorizedEntitiesFor($this->senderUser->fresh())
            ->pluck('id')->all();
    }

    private function grant(User $user, Entity $entity): void
    {
        UserScopeGrant::query()->firstOrCreate(
            ['user_id' => $user->id, 'scope_key' => 'e:'.$entity->id],
            ['entity_id' => $entity->id, 'granted_at' => now()],
        );
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();
        app(DistributionPlacePublicCodeService::class)->assign($place);

        return $place->fresh();
    }

    private function placeNamed(string $name): DistributionPlace
    {
        return DistributionPlace::query()->where('name', $name)->firstOrFail();
    }
}
