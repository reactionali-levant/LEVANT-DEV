<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountExportService;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Modules\TelegramAccountLookup\Services\AccountCardFormatter;
use App\Modules\TelegramAccountLookup\Services\AccountSearchService;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The role and scope foundation, end to end.
 *
 * Five roles, three of which resolve their account visibility differently:
 * admin and employee see everything by permission, billing sees nothing at all,
 * and a classification supervisor or sender sees exactly one branch — minus the
 * activation-ready pool, and through a sixteen-field projection.
 *
 * Two properties matter more than the individual cases and are asserted
 * repeatedly on purpose. Null is never all: every way an assignment can be
 * wrong resolves to zero rows rather than to the whole table. And the
 * restriction is one decision applied in one place: the exclusion lives on the
 * resolved scope and the projection on the capability service, so the list, the
 * detail, the search, the export and the Telegram card cannot disagree about
 * them.
 */
final class RoleScopeFoundationTest extends TestCase
{
    use RefreshDatabase;

    private Classification $mine;

    private Classification $other;

    private Entity $myEntity;

    private Entity $mySecondEntity;

    private Entity $otherEntity;

    private DistributionPlace $myPlace;

    /** Activated account inside the supervisor's branch and the sender's entity. */
    private StarlinkAccount $visible;

    /** Activation-ready account in the same branch — must never be seen. */
    private StarlinkAccount $available;

    /** Account in another classification entirely. */
    private StarlinkAccount $foreign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->other = Classification::create(['name' => 'شركة الفرات']);
        $this->myEntity = $this->entity($this->mine, 'المدير محمد');
        $this->mySecondEntity = $this->entity($this->mine, 'المدير أحمد');
        $this->otherEntity = $this->entity($this->other, 'مدير الفرات');
        $this->myPlace = $this->place($this->myEntity, 'مدرسة الزهور');

