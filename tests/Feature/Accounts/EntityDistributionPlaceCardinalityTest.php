<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\Accounts\Services\SmartImport\SmartImportApplyService;
use App\Modules\Accounts\Services\SmartImport\SmartImportPreviewService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * An Entity has MANY Distribution Places, and every reader must agree on which.
 *
 * ## The reported defect
 *
 * One Entity was linked to two Places. The admin Distribution Places table
 * showed both relationships; the account editor's الجهة الفرعية dropdown offered
 * only the one that had most recently been created under that Entity. The
 * second Place was not deleted, deactivated or replaced by anything — the
 * dropdown was reading a different table from the one that holds the answer.
 *
 * `entity_distribution_place_assignments` is the authority.
 * `distribution_places.entity_id` records only which Entity a Place was first
 * created under, and one depot serving fifty branches is one row there and
 * fifty rows here. Reading the column answers "where did this come from", which
 * is a question nobody asked, and it silently returns exactly one Place per
 * Entity — so a many-to-many relationship rendered as a one-to-many list, with
 * no error anywhere.
 *
 * ## What this file pins
 *
 * Every surface that answers "which Places does this Entity have" resolves it
 * from the assignments table, and every writer is additive: adding a second
 * Place must never retire the first. Retiring a relationship is its own
 * deliberate master-data action and has its own endpoint.
 */
final class EntityDistributionPlaceCardinalityTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private Classification $classification;

    private Entity $entity;

    private Entity $sibling;

    private DistributionPlace $p1;

    private DistributionPlace $p2;

    private DistributionPlace $p3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف الاختبار']);
        $this->entity = $this->makeEntity('الجهة الأولى');
        $this->sibling = $this->makeEntity('الجهة الثانية');

        /*
         * Creating a Place already records its origin relationship: a `created`
         * hook on the model writes the (origin Entity, Place) assignment. So
         * the fixture only has to add the SHARE and remove the one it wants
         * absent.
         *
         * P1 originates under a different Entity and is shared with $entity —
         * the shape the defect hid, where origin and assignment disagree.
         * P2 originates under $entity. P3 originates under $entity too but its
         * relationship is retired, so the origin column still points at
         * $entity while the authority says no.
         */
        $this->p1 = $this->makePlace($this->sibling, 'مكان أول');
        $this->p2 = $this->makePlace($this->entity, 'مكان ثانٍ');
        $this->p3 = $this->makePlace($this->entity, 'مكان ثالث');

        $this->assign($this->entity, $this->p1);
        $this->retire($this->entity, $this->p3);
    }

    // ---- 1-3, 5-7: the dropdown ------------------------------------------

    public function test_the_dropdown_returns_every_actively_assigned_place(): void
    {
        $this->adminSession();

        $names = $this->placeOptionNames($this->entity);

        // The whole defect in one assertion: two assignments, two options.
        $this->assertSame(['مكان أول', 'مكان ثانٍ'], $names);
    }

    public function test_the_dropdown_returns_no_duplicates(): void
    {
        $this->adminSession();

        // P1 carries two assignment rows — its origin Entity and the share.
        // A join against that table multiplies the Place unless it is written
        // to return one row per Place.
        $this->assertSame(2, EntityDistributionPlaceAssignment::query()
            ->where('distribution_place_id', $this->p1->id)->where('is_active', true)->count());

        $names = $this->placeOptionNames($this->entity);

        $this->assertSame($names, array_values(array_unique($names)));
        $this->assertCount(2, $names);
    }

    public function test_an_unassigned_place_is_not_offered(): void
    {
        $this->adminSession();

        $this->assertNotContains('مكان ثالث', $this->placeOptionNames($this->entity));
    }

    public function test_a_legacy_origin_column_alone_does_not_offer_a_place(): void
    {
        $this->adminSession();

        // P3.entity_id already points at $entity from setUp; it has no active
        // assignment. The column must not be able to speak for the relation.
        $this->assertSame((int) $this->entity->id, (int) $this->p3->entity_id);
        $this->assertNotContains('مكان ثالث', $this->placeOptionNames($this->entity));
    }

    public function test_a_place_whose_origin_is_elsewhere_is_still_offered(): void
    {
        $this->adminSession();

        // The other half of the same rule, and the exact reported case: P1 was
        // created under a sibling Entity and shared. The column says "not
        // yours"; the assignment says otherwise, and the assignment wins.
        $this->assertNotSame((int) $this->entity->id, (int) $this->p1->entity_id);
        $this->assertContains('مكان أول', $this->placeOptionNames($this->entity));
    }

    public function test_an_inactive_assignment_hides_its_place(): void
    {
        $this->adminSession();

        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->entity->id)
            ->where('distribution_place_id', $this->p2->id)
            ->update(['is_active' => false]);

        $names = $this->placeOptionNames($this->entity);

        $this->assertSame(['مكان أول'], $names);
    }

    public function test_a_sibling_entity_does_not_inherit_these_places(): void
    {
        $this->adminSession();

        // The sibling keeps its own Place and gains none of $entity's. Sharing
        // is directional: one assignment row, not a merged pool.
        $this->assertSame(['مكان أول'], $this->placeOptionNames($this->sibling));
    }

    public function test_an_inactive_place_is_not_offered_even_when_assigned(): void
    {
        $this->adminSession();

        $this->p2->forceFill(['is_active' => false])->save();

        $this->assertSame(['مكان أول'], $this->placeOptionNames($this->entity));
    }

    // ---- scope: the fix must not be undone one layer down -------------------

    public function test_an_entity_scoped_user_is_offered_the_shared_place(): void
    {
        $user = $this->loginAs(User::ROLE_EMPLOYEE);
        $this->grantScope($user, 'entity_id', $this->entity->id);

        // Without this, `assignablePlaceIds` filters the options a second time
        // through the same legacy column and the shared Place disappears again
        // for exactly the people most likely to be scoped.
        $this->assertSame(['مكان أول', 'مكان ثانٍ'], $this->placeOptionNames($this->entity));
    }

    // ---- 14: admin table and dropdown answer from one source ----------------

    public function test_the_admin_table_and_the_dropdown_agree(): void
    {
        $this->adminSession();

        $response = $this->json(
            'GET',
            '/api/accounts/master-data/admin/distribution-places?per_page=50',
            [],
            ['Referer' => 'http://localhost/'],
        )->assertOk()->json('items');

        $adminCounts = [];
        foreach ($response as $row) {
            $adminCounts[$row['name']] = (int) $row['entities_count'];
        }

        // P1 is assigned to two Entities (its origin and the share), P2 to one,
        // P3 to none because its relationship is retired. The admin table counts
        // assignments; if the dropdown counted the origin column instead, these
        // numbers and the offered list could not both be right.
        $this->assertSame(2, $adminCounts['مكان أول']);
        $this->assertSame(1, $adminCounts['مكان ثانٍ']);
        $this->assertSame(0, $adminCounts['مكان ثالث']);

        $offered = $this->placeOptionNames($this->entity);
        $withAssignments = array_keys(array_filter($adminCounts, static fn (int $n): bool => $n > 0));

        sort($withAssignments);
        $this->assertSame($withAssignments, $offered);
    }

    // ---- 8-11: Smart Import is additive -------------------------------------

    public function test_smart_import_adding_a_place_keeps_the_existing_one(): void
    {
        // Start: entity -> P1 only.
        $this->retire($this->entity, $this->p2);

        $this->importRows([['900', 'تصنيف الاختبار', 'الجهة الأولى', 'مكان ثانٍ']]);

        $this->assertActive($this->entity, $this->p1, 'the pre-existing assignment must survive');
        $this->assertActive($this->entity, $this->p2, 'the imported assignment must be created');
    }

    public function test_reimporting_the_same_place_creates_no_duplicate(): void
    {
        $this->importRows([['901', 'تصنيف الاختبار', 'الجهة الأولى', 'مكان ثانٍ']]);
        $this->importRows([['901', 'تصنيف الاختبار', 'الجهة الأولى', 'مكان ثانٍ']]);

        $this->assertSame(1, EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->entity->id)
            ->where('distribution_place_id', $this->p2->id)
            ->count());
    }

    public function test_importing_a_third_place_leaves_the_first_two_active(): void
    {
        $this->importRows([['902', 'تصنيف الاختبار', 'الجهة الأولى', 'مكان ثالث']]);

        $this->assertActive($this->entity, $this->p1);
        $this->assertActive($this->entity, $this->p2);
        $this->assertActive($this->entity, $this->p3);

        // And the dropdown now offers all three, which is the point.
        $this->adminSession();
        $this->assertCount(3, $this->placeOptionNames($this->entity));
    }

    /**
     * 12. A retired relationship is REACTIVATED by an import that names it.
     *
     * Documented rather than assumed, because it is a real choice and the
     * opposite is defensible. `EntityPlaceAssignmentService::link()` and the
     * importer both find the existing row and set `is_active = true` instead of
     * inserting a second one — so retiring is not a tombstone.
     *
     * That is the right behaviour for this product: the workbook is the
     * operator's statement of where an account belongs, and a row naming a
     * branch is an assertion that the branch serves it. The alternative would
     * make a retired link permanently unusable through the only bulk tool the
     * operators have, with no message explaining why.
     *
     * The unique (entity, place) pair is what makes this safe: there is one row
     * per relationship whatever its history, so reactivation cannot duplicate.
     */
    public function test_an_import_reactivates_a_retired_assignment_rather_than_duplicating_it(): void
    {
        $this->retire($this->entity, $this->p2);

        $this->importRows([['903', 'تصنيف الاختبار', 'الجهة الأولى', 'مكان ثانٍ']]);

        $this->assertActive($this->entity, $this->p2);
        $this->assertSame(1, EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->entity->id)
            ->where('distribution_place_id', $this->p2->id)
            ->count());
    }

    // ---- 13: the workbook reference-data workflow obeys the same rule -------

    public function test_reference_data_apply_adds_a_place_without_retiring_another(): void
    {
        // A bearer-token surface: this is the workbook's own route, so it is
        // exercised the way the workbook reaches it.
        $operator = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $operator,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            new GrantExplicitPermissionCommand,
        );
        $token = $operator->fresh()->createToken(
            'workbook',
            [ExcelAccountSyncService::ABILITY],
            now()->addDay(),
        )->plainTextToken;

        $this->withToken($token)->postJson('/api/accounts/reference-data/apply', [
            'rows' => [[
                'row' => 2,
                'classification_name' => 'تصنيف الاختبار',
                'entity_name' => 'الجهة الأولى',
                'distribution_place_name' => 'مكان رابع',
            ]],
        ])->assertOk();

        $this->assertActive($this->entity, $this->p1, 'reference-data apply must be additive');
        $this->assertActive($this->entity, $this->p2, 'reference-data apply must be additive');

        $created = DistributionPlace::query()->where('name', 'مكان رابع')->firstOrFail();
        $this->assertActive($this->entity, $created);
    }

    /**
     * A Place created through the website carries the relationship it was
     * created with.
     *
     * This already holds, via a `created` hook on the model rather than
     * anything in the service — which is easy to lose in a refactor and is the
     * reason the dropdown's own bug stayed invisible for so long: creation and
     * reading were wired to two different tables that happened to agree for
     * every Place created under exactly one Entity.
     *
     * Pinned here because if it ever stopped holding, the admin table would
     * count zero Entities for a new Place and saving an account against it
     * would be refused with `place_outside_entity` by the validator, which
     * reads the authoritative table.
     */
    public function test_creating_a_place_through_the_api_records_the_assignment(): void
    {
        $this->adminSession();

        $id = (int) $this->json('POST', '/api/accounts/master-data/distribution-places', [
            'entity_id' => $this->entity->id,
            'name' => 'مكان خامس',
        ], ['Referer' => 'http://localhost/'])->assertCreated()->json('option.id');

        $place = DistributionPlace::query()->findOrFail($id);
        $this->assertActive($this->entity, $place);
        $this->assertContains('مكان خامس', $this->placeOptionNames($this->entity));
    }

    // ---- helpers ------------------------------------------------------------

    /** @return list<string> */
    private function placeOptionNames(Entity $entity): array
    {
        $options = $this->json(
            'GET',
            '/api/accounts/master-data/distribution-places/options?entity_id='.$entity->id,
            [],
            ['Referer' => 'http://localhost/'],
        )->assertOk()->json('options');

        $names = array_map(static fn (array $o): string => (string) $o['name'], $options);
        sort($names);

        return $names;
    }

    private function assertActive(Entity $entity, DistributionPlace $place, string $why = ''): void
    {
        $this->assertTrue(
            EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $entity->id)
                ->where('distribution_place_id', $place->id)
                ->where('is_active', true)
                ->exists(),
            $why !== '' ? $why : "{$entity->name} -> {$place->name} should be an active assignment",
        );
    }

    private function makeEntity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function makePlace(Entity $origin, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $origin->id, 'name' => $name])->save();

        return $place;
    }

    private function assign(Entity $entity, DistributionPlace $place): void
    {
        $row = new EntityDistributionPlaceAssignment;
        $row->forceFill([
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
        ])->save();
    }

    private function retire(Entity $entity, DistributionPlace $place): void
    {
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entity->id)
            ->where('distribution_place_id', $place->id)
            ->update(['is_active' => false]);
    }

    private function importRows(array $rows): void
    {
        $body = "رقم الحساب,التصنيف,الجهة,مكان التوزيع\n".implode('', array_map(
            static fn (array $row): string => implode(',', $row)."\n",
            $rows,
        ));

        $path = (string) tempnam(sys_get_temp_dir(), 'cardinality-');
        file_put_contents($path, $body);

        $batch = app(SmartImportPreviewService::class)->create(
            $this->importActor(),
            new UploadedFile($path, 'accounts.csv', 'text/csv', null, true),
            AccountImportBatch::MODE_UPSERT,
        )['batch'];

        app(SmartImportApplyService::class)->apply($this->importActor(), $batch->reference);
    }

    private ?User $importer = null;

    private function importActor(): User
    {
        if ($this->importer === null) {
            $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
            $permissions = app(PlatformPermissionService::class);
            foreach ([
                PlatformPermissionService::ACCOUNTS_IMPORT,
                PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            ] as $key) {
                $permissions->bootstrapGrant($user, $key, new GrantExplicitPermissionCommand);
            }
            $this->importer = $user->fresh();
        }

        return $this->importer;
    }

    private function adminSession(): User
    {
        return $this->loginAs(User::ROLE_ADMIN);
    }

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

        return $user;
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
        $binary = pack('N*', 0).pack('N*', $counter);
        $hash = hash_hmac('sha1', $binary, $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }

    private function grantScope(User $user, string $column, int $id): void
    {
        $this->withdrawGlobalAccountVisibility($user);

        $grant = new UserScopeGrant;
        $grant->forceFill(['user_id' => $user->id, $column => $id, 'granted_at' => now()])->save();
    }
}
