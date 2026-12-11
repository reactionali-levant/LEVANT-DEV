<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AdminIntakePartiesTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;

    public function test_creating_a_party_is_refused_because_a_classification_is_the_owner(): void
    {
        $this->freshAdmin();
        $op = IntakeOperator::create(['user_id' => User::factory()->create()->id, 'telegram_id' => '90001']);

        // A second owner is exactly what the consolidation removed. The refusal
        // names the endpoint that creates the real record.
        $this->postJson('/api/platform/admin/intake/parties', [
            'name' => 'الجهة الفلانية', 'operator_id' => $op->id,
        ])->assertStatus(422)->assertJsonPath('code', 'intake_party_endpoint_retired');

        $this->assertSame(0, IntakeParty::query()->count());
        $this->assertDatabaseMissing('audit_events', ['action' => 'intake.party.added']);
    }

    public function test_deleting_a_party_is_refused_and_changes_nothing(): void
    {
        $this->freshAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $sender = IntakeSender::create(['telegram_id' => '12345', 'label' => 'P', 'party_id' => $party->id]);

        $this->deleteJson("/api/platform/admin/intake/parties/{$party->id}")
            ->assertStatus(422)->assertJsonPath('code', 'intake_party_endpoint_retired');

        // Neither disabled nor deleted, and the sender is untouched.
        $this->assertDatabaseHas('intake_parties', ['id' => $party->id, 'is_active' => true]);
        $this->assertSame($party->id, $sender->fresh()->party_id);
    }

    public function test_update_unknown_party_is_404(): void
    {
        $this->freshAdmin();
        $this->patchJson('/api/platform/admin/intake/parties/999', ['name' => 'x'])
            ->assertStatus(404)->assertJsonPath('code', 'intake_party_not_found');
    }

    public function test_non_admin_cannot_list_parties(): void
    {
        $this->freshEmployee();
        $this->getJson('/api/platform/admin/intake/parties')->assertStatus(403);
    }

    /**
     * Was: a Sender created on the legacy screen with a party id was filed
     * under the party's classification, and refused without the classification
     * permission. That screen and its API are retired (2026-10-16): Senders are
     * created on «المرسلون» with a Platform User and a branch, never a party id.
     */
    public function test_the_retired_sender_creation_with_a_party_id_files_nothing(): void
    {
        $admin = $this->freshAdmin();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $admin,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            new GrantExplicitPermissionCommand,
        );
        $classification = Classification::create(['name' => 'شركة الشام']);
        $party = IntakeParty::create(['name' => 'جهة']);
        $party->forceFill(['classification_id' => $classification->id])->save();

        $this->postJson('/api/platform/admin/intake/senders', [
            'telegram_id' => '12345', 'label' => 'Partner', 'party_id' => $party->id,
        ])->assertNotFound();

        $this->assertDatabaseMissing('intake_senders', ['telegram_id' => '12345']);
    }

    public function test_relinking_a_party_to_another_classification_is_refused(): void
    {
        $this->freshAdmin();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $other = Classification::create(['name' => 'شركة الفرات']);
        $party = IntakeParty::create(['name' => 'جهة الشام']);
        $party->forceFill(['classification_id' => $classification->id])->save();

        // The link existed to join two records that are now one. Re-pointing it
        // would move a classification's history onto another record.
        $this->patchJson("/api/platform/admin/intake/parties/{$party->id}", ['classification_id' => $other->id])
            ->assertStatus(422)->assertJsonPath('code', 'intake_party_endpoint_retired');

        $this->assertSame($classification->id, (int) $party->fresh()->classification_id);
    }
}
