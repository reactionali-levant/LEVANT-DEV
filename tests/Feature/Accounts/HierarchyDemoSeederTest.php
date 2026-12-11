<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Database\Seeders\HierarchyDemoSeeder;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The browser fixtures are only useful if they still run. This keeps the seeder
 * honest about the awkward cases it exists to produce.
 */
final class HierarchyDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_the_cases_the_browser_checklist_depends_on(): void
    {
        $this->seed(HierarchyDemoSeeder::class);

        $this->assertSame(2, Classification::query()->count());
        $this->assertSame(4, Entity::query()->count());
        $this->assertSame(1, Entity::query()->where('is_active', false)->count());
        $this->assertSame(1, DistributionPlace::query()->where('is_active', false)->count());

        // At least one grant at each level, so inheritance can be compared side
        // by side. Two are at classification level: a scoped employee and the
        // read-only billing user.
        $this->assertSame(2, UserScopeGrant::query()->whereNotNull('classification_id')->count());
        $this->assertSame(1, UserScopeGrant::query()->whereNotNull('entity_id')->count());
        $this->assertSame(1, UserScopeGrant::query()->whereNotNull('distribution_place_id')->count());

        $this->assertSame(1, IntakeParty::query()->whereNotNull('classification_id')->count());
        $this->assertSame(1, IntakeParty::query()->whereNull('classification_id')->count());
    }

    public function test_it_seeds_both_a_structured_and_a_historical_submission(): void
    {
        $this->seed(HierarchyDemoSeeder::class);

        $structured = IntakeSubmission::query()->whereNotNull('distribution_place_id')->first();
        $historical = IntakeSubmission::query()->whereNull('distribution_place_id')->first();

        $this->assertNotNull($structured);
        $this->assertNotNull($historical);
        $this->assertTrue($structured->hierarchySnapshot()['resolved']);
        $this->assertFalse($historical->hierarchySnapshot()['resolved']);
        $this->assertSame('مكان مكتوب يدوياً', $historical->hierarchySnapshot()['distribution_place']);
    }
}
