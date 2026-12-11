<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * The deprecated intake-party endpoints, as compatibility delegates.
 *
 * They no longer own anything. What this file pins down is that they translate
 * `party_id` to the classification and hand the work to the one writer — and
 * that the operations with no classification equivalent are refused, naming the
 * endpoint that replaced them, rather than quietly emulated.
 */
final class AdminIntakePartyAssignmentsTest extends TestCase
{
    use InteractsWithFreshAdmin;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_assigning_a_group_through_the_party_endpoint_configures_the_classification(): void
    {
        $this->intakeAdmin();
        $group = IntakeGroup::create(['name' => 'مجموعة الشمال', 'telegram_chat_id' => '-1001']);
        $party = IntakeParty::create(['name' => 'جهة']);
        $classificationId = $this->classificationFor($party);

        $this->patchJson("/api/platform/admin/intake/parties/{$party->id}", ['group_id' => $group->id])
            ->assertOk();

        // The classification holds the group, and the audit trail is the
        // classification service's — one action name whatever the caller used.
        $this->assertSame($group->id, (int) Classification::findOrFail($classificationId)->intake_group_id);
        $this->assertDatabaseHas('audit_events', [
            'module' => 'accounts',
            'action' => 'classification.intake_group.changed',
            'result' => 'success',
        ]);
    }

    public function test_assigning_operators_through_the_party_endpoint_assigns_the_classification(): void
    {
        $this->intakeAdmin();
        $first = $this->operator('الأول', '700');
        $second = $this->operator('الثاني', '701');
        $party = IntakeParty::create(['name' => 'جهة مشتركة']);
        $classificationId = $this->classificationFor($party);

        $this->patchJson("/api/platform/admin/intake/parties/{$party->id}", [
            'operator_ids' => [$first->id, $second->id],
        ])->assertOk();

        $assigned = DB::table('intake_operator_party')
            ->where('classification_id', $classificationId)
            ->pluck('intake_operator_id')->map(fn ($id): int => (int) $id)->sort()->values()->all();

        $this->assertSame([$first->id, $second->id], $assigned);
        $this->assertDatabaseHas('audit_events', ['action' => 'classification.operator.attached']);
    }

    public function test_a_removed_operator_is_detached_from_the_classification(): void
    {
        $this->intakeAdmin();
        $operator = $this->operator('الأول', '700');
        $party = IntakeParty::create(['name' => 'جهة']);
        $classificationId = $this->classificationFor($party);
        $this->assignOperators($party, $operator->id);

        $this->deleteJson("/api/platform/admin/intake/parties/{$party->id}/operators/{$operator->id}")
            ->assertOk();

        $this->assertDatabaseMissing('intake_operator_party', [
            'classification_id' => $classificationId,
            'intake_operator_id' => $operator->id,
        ]);
        $this->assertDatabaseHas('audit_events', ['action' => 'classification.operator.detached']);
    }

    public function test_one_operator_can_serve_two_classifications(): void
    {
        $this->intakeAdmin();
        $operator = $this->operator('الأول', '700');
        $first = IntakeParty::create(['name' => 'جهة أ']);
        $second = IntakeParty::create(['name' => 'جهة ب']);
        $firstId = $this->classificationFor($first);
        $secondId = $this->classificationFor($second);

        $this->patchJson("/api/platform/admin/intake/parties/{$first->id}", ['operator_ids' => [$operator->id]])->assertOk();
        $this->patchJson("/api/platform/admin/intake/parties/{$second->id}", ['operator_ids' => [$operator->id]])->assertOk();

        foreach ([$firstId, $secondId] as $classificationId) {
            $this->assertDatabaseHas('intake_operator_party', [
                'classification_id' => $classificationId,
                'intake_operator_id' => $operator->id,
            ]);
        }
    }

    public function test_an_unknown_group_or_operator_is_still_rejected(): void
    {
        $this->intakeAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);

        $this->patchJson("/api/platform/admin/intake/parties/{$party->id}", ['operator_ids' => [999]])->assertStatus(422);
        $this->patchJson("/api/platform/admin/intake/parties/{$party->id}", ['group_id' => 999])->assertStatus(422);
    }

    // ---- what the delegates refuse -----------------------------------------

    public function test_creating_a_party_is_refused_and_names_its_replacement(): void
    {
        $this->intakeAdmin();

        $this->postJson('/api/platform/admin/intake/parties', ['name' => 'جهة جديدة'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'intake_party_endpoint_retired');

        $this->assertSame(0, IntakeParty::query()->count());
    }

    public function test_deleting_a_party_is_refused(): void
    {
        $this->intakeAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);

        $this->deleteJson("/api/platform/admin/intake/parties/{$party->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'intake_party_endpoint_retired');

        // Nothing was disabled or removed behind the refusal.
        $this->assertTrue((bool) $party->fresh()->is_active);
    }

    public function test_renaming_or_deactivating_through_the_party_endpoint_is_refused(): void
    {
        $this->intakeAdmin();
        $party = IntakeParty::create(['name' => 'جهة']);
        $this->classificationFor($party);

        foreach ([['name' => 'اسم آخر'], ['is_active' => false]] as $payload) {
            $this->patchJson("/api/platform/admin/intake/parties/{$party->id}", $payload)
                ->assertStatus(422)
                ->assertJsonPath('code', 'intake_party_endpoint_retired');
        }

        $this->assertSame('جهة', $party->fresh()->name);
        $this->assertTrue((bool) $party->fresh()->is_active);
    }

    public function test_an_admin_without_the_classifications_permission_cannot_configure_routing(): void
    {
        // A platform admin session is not enough: intake configuration needs the
        // explicit master-data.classifications.manage grant, and the delegate
        // enforces it because the service does.
        $this->freshAdmin();
        $group = IntakeGroup::create(['name' => 'مجموعة', 'telegram_chat_id' => '-1001']);
        $party = IntakeParty::create(['name' => 'جهة']);
        $classificationId = $this->classificationFor($party);

        $this->patchJson("/api/platform/admin/intake/parties/{$party->id}", ['group_id' => $group->id])
            ->assertStatus(403);

        $this->assertNull(Classification::findOrFail($classificationId)->intake_group_id);
    }

    public function test_an_unmapped_party_cannot_be_configured(): void
    {
        $this->intakeAdmin();
        $group = IntakeGroup::create(['name' => 'مجموعة', 'telegram_chat_id' => '-1001']);
        // Deliberately not mapped: there is no classification to delegate to.
        $party = IntakeParty::create(['name' => 'جهة معلّقة']);

        $this->patchJson("/api/platform/admin/intake/parties/{$party->id}", ['group_id' => $group->id])
            ->assertStatus(404)
            ->assertJsonPath('code', 'intake_party_not_found');
    }

    // ---- helpers ------------------------------------------------------------

    private function intakeAdmin(): User
    {
        $user = $this->freshAdmin();
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    private function operator(string $name, string $telegramId): IntakeOperator
    {
        return IntakeOperator::create([
            'user_id' => User::factory()->create(['name' => $name])->id,
            'telegram_id' => $telegramId,
        ]);
    }
}
