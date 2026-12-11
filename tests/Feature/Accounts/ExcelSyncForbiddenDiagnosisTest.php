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
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\WithdrawsGlobalAccountVisibility;
use Tests\TestCase;

/**
 * Where a 403 can come from on the workbook's sync route, and where it cannot.
 *
 * ## The report
 *
 * "Many rows sync, then a few specific accounts fail with 403, then the rows
 * after them sync again." That description contains a contradiction worth
 * pinning, because it is the fastest way to tell two very different causes
 * apart.
 *
 * `POST /api/accounts/excel-sync/rows` answers **200** with a result per row.
 * Every content-dependent refusal — outside scope, missing permission, an
 * identifier belonging to someone else, an activation in flight — is a row
 * entry inside that 200, never an HTTP status. The controller emits 401 and
 * 422 and nothing else; the service throws `ExcelSyncRowRefused`, which is
 * collected per row.
 *
 * So the route has exactly ONE 403: `token_legacy`, from `RequireTokenAbility`,
 * when the bearer token does not carry the Excel ability. It is a property of
 * the token, not of any row — it refuses every request equally, and the
 * workbook writes nothing at all for that selection.
 *
 * That matters because the VBA sends ONE request per selection
 * (`LeventSyncSelection` → `LeventApiSyncRows`) and abandons the whole
 * selection on a non-2xx. A 403 cannot fail three rows and spare their
 * neighbours. Something that looks like it did is one of:
 *
 *  * per-row refusals in a 200, which the workbook already renders as
 *    `صف N (رقم): <سبب>` — the operator is reading a refusal, not a status; or
 *  * a 403 from in front of the application, which carries no JSON envelope and
 *    so reaches the operator as the bare status with no `Code:` line.
 *
 * This file pins the first half so the second is diagnosable by elimination.
 */
final class ExcelSyncForbiddenDiagnosisTest extends TestCase
{
    use RefreshDatabase;
    use WithdrawsGlobalAccountVisibility;

    private const URL = '/api/accounts/excel-sync/rows';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $ownPlace;

