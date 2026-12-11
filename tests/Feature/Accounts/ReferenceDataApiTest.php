<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\EntityPlaceAssignmentService;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\Accounts\Services\MasterDataService;
use App\Modules\Accounts\Services\ReferenceData\ReferenceDataPlanner;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * "إنشاء البيانات المرجعية الناقصة" — the workbook asking for the branches its
 * rows name.
 *
 * ## The two failures this workflow sits between
 *
 * Refusing every row whose branch is new means Data Entry retypes the same three
 * names into the website every day — real, repeated, avoidable work.
 *
 * Creating every unknown name on sight means `شركة الشمأل` becomes a permanent
 * Classification and every account filed under it is filed wrong, invisibly, in
 * the table everything else reports from.
 *
 * So: preview, a human reads the names, confirm, create. The most important
 * assertion in this file is the one that looks least like a feature —
 * **preview writes nothing** — because the entire safety of the design rests on
 * a person seeing the list before anything exists.
 */
final class ReferenceDataApiTest extends TestCase
{
    use RefreshDatabase;

    private const PREVIEW = '/api/accounts/reference-data/preview';

    private const APPLY = '/api/accounts/reference-data/apply';

    private User $operator;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operator = $this->dataEntryUser();
        $this->token = $this->operator->createToken(
            'workbook',
            [ExcelAccountSyncService::ABILITY],
            now()->addDay(),
        )->plainTextToken;
    }

    // ---- nothing to do ---------------------------------------------------------

    public function test_a_selection_with_no_hierarchy_produces_no_actions(): void
    {
        $this->preview([
            ['row' => 3],
            ['row' => 4, 'classification_name' => '', 'entity_name' => '   ', 'distribution_place_name' => null],
        ])
            ->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonPath('blocked', []);
    }

    public function test_a_complete_existing_hierarchy_is_a_no_op(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();

        $response = $this->preview([[
            'classification_name' => $classification->name,
            'entity_name' => $entity->name,
            'distribution_place_name' => $place->name,
        ]])->assertOk();

        $this->assertSame([], $response->json('actions'));
        $this->assertSame(3, count($response->json('existing')));
    }

    // ---- what is missing --------------------------------------------------------

    public function test_a_missing_classification_is_previewed_as_a_create(): void
    {
        $response = $this->preview([['classification_name' => 'تصنيف جديد']])->assertOk();

        $this->assertSame([[
            'action' => ReferenceDataPlanner::ACTION_CREATE_CLASSIFICATION,
            'classification_name' => 'تصنيف جديد',
        ]], $response->json('actions'));
        $this->assertSame(1, $response->json('summary.classifications'));
    }

    public function test_a_missing_entity_under_an_existing_classification_is_previewed(): void
    {
        [$classification] = $this->hierarchy();

        $response = $this->preview([[
            'classification_name' => $classification->name,
            'entity_name' => 'جهة جديدة',
        ]])->assertOk();

        $this->assertSame(0, $response->json('summary.classifications'));
        $this->assertSame(1, $response->json('summary.entities'));
    }

    public function test_a_whole_missing_branch_is_previewed_at_every_level(): void
    {
        $response = $this->preview([[
            'classification_name' => 'تصنيف ج',
            'entity_name' => 'جهة ج',
            'distribution_place_name' => 'مكان ج',
        ]])->assertOk();

        $this->assertSame(1, $response->json('summary.classifications'));
        $this->assertSame(1, $response->json('summary.entities'));
        $this->assertSame(1, $response->json('summary.distribution_places'));
        $this->assertSame(0, $response->json('summary.assignments'));
    }

    /**
     * The place exists in this classification and this entity does not use it.
     *
     * That is an ASSIGNMENT, not a second place. One depot serving fifty
     * branches is one record and fifty assignment rows —
     * `distribution_places.entity_id` says where it was created, never who uses
     * it now, and duplicating on that basis is exactly the mess this workflow
     * exists to stop an operator making by hand.
     */
    public function test_an_existing_place_with_no_link_to_this_entity_is_previewed_as_an_assignment(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $second = $this->entity($classification, 'جهة ثانية');

        $response = $this->preview([[
            'classification_name' => $classification->name,
            'entity_name' => $second->name,
            'distribution_place_name' => $place->name,
        ]])->assertOk();

        $this->assertSame(0, $response->json('summary.distribution_places'), 'a duplicate place was proposed');
        $this->assertSame(1, $response->json('summary.assignments'));
    }

    /**
     * The control for the test above, and the rule docs/project/ARCHITECTURE.md
     * § 4 states outright: the legacy origin column is not current assignment truth.
     */
    public function test_the_legacy_entity_id_column_alone_does_not_satisfy_an_assignment(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $second = $this->entity($classification, 'جهة ثانية');

        // The place's origin column points at `$entity`, and the model's own
        // booted() gave it an active assignment there. Retire that row: the
        // column still says `$entity`, and the authority now says nobody.
        EntityDistributionPlaceAssignment::query()
            ->where('distribution_place_id', $place->id)
            ->update(['is_active' => false]);

        $response = $this->preview([[
            'classification_name' => $classification->name,
            'entity_name' => $entity->name,
            'distribution_place_name' => $place->name,
        ]])->assertOk();

        // Its own origin entity needs a link like anybody else. If the planner
        // read `entity_id`, this would be a no-op and the account would later
        // fail to resolve.
        $this->assertSame(1, $response->json('summary.assignments'));
        $this->assertSame(0, $response->json('summary.distribution_places'));
    }

    // ---- deduplication -----------------------------------------------------------

    public function test_fifty_rows_naming_one_new_branch_produce_one_action_each(): void
    {
        $rows = [];
        for ($i = 0; $i < 50; $i++) {
            $rows[] = [
                'row' => $i + 3,
                'classification_name' => 'تصنيف مكرر',
                'entity_name' => 'جهة مكررة',
                'distribution_place_name' => 'مكان مكرر',
            ];
        }

        $response = $this->preview($rows)->assertOk();

        $this->assertSame(1, $response->json('summary.classifications'));
        $this->assertSame(1, $response->json('summary.entities'));
        $this->assertSame(1, $response->json('summary.distribution_places'));
        $this->assertCount(3, $response->json('actions'));
    }

    public function test_the_same_entity_under_two_places_is_created_once(): void
    {
        $response = $this->preview([
            ['classification_name' => 'ت', 'entity_name' => 'ج', 'distribution_place_name' => 'م١'],
            ['classification_name' => 'ت', 'entity_name' => 'ج', 'distribution_place_name' => 'م٢'],
        ])->assertOk();

        $this->assertSame(1, $response->json('summary.entities'));
        $this->assertSame(2, $response->json('summary.distribution_places'));
    }

    // ---- incoherent input ---------------------------------------------------------

    public function test_an_entity_without_a_classification_is_refused_not_guessed(): void
    {
        $response = $this->preview([['row' => 7, 'entity_name' => 'جهة يتيمة']])->assertOk();

        $this->assertSame([], $response->json('actions'));
        $this->assertSame(
            ReferenceDataPlanner::BLOCKED_ENTITY_WITHOUT_CLASSIFICATION,
            $response->json('blocked.0.reason'),
        );
        $this->assertSame(7, $response->json('blocked.0.row'), 'the row number is carried for the operator');
    }

    public function test_a_place_without_an_entity_is_refused_not_guessed(): void
    {
        $response = $this->preview([[
            'classification_name' => 'ت',
            'distribution_place_name' => 'مكان يتيم',
        ]])->assertOk();

        $this->assertSame(
            ReferenceDataPlanner::BLOCKED_PLACE_WITHOUT_ENTITY,
            $response->json('blocked.0.reason'),
        );
    }

    public function test_a_retired_record_is_named_rather_than_recreated(): void
    {
        $classification = Classification::create(['name' => 'تصنيف متقاعد']);
        $classification->forceFill(['is_active' => false])->save();

        $response = $this->preview([['classification_name' => 'تصنيف متقاعد']])->assertOk();

        $this->assertSame([], $response->json('actions'));
        $this->assertSame(ReferenceDataPlanner::BLOCKED_INACTIVE, $response->json('blocked.0.reason'));
    }

    // ---- preview writes nothing ------------------------------------------------------

    public function test_preview_creates_nothing_at_all(): void
    {
        $before = $this->masterDataCounts();

        $this->preview([
            ['classification_name' => 'تصنيف أ', 'entity_name' => 'جهة أ', 'distribution_place_name' => 'مكان أ'],
            ['classification_name' => 'تصنيف ب', 'entity_name' => 'جهة ب'],
            ['classification_name' => 'تصنيف ج'],
        ])->assertOk();

        // Asserted against every master-data table rather than one of them: a
        // preview that wrote anywhere would defeat the whole design, and the
        // interesting failure is the one nobody thought to look for.
        $this->assertSame($before, $this->masterDataCounts());
    }

    // ---- apply -----------------------------------------------------------------------

    public function test_apply_creates_exactly_what_the_preview_listed(): void
    {
        $rows = [[
            'classification_name' => 'تصنيف التطبيق',
            'entity_name' => 'جهة التطبيق',
            'distribution_place_name' => 'مكان التطبيق',
        ]];

        $preview = $this->preview($rows)->assertOk();
        $apply = $this->apply($rows)->assertOk();

        $this->assertTrue($apply->json('applied'));
        $this->assertSame($preview->json('summary.classifications'), $apply->json('created.classifications'));
        $this->assertSame($preview->json('summary.entities'), $apply->json('created.entities'));
        $this->assertSame($preview->json('summary.distribution_places'), $apply->json('created.distribution_places'));

        $classification = Classification::query()->where('name', 'تصنيف التطبيق')->firstOrFail();
        $entity = Entity::query()->where('name', 'جهة التطبيق')->firstOrFail();
        $place = DistributionPlace::query()->where('name', 'مكان التطبيق')->firstOrFail();

        $this->assertSame($classification->id, $entity->classification_id);
        $this->assertSame($entity->id, $place->entity_id);
        $this->assertTrue(
            EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $entity->id)
                ->where('distribution_place_id', $place->id)
                ->where('is_active', true)
                ->exists(),
            'the new place has no active assignment to its entity',
        );
    }

    public function test_applying_the_same_selection_twice_creates_nothing_the_second_time(): void
    {
        $rows = [[
            'classification_name' => 'تصنيف مرتين',
            'entity_name' => 'جهة مرتين',
            'distribution_place_name' => 'مكان مرتين',
        ]];

        $this->apply($rows)->assertOk();
        $before = $this->masterDataCounts();

        $second = $this->apply($rows)->assertOk();

        $this->assertSame($before, $this->masterDataCounts());
        $this->assertSame(
            ['classifications' => 0, 'entities' => 0, 'distribution_places' => 0, 'assignments' => 0],
            $second->json('created'),
        );
    }

    /**
     * Two operators confirm the same preview.
     *
     * The second Apply must find the object the first one made and carry on. A
     * duplicate-key collision here is not a server error — it is the truthful
     * outcome of two people asking for the same thing — so it resolves to the
     * existing record and the batch continues.
     */
    public function test_a_record_created_between_preview_and_apply_is_adopted_not_duplicated(): void
    {
        $rows = [[
            'classification_name' => 'تصنيف السباق',
            'entity_name' => 'جهة السباق',
        ]];

        $this->preview($rows)->assertOk();

        // Somebody else's Apply lands first, through the same canonical service.
        $other = $this->dataEntryUser();
        app(MasterDataService::class)
            ->createClassification($other, 'تصنيف السباق');

        $this->apply($rows)->assertOk()->assertJsonPath('applied', true);

        $this->assertSame(1, Classification::query()->where('name', 'تصنيف السباق')->count());
        $this->assertSame(1, Entity::query()->where('name', 'جهة السباق')->count());
    }

    /**
     * The window the re-resolve cannot close.
     *
     * `execute()` looks the object up again before writing, which handles the
     * ordinary case of another Apply landing between preview and apply. It
     * cannot handle the row that appears between that lookup and the INSERT —
     * nothing single-threaded can. The database catches that one, and this
     * proves the catch is load-bearing rather than decorative: without it, two
     * operators confirming the same preview at the same instant get a 500 and
     * the whole batch is lost.
     *
     * Forced deterministically with a model event, because scheduling a real
     * race in one process is not something a test can do honestly — and because
     * it cannot, this asserts the SAFE half of the rule: a duplicate failure is
     * adopted only when the object is actually there afterwards. Here the racing
     * insert shares this test's transaction and is rolled back with the failed
     * one, so nothing exists at the end; the batch must therefore fail loudly
     * rather than report a success that created nothing.
     */
    public function test_a_duplicate_failure_that_produced_no_object_is_not_reported_as_success(): void
    {
        $raced = false;
        Classification::creating(function (Classification $pending) use (&$raced): bool|null {
            if ($raced) {
                return null;
            }
            $raced = true;

            // Another request commits the same name, right now.
            DB::table('classifications')->insert([
                'name' => 'تصنيف متسابق',
                'name_normalized' => $pending->name_normalized,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return null;
        });

        try {
            $this->apply([['classification_name' => 'تصنيف متسابق']])->assertStatus(500);
        } finally {
            Classification::flushEventListeners();
        }

        // Nothing half-made, and nobody told it worked.
        $this->assertSame(0, Classification::query()->where('name_normalized', 'تصنيف متسابق')->count());
    }

    public function test_a_blocked_row_refuses_the_whole_batch_and_creates_nothing(): void
    {
        $before = $this->masterDataCounts();

        $this->apply([
            ['classification_name' => 'تصنيف صالح', 'entity_name' => 'جهة صالحة'],
            ['entity_name' => 'جهة يتيمة'],
        ])
            ->assertStatus(422)
            ->assertJsonPath('applied', false);

        // The valid half must not have been created: the operator confirmed one
        // plan, and half of it is not that plan.
        $this->assertSame($before, $this->masterDataCounts());
    }

    public function test_the_created_hierarchy_is_immediately_usable_by_the_row_sync(): void
    {
        $rows = [[
            'classification_name' => 'تصنيف المزامنة',
            'entity_name' => 'جهة المزامنة',
            'distribution_place_name' => 'مكان المزامنة',
        ]];
        $this->apply($rows)->assertOk();

        $account = StarlinkAccount::createWithNumber(['account_number' => '990001']);
        $this->grantScope($this->operator, Classification::query()->where('name', 'تصنيف المزامنة')->value('id'));

        // The row sync's own rule, unrelated to this feature: moving an account
        // between branches needs `starlink-accounts.import`, which is
        // EXPLICIT_ONLY. Granted the way an administrator would, so this test is
        // about whether the new hierarchy RESOLVES rather than about permissions.
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->operator,
            PlatformPermissionService::ACCOUNTS_IMPORT,
            new GrantExplicitPermissionCommand,
        );

        $response = $this->withToken($this->token)->postJson('/api/accounts/excel-sync/rows', [
            'rows' => [[
                'row' => 3,
                'account_number' => '990001',
                'source_classification' => 'تصنيف المزامنة',
                'source_entity' => 'جهة المزامنة',
                'source_distribution_place' => 'مكان المزامنة',
            ]],
        ]);

        $response->assertOk();
        // Named in the message so a failure says WHY the row was refused rather
        // than only that it was.
        $this->assertSame(
            'synced',
            $response->json('results.0.status'),
            'the row sync refused a hierarchy this workflow just created: '.($response->json('results.0.reason') ?? '—'),
        );

        $this->assertNotNull($account->refresh()->distribution_place_id);
    }

    // ---- authorization ----------------------------------------------------------------

    public function test_the_excel_ability_alone_does_not_create_reference_data(): void
    {
        /*
         * The boundary that matters. The token is the same one that syncs rows;
         * the person behind it has had the master-data create permissions taken
         * away. Syncing accounts is not inventing the branches accounts are
         * filed under, and no token ability was widened to build this feature.
         */
        $this->revokeMasterData();

        $this->preview([['classification_name' => 'تصنيف ممنوع']])
            ->assertOk()
            ->assertJsonPath('actions', [])
            ->assertJsonPath('blocked.0.reason', ReferenceDataPlanner::BLOCKED_FORBIDDEN);

        $this->apply([['classification_name' => 'تصنيف ممنوع']])->assertStatus(422);

        $this->assertSame(0, Classification::query()->where('name', 'تصنيف ممنوع')->count());
    }

    /**
     * The operator this workflow is FOR, holding only the key it needs.
     *
     * An `employee` — the role the Excel token is actually issued to — holds
     * none of the `...manage` keys. Measured, not assumed: before
     * `master-data.reference-data.create` existed, this exact user got
     * `permission_denied` at every level in the preview and a refusal from
     * every apply. The feature was unusable by the only people meant to use it.
     */
    public function test_a_data_entry_employee_with_only_the_narrow_key_can_create_the_branch(): void
    {
        $operator = $this->narrowOperator();
        $token = $operator->createToken('wb', [ExcelAccountSyncService::ABILITY], now()->addDay())->plainTextToken;

        $rows = [[
            'classification_name' => 'تصنيف الإدخال',
            'entity_name' => 'جهة الإدخال',
            'distribution_place_name' => 'مكان الإدخال',
        ]];

        $this->withToken($token)->postJson(self::PREVIEW, ['rows' => $rows])
            ->assertOk()
            ->assertJsonPath('blocked', [])
            ->assertJsonPath('summary.classifications', 1)
            ->assertJsonPath('summary.entities', 1)
            ->assertJsonPath('summary.distribution_places', 1);

        $this->withToken($token)->postJson(self::APPLY, ['rows' => $rows])
            ->assertOk()
            ->assertJsonPath('applied', true);

        $classification = Classification::query()->where('name', 'تصنيف الإدخال')->firstOrFail();
        $entity = Entity::query()->where('name', 'جهة الإدخال')->firstOrFail();
        $place = DistributionPlace::query()->where('name', 'مكان الإدخال')->firstOrFail();
        $this->assertSame($classification->id, $entity->classification_id);
        $this->assertTrue(
            EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $entity->id)
                ->where('distribution_place_id', $place->id)
                ->where('is_active', true)
                ->exists(),
        );
    }

    public function test_the_narrow_key_can_link_an_existing_place_to_another_entity(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $second = $this->entity($classification, 'جهة ثانية');

        $operator = $this->narrowOperator();
        $token = $operator->createToken('wb', [ExcelAccountSyncService::ABILITY], now()->addDay())->plainTextToken;

        $this->withToken($token)->postJson(self::APPLY, ['rows' => [[
            'classification_name' => $classification->name,
            'entity_name' => $second->name,
            'distribution_place_name' => $place->name,
        ]]])->assertOk()->assertJsonPath('created.assignments', 1);

        // The link, and no duplicate place.
        $this->assertSame(1, DistributionPlace::query()->where('name', $place->name)->count());
        $this->assertTrue(
            EntityDistributionPlaceAssignment::query()
                ->where('entity_id', $second->id)
                ->where('distribution_place_id', $place->id)
                ->where('is_active', true)
                ->exists(),
        );
    }

    /**
     * Create, and ONLY create.
     *
     * The whole reason for a new key rather than an existing `...manage` one. A
     * holder may add a branch; they may not rename one or retire one. If any of
     * these ever starts succeeding, the key has quietly become the thing it was
     * written to avoid.
     */
    public function test_the_narrow_key_confers_no_administrative_authority(): void
    {
        [$classification, $entity, $place] = $this->hierarchy();
        $operator = $this->narrowOperator();
        $service = app(MasterDataService::class);

        $attempts = [
            'rename a classification' => fn () => $service->update($operator, 'classification', $classification->id, ['name' => 'اسم آخر']),
            'rename an entity' => fn () => $service->update($operator, 'entity', $entity->id, ['name' => 'اسم آخر']),
            'rename a place' => fn () => $service->update($operator, 'distribution_place', $place->id, ['name' => 'اسم آخر']),
            'retire a classification' => fn () => $service->setActive($operator, 'classification', $classification->id, false),
            'retire an entity' => fn () => $service->setActive($operator, 'entity', $entity->id, false),
            'retire a place' => fn () => $service->setActive($operator, 'distribution_place', $place->id, false),
        ];

        foreach ($attempts as $what => $attempt) {
            try {
                $attempt();
                $this->fail("the narrow key was allowed to {$what}");
            } catch (InvalidArgumentException $e) {
                $this->assertSame('permission_denied', $e->getMessage(), $what);
            }
        }

        // And nothing moved.
        $this->assertSame('تصنيف قائم', $classification->fresh()->name);
        $this->assertTrue((bool) $classification->fresh()->is_active);
    }

    /**
     * The narrow key is not a global place manager.
     *
     * `link()` reads that distinction to decide whether a Place from ANOTHER
     * Classification may be attached. This workflow never needs it — it only
     * links a Place found inside the same Classification — and conferring it
     * would let a Data Entry operator wire two companies together.
     */
    public function test_the_narrow_key_cannot_link_across_classifications(): void
    {
        [, , $place] = $this->hierarchy();
        $other = Classification::create(['name' => 'شركة أخرى']);
        $foreign = $this->entity($other, 'جهة أجنبية');

        $operator = $this->narrowOperator();

        try {
            app(EntityPlaceAssignmentService::class)->link($operator, $foreign->id, $place->id);
            $this->fail('the narrow key crossed a classification boundary');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                EntityPlaceAssignmentService::ERR_CROSS_CLASSIFICATION,
                $e->getMessage(),
            );
        }
    }

    /**
     * An own-Classification key plans only in the holder's own Classification
     * (ACC-13).
     *
     * `mayScoped()` / `mayScopedPlaces()` took the target Classification and
     * never read it, so a Classification Supervisor's preview promised an
     * Entity or a Place in ANOTHER company. The apply then refused it inside
     * `MasterDataService::authorizeScoped()` and rolled the whole batch back —
     * no escalation, but a preview that described something the apply would
     * never do. The planner now asks the apply's question.
     */
    public function test_an_own_classification_key_plans_nothing_in_another_classification(): void
    {
        $own = Classification::create(['name' => 'شركتي']);
        $ownEntity = $this->entity($own, 'جهتي');
        $foreign = Classification::create(['name' => 'شركة أخرى']);
        $foreignEntity = $this->entity($foreign, 'جهة أخرى');
        $supervisor = $this->ownClassificationSupervisor($own);

        $foreignRows = [
            ['row' => 3, 'classification_name' => 'شركة أخرى', 'entity_name' => 'جهة جديدة'],
            ['row' => 4, 'classification_name' => 'شركة أخرى', 'entity_name' => 'جهة أخرى', 'distribution_place_name' => 'مكان جديد'],
        ];

        $preview = $this->withToken($supervisor)->postJson(self::PREVIEW, ['rows' => $foreignRows])->assertOk();
        $this->assertSame([], $preview->json('actions'), 'the preview promised a write in another company');
        $this->assertEqualsCanonicalizing(
            ['entity', 'distribution_place'],
            array_column($preview->json('blocked'), 'level'),
        );
        foreach ($preview->json('blocked') as $blocked) {
            $this->assertSame(ReferenceDataPlanner::BLOCKED_FORBIDDEN, $blocked['reason']);
        }

        $before = $this->masterDataCounts();
        $this->withToken($supervisor)->postJson(self::APPLY, ['rows' => $foreignRows])->assertStatus(422);
        $this->assertSame($before, $this->masterDataCounts());
        $this->assertSame(0, Entity::query()->where('classification_id', $foreign->id)->where('name', 'جهة جديدة')->count());
        $this->assertNotNull($foreignEntity->fresh());
    }

    public function test_an_own_classification_key_still_plans_and_creates_in_its_own(): void
    {
        // The control: the same person, in the Classification they serve.
        $own = Classification::create(['name' => 'شركتي']);
        $this->entity($own, 'جهتي');
        $supervisor = $this->ownClassificationSupervisor($own);

        $rows = [
            ['row' => 3, 'classification_name' => 'شركتي', 'entity_name' => 'جهة جديدة'],
            ['row' => 4, 'classification_name' => 'شركتي', 'entity_name' => 'جهتي', 'distribution_place_name' => 'مكان جديد'],
        ];

        $preview = $this->withToken($supervisor)->postJson(self::PREVIEW, ['rows' => $rows])->assertOk();
        $this->assertSame([], $preview->json('blocked'));
        $this->assertEqualsCanonicalizing(
            [ReferenceDataPlanner::ACTION_CREATE_ENTITY, ReferenceDataPlanner::ACTION_CREATE_PLACE],
            array_column($preview->json('actions'), 'action'),
        );

        $this->withToken($supervisor)->postJson(self::APPLY, ['rows' => $rows])->assertOk();
        $this->assertSame(1, Entity::query()->where('classification_id', $own->id)->where('name', 'جهة جديدة')->count());
        $this->assertSame(1, DistributionPlace::query()->where('name', 'مكان جديد')->count());
    }

    public function test_a_classification_the_batch_creates_is_nobody_s_own(): void
    {
        // The null branch of `isOwnClassification()`, reached by a Supervisor
        // who also holds `classifications.manage` by name: the new company is
        // planned, and a branch under it is not — `authorizeScoped()` would
        // refuse it, because the assignment names their own company.
        $own = Classification::create(['name' => 'شركتي']);
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        $this->grantScope($user, (int) $own->id);
        $permissions = app(PlatformPermissionService::class);
        $permissions->bootstrapGrant($user, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE, new GrantExplicitPermissionCommand);
        $user = $user->fresh();
        $this->assertTrue($permissions->allows($user, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN));
        $this->assertFalse($permissions->allows($user, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE));
        $this->assertFalse($permissions->allows($user, PlatformPermissionService::MASTER_DATA_REFERENCE_CREATE));
        $token = $user->createToken('workbook', [ExcelAccountSyncService::ABILITY], now()->addDay())->plainTextToken;

        $rows = [['row' => 3, 'classification_name' => 'شركة جديدة', 'entity_name' => 'جهة جديدة']];

        $preview = $this->withToken($token)->postJson(self::PREVIEW, ['rows' => $rows])->assertOk();
        $this->assertSame([ReferenceDataPlanner::ACTION_CREATE_CLASSIFICATION], array_column($preview->json('actions'), 'action'));
        $this->assertSame([['entity', ReferenceDataPlanner::BLOCKED_FORBIDDEN]], array_map(
            fn (array $blocked): array => [$blocked['level'], $blocked['reason']],
            $preview->json('blocked'),
        ));

        $before = $this->masterDataCounts();
        $this->withToken($token)->postJson(self::APPLY, ['rows' => $rows])->assertStatus(422);
        $this->assertSame($before, $this->masterDataCounts());
    }

    /**
     * A Place belongs where it was CREATED, and the preview asks that too (ACC-13).
     *
     * The depot was created in one company and a global manager already shares
     * it with a branch of a second. `placeInClassification()` finds it inside
     * the second company through that link, so a holder of the second
     * company's own-Classification key was promised a further branch's link —
     * and `link()`, which reads the Place's ORIGIN, refused it as
     * `relationship_crosses_classification` and rolled the batch back. Only a
     * global place manager may link across an origin; the preview now says so.
     */
    public function test_an_own_classification_key_is_not_promised_a_place_from_another_origin(): void
    {
        [$partner, $second, $depot, $rows] = $this->depotSharedAcrossOrigin();
        $supervisor = $this->ownClassificationSupervisor($partner);

        $this->assertCrossOriginLinkRefused($supervisor, $rows, $second, $depot);
    }

    public function test_the_narrow_key_is_not_promised_a_place_from_another_origin(): void
    {
        [, $second, $depot, $rows] = $this->depotSharedAcrossOrigin();
        $operator = $this->narrowOperator();
        $this->assertFalse(app(PlatformPermissionService::class)->allows($operator, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE));
        $token = $operator->createToken('wb', [ExcelAccountSyncService::ABILITY], now()->addDay())->plainTextToken;

        $this->assertCrossOriginLinkRefused($token, $rows, $second, $depot);
    }

    public function test_a_global_place_manager_is_promised_and_given_a_place_from_another_origin(): void
    {
        // The control: the same topology for the one authority `link()` lets
        // cross, so the two refusals above are the origin rule and not a
        // blanket one.
        [, $second, $depot, $rows] = $this->depotSharedAcrossOrigin();
        $this->assertTrue(app(PlatformPermissionService::class)->allows($this->operator, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE));

        $preview = $this->preview($rows)->assertOk();
        $this->assertSame([], $preview->json('blocked'));
        $this->assertSame([ReferenceDataPlanner::ACTION_ASSIGN_PLACE], array_column($preview->json('actions'), 'action'));

        $this->apply($rows)->assertOk()->assertJsonPath('created.assignments', 1);
        $this->assertTrue(EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $second->id)
            ->where('distribution_place_id', $depot->id)
            ->where('is_active', true)
            ->exists());
        $this->assertSame(1, DistributionPlace::query()->where('name', $depot->name)->count());
    }

    public function test_the_narrow_key_is_explicit_only_and_no_role_confers_it(): void
    {
        // A permission a role could confer would arrive with the role, and
        // "everyone who is an employee may create master data" is not the grant
        // anybody made.
        $permissions = app(PlatformPermissionService::class);

        foreach ([User::ROLE_EMPLOYEE, User::ROLE_ADMIN, User::ROLE_BILLING, User::ROLE_CLASSIFICATION_SUPERVISOR] as $role) {
            $user = User::factory()->create(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN]);
            $this->assertFalse(
                $permissions->allows($user->fresh(), PlatformPermissionService::MASTER_DATA_REFERENCE_CREATE),
                "the {$role} role confers the reference-data key",
            );
        }

        $this->assertDatabaseHas('platform_permissions', ['key' => 'master-data.reference-data.create']);
        $this->assertSame(0, DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.key', 'master-data.reference-data.create')
            ->count());
    }

    public function test_a_request_without_the_excel_ability_is_refused(): void
    {
        $token = $this->operator->createToken('wrong', ['module.starlink.code.request'], now()->addDay());

        $this->withToken($token->plainTextToken)
            ->postJson(self::PREVIEW, ['rows' => [['classification_name' => 'ت']]])
            ->assertStatus(403);
    }

    public function test_a_request_without_a_token_is_refused(): void
    {
        $this->postJson(self::PREVIEW, ['rows' => [['classification_name' => 'ت']]])->assertStatus(401);
    }

    public function test_the_batch_size_is_bounded(): void
    {
        $rows = array_fill(0, 201, ['classification_name' => 'ت']);

        $this->preview($rows)->assertStatus(422)->assertJsonPath('code', 'validation_error');
    }

    // ---- audit --------------------------------------------------------------------------

    public function test_every_created_object_is_audited_and_no_row_content_is_logged(): void
    {
        $this->apply([[
            'row' => 42,
            'classification_name' => 'تصنيف مدقق',
            'entity_name' => 'جهة مدققة',
            'distribution_place_name' => 'مكان مدقق',
        ]])->assertOk();

        foreach ([
            'master-data.classification.created',
            'master-data.entity.created',
            'master-data.distribution_place.created',
        ] as $action) {
            $this->assertDatabaseHas('audit_events', ['action' => $action, 'result' => 'success']);
        }

        // The names are master data and belong in the log. The workbook row
        // number is a coordinate in somebody's spreadsheet and is not.
        // Decoded, not matched as raw JSON: the column stores `ت...`
        // escapes, so a substring check against the Arabic would pass or fail
        // for the wrong reason entirely.
        $metadata = json_decode((string) DB::table('audit_events')
            ->where('action', 'master-data.classification.created')
            ->value('metadata'), true);

        $this->assertSame('تصنيف مدقق', $metadata['name'] ?? null);
        $this->assertArrayNotHasKey('row', $metadata, 'a workbook row number is not audit data');
    }

    // ---- helpers ---------------------------------------------------------------------------

    /** @param list<array<string,mixed>> $rows */
    private function preview(array $rows): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::PREVIEW, ['rows' => $rows]);
    }

    /** @param list<array<string,mixed>> $rows */
    private function apply(array $rows): TestResponse
    {
        return $this->withToken($this->token)->postJson(self::APPLY, ['rows' => $rows]);
    }

    /** @return array<string,int> */
    private function masterDataCounts(): array
    {
        return [
            'classifications' => Classification::query()->count(),
            'entities' => Entity::query()->count(),
            'places' => DistributionPlace::query()->count(),
            'assignments' => EntityDistributionPlaceAssignment::query()->count(),
        ];
    }

    /** @return array{Classification,Entity,DistributionPlace} */
    private function hierarchy(): array
    {
        $classification = Classification::create(['name' => 'تصنيف قائم']);
        $entity = $this->entity($classification, 'جهة قائمة');
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مكان قائم', 'name_normalized' => 'مكان قائم'])->save();

        return [$classification, $entity, $place->fresh()];
    }

    /**
     * A depot created in one company and already shared, by a global manager,
     * with a branch of a second; the row asks to link it to the second
     * company's other branch.
     *
     * @return array{Classification,Entity,DistributionPlace,list<array<string,mixed>>}
     */
    private function depotSharedAcrossOrigin(): array
    {
        $origin = Classification::create(['name' => 'شركة المنشأ']);
        $originEntity = $this->entity($origin, 'جهة المنشأ');
        $depot = new DistributionPlace;
        $depot->forceFill(['entity_id' => $originEntity->id, 'name' => 'مستودع مشترك', 'name_normalized' => 'مستودع مشترك'])->save();

        $partner = Classification::create(['name' => 'شركة الشريك']);
        $first = $this->entity($partner, 'الجهة الأولى');
        $second = $this->entity($partner, 'الجهة الثانية');
        (new EntityDistributionPlaceAssignment)->forceFill([
            'entity_id' => $first->id,
            'distribution_place_id' => $depot->id,
            'is_active' => true,
        ])->save();

        $rows = [[
            'row' => 3,
            'classification_name' => 'شركة الشريك',
            'entity_name' => 'الجهة الثانية',
            'distribution_place_name' => 'مستودع مشترك',
        ]];

        return [$partner, $second, $depot->fresh(), $rows];
    }

    /** @param list<array<string,mixed>> $rows */
    private function assertCrossOriginLinkRefused(string $token, array $rows, Entity $second, DistributionPlace $depot): void
    {
        $preview = $this->withToken($token)->postJson(self::PREVIEW, ['rows' => $rows])->assertOk();
        $this->assertNotContains(
            ReferenceDataPlanner::ACTION_ASSIGN_PLACE,
            array_column($preview->json('actions'), 'action'),
            'the preview promised a link the apply refuses',
        );
        $this->assertSame([['distribution_place', ReferenceDataPlanner::BLOCKED_FORBIDDEN]], array_map(
            fn (array $blocked): array => [$blocked['level'], $blocked['reason']],
            $preview->json('blocked'),
        ));

        $before = $this->masterDataCounts();
        $this->withToken($token)->postJson(self::APPLY, ['rows' => $rows])->assertStatus(422);
        $this->assertSame($before, $this->masterDataCounts());
        $this->assertFalse(EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $second->id)
            ->where('distribution_place_id', $depot->id)
            ->exists());
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill([
            'classification_id' => $classification->id,
            'name' => $name,
            'name_normalized' => $name,
        ])->save();

        return $entity;
    }

    private function dataEntryUser(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        // Classification management is EXPLICIT_ONLY: no role confers it, so the
        // fixture grants it exactly as an administrator would for a named person.
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    /**
     * The intended operator: an `employee`, holding ONLY the narrow key.
     *
     * No manage keys, no admin flag. If this workflow works for them and the
     * administrative attempts above do not, the model is right.
     */
    private function narrowOperator(): User
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);

        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::MASTER_DATA_REFERENCE_CREATE,
            new GrantExplicitPermissionCommand,
        );

        return $user->fresh();
    }

    /**
     * A Classification Supervisor: the own-Classification keys by role, one
     * Classification by assignment, and a workbook token. Returns the token.
     */
    private function ownClassificationSupervisor(Classification $own): string
    {
        $user = User::factory()->create(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR]);
        $this->grantScope($user, (int) $own->id);
        $user = $user->fresh();

        $permissions = app(PlatformPermissionService::class);
        $this->assertTrue($permissions->allows($user, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN));
        $this->assertTrue($permissions->allows($user, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN));
        $this->assertFalse($permissions->allows($user, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE));
        $this->assertFalse($permissions->allows($user, PlatformPermissionService::MASTER_DATA_REFERENCE_CREATE));

        return $user->createToken('workbook', [ExcelAccountSyncService::ABILITY], now()->addDay())->plainTextToken;
    }

    private function revokeMasterData(): void
    {
        DB::table('platform_user_permissions')->delete();
        DB::table('platform_role_permissions as rp')
            ->join('platform_permissions as p', 'p.id', '=', 'rp.permission_id')
            ->whereIn('p.key', [
                PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
                PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE,
                PlatformPermissionService::MASTER_DATA_PLACES_MANAGE,
                PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN,
                PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN,
            ])
            ->delete();
    }

    private function grantScope(User $user, int $classificationId): void
    {
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classificationId,
            'granted_at' => now(),
        ])->save();
    }
}
