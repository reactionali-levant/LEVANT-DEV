<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\HierarchyResolution;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * A duplicated legacy Place name is not ambiguous once the row names the branch.
 *
 * The estate predates the shared-Place model, so one depot serving three
 * branches exists as three `distribution_places` rows rather than one row with
 * three assignments. Places are looked up per Classification — which is right,
 * and is what makes a genuinely shared depot resolve to a single record — so
 * those three legacy rows collide on name and every row naming that depot was
 * refused as `ambiguous_exact_match`. On the owner's real file that was 2,463
 * of 5,000 rows.
 *
 * ## Why narrowing is not guessing
 *
 * The refusal is correct when the importer has nothing to tell the candidates
 * apart. It is not correct when the workbook has already said which branch the
 * account belongs to: an Entity resolved from the row is an explicit
 * instruction, and exactly one of the legacy rows is reachable from it. Picking
 * that one is reading the data, not choosing between equals.
 *
 * The rule is deliberately conservative, and the two limbs matter:
 *
 *  * narrowing runs **only** when there is more than one candidate, so healthy
 *    data takes the unchanged path;
 *  * it requires the narrowed set to be **exactly one**. Zero stays ambiguous
 *    and more than one stays ambiguous. There is no first-wins anywhere.
 *
 * Nothing is merged, deleted, or rewritten. The duplicate rows stay exactly as
 * they are; the importer simply stops refusing rows it can answer.
 */
final class SmartImportLegacyPlaceNarrowingTest extends TestCase
{
    use RefreshDatabase;

    private Classification $company;

    private Entity $first;

