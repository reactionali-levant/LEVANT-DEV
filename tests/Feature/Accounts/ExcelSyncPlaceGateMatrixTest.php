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
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Every gate a NON-EMPTY الجهة الفرعية (Distribution Place) opens, and which key answers each.
 *
 * ## Three gates, in order, and the move gate is the LAST
 *
 * A row refused by an earlier gate never reaches the later ones, so import
 * authority alone changes nothing for a row that fails gate 1 — which is why
 * granting `starlink-accounts.import` did not fix the reported rows:
 *
 *   1. the name must RESOLVE to a Distribution Place that exists;
 *   2. if it resolves but this Entity is not linked to it, linking is a
 *      place-management act (`canCreatePlaces`);
 *   3. only then, moving the account is Smart Import's authority
 *      (`canApply && canUpsert`).
 *
 * And gate 1 has no key at all. When the name does not exist, an actor WITH
 * every creation permission does not get the place created — the resolver
 * proposes it and this boundary refuses the proposal, `hierarchy_not_found`,
 * because a workbook token must not mint master data from a typo. More
 * authority makes that row fail differently, never succeed.
 *
 * ## The differential this explains
 *
 *     blank                 -> succeeds
 *     "بتعليمات المركزية"   -> fails
 *     "ب"                    -> fails
 *
 * Read as "the value does not matter", which is true and is not the same as
 * "the content is not being looked at". Every value tried named a Place the
 * estate does not have, so every value hit gate 1.
 *
 * Blank is narrower than it looks, and this file corrects the earlier reading
 * of it. A blank cell does not preserve — the workbook sends the column, so
 * blank is an instruction to CLEAR. It succeeded on the reported rows only
 * because those accounts carry no place, and clearing nothing is not a change.
 * The same blank cell on an account that HAS a place is a move and is refused
 * by gate 3.
 *
 * ## What each test pins
 *
 * The five cases A–E below are the runtime cases, each measured rather than
 * predicted, plus the permission matrix that says which key moves which gate —
 * including the two that no key moves.
 */
final class ExcelSyncPlaceGateMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/accounts/excel-sync/rows';

    private Classification $classification;

    private Entity $entity;

    /** An existing, linked Place — the account's current home in cases C and D. */
    private DistributionPlace $placeOne;

    /** A second existing, linked Place in the same branch. */
    private DistributionPlace $placeTwo;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف الاختبار']);

        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id,
            'name' => 'جهة الاختبار',
        ])->save();

        $this->placeOne = $this->place('مكان الأول');
        $this->placeTwo = $this->place('مكان الثاني');

        $this->actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    // ---- the fixture must be what it claims -------------------------------

    /**
     * A control. Without it every refusal below could be a broken fixture.
     *
     * Both Places exist, are active, and are linked to the Entity — so a
     * refusal in the matrix is authority or resolution, never an unlinked row
     * the test forgot to create.
     */
    public function test_the_fixture_places_exist_and_are_linked(): void
    {
        foreach ([$this->placeOne, $this->placeTwo] as $place) {
            $this->assertTrue((bool) $place->fresh()->is_active);
            $this->assertTrue(
                EntityDistributionPlaceAssignment::query()
                    ->where('entity_id', $this->entity->id)
                    ->where('distribution_place_id', $place->id)
                    ->where('is_active', true)
                    ->exists(),
                'the fixture Place is not linked to the Entity, so the matrix would measure the wrong gate',
            );
        }
    }

    // ---- CASE E: blank ------------------------------------------------------

    /**
     * Blank CLEARS. It does not preserve — and that distinction is the whole
     * reason "blank works" was read as "blank is safe".
     *
     * The workbook always sends the mapped hierarchy columns, so a blank cell
     * is a column the file HAS and left empty: an instruction to clear. On an
     * account that carries a place that is a change like any other, it is a
     * move, and the move gate refuses it exactly as a new value would.
     *
     * So blank succeeded for the reported accounts for a narrower reason than
     * it appeared: those rows already had NO place, and clearing nothing is not
     * a change. An account that HAS a place gets the identical refusal from a
     * blank cell.
     */
    public function test_case_e_blank_clears_and_is_therefore_a_move(): void
    {
        $account = $this->account('500', $this->placeOne);
        $token = $this->token();

        $this->sync($token, '500', '')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'permission_denied');
        $this->assertSame((int) $this->placeOne->id, (int) $account->fresh()->distribution_place_id);

        $this->grant(PlatformPermissionService::ACCOUNTS_IMPORT);

        $this->sync($token, '500', '')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('اسم جديد', $account->fresh()->account_name);
        $this->assertNull($account->fresh()->distribution_place_id, 'a blank cell did not clear the place');
    }

    /**
     * Blank on an account that has no place is genuinely no change — which is
     * the case the reported rows are in, and why blank looked unconditionally
     * safe.
     */
    public function test_case_e_blank_on_an_account_without_a_place_syncs(): void
    {
        $account = $this->account('501', null);

        $this->assertFalse(
            app(PlatformPermissionService::class)
                ->allows($this->actor, PlatformPermissionService::ACCOUNTS_IMPORT),
            'the actor holds the import key, so this would not show that no gate was reached',
        );

        $this->sync($this->token(), '501', '')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');

        $this->assertNull($account->fresh()->distribution_place_id);
    }

    // ---- CASE D: the same place restated -----------------------------------

    /**
     * Restating the place the account already sits in is not a move.
     *
     * The load-bearing half of the move gate: it refuses CHANGES, not the
     * mention of a hierarchy. An operator re-sending an unchanged row must not
     * need import authority, and this is what stops the gate from turning into
     * "the workbook may never name a place".
     */
    public function test_case_d_restating_the_current_place_needs_no_import_key(): void
    {
        $account = $this->account('502', $this->placeOne);

        $this->assertFalse(
            app(PlatformPermissionService::class)
                ->allows($this->actor, PlatformPermissionService::ACCOUNTS_IMPORT),
            'the actor already holds the import key, so this would prove nothing',
        );

        $this->sync($this->token(), '502', 'مكان الأول')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');

        $this->assertSame((int) $this->placeOne->id, (int) $account->fresh()->distribution_place_id);
    }

    // ---- CASE C: one existing place to another -----------------------------

    /** P1 -> P2 is a move, and the move gate answers it. */
    public function test_case_c_moving_between_two_existing_places_needs_the_import_key(): void
    {
        $account = $this->account('503', $this->placeOne);
        $token = $this->token();

        $this->sync($token, '503', 'مكان الثاني')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'permission_denied');
        $this->assertSame((int) $this->placeOne->id, (int) $account->fresh()->distribution_place_id);

        $this->grant(PlatformPermissionService::ACCOUNTS_IMPORT);

        $this->sync($token, '503', 'مكان الثاني')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');
        $this->assertSame((int) $this->placeTwo->id, (int) $account->fresh()->distribution_place_id);
    }

    // ---- CASE A: null -> an existing place ---------------------------------

    /** NULL -> P is a move too, and the same key opens it. */
    public function test_case_a_filling_an_empty_place_needs_the_import_key(): void
    {
        $account = $this->account('504', null);
        $token = $this->token();

        $this->sync($token, '504', 'مكان الأول')
            ->assertOk()
            ->assertJsonPath('results.0.reason', 'permission_denied');

        $this->grant(PlatformPermissionService::ACCOUNTS_IMPORT);

        $this->sync($token, '504', 'مكان الأول')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');
        $this->assertSame((int) $this->placeOne->id, (int) $account->fresh()->distribution_place_id);
    }

    // ---- CASE B: an unknown name -------------------------------------------

    /**
     * The finding. A name the estate does not carry is refused by EVERY actor.
     *
     * With no creation authority the resolver blocks first, and the reason
     * names creation because that is what would be required. With full
     * creation authority the resolver PROPOSES the place and this boundary
     * refuses the proposal — a workbook token does not mint master data.
     *
     * Both are failures, and no import key appears in either answer. This is
     * why granting `starlink-accounts.import` changed nothing for the reported
     * rows.
     */
    public function test_case_b_an_unknown_place_name_fails_for_everyone(): void
    {
        $account = $this->account('505', null);
        $permissions = app(PlatformPermissionService::class);

        // An employee: no place-management authority at all.
        $this->actor = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_admin' => false]);
        $this->assertFalse($permissions->allows($this->actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE));

        $this->sync($this->token(), '505', 'ب')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'requires_admin_hierarchy_creation');

        // An admin, who DOES hold place management, plus the import key. The
        // strongest actor this boundary can carry — and the row still fails.
        $this->actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->assertTrue($permissions->allows($this->actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE));
        $this->grant(PlatformPermissionService::ACCOUNTS_IMPORT);

        $this->sync($this->token(), '505', 'ب')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'hierarchy_not_found');

        $this->assertNull($account->fresh()->distribution_place_id, 'an unknown name wrote a place anyway');
        $this->assertNull($account->fresh()->account_name, 'a refused row wrote its other columns');
    }

    /**
     * The reported phrase behaves exactly like the single letter.
     *
     * Same gate, same reason, same everything. Content is not being inspected;
     * both names are simply absent from the estate.
     */
    public function test_case_b_the_reported_phrase_is_an_unknown_name_like_any_other(): void
    {
        $this->account('506', null);
        $this->grant(PlatformPermissionService::ACCOUNTS_IMPORT);
        $token = $this->token();

        foreach (['ب', 'بتعليمات المركزية', 'اسم لا وجود له'] as $unknown) {
            $this->sync($token, '506', $unknown)
                ->assertOk()
                ->assertJsonPath('results.0.status', 'failed')
                ->assertJsonPath('results.0.reason', 'hierarchy_not_found');
        }
    }

    // ---- CASE A': the place exists but this Entity is not linked to it -----

    /**
     * The gate BETWEEN resolution and the move, and the one the import key
     * cannot answer.
     *
     * A Place is identified by (classification, name); an Entity reaches it
     * through `entity_distribution_place_assignments`. A depot that exists in
     * the branch's classification but has never served this branch needs the
     * link created, and creating it is place management — so an employee
     * holding the import key is still refused, and the reason names creation
     * rather than permission.
     *
     * ## This gate is enforced twice, and each guard hides the other
     *
     * `HierarchyResolutionService` blocks it, and `ExcelAccountSyncService`
     * blocks it again on `needsPlaceAssignment`. Disabling EITHER one alone
     * leaves this test green, because the survivor still refuses the row —
     * measured, not assumed. Only disabling both turns it red.
     *
     * Recorded because it is the shape CLAUDE.md warns about: two guards where
     * one silently covers the other, so a future edit can delete one and watch
     * every test still pass. Both are kept — the resolver's answer is the one
     * that names the reason, the service's is this boundary refusing to act on
     * a resolution it was handed — but anyone removing one should know the
     * suite will not object.
     */
    public function test_an_existing_but_unlinked_place_needs_place_management_not_the_import_key(): void
    {
        $orphan = $this->place('مكان غير مرتبط');
        EntityDistributionPlaceAssignment::query()
            ->where('distribution_place_id', $orphan->id)
            ->delete();

        $this->account('507', null);

        // An employee holding the import key and nothing else.
        $this->actor = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_admin' => false]);
        $this->grant(PlatformPermissionService::ACCOUNTS_IMPORT);

        $this->sync($this->token(), '507', 'مكان غير مرتبط')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'failed')
            ->assertJsonPath('results.0.reason', 'requires_admin_hierarchy_creation');

        // An admin holds place management, so the link is theirs to make.
        $this->actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->grant(PlatformPermissionService::ACCOUNTS_IMPORT);

        $this->sync($this->token(), '507', 'مكان غير مرتبط')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');
    }

    // ---- A4: the permission matrix -----------------------------------------

    /**
     * Which key answers the MOVE gate, on the production permission model.
     *
     * `admin` alone does not: the import keys are EXPLICIT_ONLY and live in
     * `platform_user_permissions`, granted per named person. That is the fact
     * that made this incident confusing, because a token believed to be "an
     * admin token" is normally assumed to be unrestricted.
     */
    public function test_the_move_gate_matrix(): void
    {
        $cases = [
            // [role, is_admin, granted key or null, expected status]
            'admin role alone' => [User::ROLE_ADMIN, true, null, 'failed'],
            'admin + import' => [User::ROLE_ADMIN, true, PlatformPermissionService::ACCOUNTS_IMPORT, 'synced'],
            'admin + import.upsert' => [User::ROLE_ADMIN, true, PlatformPermissionService::ACCOUNTS_IMPORT_UPSERT, 'synced'],
            'admin + import.insert' => [User::ROLE_ADMIN, true, PlatformPermissionService::ACCOUNTS_IMPORT_INSERT, 'failed'],
            'employee alone' => [User::ROLE_EMPLOYEE, false, null, 'failed'],
            'employee + import' => [User::ROLE_EMPLOYEE, false, PlatformPermissionService::ACCOUNTS_IMPORT, 'synced'],
            'employee + import.upsert' => [User::ROLE_EMPLOYEE, false, PlatformPermissionService::ACCOUNTS_IMPORT_UPSERT, 'synced'],
        ];

        $number = 600;
        foreach ($cases as $label => [$role, $isAdmin, $key, $expected]) {
            $number++;
            $account = $this->account((string) $number, null);
            $this->actor = User::factory()->create(['role' => $role, 'is_admin' => $isAdmin]);
            if ($key !== null) {
                $this->grant($key);
            }

            $response = $this->sync($this->token(), (string) $number, 'مكان الأول')
                ->assertOk()
                ->assertJsonPath('results.0.status', $expected);

            // The REASON, not only the status: a refusal that started arriving
            // as `hierarchy_not_found` would mean the row stopped reaching this
            // gate at all, and the matrix would still look green.
            if ($expected === 'failed') {
                $response->assertJsonPath('results.0.reason', 'permission_denied');
            }

            $this->assertSame(
                $expected === 'synced' ? (int) $this->placeOne->id : null,
                $account->fresh()->distribution_place_id === null
                    ? null
                    : (int) $account->fresh()->distribution_place_id,
                "case: {$label}",
            );
        }
    }

    // ---- A2 sabotage: the token acts as the PERSON, live -------------------

    /**
     * A grant issued to somebody else does nothing for this token.
     *
     * The token acts AS the named person and authority is read from them at
     * request time. So a permission granted to the wrong account — the failure
     * this investigation had to rule out — leaves the row refused exactly as
     * before, while granting to the token's own person on the SAME token fixes
     * it without re-issuing anything.
     */
    public function test_a_grant_to_a_different_user_does_not_move_this_token(): void
    {
        $account = $this->account('700', null);
        $token = $this->token();

        $bystander = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        app(PlatformPermissionService::class)->bootstrapGrant(
            $bystander,
            PlatformPermissionService::ACCOUNTS_IMPORT,
            new GrantExplicitPermissionCommand,
        );

        $this->sync($token, '700', 'مكان الأول')
            ->assertOk()
            ->assertJsonPath('results.0.reason', 'permission_denied');
        $this->assertNull($account->fresh()->distribution_place_id);

        // The same grant, to the token's own person, and the same token.
        $this->grant(PlatformPermissionService::ACCOUNTS_IMPORT);

        $this->sync($token, '700', 'مكان الأول')
            ->assertOk()
            ->assertJsonPath('results.0.status', 'synced');
    }

    // ---- helpers ------------------------------------------------------------

    private function sync(string $token, string $number, string $place): TestResponse
    {
        return $this->withToken($token)->postJson(self::URL, ['rows' => [[
            'row' => 3,
            'account_number' => $number,
            'account_name' => 'اسم جديد',
            'source_classification' => 'تصنيف الاختبار',
            'source_entity' => 'جهة الاختبار',
            'source_distribution_place' => $place,
        ]]]);
    }

    private function grant(string $key): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant(
            $this->actor,
            $key,
            new GrantExplicitPermissionCommand,
        );
    }

    private function token(): string
    {
        return $this->actor->fresh()
            ->createToken('excel-sync', [ExcelAccountSyncService::ABILITY], now()->addDay())
            ->plainTextToken;
    }

    private function place(string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $this->entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function account(string $number, ?DistributionPlace $place): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $place?->id,
        ])->saveQuietly();

        return $account->fresh();
    }
}