    private DistributionPlace $sharedPlace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => 'تصنيف المزامنة']);
        $this->entity = $this->makeEntity('جهة المزامنة');
        $origin = $this->makeEntity('جهة المنشأ');

        $this->ownPlace = $this->makePlace($this->entity, 'مكان الجهة');

        // Created under another Entity and shared: the shape that broke the web
        // dropdown in f614e91. Whether it also breaks Excel Sync is measured
        // below rather than assumed.
        $this->sharedPlace = $this->makePlace($origin, 'مكان مشترك');
        (new EntityDistributionPlaceAssignment)->forceFill([
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->sharedPlace->id,
            'is_active' => true,
        ])->save();
    }

    // ---- the one real 403 ---------------------------------------------------

    public function test_the_only_forbidden_on_this_route_is_the_token_ability(): void
    {
        $user = $this->admin();
        $this->account('500', $this->ownPlace);

        // A token for a different module: same person, same permissions, no
        // Excel ability.
        $wrong = $user->createToken('other', ['module.starlink.code.request'], now()->addDay());

        $this->withToken($wrong->plainTextToken)
            ->postJson(self::URL, ['rows' => [['row' => 3, 'account_number' => '500', 'account_name' => 'اسم']]])
            ->assertStatus(403)
            // It carries a machine code, so the workbook can say WHICH refusal
            // this was rather than printing a bare number.
            ->assertJsonPath('code', 'token_legacy')
            ->assertJsonStructure(['code', 'message']);

        $this->assertNull(
            StarlinkAccount::query()->where('account_number', '500')->value('account_name'),
            'a refused token wrote data',
        );
    }

    public function test_the_token_forbidden_is_whole_request_and_row_independent(): void
    {
        $user = $this->admin();
        $this->account('501', $this->ownPlace);
        $this->account('502', $this->ownPlace);
        $wrong = $user->createToken('other', ['module.starlink.code.request'], now()->addDay());

        // Three perfectly valid rows and one nonexistent account: the refusal
        // is identical, because it is decided before any row is read. This is
        // why a token 403 cannot spare a neighbour.
        $this->withToken($wrong->plainTextToken)
            ->postJson(self::URL, ['rows' => [
                ['row' => 3, 'account_number' => '501', 'account_name' => 'أ'],
                ['row' => 4, 'account_number' => '502', 'account_name' => 'ب'],
                ['row' => 5, 'account_number' => 'لا-يوجد', 'account_name' => 'ج'],
            ]])
            ->assertStatus(403)
            ->assertJsonPath('code', 'token_legacy')
            ->assertJsonMissingPath('results');
    }

    // ---- every row-varying refusal is a 200 --------------------------------

    /**
     * The invariant this whole investigation turns on.
     *
     * If any per-row refusal were an HTTP status, the workbook would abandon
     * the entire selection and the surviving rows in the operator's report
     * could not exist. Each of these is a genuinely different refusal reached
     * by a genuinely different row, and every one of them is 200.
     */
    public function test_every_row_level_refusal_is_reported_inside_a_200(): void
    {
        $user = $this->admin();
        $this->withdrawGlobalAccountVisibility($user);
        $this->grant($user, 'classification_id', $this->classification->id);
        $token = $this->excelToken($user);

        $foreign = Classification::create(['name' => 'تصنيف غريب']);
        $theirs = StarlinkAccount::createWithNumber(['account_number' => '610']);
        $theirs->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $foreign->id,
            'account_name' => 'ملك غيرنا',
        ])->saveQuietly();

        $this->account('600', $this->ownPlace);

        $response = $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '600', 'account_name' => 'يمر'],
            ['row' => 4, 'account_number' => '610', 'account_name' => 'خارج النطاق'],
            // Valid grammar, no such account: `account_not_found`. A number that
            // fails the grammar is a different refusal (`invalid_account_number`).
            ['row' => 5, 'account_number' => '999999', 'account_name' => 'مفقود'],
        ]])->assertOk();

        // A success and three different refusals, side by side in one 200 —
        // exactly the "some rows failed, the rest went through" shape.
        $response->assertJsonPath('results.0.status', 'synced');
        $response->assertJsonPath('results.1.status', 'failed');
        $response->assertJsonPath('results.1.reason', 'account_outside_scope');
        $response->assertJsonPath('results.2.status', 'failed');
        $response->assertJsonPath('results.2.reason', 'account_not_found');

        $this->assertSame('يمر', StarlinkAccount::query()->where('account_number', '600')->value('account_name'));
        $this->assertSame('ملك غيرنا', $theirs->fresh()->account_name, 'a refused row still wrote');
    }

    // ---- the row-varying differentiator ------------------------------------

    /**
     * A hierarchy MOVE needs the import keys; restating the same hierarchy does
     * not.
     *
     * This is the only mechanism in the service that refuses one row and passes
     * the row beside it on the strength of the row's own content, for an actor
     * whose scope covers both accounts. It is the closest thing in the codebase
     * to the reported pattern.
     *
     * The keys are EXPLICIT_ONLY, so a person holding only
     * `starlink-accounts.import.insert` has `canUpsert` false and cannot move an
     * account, while every row that merely restates where its account already
     * sits passes untouched.
     */
    public function test_only_the_rows_that_move_an_account_are_refused(): void
    {
        $user = $this->admin();
        // Insert authority only — not upsert. Granted explicitly, the way an
        // administrator grants it, because no role can confer these.
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user,
            PlatformPermissionService::ACCOUNTS_IMPORT_INSERT,
            new GrantExplicitPermissionCommand,
        );
        $token = $this->excelToken($user->fresh());

        $staying = $this->account('700', $this->ownPlace);
        $moving = $this->account('701', $this->ownPlace);

        $response = $this->withToken($token)->postJson(self::URL, ['rows' => [
            // Restates the hierarchy it already has.
            ['row' => 3, 'account_number' => '700', 'account_name' => 'باقٍ',
                'source_classification' => 'تصنيف المزامنة', 'source_entity' => 'جهة المزامنة',
                'source_distribution_place' => 'مكان الجهة'],
            // Names a different place: a move.
            ['row' => 4, 'account_number' => '701', 'account_name' => 'منقول',
                'source_classification' => 'تصنيف المزامنة', 'source_entity' => 'جهة المزامنة',
                'source_distribution_place' => 'مكان مشترك'],
        ]])->assertOk();

        $response->assertJsonPath('results.0.status', 'synced');
        $response->assertJsonPath('results.1.status', 'failed');
        $response->assertJsonPath('results.1.reason', 'permission_denied');

        $this->assertSame('باقٍ', $staying->fresh()->account_name);
        $this->assertNull($moving->fresh()->account_name, 'the refused row wrote anyway');
    }

    /**
     * And `admin` does not lift it.
     *
     * The owner's working theory is that the workbook token is an admin token
     * and therefore unrestricted. It is not: the import keys are EXPLICIT_ONLY,
     * granted per named person and never conferred by a role. An administrator
     * holding `import.insert` and nothing else is refused a move exactly as
     * anybody else is.
     */
    public function test_no_role_confers_the_import_keys(): void
    {
        $permissions = app(PlatformPermissionService::class);

        // Both roles, because "admin does not have it" invites the reading that
        // some lesser role does. These keys live in `platform_user_permissions`
        // and are granted per named person; no role reaches them.
        $admin = $this->admin();
        $this->assertTrue($admin->is_admin);
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_admin' => false]);

        foreach ([$admin, $employee] as $user) {
            foreach ([
                PlatformPermissionService::ACCOUNTS_IMPORT,
                PlatformPermissionService::ACCOUNTS_IMPORT_INSERT,
                PlatformPermissionService::ACCOUNTS_IMPORT_UPSERT,
            ] as $key) {
                $this->assertFalse(
                    $permissions->allows($user, $key),
                    "role {$user->role} conferred {$key}, which is EXPLICIT_ONLY",
                );
            }
        }
    }

    /**
     * Holding NO import key refuses every MOVE, and passes everything else.
     *
     * This is the differentiator the report describes, and it is by design:
     * `SmartImportScope::for()` answers `$denied` for an actor who holds no
     * import key, is not a scoped master-data manager and is not an intake
     * operator, so `canApply` is false and the move gate refuses. Moving an
     * account between branches is Smart Import's authority — the EXPLICIT_ONLY
     * import keys — and the workbook token must not be a cheaper way to it.
     *
     * The consequence for an operator is precisely "most rows sync, a few
     * named accounts fail": the failing ones are the rows whose hierarchy
     * differs from what the account already carries. Nothing about those
     * accounts looks unusual in the sheet, because the difference is between
     * the sheet and the database, not inside the row.
     */
    public function test_without_an_import_key_only_the_moving_rows_are_refused(): void
    {
        $token = $this->excelToken($this->admin());
        $staying = $this->account('702', $this->ownPlace);
        $moving = $this->account('703', $this->ownPlace);

        $response = $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '702', 'account_name' => 'باقٍ',
                'source_classification' => 'تصنيف المزامنة', 'source_entity' => 'جهة المزامنة',
                'source_distribution_place' => 'مكان الجهة'],
            ['row' => 4, 'account_number' => '703', 'account_name' => 'منقول',
                'source_classification' => 'تصنيف المزامنة', 'source_entity' => 'جهة المزامنة',
                'source_distribution_place' => 'مكان مشترك'],
        ]])->assertOk();

        $response->assertJsonPath('results.0.status', 'synced');
        $response->assertJsonPath('results.1.status', 'failed');
        $response->assertJsonPath('results.1.reason', 'permission_denied');

        $this->assertSame('باقٍ', $staying->fresh()->account_name);
        $this->assertNull($moving->fresh()->account_name);
        $this->assertSame((int) $this->ownPlace->id, (int) $moving->fresh()->distribution_place_id);
    }

    /**
     * Restating a SHARED place is not a move.
     *
     * The case that would turn the design above into a defect. An account filed
     * at a Place created under another Entity restates its own three names in
     * every sync. If the resolver answered with a different Place id — or with
     * nothing — the row would look like a move it never was, and the account
     * would be refused `permission_denied` forever while its neighbours synced.
     *
     * That is the reported shape exactly, so it is measured rather than
     * reasoned about. `HierarchyResolutionService` reads
     * `entity_distribution_place_assignments`, and the row resolves back to the
     * same id it started from.
     */
    public function test_restating_a_shared_place_is_not_treated_as_a_move(): void
    {
        $token = $this->excelToken($this->admin());
        $account = $this->account('704', $this->sharedPlace);

        $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '704', 'account_name' => 'ثابت',
                'source_classification' => 'تصنيف المزامنة', 'source_entity' => 'جهة المزامنة',
                'source_distribution_place' => 'مكان مشترك'],
        ]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('ثابت', $account->fresh()->account_name);
        $this->assertSame((int) $this->sharedPlace->id, (int) $account->fresh()->distribution_place_id);
    }

    // ---- the shared M2M place, which f614e91 did NOT touch here -------------

    /**
     * A shared Place syncs for an admin and for a scoped employee alike.
     *
     * f614e91 fixed `AccountScopeResolver::assignablePlaceIds()`, which has
     * exactly two callers — the master-data options endpoint and
     * `HierarchyValidator`. Excel Sync calls NEITHER: its visibility check is
     * `AccountScopeResolver::apply()`, which filters the account's own
     * `classification_id` / `entity_id` / `distribution_place_id` against the
     * grants and never reads `distribution_places.entity_id`; its hierarchy
     * resolution is `HierarchyResolutionService`, which already reads the
     * assignments table.
     *
     * So this passes before f614e91 and after it, and that commit is not a fix
     * for the reported 403. Pinned so the claim is checkable rather than
     * asserted.
     */
    public function test_a_shared_place_syncs_for_an_admin(): void
    {
        $token = $this->excelToken($this->admin());
        $account = $this->account('800', $this->sharedPlace);

        $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '800', 'account_name' => 'مشترك'],
        ]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('مشترك', $account->fresh()->account_name);
    }

    public function test_a_shared_place_syncs_for_a_scoped_employee(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'is_admin' => false]);
        $this->withdrawGlobalAccountVisibility($user);
        $this->grant($user, 'entity_id', $this->entity->id);
        $token = $this->excelToken($user->fresh());

        $account = $this->account('801', $this->sharedPlace);

        $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '801', 'account_name' => 'مشترك للموظف'],
        ]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('مشترك للموظف', $account->fresh()->account_name);
    }

    // ---- sensitive columns cannot be the cause here -------------------------

    /**
     * Echoing an unchanged financial column refuses nothing — and neither does
     * changing one.
     *
     * Ruling out a hypothesis rather than confirming one. `billing_account` and
     * `ameen_code` are in `AccountRowDiff::IMPORTABLE` and this service consults
     * no sensitive-field permission at all: the only permissions it reads are
     * the import keys, `ACCOUNTS_NOTES_UPDATE`, and the place-manage key. So a
     * workbook that carries the financial columns on every row cannot be
     * refused for carrying them.
     *
     * That is a genuine asymmetry with the web account editor, which does gate
     * these behind `starlink-accounts.sensitive-fields.view`. It is reported
     * rather than changed here: tightening it is a security decision with its
     * own blast radius, and it is not the cause of the reported 403.
     */
    public function test_financial_columns_do_not_trip_a_permission_on_this_route(): void
    {
        $token = $this->excelToken($this->admin());
        $account = $this->account('900', $this->ownPlace);
        $account->forceFill(['billing_account' => 'bg.28', 'ameen_code' => '00012345'])->saveQuietly();

        $response = $this->withToken($token)->postJson(self::URL, ['rows' => [
            // Row 3 echoes both unchanged; row 4 changes one.
            ['row' => 3, 'account_number' => '900', 'account_name' => 'صدى',
                'billing_account' => 'bg.28', 'ameen_code' => '00012345'],
        ]])->assertOk();
        $response->assertJsonPath('results.0.status', 'synced');

        $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 4, 'account_number' => '900', 'ameen_code' => '99999'],
        ]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $this->assertSame('99999', $account->fresh()->ameen_code);
    }

    // ---- diagnosability ------------------------------------------------------

    /**
     * An authorization refusal leaves a server-side record naming the account.
     *
     * Before this, only the scope denial was audited. A workbook that synced
     * three hundred rows and refused four left no trace of which four or why,
     * so the only account of an incident was the operator's description of a
     * dialog — which is how "a few accounts fail with 403" arrives without
     * anything to check it against.
     *
     * Actor, account, reason and operation. No row data, no financial values,
     * no token, and only for authorization refusals: a bad date is the
     * operator's own row to fix and is already in front of them.
     */
    public function test_an_authorization_refusal_is_audited_with_its_reason(): void
    {
        $token = $this->excelToken($this->admin());
        $moving = $this->account('705', $this->ownPlace);

        $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '705', 'account_name' => 'منقول',
                'source_classification' => 'تصنيف المزامنة', 'source_entity' => 'جهة المزامنة',
                'source_distribution_place' => 'مكان مشترك'],
        ]])->assertOk()->assertJsonPath('results.0.reason', 'permission_denied');

        $this->assertDatabaseHas('audit_events', [
            'module' => 'accounts',
            'action' => 'excel_sync.row_denied',
            'result' => 'denied',
        ]);

        $row = DB::table('audit_events')->where('action', 'excel_sync.row_denied')->latest('id')->first();
        $meta = json_decode((string) $row->metadata, true);
        $this->assertSame((int) $moving->id, (int) $meta['account_id']);
        $this->assertSame('permission_denied', $meta['reason']);

        // Nothing from the row itself.
        $encoded = (string) $row->metadata;
        $this->assertStringNotContainsString('منقول', $encoded);
    }

    /** The scope denial keeps the metadata value it has always written. */
    public function test_the_scope_denial_keeps_its_original_audited_reason(): void
    {
        $user = $this->admin();
        $this->withdrawGlobalAccountVisibility($user);
        $this->grant($user, 'classification_id', $this->classification->id);
        $token = $this->excelToken($user);

        $foreign = Classification::create(['name' => 'تصنيف بعيد']);
        $theirs = StarlinkAccount::createWithNumber(['account_number' => '706']);
        $theirs->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $foreign->id,
        ])->saveQuietly();

        $this->withToken($token)->postJson(self::URL, ['rows' => [
            ['row' => 3, 'account_number' => '706', 'account_name' => 'خارج'],
        ]])->assertOk()->assertJsonPath('results.0.reason', 'account_outside_scope');

        $row = DB::table('audit_events')->where('action', 'excel_sync.row_denied')->latest('id')->first();
        $meta = json_decode((string) $row->metadata, true);
        $this->assertSame('outside_scope', $meta['reason']);
    }

    // ---- helpers ------------------------------------------------------------

    private function excelToken(User $user): string
    {
        return $user->createToken('excel-sync', [ExcelAccountSyncService::ABILITY], now()->addDay())
            ->plainTextToken;
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
    }

    private function grant(User $user, string $column, int $id): void
    {
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            $column => $id,
            'granted_at' => now(),
        ])->save();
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

    private function account(string $number, DistributionPlace $place): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $place->id,
        ])->saveQuietly();

        return $account->fresh();
    }
}
