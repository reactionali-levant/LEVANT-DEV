<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\MasterDataResolver;
use App\Modules\Accounts\Services\MasterDataService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Renaming an Entity is a rename, not a re-creation.
 *
 * Written because the owner is about to rename several Entities by hand and
 * needs to know that accounts stay attached. The invariant is that the primary
 * key never moves: `starlink_accounts.entity_id` points at an id, so as long as
 * the id survives, every account, place, grant and assignment survives with it.
 *
 * This asserts the behaviour rather than the implementation, so it keeps
 * holding if the rename path is refactored.
 */
final class EntityRenamePreservesRelationshipsTest extends TestCase
{
    use RefreshDatabase;

    public function test_renaming_an_entity_keeps_its_id_and_everything_attached_to_it(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $classification = Classification::create(['name' => 'تصنيف ألف']);
        $entity = new Entity;
        $entity->forceFill([
            'classification_id' => $classification->id,
            'name' => 'الاسم القديم',
            'is_active' => true,
        ])->save();
        $originalId = (int) $entity->id;

        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان', 'is_active' => true])->save();

        $account = StarlinkAccount::createWithNumber(['account_number' => '009100']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'is_active' => true,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ])->saveQuietly();

        $entityCountBefore = Entity::query()->count();

        app(MasterDataService::class)->update($admin, 'entity', $originalId, ['name' => 'الاسم الجديد']);

        // The same row, renamed — not a new one beside the old.
        $this->assertSame($entityCountBefore, Entity::query()->count(), 'rename must not create a second Entity');
        $renamed = Entity::query()->findOrFail($originalId);
        $this->assertSame('الاسم الجديد', $renamed->name);
        $this->assertSame($classification->id, (int) $renamed->classification_id);

        // Everything that pointed at the id still does.
        $this->assertSame($originalId, (int) $account->fresh()->entity_id);
        $this->assertSame($originalId, (int) $place->fresh()->entity_id);
        $this->assertSame(
            1,
            EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $originalId)->where('is_active', true)->count(),
            'the Entity↔Place link is untouched by a rename',
        );
    }

    /**
     * The lookup key follows the display name.
     *
     * `MasterDataResolver` indexes on `name_normalized`, and the rename service
     * only assigns `name` — the `NormalizesName` trait derives the other on
     * save. If that ever stopped happening, Excel would keep resolving the OLD
     * name and silently fail on the new one, which is exactly the failure this
     * audit was asked to rule out.
     */
    public function test_the_new_name_resolves_and_the_old_one_stops_resolving(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $classification = Classification::create(['name' => 'تصنيف ألف']);
        $entity = new Entity;
        $entity->forceFill([
            'classification_id' => $classification->id,
            'name' => 'الاسم القديم',
            'is_active' => true,
        ])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان', 'is_active' => true])->save();

        app(MasterDataService::class)->update($admin, 'entity', (int) $entity->id, ['name' => 'الاسم الجديد']);

        $resolved = app(MasterDataResolver::class)->resolve('تصنيف ألف', 'الاسم الجديد', 'مكان');
        $this->assertSame((int) $entity->id, $resolved['ids']['entity_id']);
        $this->assertFalse($resolved['has_pending']);

        // No alias is created automatically, so the old name no longer resolves.
        // Stated as a test because it is the half of the answer that decides
        // whether the workbook has to be updated — and it does.
        $stale = app(MasterDataResolver::class)->resolve('تصنيف ألف', 'الاسم القديم', 'مكان');
        $this->assertNull($stale['ids']['entity_id']);
        $this->assertTrue($stale['has_pending']);
    }
}