        $this->visible = $this->account('M500', $this->myPlace, AllocationStatus::Activated);
        $this->available = $this->account('M501', $this->myPlace, AllocationStatus::Available);
        $this->foreign = $this->account('M900', $this->place($this->otherEntity, 'مركز الفرات'), AllocationStatus::Activated);
        // A second in-branch row under the supervisor's *other* entity, so a
        // sender's entity bound is distinguishable from a supervisor's.
        $this->account('M600', $this->place($this->mySecondEntity, 'مدرسة النور'), AllocationStatus::Activated);
    }

    // ---- roles and the migration -------------------------------------------

    public function test_the_role_column_accepts_the_new_roles(): void
    {
        foreach ([User::ROLE_CLASSIFICATION_SUPERVISOR, User::ROLE_SENDER] as $role) {
            $user = User::factory()->create();
            $user->forceFill(['role' => $role])->save();

            $this->assertSame($role, $user->fresh()->role, "{$role} must survive a round trip");
            $this->assertSame($role, DB::table('users')->where('id', $user->id)->value('role'));
        }
    }

    public function test_the_invite_role_column_accepts_the_new_roles_too(): void
    {
        // An invitation carries the role it applies on acceptance. Widening
        // only `users` would let an invitation be created that cannot be
        // accepted.
        $inviter = $this->user(User::ROLE_ADMIN, 'inviter@example.test');
        $id = DB::table('user_invites')->insertGetId([
            'email' => 'sup@example.test',
            'name' => 'مشرف',
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'token_hash' => str_repeat('a', 64),
            'invited_by_user_id' => $inviter->id,
            'expires_at' => now()->addDay(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(User::ROLE_CLASSIFICATION_SUPERVISOR, DB::table('user_invites')->where('id', $id)->value('role'));
    }

    public function test_the_existing_roles_are_still_valid_and_unknown_ones_are_still_rejected(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE, User::ROLE_BILLING] as $role) {
            $this->assertContains($role, User::ROLES);
        }
        $this->assertNotContains('guest', User::ROLES);
        $this->assertNotContains('operator', User::ROLES, 'Operator is an additive assignment, not a role.');

        /*
         * 5 -> 6: `finance` (المالية) joined the list.
         *
         * The count is exact rather than a floor because a role is a default
         * PERMISSION BUNDLE, and one arriving unnoticed is a set of permissions
         * arriving unnoticed. Adding one is a deliberate act that says so here.
         */
        $this->assertContains(User::ROLE_FINANCE, User::ROLES);
        $this->assertCount(6, User::ROLES);

        /*
         * Finance sees rows by permission, not by a scope grant.
         *
         * `ROLE_ASSIGNMENT_COLUMN` is the map for roles whose visibility comes
         * from exactly one `user_scope_grants` row, and finance is not one of
         * them: the provider ledger is company-wide supplier cost, and filing it
         * under a single Classification would be a hierarchy claim the money
         * does not carry. Listing it here would silently demand a grant that
         * nothing issues, and the workspace would read empty.
         */
        $this->assertArrayNotHasKey(User::ROLE_FINANCE, User::ROLE_ASSIGNMENT_COLUMN);
    }

    public function test_no_existing_user_changed_role(): void
    {
        // The migrations widen a column and seed permissions. Neither reads or
        // writes a user row, so a pre-existing account keeps whatever it had.
        $employee = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $billing = User::factory()->create(['role' => User::ROLE_BILLING]);

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);

        $this->assertSame(User::ROLE_EMPLOYEE, $employee->fresh()->role);
        $this->assertSame(User::ROLE_BILLING, $billing->fresh()->role);
    }

    // ---- scope per role ------------------------------------------------------

    public function test_admin_and_employee_see_every_account_without_a_grant(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE] as $role) {
            $user = $this->user($role);
            $scope = app(AccountScopeResolver::class)->resolve($user);

            $this->assertTrue($scope->seesEverything, "{$role} must see everything");
            $this->assertFalse($scope->excludesAvailableInventory, "{$role} keeps the allocation pool");
            $this->assertSame(4, $this->visibleCount($user), "{$role} sees every row");
        }
    }

    public function test_billing_sees_no_accounts_at_all(): void
    {
        $billing = $this->user(User::ROLE_BILLING);
        $this->assign($billing, ['classification_id' => $this->mine->id]);

        $this->assertTrue(app(AccountScopeResolver::class)->resolve($billing)->isEmpty());
        $this->assertSame(0, $this->visibleCount($billing));
    }

    public function test_a_supervisor_sees_its_classification_and_nothing_else(): void
    {
        $supervisor = $this->supervisor();

        $numbers = $this->visibleNumbers($supervisor);

        $this->assertSame(['M500', 'M600'], $numbers);
        $this->assertNotContains('M900', $numbers, 'no cross-classification access');
        $this->assertNotContains('M501', $numbers, 'no activation-ready inventory');
    }

    public function test_a_sender_sees_its_entity_and_nothing_else(): void
    {
        $sender = $this->sender();

        $numbers = $this->visibleNumbers($sender);

        $this->assertSame(['M500'], $numbers);
        $this->assertNotContains('M600', $numbers, 'no sibling-entity access inside the same classification');
        $this->assertNotContains('M900', $numbers, 'no cross-classification access');
        $this->assertNotContains('M501', $numbers, 'no activation-ready inventory');
    }

    public function test_a_sender_derives_its_classification_from_its_entity(): void
    {
        $sender = $this->sender();

        $this->assertSame($this->mine->id, app(UserAssignmentService::class)->classificationIdFor($sender));
    }

    /**
     * Every way an assignment can be wrong. All of them mean zero rows.
     *
     * @return array<string,array{string,string}>
     */
    public static function brokenAssignments(): array
    {
        return [
            'no assignment at all' => [User::ROLE_CLASSIFICATION_SUPERVISOR, 'none'],
            'two assignments' => [User::ROLE_CLASSIFICATION_SUPERVISOR, 'duplicate'],
            'supervisor assigned to an entity' => [User::ROLE_CLASSIFICATION_SUPERVISOR, 'wrong_level'],
            'supervisor assigned to a deactivated classification' => [User::ROLE_CLASSIFICATION_SUPERVISOR, 'inactive'],
            'sender with no assignment' => [User::ROLE_SENDER, 'none'],
            'sender assigned to a classification' => [User::ROLE_SENDER, 'wrong_level'],
            'sender assigned to a deactivated entity' => [User::ROLE_SENDER, 'inactive'],
            'sender under a deactivated classification' => [User::ROLE_SENDER, 'parent_inactive'],
        ];
    }

    #[DataProvider('brokenAssignments')]
    public function test_a_broken_assignment_resolves_to_nothing_never_to_everything(string $role, string $breakage): void
    {
        $user = $this->user($role);
        $this->breakAssignment($user, $role, $breakage);

        $scope = app(AccountScopeResolver::class)->resolve($user);

        $this->assertFalse($scope->seesEverything, 'a broken assignment must never widen to everything');
        $this->assertTrue($scope->isEmpty());
        $this->assertSame(0, $this->visibleCount($user));
        $this->assertNotSame([], app(UserAssignmentService::class)->problemsFor($user));
    }

    // ---- activation-ready exclusion, on every path --------------------------

    public function test_the_available_pool_is_hidden_from_the_list_detail_and_search(): void
    {
        $supervisor = $this->loginAs($this->supervisor());

        $list = $this->getJson('/api/accounts/starlink-accounts')->assertOk();
        $this->assertSame(['M500', 'M600'], array_column($list->json('items'), 'account_number'));

        // Detail: a row outside the scope is not distinguishable from one that
        // does not exist.
        $this->session(['2fa_verified_at' => time()]);
        $this->getJson('/api/accounts/starlink-accounts/'.$this->available->id)
            ->assertStatus(404)->assertJsonPath('code', 'account_not_found');

        $this->session(['2fa_verified_at' => time()]);
        $this->getJson('/api/accounts/starlink-accounts/'.$this->foreign->id)
            ->assertStatus(404)->assertJsonPath('code', 'account_not_found');

        // Search is the same query with a filter, so it inherits the exclusion.
        $this->session(['2fa_verified_at' => time()]);
        $search = $this->getJson('/api/accounts/starlink-accounts?search=M50')->assertOk();
        $this->assertSame(['M500'], array_column($search->json('items'), 'account_number'));
        unset($supervisor);
    }

    public function test_the_available_pool_is_hidden_from_the_export(): void
    {
        $supervisor = $this->supervisor();
        $this->grantExplicit($supervisor, PlatformPermissionService::ACCOUNTS_EXPORT);

        $rows = $this->exportRows($supervisor->fresh());

        $numbers = array_column(array_slice($rows, 1), 0);
        $this->assertSame(['M500', 'M600'], $numbers);
    }

    public function test_the_available_pool_is_hidden_from_the_lookup_bot(): void
    {
        // No HTTP session involved, so both roles can be checked in one test.
        foreach ([$this->supervisor(), $this->sender()] as $user) {
            $visible = app(AccountSearchService::class)->visibleIds($user);

            $this->assertNotContains($this->available->id, $visible, 'activation-ready row reached the bot');
            $this->assertNotContains($this->foreign->id, $visible, 'foreign row reached the bot');
            $this->assertContains($this->visible->id, $visible);
        }
    }

    public function test_the_lookup_and_the_web_agree_on_what_a_scoped_role_can_see(): void
    {
        // The one property that keeps a bot from becoming a second authority.
        $supervisor = $this->supervisor();

        $web = app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query(), $supervisor)->orderBy('id')->pluck('id')->all();

        $this->assertSame($web, app(AccountSearchService::class)->visibleIds($supervisor));
    }

    // ---- the restricted projection -------------------------------------------

    /** The sixteen approved fields plus the record's own id. */
    private const RESTRICTED_KEYS = [
        'id', 'account_number', 'type', 'account_name', 'serial_number', 'kit_number',
        'ut_number', 'acc_number', 'classification_name', 'entity_name',
        'distribution_place_name', 'payment_due_date', 'payment_date', 'ownership_type',
        'notes', // Three operational fields the owner added for scoped viewers: is this
        // dish running, on what plan, since when. Visibility only — no edit
        // route changed, and nothing financial joined them.
        'service_status',
        'package', 'package_label', 'commercial_plan',
        'activated_at', 'updated_at',
    ];

    /** Keys that must never reach a restricted viewer, by any route. */
    private const FORBIDDEN_KEYS = [
        'allocation_status', 'allocation_order', 'availability_status',
        'inventory_service_status', 'reserved_at', 'active_activation', 'origin',
        'row_color', 'is_active', 'intake_party_id', 'intake_party_name',
        'classification_id', 'entity_id', 'distribution_place_id',
        'pending_classification_name', 'pending_classification_hash',
        'pending_entity_name', 'pending_entity_hash',
        'pending_distribution_place_name', 'pending_distribution_place_hash',
        'has_unresolved_hierarchy', 'has_notes', 'created_at',
        'financial_status', 'billing_account', 'ameen_code',
    ];

    public function test_a_supervisor_receives_exactly_the_approved_fields(): void
    {
        $this->assertRestrictedFieldSet($this->supervisor());
    }

    public function test_a_sender_receives_exactly_the_approved_fields(): void
    {
        $this->assertRestrictedFieldSet($this->sender());
    }

    public function test_restricted_readers_see_linked_identity_but_no_prices_or_outside_plan_options(): void
    {
        $plan = new CommercialPlan;
        $plan->forceFill(['key' => 'visible-priority', 'name_ar' => 'Local Priority - 500GB', 'configuration_kind' => 'fixed', 'status' => 'active'])->save();
        $other = new CommercialPlan;
        $other->forceFill(['key' => 'foreign-priority', 'name_ar' => 'Foreign plan', 'configuration_kind' => 'fixed', 'status' => 'active'])->save();
        $this->visible->forceFill(['commercial_plan_id' => $plan->id, 'package' => '100gb'])->save();
        $this->foreign->forceFill(['commercial_plan_id' => $other->id])->save();
        $this->loginAs($this->sender());
        $item = $this->getJson('/api/accounts/starlink-accounts')->assertOk()->json('items.0');
        $this->assertSame($plan->name_ar, $item['package_label']);
        $this->assertSame(['id' => $plan->id, 'key' => $plan->key, 'name_ar' => $plan->name_ar], $item['commercial_plan']);
        $this->assertArrayNotHasKey('prices', $item['commercial_plan']);
        $this->assertArrayNotHasKey('financial_value_amount', $item);
        $this->getJson('/api/accounts/starlink-accounts/filters')->assertOk()->assertJsonPath('commercial_plans', [['id' => $plan->id, 'name_ar' => $plan->name_ar]]);
        $this->getJson('/api/accounts/starlink-accounts?commercial_plan_id='.$other->id)->assertOk()->assertJsonPath('meta.total', 0);
    }

    private function assertRestrictedFieldSet(User $user): void
    {
        $keys = array_keys($this->listAs($user)->assertOk()->json('items.0'));
        sort($keys);
        $expected = self::RESTRICTED_KEYS;
        sort($expected);

        $this->assertSame($expected, $keys, "{$user->role} received the wrong field set");
    }

    public function test_no_excluded_field_reaches_a_restricted_role_through_the_api(): void
    {
        $this->loginAs($this->supervisor());

        $body = (string) $this->getJson('/api/accounts/starlink-accounts')->assertOk()->getContent();

        foreach (self::FORBIDDEN_KEYS as $key) {
            $this->assertStringNotContainsString('"'.$key.'"', $body, "[{$key}] leaked into the account list");
        }
    }

    public function test_the_allow_list_and_the_resource_describe_the_same_payload(): void
    {
        // Two lists that must not drift: the capability service's allow-list
        // and what the resource actually builds.
        $this->loginAs($this->supervisor());
        $item = $this->getJson('/api/accounts/starlink-accounts')->assertOk()->json('items.0');

        $declared = app(AccountCapabilities::class)->restrictedFields();
        sort($declared);
        $actual = array_keys($item);
        sort($actual);

        $this->assertSame($declared, $actual);
    }

    public function test_the_export_carries_the_restricted_columns_only(): void
    {
        $supervisor = $this->supervisor();
        $this->grantExplicit($supervisor, PlatformPermissionService::ACCOUNTS_EXPORT);

        $header = $this->exportRows($supervisor->fresh())[0];

        // Eighteen: the restricted table's columns, which gained «حالة الخدمة»
        // and «الباقة» on 2026-09-20 — the file follows the table
        // (`ExportColumnParityTest`), and nothing outside the projection joins.
        $this->assertCount(18, $header);
        foreach (['الحالة المالية', 'حساب الفوترة', 'رمز الأمين', 'حالة التخصيص', 'الإتاحة', 'حالة المخزون التقنية'] as $forbidden) {
            $this->assertNotContains($forbidden, $header, "[{$forbidden}] reached a restricted export");
        }
        foreach (['تاريخ التفعيل', 'حالة الخدمة', 'الباقة'] as $shown) {
            $this->assertContains($shown, $header);
        }
    }

    public function test_the_telegram_card_carries_the_restricted_fields_only(): void
    {
        $this->visible->forceFill([
            'financial_status' => 'FINSECRET', 'billing_account' => 'BILLSECRET',
            'ameen_code' => 'TEMPSECRET', 'inventory_service_status' => 'INVSECRET',
        ])->save();

        $card = app(AccountCardFormatter::class)->card($this->visible->fresh(), true, true);

        foreach (['FINSECRET', 'BILLSECRET', 'TEMPSECRET', 'INVSECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $card, "[{$secret}] reached a restricted card");
        }
        // Allocation state is gone; the approved operational fields remain.
        $this->assertStringNotContainsString('حالة المخزون', $card);
        $this->assertStringContainsString('نوع الملكية', $card);
        $this->assertStringContainsString('تاريخ التفعيل', $card);
        $this->assertStringContainsString('M500', $card);
    }

    public function test_an_unrestricted_card_is_unchanged(): void
    {
        // The restriction must be role-shaped, not a blanket reduction. This
        // asserted «حالة المخزون» on the full card; that line left both cards
        // with the other allocation lines (owner, 2026-10-14), so the full
        // card's own fields carry the control now.
        $card = app(AccountCardFormatter::class)->card($this->visible, true, false);

        $this->assertStringContainsString('نوع الجهاز', $card);
        $this->assertStringContainsString('البيانات المالية', $card);
        $this->assertStringNotContainsString('حالة المخزون', $card);
    }

    public function test_an_admin_keeps_the_full_projection(): void
    {
        $this->assertFullFieldSet(User::ROLE_ADMIN);
    }

    public function test_an_employee_keeps_the_full_projection(): void
    {
        $this->assertFullFieldSet(User::ROLE_EMPLOYEE);
    }

    private function assertFullFieldSet(string $role): void
    {
        // The restriction has to be role-shaped, not a blanket reduction.
        $item = $this->listAs($this->user($role))->assertOk()->json('items.0');

        $this->assertArrayHasKey('allocation_status', $item, "{$role} lost the full projection");
        $this->assertArrayHasKey('availability_status', $item);
        $this->assertFalse(app(AccountCapabilities::class)->isRestricted($this->user($role)));
    }

    // ---- employee -------------------------------------------------------------

    public function test_the_employee_lookup_works_without_any_manual_grant(): void
    {
        // The "لا يوجد نطاق" symptom: an employee resolved through grant rows
        // that nobody ever issued, so the bot returned nothing for everybody.
        $employee = $this->user(User::ROLE_EMPLOYEE);

        $this->assertSame(0, UserScopeGrant::query()->where('user_id', $employee->id)->count());
        $this->assertCount(4, app(AccountSearchService::class)->visibleIds($employee));
        $this->assertTrue(app(PlatformPermissionService::class)->allows($employee, PlatformPermissionService::TELEGRAM_LOOKUP_USE));
    }

    public function test_the_employee_gained_no_administrative_permission(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $permissions = app(PlatformPermissionService::class);

        foreach ([
            PlatformPermissionService::PERMISSIONS_MANAGE,
            PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::ACCOUNTS_IMPORT_INSERT,
            PlatformPermissionService::TELEGRAM_LOOKUP_AUDIT_VIEW,
        ] as $permission) {
            $this->assertFalse($permissions->allows($employee, $permission), "employee must not hold {$permission}");
        }
    }

    // ---- the scoped roles' permissions ---------------------------------------

    public function test_the_scoped_roles_hold_only_what_the_matrix_approves(): void
    {
        $permissions = app(PlatformPermissionService::class);

        foreach ([User::ROLE_CLASSIFICATION_SUPERVISOR, User::ROLE_SENDER] as $role) {
            $user = $this->user($role, $role.'@matrix.test');

            $this->assertTrue($permissions->allows($user, PlatformPermissionService::ACCOUNTS_VIEW));
            $this->assertTrue($permissions->allows($user, PlatformPermissionService::TELEGRAM_LOOKUP_USE));

            // Never global, never administrative, never import.
            foreach ([
                PlatformPermissionService::ACCOUNTS_VIEW_ALL,
                PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
                PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE,
                PlatformPermissionService::PERMISSIONS_MANAGE,
                PlatformPermissionService::ACCOUNTS_IMPORT,
                PlatformPermissionService::ACCOUNTS_DELETE,
            ] as $denied) {
                $this->assertFalse($permissions->allows($user, $denied), "{$role} must not hold {$denied}");
            }
        }
    }

    public function test_a_supervisor_manages_hierarchy_only_inside_its_own_classification(): void
    {
        $permissions = app(PlatformPermissionService::class);
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, 'sup@scoped.test');

        $this->assertTrue($permissions->allows($supervisor, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN));
        $this->assertTrue($permissions->allows($supervisor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN));
        $this->assertTrue($permissions->allows($supervisor, PlatformPermissionService::SENDERS_MANAGE));
        // Not the global keys, which is what the endpoints check today.
        $this->assertFalse($permissions->allows($supervisor, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE));
        $this->assertFalse($permissions->allows($supervisor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE));
    }

    public function test_a_sender_gets_no_hierarchy_or_sender_management(): void
    {
        $permissions = app(PlatformPermissionService::class);
        $sender = $this->user(User::ROLE_SENDER, 'sender@scoped.test');

        foreach ([
            PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN,
            PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN,
            PlatformPermissionService::SENDERS_MANAGE,
            PlatformPermissionService::ACCOUNTS_EXPORT,
        ] as $denied) {
            $this->assertFalse($permissions->allows($sender, $denied), "sender must not hold {$denied}");
        }
    }

    public function test_export_stays_an_explicit_grant_for_every_role(): void
    {
        // starlink-accounts.export is EXPLICIT_ONLY and stays that way: it is
        // the widest data-egress channel in the system, and seeding it at role
        // level would turn "issued to a person" into "held by a job title".
        foreach (User::ROLES as $role) {
            $user = $this->user($role, $role.'@export.test');
            $this->assertFalse(
                app(PlatformPermissionService::class)->allows($user, PlatformPermissionService::ACCOUNTS_EXPORT),
                "{$role} must not hold export by role alone",
            );
        }
    }

    // ---- fixtures --------------------------------------------------------------

    private function supervisor(): User
    {
        $user = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, 'supervisor@example.test');
        $this->assign($user, ['classification_id' => $this->mine->id]);

        return $user;
    }

    private function sender(): User
    {
        $user = $this->user(User::ROLE_SENDER, 'sender@example.test');
        $this->assign($user, ['entity_id' => $this->myEntity->id]);

        return $user;
    }

    private function breakAssignment(User $user, string $role, string $breakage): void
    {
        match ($breakage) {
            'none' => null,
            'duplicate' => (function () use ($user, $role): void {
                $this->assign($user, $role === User::ROLE_SENDER
                    ? ['entity_id' => $this->myEntity->id]
                    : ['classification_id' => $this->mine->id]);
                $this->assign($user, $role === User::ROLE_SENDER
                    ? ['entity_id' => $this->mySecondEntity->id]
                    : ['classification_id' => $this->other->id]);
            })(),
            'wrong_level' => $this->assign($user, $role === User::ROLE_SENDER
                ? ['classification_id' => $this->mine->id]
                : ['entity_id' => $this->myEntity->id]),
            'inactive' => (function () use ($user, $role): void {
                if ($role === User::ROLE_SENDER) {
                    $this->myEntity->forceFill(['is_active' => false])->save();
                    $this->assign($user, ['entity_id' => $this->myEntity->id]);
                } else {
                    $this->mine->forceFill(['is_active' => false])->save();
                    $this->assign($user, ['classification_id' => $this->mine->id]);
                }
            })(),
            'parent_inactive' => (function () use ($user): void {
                $this->mine->forceFill(['is_active' => false])->save();
                $this->assign($user, ['entity_id' => $this->myEntity->id]);
            })(),
            default => throw new \InvalidArgumentException($breakage),
        };

        app(AccountScopeResolver::class)->forget($user);
    }

    /** @param array<string,int> $target */
    private function assign(User $user, array $target): void
    {
        (new UserScopeGrant)->forceFill($target + ['user_id' => $user->id, 'granted_at' => now()])->save();
        app(AccountScopeResolver::class)->forget($user);
    }

    private function user(string $role, ?string $email = null): User
    {
        $existing = User::query()->where('email', $email ?? $role.'@example.test')->first();
        if ($existing !== null) {
            return $existing;
        }

        $user = User::factory()->create([
            'email' => $email ?? $role.'@example.test',
            'password' => 'CorrectHorse99',
        ]);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        return $user->fresh();
    }

    /**
     * One authenticated account-list request.
     *
     * A separate helper because the session marker only applies to the next
     * request, so a loop that logs in twice must re-establish it each time.
     */
    private function listAs(User $user): TestResponse
    {
        $this->loginAs($user);

        return $this->getJson('/api/accounts/starlink-accounts');
    }

    private function loginAs(User $user): User
    {
        $svc = app(TwoFactorService::class);
        if (! $user->hasTwoFactorEnrolled()) {
            $payload = $svc->beginSetup($user);
            $svc->confirmSetup($user, $this->totpCodeFor($payload['secret']));
        }
        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()])->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function grantExplicit(User $user, string $permission): void
    {
        app(PlatformPermissionService::class)->bootstrapGrant($user, $permission, new GrantExplicitPermissionCommand);
    }

    /** @return array<int,array<int,mixed>> */
    private function exportRows(User $user): array
    {
        $result = app(AccountExportService::class)->export($user, StarlinkAccount::query(), 'xlsx');
        $rows = IOFactory::load($result['path'])->getActiveSheet()->toArray();
        @unlink($result['path']);

        return $rows;
    }

    /** @return list<string> */
    private function visibleNumbers(User $user): array
    {
        return app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query(), $user)
            ->orderBy('account_number')->pluck('account_number')->all();
    }

    private function visibleCount(User $user): int
    {
        return app(AccountScopeResolver::class)->apply(StarlinkAccount::query(), $user)->count();
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    private function account(string $number, DistributionPlace $place, AllocationStatus $status): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'classification_id' => $place->entity->classification_id,
            'entity_id' => $place->entity_id,
            'distribution_place_id' => $place->id,
            'allocation_status' => $status,
            'activated_at' => $status === AllocationStatus::Activated ? now() : null,
            'ownership_type' => 'ملك الشركة',
        ])->save();

        return $account->fresh();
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
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24) | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8) | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