    private Entity $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Classification::create(['name' => 'شركة الشام']);
        $this->first = $this->entity('الفرع الأول');
        $this->second = $this->entity('الفرع الثاني');
    }

    /** A — two legacy rows, the row names the second branch. */
    public function test_a_the_place_belonging_to_the_named_entity_wins(): void
    {
        $ten = $this->place($this->first, 'المركزية');
        $twenty = $this->place($this->second, 'المركزية');
        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);
        $this->assertSame(0, $batch->summary['blocked'], (string) json_encode($batch->summary['blocked_by']));

        $this->apply($batch);

        $this->assertSame($twenty->id, $account->refresh()->distribution_place_id);

        // And nothing was created, merged or removed.
        $this->assertSame(2, DistributionPlace::query()->where('name', 'المركزية')->count());
        $this->assertNotNull(DistributionPlace::query()->find($ten->id));
    }

    /** B — reachable through an active assignment while the origin is elsewhere. */
    public function test_b_an_active_assignment_reaches_the_place_when_the_origin_does_not(): void
    {
        $third = $this->entity('الفرع الثالث');

        $this->place($this->first, 'المركزية');
        // Origin is the third branch; the row's branch reaches it only by link.
        $twenty = $this->place($third, 'المركزية');
        $this->link($this->second, $twenty);

        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);
        $this->assertSame(0, $batch->summary['blocked'], (string) json_encode($batch->summary['blocked_by']));

        $this->apply($batch);

        $this->assertSame($twenty->id, $account->refresh()->distribution_place_id);
    }

    /** C — the named branch reaches both. Still ambiguous; never first-wins. */
    public function test_c_an_entity_reaching_both_candidates_stays_ambiguous(): void
    {
        $ten = $this->place($this->first, 'المركزية');
        $twenty = $this->place($this->second, 'المركزية');
        $this->link($this->second, $ten);

        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertArrayHasKey(HierarchyResolution::AMBIGUOUS, $batch->summary['blocked_by']);

        $this->apply($batch);
        $this->assertNull($account->refresh()->distribution_place_id, 'a candidate was guessed');
        $this->assertNotNull(DistributionPlace::query()->find($twenty->id));
    }

    /** D — the named branch reaches neither. Ambiguous, and nothing invented. */
    public function test_d_an_entity_reaching_neither_candidate_stays_ambiguous(): void
    {
        $third = $this->entity('الفرع الثالث');
        $fourth = $this->entity('الفرع الرابع');
        $this->place($third, 'المركزية');
        $this->place($fourth, 'المركزية');

        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertArrayHasKey(HierarchyResolution::AMBIGUOUS, $batch->summary['blocked_by']);

        $this->apply($batch);

        $this->assertNull($account->refresh()->distribution_place_id);
        $this->assertSame(2, DistributionPlace::query()->where('name', 'المركزية')->count(), 'a third Place was created');
    }

    /** E — one genuinely shared record serving both branches resolves normally. */
    public function test_e_a_genuinely_shared_place_still_resolves(): void
    {
        $shared = $this->place($this->first, 'المركزية');
        $this->link($this->second, $shared);

        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);
        $this->assertSame(0, $batch->summary['blocked']);

        $this->apply($batch);

        $this->assertSame($shared->id, $account->refresh()->distribution_place_id);
        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
    }

    /** F — the same name in another Classification never leaks in. */
    public function test_f_candidates_never_cross_a_classification(): void
    {
        $other = Classification::create(['name' => 'شركة الفرات']);
        $otherBranch = new Entity;
        $otherBranch->forceFill(['classification_id' => $other->id, 'name' => 'فرع الفرات'])->save();
        $foreign = $this->place($otherBranch, 'المركزية');

        $mine = $this->place($this->second, 'المركزية');
        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الثاني', 'المركزية']]);
        $this->assertSame(0, $batch->summary['blocked'], 'a foreign Classification made the row ambiguous');

        $this->apply($batch);

        $account->refresh();
        $this->assertSame($mine->id, $account->distribution_place_id);
        $this->assertNotSame($foreign->id, $account->distribution_place_id);
    }

    /** G — a named Place under an emptied Entity cell is still a contradiction. */
    public function test_g_a_named_place_with_a_blank_entity_still_blocks(): void
    {
        $this->place($this->first, 'المركزية');
        $this->place($this->second, 'المركزية');
        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', '', 'المركزية']]);

        $this->assertSame(1, $batch->summary['blocked']);
        $this->assertArrayHasKey(
            HierarchyResolution::CONTRADICTORY_HIERARCHY,
            $batch->summary['blocked_by'],
            'narrowing must not run without an Entity from the row',
        );

        $this->apply($batch);
        $this->assertNull($account->refresh()->distribution_place_id);
    }

    /** H — healthy unique data takes the unchanged path. */
    public function test_h_a_single_candidate_resolves_exactly_as_before(): void
    {
        $only = $this->place($this->first, 'المركزية');
        $account = $this->account('700');

        $batch = $this->preview([['700', 'شركة الشام', 'الفرع الأول', 'المركزية']]);
        $this->assertSame(0, $batch->summary['blocked']);

        $this->apply($batch);

        $this->assertSame($only->id, $account->refresh()->distribution_place_id);
        $this->assertSame(1, DistributionPlace::query()->where('name', 'المركزية')->count());
    }

    // ---- helpers -----------------------------------------------------------

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->company->id, 'name' => $name])->save();

        return $entity;
    }

    /** A Place row owned by one Entity, as the legacy per-branch model created them. */
    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    /** An extra active link, on top of whatever the origin already created. */
    private function link(Entity $entity, DistributionPlace $place): void
    {
        $assignment = EntityDistributionPlaceAssignment::query()->firstOrNew([
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ]);
        $assignment->forceFill(['is_active' => true])->save();
    }

    private function account(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['device_type' => 'standard'])->saveQuietly();

        return $account->fresh();
    }

    /** @param list<list<string>> $rows */
    private function preview(array $rows): AccountImportBatch
    {
        $body = "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n".implode('', array_map(
            static fn (array $row): string => implode(',', $row)."\n",
            $rows,
        ));

        $path = (string) tempnam(sys_get_temp_dir(), 'legacy-place-');
        file_put_contents($path, $body);

        return app(SmartImportPreviewService::class)->create(
            $this->actor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];
    }

    private function apply(AccountImportBatch $batch): void
    {
        app(SmartImportApplyService::class)->apply($this->actor(), $batch->reference);
    }

    private ?User $actor = null;

    private function actor(): User
    {
        if ($this->actor === null) {
            $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
            $permissions = app(PlatformPermissionService::class);
            foreach ([
                PlatformPermissionService::ACCOUNTS_IMPORT,
                PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            ] as $key) {
                $permissions->bootstrapGrant($user, $key, new GrantExplicitPermissionCommand);
            }
            $this->actor = $user->fresh();
        }

        return $this->actor;
    }
}
