<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Hierarchy administration: CRUD, parent integrity, and the user grants that
 * hang off each level.
 */
final class MasterDataAdminTest extends TestCase
{
    use RefreshDatabase;

    private Classification $shams;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shams = Classification::create(['name' => 'شركة الشام']);
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->shams->id, 'name' => 'المدير محمد'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
    }

    // -- Listing -------------------------------------------------------------

    public function test_classification_list_reports_child_and_account_counts(): void
    {
        $this->accountAt($this->place, '500');
        $this->loginAs(User::ROLE_ADMIN);

        $this->get('/api/accounts/master-data/admin/classifications')
            ->assertOk()
            ->assertJsonPath('items.0.name', 'شركة الشام')
            ->assertJsonPath('items.0.entities_count', 1)
            ->assertJsonPath('items.0.distribution_places_count', 1)
            ->assertJsonPath('items.0.accounts_count', 1)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_entities_can_be_filtered_by_classification(): void
    {
        $other = Classification::create(['name' => 'شركة الفرات']);
        $stray = new Entity;
        $stray->forceFill(['classification_id' => $other->id, 'name' => 'مدير الفرات'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->get('/api/accounts/master-data/admin/entities?classification_id='.$this->shams->id)
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'المدير محمد')
            ->assertJsonPath('items.0.classification_name', 'شركة الشام');
    }

    public function test_places_can_be_filtered_by_classification_through_their_entity(): void
    {
        $other = Classification::create(['name' => 'شركة الفرات']);
        $otherEntity = new Entity;
        $otherEntity->forceFill(['classification_id' => $other->id, 'name' => 'مدير الفرات'])->save();
        $otherPlace = new DistributionPlace;
        $otherPlace->forceFill(['entity_id' => $otherEntity->id, 'name' => 'مركز الفرات'])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->get('/api/accounts/master-data/admin/distribution-places?classification_id='.$other->id)
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'مركز الفرات')
            ->assertJsonPath('items.0.classification_name', 'شركة الفرات');
    }

    public function test_search_and_active_filter_apply(): void
    {
        $inactive = new Entity;
        $inactive->forceFill(['classification_id' => $this->shams->id, 'name' => 'جهة قديمة', 'is_active' => false])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->get('/api/accounts/master-data/admin/entities?is_active=0')
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'جهة قديمة');

        $this->get('/api/accounts/master-data/admin/entities?search='.urlencode('محمد'))
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'المدير محمد');
    }

    // -- Detail --------------------------------------------------------------

    public function test_classification_detail_lists_entities_and_its_intake_configuration(): void
    {
        $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit(User::query()->find(auth()->id()), PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);

        $this->get('/api/accounts/master-data/admin/classifications/'.$this->shams->id)
            ->assertOk()
            ->assertJsonPath('record.name', 'شركة الشام')
            ->assertJsonPath('children.0.name', 'المدير محمد')
            // The intake configuration is part of the classification now, not a
            // read-only chip pointing at a separate page.
            ->assertJsonPath('intake.group', null)
            ->assertJsonPath('intake.senders', [])
            ->assertJsonPath('intake.supervisors', [])
            ->assertJsonPath('intake.operators', [])
            ->assertJsonPath('intake.routing_ready', false);
    }

    public function test_entity_detail_lists_its_places(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->get('/api/accounts/master-data/admin/entities/'.$this->entity->id)
            ->assertOk()
            ->assertJsonPath('record.classification_name', 'شركة الشام')
            ->assertJsonPath('children.0.name', 'مدرسة الزهور');
    }

    // -- Creation ------------------------------------------------------------

    public function test_admin_creates_an_entity_under_a_classification(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/master-data/admin/entities', [
            'classification_id' => $this->shams->id,
            'name' => 'جهة جديدة',
        ], ['Referer' => 'http://localhost/'])
            ->assertCreated()
            ->assertJsonPath('record.name', 'جهة جديدة')
            ->assertJsonPath('record.classification_id', $this->shams->id);
    }

    public function test_admin_creates_a_place_under_an_entity(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/master-data/admin/distribution-places', [
            'classification_id' => $this->shams->id,
            'entity_id' => $this->entity->id,
            'name' => 'مدرسة جديدة',
        ], ['Referer' => 'http://localhost/'])
            ->assertCreated()
            ->assertJsonPath('record.entity_id', $this->entity->id);
    }

    public function test_place_creation_rejects_an_entity_outside_the_submitted_classification(): void
    {
        $other = Classification::create(['name' => 'شركة الفرات']);
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/master-data/admin/distribution-places', [
            'classification_id' => $other->id,
            'entity_id' => $this->entity->id,
            'name' => 'مكان خاطئ',
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'entity_outside_classification');
    }

    public function test_duplicate_names_under_the_same_parent_are_rejected(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/master-data/admin/entities', [
            'classification_id' => $this->shams->id,
            'name' => 'المدير محمد',
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'duplicate_name');
    }

    public function test_the_same_name_is_allowed_under_a_different_parent(): void
    {
        $other = Classification::create(['name' => 'شركة الفرات']);
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/master-data/admin/entities', [
            'classification_id' => $other->id,
            'name' => 'المدير محمد',
        ], ['Referer' => 'http://localhost/'])
            ->assertCreated();
    }

    public function test_children_cannot_be_added_under_an_inactive_parent(): void
    {
        $this->entity->forceFill(['is_active' => false])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/master-data/admin/distribution-places', [
            'entity_id' => $this->entity->id,
            'name' => 'مكان تحت جهة معطلة',
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'entity_not_found');
    }

    public function test_classification_creation_needs_the_explicit_permission(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/master-data/admin/classifications', ['name' => 'تصنيف جديد'], ['Referer' => 'http://localhost/'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
    }

    public function test_billing_cannot_create_or_modify_hierarchy(): void
    {
        $this->loginAs(User::ROLE_BILLING);

        $this->postJson('/api/accounts/master-data/admin/entities', [
            'classification_id' => $this->shams->id, 'name' => 'محاولة',
        ], ['Referer' => 'http://localhost/'])->assertStatus(403);

        $this->patchJson('/api/accounts/master-data/admin/entities/'.$this->entity->id, [
            'name' => 'اسم آخر',
        ], ['Referer' => 'http://localhost/'])->assertStatus(403);

        $this->postJson('/api/accounts/master-data/admin/entities/'.$this->entity->id.'/status', [
            'is_active' => false,
        ], ['Referer' => 'http://localhost/'])->assertStatus(403);
    }

    // -- Update / status -----------------------------------------------------

    // -- Telegram entity-name display ----------------------------------------
    //
    // A Classification may let its own branches be named in Telegram, which is
    // an exception to the rule that no hierarchy name crosses that channel. It
    // travels through this same update endpoint on purpose: a setting that
    // decides what a third party sees should inherit the authorisation, the row
    // lock and the audit entry every other Classification edit already gets,
    // rather than growing an endpoint of its own with its own copy of them.

    public function test_a_classification_does_not_name_its_branches_by_default(): void
    {
        // What every existing row gets after the migration, and what a new one
        // gets without asking: no change to today's Telegram behaviour.
        $this->assertFalse($this->shams->fresh()->telegram_show_entity_names);
        $this->assertFalse(Classification::create(['name' => 'شركة جديدة'])->fresh()->telegram_show_entity_names);
    }

    public function test_an_authorized_admin_turns_entity_names_on_through_the_normal_update(): void
    {
        $this->grantExplicit($this->loginAs(User::ROLE_ADMIN), PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'telegram_show_entity_names' => true,
        ], ['Referer' => 'http://localhost/'])
            ->assertOk()
            ->assertJsonPath('record.telegram_show_entity_names', true);

        $this->assertTrue($this->shams->fresh()->telegram_show_entity_names);
    }

    public function test_turning_it_off_again_works_and_leaves_the_name_alone(): void
    {
        // The control for the test above: a one-way switch would pass it just
        // as well, and a setting that cannot be withdrawn is not a setting.
        $this->shams->forceFill(['telegram_show_entity_names' => true])->save();
        $this->grantExplicit($this->loginAs(User::ROLE_ADMIN), PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'telegram_show_entity_names' => false,
        ], ['Referer' => 'http://localhost/'])->assertOk();

        $this->assertFalse($this->shams->fresh()->telegram_show_entity_names);
        $this->assertSame('شركة الشام', $this->shams->fresh()->name);
    }

    public function test_the_audit_entry_records_the_change(): void
    {
        $this->grantExplicit($this->loginAs(User::ROLE_ADMIN), PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'telegram_show_entity_names' => true,
        ], ['Referer' => 'http://localhost/'])->assertOk();

        // Through the existing mechanism, not a new action name: this is a
        // Classification update and reads as one in the trail.
        $event = DB::table('audit_events')
            ->where('action', 'master-data.classification.updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $metadata = json_decode((string) $event->metadata, true);
        $this->assertFalse($metadata['before']['telegram_show_entity_names']);
        $this->assertTrue($metadata['after']['telegram_show_entity_names']);
    }

    public function test_a_role_without_hierarchy_rights_cannot_change_it(): void
    {
        $this->loginAs(User::ROLE_BILLING);

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'telegram_show_entity_names' => true,
        ], ['Referer' => 'http://localhost/'])->assertStatus(403);

        $this->assertFalse($this->shams->fresh()->telegram_show_entity_names);
    }

    public function test_an_admin_without_the_explicit_grant_cannot_change_it(): void
    {
        /*
         * `master-data.classifications.manage` is EXPLICIT_ONLY: it lives in
         * `platform_user_permissions` and no role confers it, admin included.
         * This setting decides what a third party sees, so it inherits that and
         * does not quietly become the one Classification field an unnamed admin
         * can write.
         */
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'telegram_show_entity_names' => true,
        ], ['Referer' => 'http://localhost/'])->assertStatus(403);

        $this->assertFalse($this->shams->fresh()->telegram_show_entity_names);
    }

    // -- «رقم الكتاب» in New Activation -------------------------------------
    //
    // Whether a Classification's New Activations ask the book number. The same
    // endpoint, authorisation, row lock and audit entry as every other
    // Classification edit; off for every existing and new Classification.

    public function test_no_classification_asks_the_book_number_until_somebody_turns_it_on(): void
    {
        $this->assertFalse($this->shams->fresh()->new_activation_book_number_enabled);
        $this->assertFalse(Classification::create(['name' => 'شركة جديدة'])->fresh()->new_activation_book_number_enabled);
    }

    public function test_an_authorized_admin_turns_the_book_number_on_and_off_and_it_is_audited(): void
    {
        $this->grantExplicit($this->loginAs(User::ROLE_ADMIN), PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);
        $url = '/api/accounts/master-data/admin/classifications/'.$this->shams->id;

        $this->patchJson($url, ['new_activation_book_number_enabled' => true], ['Referer' => 'http://localhost/'])
            ->assertOk()
            ->assertJsonPath('record.new_activation_book_number_enabled', true);
        $this->assertTrue($this->shams->fresh()->new_activation_book_number_enabled);

        $event = DB::table('audit_events')->where('action', 'master-data.classification.updated')->latest('id')->first();
        $metadata = json_decode((string) $event?->metadata, true);
        $this->assertFalse($metadata['before']['new_activation_book_number_enabled']);
        $this->assertTrue($metadata['after']['new_activation_book_number_enabled']);

        // And back: a switch that cannot be withdrawn is not a setting.
        $this->patchJson($url, ['new_activation_book_number_enabled' => false], ['Referer' => 'http://localhost/'])->assertOk();
        $this->assertFalse($this->shams->fresh()->new_activation_book_number_enabled);
        $this->assertSame('شركة الشام', $this->shams->fresh()->name);
    }

    public function test_a_role_without_hierarchy_rights_cannot_change_the_book_number_setting(): void
    {
        // The existing edit authorisation and nothing new.
        $this->loginAs(User::ROLE_BILLING);

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'new_activation_book_number_enabled' => true,
        ], ['Referer' => 'http://localhost/'])->assertStatus(403);

        $this->assertFalse($this->shams->fresh()->new_activation_book_number_enabled);
    }

    public function test_an_admin_without_the_explicit_grant_cannot_change_the_book_number_setting(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'new_activation_book_number_enabled' => true,
        ], ['Referer' => 'http://localhost/'])->assertStatus(403);

        $this->assertFalse($this->shams->fresh()->new_activation_book_number_enabled);
    }

    public function test_the_book_number_setting_belongs_to_classifications_only(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        foreach (['entities/'.$this->entity->id, 'distribution-places/'.$this->place->id] as $path) {
            $this->patchJson('/api/accounts/master-data/admin/'.$path, [
                'new_activation_book_number_enabled' => true,
            ], ['Referer' => 'http://localhost/'])
                ->assertStatus(422)
                ->assertJsonValidationErrors('new_activation_book_number_enabled');
        }
    }

    public function test_the_setting_is_reported_for_classifications_and_nowhere_else(): void
    {
        // An always-false key on an Entity or a Place would read as a setting
        // somebody could turn on, and there is no column behind it.
        $this->grantExplicit($this->loginAs(User::ROLE_ADMIN), PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);

        $this->getJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id)
            ->assertOk()
            ->assertJsonPath('record.telegram_show_entity_names', false);

        $this->getJson('/api/accounts/master-data/admin/entities/'.$this->entity->id)
            ->assertOk()
            ->assertJsonMissingPath('record.telegram_show_entity_names');
    }

    public function test_the_key_is_refused_for_an_entity_or_a_place(): void
    {
        /*
         * Refused, not ignored.
         *
         * Only a Classification has the column. Answering 200 and dropping the
         * key would tell a caller they had just configured something - the
         * mistake found months later by somebody wondering why the setting
         * "stopped working" on a branch that never had it.
         */
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson('/api/accounts/master-data/admin/entities/'.$this->entity->id, [
            'telegram_show_entity_names' => true,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('telegram_show_entity_names');

        $this->patchJson('/api/accounts/master-data/admin/distribution-places/'.$this->place->id, [
            'telegram_show_entity_names' => true,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('telegram_show_entity_names');

        // The control: the same endpoint still takes an ordinary edit at those
        // levels, so the rule refuses one field rather than the request.
        $this->patchJson('/api/accounts/master-data/admin/entities/'.$this->entity->id, [
            'name' => 'اسم آخر',
        ], ['Referer' => 'http://localhost/'])->assertOk();
    }

    // -- fresh 2FA for the disclosure toggle ---------------------------------
    //
    // `telegram_show_entity_names` decides whether internal branch names are
    // disclosed through a third party's servers, which is exactly the profile
    // `2fa.fresh:15` exists for. It needed no new gate: this route is already
    // inside that group with every other master-data admin write, and a check
    // in the controller would have been one the middleware always reached
    // first - unable to fail, and easy to mistake for the thing enforcing the
    // rule.
    //
    // Asserted here anyway, because "it is covered by a group three files away"
    // is the kind of protection that gets deleted by accident.

    public function test_a_stale_session_cannot_turn_the_disclosure_setting_on(): void
    {
        $user = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($user, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);
        $this->staleTwoFactor();

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'telegram_show_entity_names' => true,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');

        $this->assertFalse($this->shams->fresh()->telegram_show_entity_names);
    }

    public function test_a_stale_session_cannot_turn_it_off_either(): void
    {
        // Both directions. Turning disclosure off is not obviously dangerous,
        // but "who may quietly change this" is the question, and flipping it
        // off and on again is how a change hides.
        $this->shams->forceFill(['telegram_show_entity_names' => true])->save();
        $user = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($user, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);
        $this->staleTwoFactor();

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'telegram_show_entity_names' => false,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');

        $this->assertTrue($this->shams->fresh()->telegram_show_entity_names);
    }

    public function test_a_fresh_session_can_toggle_it_both_ways(): void
    {
        /*
         * The control. Without it the two refusals above would pass just as
         * well on an endpoint that refused everybody - a working gate and a
         * broken feature.
         */
        $user = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($user, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'telegram_show_entity_names' => true,
        ], ['Referer' => 'http://localhost/'])->assertOk();
        $this->assertTrue($this->shams->fresh()->telegram_show_entity_names);

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'telegram_show_entity_names' => false,
        ], ['Referer' => 'http://localhost/'])->assertOk();
        $this->assertFalse($this->shams->fresh()->telegram_show_entity_names);
    }

    public function test_an_ordinary_rename_keeps_the_contract_it_already_had(): void
    {
        /*
         * Which is the same one: every master-data admin write is inside the
         * `2fa.fresh:15` group and always has been. Recorded rather than
         * changed - the brief asked that ordinary edits keep their existing
         * behaviour, and their existing behaviour is this.
         */
        $user = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($user, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);
        $this->staleTwoFactor();

        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'name' => 'شركة الشام المحدثة',
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(403)
            ->assertJsonPath('code', '2fa_fresh_required');

        // Fresh again, and it goes through - so the refusal was the freshness
        // window and not the permission.
        $this->withSession(['2fa_verified_at' => time()]);
        $this->patchJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id, [
            'name' => 'شركة الشام المحدثة',
        ], ['Referer' => 'http://localhost/'])->assertOk();

        $this->assertSame('شركة الشام المحدثة', $this->shams->fresh()->name);
    }

    public function test_renaming_keeps_the_normalized_key_in_sync(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->patchJson('/api/accounts/master-data/admin/entities/'.$this->entity->id, [
            'name' => '  المدير   أحمد  ',
        ], ['Referer' => 'http://localhost/'])->assertOk();

        $this->assertSame('المدير أحمد', $this->entity->fresh()->name_normalized);
        $this->assertDatabaseHas('audit_events', ['action' => 'master-data.entity.updated']);
    }

    public function test_deactivation_is_audited_and_hides_the_record_from_new_assignment(): void
    {
        $this->loginAs(User::ROLE_ADMIN);

        $this->postJson('/api/accounts/master-data/admin/distribution-places/'.$this->place->id.'/status', [
            'is_active' => false,
        ], ['Referer' => 'http://localhost/'])->assertOk()->assertJsonPath('record.is_active', false);

        $this->assertDatabaseHas('audit_events', ['action' => 'master-data.distribution_place.deactivated']);

        // The options endpoint feeds every assignment dropdown.
        $this->get('/api/accounts/master-data/distribution-places/options?entity_id='.$this->entity->id)
            ->assertOk()->assertJsonCount(0, 'options');
    }

    public function test_an_inactive_record_still_resolves_on_existing_accounts(): void
    {
        $account = $this->accountAt($this->place, '500');
        $this->place->forceFill(['is_active' => false])->save();
        $this->loginAs(User::ROLE_ADMIN);

        $this->get('/api/accounts/starlink-accounts/'.$account->id)
            ->assertOk()
            ->assertJsonPath('account.distribution_place_name', 'مدرسة الزهور')
            ->assertJsonPath('account.distribution_place_is_active', false);
    }

    // -- User grants ---------------------------------------------------------

    public function test_users_can_be_assigned_and_revoked_at_each_level(): void
    {
        $actor = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($actor, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);
        $target = User::factory()->create(['name' => 'موظف', 'role' => User::ROLE_EMPLOYEE]);

        foreach ([
            ['classifications', $this->shams->id],
            ['entities', $this->entity->id],
            ['distribution-places', $this->place->id],
        ] as [$level, $id]) {
            $this->postJson("/api/accounts/master-data/admin/{$level}/{$id}/users", [
                'user_id' => $target->id,
            ], ['Referer' => 'http://localhost/'])
                ->assertOk()
                ->assertJsonPath('users.direct.0.user_id', $target->id);
        }

        $this->assertSame(3, UserScopeGrant::query()->where('user_id', $target->id)->count());

        $this->deleteJson('/api/accounts/master-data/admin/entities/'.$this->entity->id.'/users', [
            'user_id' => $target->id,
        ], ['Referer' => 'http://localhost/'])->assertOk()->assertJsonCount(0, 'users.direct');

        $this->assertSame(2, UserScopeGrant::query()->where('user_id', $target->id)->count());
        $this->assertDatabaseHas('audit_events', ['action' => 'scope-grant.revoked']);
    }

    public function test_assigning_the_same_user_twice_does_not_duplicate_the_grant(): void
    {
        $actor = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($actor, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);
        $target = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        foreach ([1, 2] as $ignored) {
            $this->postJson('/api/accounts/master-data/admin/entities/'.$this->entity->id.'/users', [
                'user_id' => $target->id,
            ], ['Referer' => 'http://localhost/'])->assertOk();
        }

        $this->assertSame(1, UserScopeGrant::query()->where('user_id', $target->id)->count());
    }

    public function test_detail_separates_direct_from_inherited_access(): void
    {
        $actor = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($actor, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);
        $inheritor = User::factory()->create(['name' => 'وارث', 'role' => User::ROLE_EMPLOYEE]);
        $direct = User::factory()->create(['name' => 'مباشر', 'role' => User::ROLE_EMPLOYEE]);

        $this->postJson('/api/accounts/master-data/admin/classifications/'.$this->shams->id.'/users', ['user_id' => $inheritor->id], ['Referer' => 'http://localhost/'])->assertOk();
        $this->postJson('/api/accounts/master-data/admin/distribution-places/'.$this->place->id.'/users', ['user_id' => $direct->id], ['Referer' => 'http://localhost/'])->assertOk();

        $response = $this->get('/api/accounts/master-data/admin/distribution-places/'.$this->place->id)->assertOk();

        $this->assertSame('مباشر', $response->json('users.direct.0.name'));
        $this->assertSame('وارث', $response->json('users.inherited.0.name'));
        $this->assertSame('classification', $response->json('users.inherited.0.source'));
    }

    public function test_grant_management_requires_its_own_explicit_permission(): void
    {
        $this->loginAs(User::ROLE_ADMIN);
        $target = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        // Admin may edit entities but that must not imply granting access.
        $this->postJson('/api/accounts/master-data/admin/entities/'.$this->entity->id.'/users', [
            'user_id' => $target->id,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
    }

    public function test_an_actor_cannot_grant_scope_to_themselves(): void
    {
        $actor = $this->loginAs(User::ROLE_ADMIN);
        $this->grantExplicit($actor, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);

        $this->postJson('/api/accounts/master-data/admin/entities/'.$this->entity->id.'/users', [
            'user_id' => $actor->id,
        ], ['Referer' => 'http://localhost/'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');

        $this->assertDatabaseHas('audit_events', ['action' => 'scope-grant.grant_denied']);
    }

    public function test_capabilities_are_server_computed(): void
    {
        // An employee holds account view but neither hierarchy-management
        // permission, so the flags come back false while the page still loads.
        // Billing used to stand in here; it can no longer reach the endpoint.
        $this->loginAs(User::ROLE_EMPLOYEE);

        $this->get('/api/accounts/master-data/admin/entities')
            ->assertOk()
            ->assertJsonPath('capabilities.can_create_entity', false)
            ->assertJsonPath('capabilities.can_manage_user_grants', false);
    }

    public function test_billing_cannot_reach_the_hierarchy_at_all(): void
    {
        // Not "sees it with the buttons off" — Billing is requests-only and the
        // endpoint refuses it. The full matrix lives in BillingIsolationTest.
        $this->loginAs(User::ROLE_BILLING);

        $this->getJson('/api/accounts/master-data/admin/entities')
            ->assertStatus(403)
            ->assertJsonPath('code', 'forbidden');
    }

    // -- Helpers -------------------------------------------------------------

    private function loginAs(string $role): User
    {
        $user = User::factory()->create([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
            'password' => 'CorrectHorse99',
        ]);
        $svc = app(TwoFactorService::class);
        $payload = $svc->beginSetup($user);
        $svc->confirmSetup($user, $this->totpCodeFor($payload['secret']));
        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    /**
     * Age this session's second factor past the freshness window.
     *
     * `loginAs()` stamps `2fa_verified_at` with the current time, which is what
     * somebody who just answered a challenge has. Sixteen minutes ago is the
     * same session an hour into an admin's working day: still authenticated,
     * still 2FA-verified, no longer fresh.
     */
    private function staleTwoFactor(): void
    {
        $this->withSession(['2fa_verified_at' => time() - (16 * 60)]);
    }

    private function grantExplicit(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant($user, $permission, new GrantExplicitPermissionCommand);
    }

    private function accountAt(DistributionPlace $place, string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
        ])->save();

        return $account;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = (int) floor(time() / 30);
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', $counter), $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }
}
