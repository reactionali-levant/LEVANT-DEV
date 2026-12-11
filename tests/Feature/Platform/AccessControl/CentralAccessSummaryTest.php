<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\OperatorHierarchyScopeResolver;
use App\Platform\Admin\UserAccessSummary;
use App\Platform\Auth\Models\PlatformUserPermission;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use Illuminate\Testing\TestResponse;

/**
 * One person's access on the central page: the result first, and where each
 * part of it comes from.
 *
 * The page renders these fields and decides nothing. So every persona the
 * owner named is read through the real endpoint, and each assertion checks a
 * value the page would otherwise have had to compute — which is the
 * precedence the page must never reproduce.
 */
final class CentralAccessSummaryTest extends AccessControlTestCase
{
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = $this->login($this->manager());
    }

    public function test_an_ordinary_employee_needs_no_configuration_at_all(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);

        $body = $this->read($employee)->assertOk()->json();

        $this->assertSame(0, $body['summary']['exceptions_count']);
        $this->assertSame(0, PlatformUserPermission::query()->where('user_id', $employee->id)->count(), 'reading copied role permissions into user rows');
        $this->assertNull($body['summary']['dedicated_assignment']);
        $this->assertSame(['mode' => 'all', 'source' => 'role'], array_intersect_key($body['summary']['scope'], ['mode' => 1, 'source' => 1]));
        $this->assertSame('role', $this->permission($body, P::ACCOUNTS_VIEW)['source']);
        $this->assertSame('inherit', $this->permission($body, P::ACCOUNTS_VIEW)['override']);

        $this->assertSame(
            ['allowed' => true, 'accounts' => 'generic_scope'],
            array_intersect_key($this->surface($body, UserAccessSummary::SURFACE_WEBSITE), ['allowed' => 1, 'accounts' => 1]),
        );
        $this->assertSame(
            ['allowed' => true, 'accounts' => 'all'],
            array_intersect_key($this->surface($body, UserAccessSummary::SURFACE_EXTENSION), ['allowed' => 1, 'accounts' => 1]),
        );
    }

    public function test_a_user_allow_is_an_exception_and_says_so(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($employee, P::TELEGRAM_LOOKUP_AUDIT_VIEW, P::EFFECT_ALLOW);

        $body = $this->read($employee)->json();

        $this->assertSame(1, $body['summary']['exceptions_count']);
        $this->assertSame(
            ['allowed' => true, 'source' => 'allowed', 'override' => 'allow'],
            array_intersect_key($this->permission($body, P::TELEGRAM_LOOKUP_AUDIT_VIEW), ['allowed' => 1, 'source' => 1, 'override' => 1]),
        );
    }

    public function test_a_user_deny_of_the_operations_permission_closes_the_extension(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($employee, P::STARLINK_OPERATIONS_USE, P::EFFECT_DENY);

        $body = $this->read($employee)->json();

        $this->assertSame(
            ['allowed' => false, 'source' => 'denied', 'override' => 'deny'],
            array_intersect_key($this->permission($body, P::STARLINK_OPERATIONS_USE), ['allowed' => 1, 'source' => 1, 'override' => 1]),
        );
        $this->assertSame(
            ['allowed' => false, 'accounts' => 'none'],
            array_intersect_key($this->surface($body, UserAccessSummary::SURFACE_EXTENSION), ['allowed' => 1, 'accounts' => 1]),
        );
        // The website is a different permission and a different answer.
        $this->assertTrue($this->surface($body, UserAccessSummary::SURFACE_WEBSITE)['allowed']);
    }

    public function test_a_restricted_user_is_summarised_by_level_never_by_account_list(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $employee->forceFill(['account_scope_mode' => 'restricted'])->save();
        $this->grant($employee, ['classification_id' => $this->north->id]);
        $this->grant($employee, ['starlink_account_id' => $this->s1->id]);

        $scope = $this->read($employee)->json('summary.scope');

        $this->assertSame('restricted', $scope['mode']);
        $this->assertSame('user', $scope['source']);
        $this->assertSame('all', $scope['role_default']);
        $this->assertFalse($scope['locked_by_assignment']);
        $this->assertSame(['classification' => 1, 'entity' => 0, 'distribution_place' => 0, 'account' => 1], $scope['grants']);
        // A restricted website scope does not reach the Extension.
        $this->assertSame('all', $this->surface($this->read($employee)->json(), UserAccessSummary::SURFACE_EXTENSION)['accounts']);
    }

    public function test_a_classification_supervisor_is_read_only_and_names_the_assignment(): void
    {
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($supervisor, ['classification_id' => $this->north->id]);
        $row = IntakePartySupervisor::create(['classification_id' => $this->north->id, 'name' => 'مشرف', 'telegram_id' => '800'.$supervisor->id, 'is_active' => true]);
        $row->forceFill(['user_id' => $supervisor->id])->save();

        $summary = $this->read($supervisor)->json('summary');

        $this->assertSame('assignment', $summary['scope']['mode']);
        $this->assertSame('assignment', $summary['scope']['source']);
        $this->assertTrue($summary['scope']['locked_by_assignment']);
        $this->assertFalse($summary['can_manage_scope']);
        $this->assertSame([['id' => $this->north->id, 'name' => 'شركة الشمال']], $summary['dedicated_assignment']['classifications']);
        $this->assertSame([], $summary['dedicated_assignment']['problems']);
        $this->assertSame('/admin/intake/supervisor-identities', $summary['dedicated_assignment']['manage_path']);
        $this->assertSame('intake_identity', $this->surface(['summary' => $summary], UserAccessSummary::SURFACE_INTAKE_BOT)['accounts']);
    }

    public function test_a_sender_is_read_only_and_names_every_entity(): void
    {
        $sender = $this->user(User::ROLE_SENDER);
        $this->grant($sender, ['entity_id' => $this->northEntity->id]);
        $this->grant($sender, ['entity_id' => $this->northSecondEntity->id]);
        $record = new IntakeSender;
        $record->forceFill(['telegram_id' => '700'.$sender->id, 'label' => 'مرسل', 'classification_id' => $this->north->id, 'user_id' => $sender->id, 'is_active' => true])->save();

        $summary = $this->read($sender)->json('summary');

        $this->assertTrue($summary['scope']['locked_by_assignment']);
        $this->assertFalse($summary['can_manage_scope']);
        $this->assertEqualsCanonicalizing(
            [$this->northEntity->id, $this->northSecondEntity->id],
            array_column($summary['dedicated_assignment']['entities'], 'id'),
        );
        // «المرسلون», the one Sender page since 2026-10-16 — the old screen
        // this pointed at could not fix what it was sent there to fix.
        $this->assertSame('/senders', $summary['dedicated_assignment']['manage_path']);
        $this->assertSame(['kind' => 'sender', 'active' => true, 'manage_path' => '/senders'], $summary['intake_identities'][0]);
    }

    public function test_an_unusable_assignment_is_reported_rather_than_read_as_access(): void
    {
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);

        $summary = $this->read($supervisor)->json('summary');

        $this->assertSame(['missing_assignment'], $summary['dedicated_assignment']['problems']);
    }

    public function test_an_operator_identity_lists_its_classifications_and_does_not_lock_the_scope(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $operator = IntakeOperator::create(['user_id' => $employee->id, 'telegram_id' => '900'.$employee->id, 'is_active' => true]);
        $operator->assignedClassifications()->attach([$this->north->id, $this->south->id]);

        $summary = $this->read($employee)->json('summary');

        $this->assertNull($summary['dedicated_assignment']);
        $this->assertFalse($summary['scope']['locked_by_assignment']);
        $this->assertTrue($summary['can_manage_scope']);
        $this->assertSame('operator', $summary['intake_identities'][0]['kind']);
        $this->assertCount(2, $summary['intake_identities'][0]['classifications']);
    }

    public function test_the_lookup_line_needs_both_keys_and_reports_the_link(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $employee->forceFill(['telegram_chat_id' => '5550001'])->save();
        $this->rowOverride($employee, P::TELEGRAM_LOOKUP_USE, P::EFFECT_ALLOW);

        $withView = $this->surface($this->read($employee)->json(), UserAccessSummary::SURFACE_LOOKUP);
        $this->rowOverride($employee, P::ACCOUNTS_VIEW, P::EFFECT_DENY);
        $withoutView = $this->surface($this->read($employee)->json(), UserAccessSummary::SURFACE_LOOKUP);

        $this->assertSame(['allowed' => true, 'accounts' => 'generic_scope', 'telegram_linked' => true], array_intersect_key($withView, ['allowed' => 1, 'accounts' => 1, 'telegram_linked' => 1]));
        $this->assertFalse($withoutView['allowed'], 'lookup without account view is not lookup');
    }

    public function test_the_scope_block_needs_the_scope_key_and_the_rest_does_not(): void
    {
        // Permissions manager only: sees permissions and channels, never the scope.
        $permissionsOnly = $this->user(User::ROLE_ADMIN);
        $this->grantNamed($permissionsOnly, P::PERMISSIONS_MANAGE);
        $this->login($permissionsOnly);
        $employee = $this->user(User::ROLE_EMPLOYEE);

        $body = $this->getJson("/api/platform/admin/access/users/{$employee->id}")->assertOk()->json();

        $this->assertNull($body['summary']['scope']);
        $this->assertFalse($body['summary']['can_view_scope']);
        $this->assertFalse($body['summary']['can_manage_scope']);
        $this->assertTrue($body['can_manage_permissions']);
        $this->assertNotEmpty($body['summary']['surfaces']);
    }

    public function test_a_scope_manager_without_the_permissions_key_edits_scope_and_not_permissions(): void
    {
        $scopeOnly = $this->user(User::ROLE_ADMIN);
        $this->grantNamed($scopeOnly, P::ACCOUNTS_SCOPE_GRANTS_MANAGE);
        $this->login($scopeOnly);
        $employee = $this->user(User::ROLE_EMPLOYEE);

        $body = $this->getJson("/api/platform/admin/access/users/{$employee->id}")->assertOk()->json();
        $this->assertTrue($body['summary']['can_manage_scope']);
        $this->assertFalse($body['can_manage_permissions']);

        // And the server agrees, whatever a page would offer.
        $this
            ->putJson("/api/platform/admin/access/users/{$employee->id}/permission-overrides", ['permission' => P::ACCOUNTS_UPDATE, 'state' => 'deny'])
            ->assertStatus(403);
        $this
            ->postJson("/api/accounts/access/users/{$employee->id}/scope/grants", ['level' => 'classification', 'id' => $this->north->id])
            ->assertOk();
    }

    public function test_nobody_edits_their_own_access_here(): void
    {
        $body = $this->read($this->manager)->json();

        $this->assertFalse($body['can_manage_permissions']);
        $this->assertFalse($body['summary']['can_manage_scope']);

        $this
            ->putJson("/api/platform/admin/access/users/{$this->manager->id}/permission-overrides", ['permission' => P::ACCOUNTS_EXPORT, 'state' => 'allow'])
            ->assertStatus(422)->assertJsonPath('code', 'cannot_self');
        $this
            ->putJson("/api/accounts/access/users/{$this->manager->id}/scope/mode", ['mode' => 'all'])
            ->assertStatus(403);
    }

    public function test_a_generic_scope_grant_is_not_an_intake_escalation(): void
    {
        /*
         * Account visibility is not Intake authority. An Operator assigned the
         * north Classification is given a generic grant on the south one: they
         * now SEE south accounts on the website, and still may not act in the
         * south as an Operator — that is `intake_operator_party`, which the
         * generic scope editor never touches.
         */
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $employee->forceFill(['account_scope_mode' => 'restricted'])->save();
        $operator = IntakeOperator::create(['user_id' => $employee->id, 'telegram_id' => '901'.$employee->id, 'is_active' => true]);
        $operator->assignedClassifications()->attach([$this->north->id]);

        $this->postJson("/api/accounts/access/users/{$employee->id}/scope/grants", ['level' => 'classification', 'id' => $this->south->id])
            ->assertOk();

        $this->assertSame(['201', '202'], $this->visibleNumbers($employee));
        $operators = app(OperatorHierarchyScopeResolver::class);
        $this->assertFalse($operators->canAccessClassification($employee->fresh(), $this->south->id));
        $this->assertSame([$this->north->id], $operators->classificationIdsFor($employee->fresh()));
    }

    public function test_reading_the_page_writes_nothing(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $before = [PlatformUserPermission::query()->count(), UserScopeGrant::query()->count(), $employee->fresh()->account_scope_mode];

        $this->read($employee)->assertOk();

        $this->assertSame($before, [PlatformUserPermission::query()->count(), UserScopeGrant::query()->count(), $employee->fresh()->account_scope_mode]);
    }

    private function read(User $target): TestResponse
    {
        return $this->getJson("/api/platform/admin/access/users/{$target->id}");
    }

    /** @param array<string,int> $columns */
    private function grant(User $user, array $columns): void
    {
        $row = new UserScopeGrant;
        $row->forceFill($columns + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    /**
     * @param  array<string,mixed>  $body
     * @return array<string,mixed>
     */
    private function permission(array $body, string $key): array
    {
        foreach ($body['permissions'] as $permission) {
            if ($permission['key'] === $key) {
                return $permission;
            }
        }
        $this->fail("no {$key} in the effective list");
    }

    /**
     * @param  array<string,mixed>  $body
     * @return array<string,mixed>
     */
    private function surface(array $body, string $key): array
    {
        foreach ($body['summary']['surfaces'] as $surface) {
            if ($surface['key'] === $key) {
                return $surface;
            }
        }
        $this->fail("no {$key} surface");
    }
}
