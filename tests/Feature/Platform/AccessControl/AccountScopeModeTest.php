<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountExportService;
use App\Modules\TelegramAccountLookup\Services\AccountSearchService;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Which accounts a person sees: an explicit mode, then a union of grants at
 * four levels, all enforced by `AccountScopeResolver` and nothing else.
 */
final class AccountScopeModeTest extends AccessControlTestCase
{
    private const SCOPE = '/api/accounts/access/users/';

    // ---- the mode -----------------------------------------------------------------

    public function test_restricted_with_no_grants_is_nothing_never_everything(): void
    {
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->assertCount(4, $this->visibleNumbers($employee), 'control: the role default is all');

        $employee->forceFill(['account_scope_mode' => 'restricted'])->save();

        $this->assertSame([], $this->visibleNumbers($employee));
    }

    public function test_the_person_setting_beats_the_role_default_in_both_directions(): void
    {
        $this->customRole('narrow', [P::ACCOUNTS_VIEW]);
        $person = $this->user('narrow');
        $this->assertSame([], $this->visibleNumbers($person), 'control: the role default is restricted');

        $person->forceFill(['account_scope_mode' => 'all'])->save();

        $this->assertSame(['101', '102', '201', '202'], $this->visibleNumbers($person));
    }

    public function test_a_role_default_of_all_needs_no_grant(): void
    {
        $this->customRole('wide', [P::ACCOUNTS_VIEW], scopeAll: true);

        $this->assertSame(['101', '102', '201', '202'], $this->visibleNumbers($this->user('wide')));
    }

    public function test_scope_never_replaces_the_permission_to_see_accounts(): void
    {
        $this->customRole('no_view', [P::TELEGRAM_LOOKUP_USE], scopeAll: true);

        $this->assertSame([], $this->visibleNumbers($this->user('no_view')));
    }

    // ---- the four levels and their union --------------------------------------------

    public function test_each_level_alone(): void
    {
        $cases = [
            ['classification_id', $this->north->id, ['101', '102']],
            ['entity_id', $this->northEntity->id, ['101']],
            ['distribution_place_id', $this->northSecondPlace->id, ['102']],
            ['starlink_account_id', $this->s2->id, ['202']],
        ];

        foreach ($cases as [$column, $id, $expected]) {
            $person = $this->restrictedEmployee();
            $this->grantRow($person, [$column => $id]);

            $this->assertSame($expected, $this->visibleNumbers($person), "{$column} grant");
        }
    }

    public function test_grants_at_different_levels_are_a_union(): void
    {
        // Classification North plus ONE account from South: both, and nothing else.
        $person = $this->restrictedEmployee();
        $this->grantRow($person, ['classification_id' => $this->north->id]);
        $this->grantRow($person, ['starlink_account_id' => $this->s1->id]);

        $this->assertSame(['101', '102', '201'], $this->visibleNumbers($person));
    }

    public function test_an_exact_account_grant_reaches_every_scoped_surface_and_no_further(): void
    {
        // The web list, the export and the lookup bot all go through the
        // resolver; an exact grant that only one of them honoured is the
        // second filter this design refuses to have.
        $person = $this->restrictedEmployee();
        $this->grantRow($person, ['starlink_account_id' => $this->s1->id]);
        $this->assertTrue($this->allows($person, P::ACCOUNTS_EXPORT_SCOPED), 'control: employees export their own scope');

        $this->login($person);
        $numbers = array_column($this->getJson('/api/accounts/starlink-accounts')->assertOk()->json('items'), 'account_number');
        $this->assertSame(['201'], array_map('strval', $numbers));
        $this->getJson('/api/accounts/starlink-accounts/'.$this->s2->id)->assertNotFound();

        $result = app(AccountExportService::class)->export($person->fresh(), StarlinkAccount::query(), 'xlsx');
        $rows = IOFactory::load($result['path'])->getActiveSheet()->toArray();
        @unlink($result['path']);
        $exported = array_values(array_filter(array_map(fn (array $row): string => (string) $row[0], array_slice($rows, 1))));
        $this->assertSame(['201'], $exported);

        $this->assertSame([$this->s1->id], app(AccountSearchService::class)->visibleIds($person->fresh()));
    }

    // ---- intake identities stay on their assignment -----------------------------------

    public function test_an_intake_identity_is_never_widened_by_a_scope_mode(): void
    {
        $sender = $this->user(User::ROLE_SENDER);
        $this->grantRow($sender, ['entity_id' => $this->northEntity->id]);
        $this->assertSame(['101'], $this->visibleNumbers($sender), 'control: the assignment');

        // Written straight to the column, past the service that refuses it.
        $sender->forceFill(['account_scope_mode' => 'all'])->save();

        $this->assertSame(['101'], $this->visibleNumbers($sender));
    }

    // ---- the API ---------------------------------------------------------------------

    public function test_a_scope_manager_sets_the_mode_and_grants_an_account(): void
    {
        $target = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->manager());

        $this->getJson(self::SCOPE.$target->id.'/scope')->assertOk()
            ->assertJsonPath('scope.setting', 'inherit')
            ->assertJsonPath('scope.effective_mode', 'all')
            ->assertJsonPath('scope.source', 'role');

        $this->putJson(self::SCOPE.$target->id.'/scope/mode', ['mode' => 'restricted'])->assertOk()
            ->assertJsonPath('scope.effective_mode', 'restricted')
            ->assertJsonPath('scope.source', 'user');
        $this->assertSame([], $this->visibleNumbers($target));

        $this->postJson(self::SCOPE.$target->id.'/scope/grants', ['level' => 'account', 'id' => $this->s2->id])->assertOk()
            ->assertJsonPath('scope.grants.0.level', 'account')
            ->assertJsonPath('scope.grants.0.label', '202');
        $this->assertSame(['202'], $this->visibleNumbers($target));

        $this->deleteJson(self::SCOPE.$target->id.'/scope/grants', ['level' => 'account', 'id' => $this->s2->id])->assertOk();
        $this->assertSame([], $this->visibleNumbers($target));

        $this->assertDatabaseHas('audit_events', ['action' => 'scope-mode.changed', 'result' => 'success']);
        $this->assertDatabaseHas('audit_events', ['action' => 'scope-grant.granted', 'result' => 'success']);
        $this->assertDatabaseHas('audit_events', ['action' => 'scope-grant.revoked', 'result' => 'success']);
    }

    public function test_intake_identities_are_refused_a_mode_and_an_account_grant(): void
    {
        $sender = $this->user(User::ROLE_SENDER);
        $this->grantRow($sender, ['entity_id' => $this->northEntity->id]);
        $this->login($this->manager());

        $this->putJson(self::SCOPE.$sender->id.'/scope/mode', ['mode' => 'all'])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_role_scope');
        $this->postJson(self::SCOPE.$sender->id.'/scope/grants', ['level' => 'account', 'id' => $this->s1->id])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_role_scope');

        $this->assertNull($sender->fresh()->account_scope_mode);
        $this->assertSame(1, UserScopeGrant::query()->where('user_id', $sender->id)->count());
    }

    public function test_reading_somebody_else_scope_needs_the_named_key_too(): void
    {
        $target = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->user(User::ROLE_ADMIN));

        $this->getJson(self::SCOPE.$target->id.'/scope')->assertForbidden();
        $this->getJson('/api/accounts/access/scope-options?level=account&q=20')->assertForbidden();
        $this->putJson(self::SCOPE.$target->id.'/scope/mode', ['mode' => 'restricted'])->assertForbidden();
        $this->assertNull($target->fresh()->account_scope_mode);
    }

    public function test_the_chooser_finds_accounts_and_active_branches(): void
    {
        $this->login($this->manager());

        $accounts = $this->getJson('/api/accounts/access/scope-options?level=account&q=20')->assertOk()->json('options');
        $this->assertSame(['201', '202'], array_column($accounts, 'label'));

        $this->north->forceFill(['is_active' => false])->save();
        $classes = $this->getJson('/api/accounts/access/scope-options?level=classification&q='.urlencode('شركة'))->assertOk()->json('options');
        $this->assertSame([$this->south->name], array_column($classes, 'label'), 'a retired branch was offered');
    }

    private function restrictedEmployee(): User
    {
        $person = $this->user(User::ROLE_EMPLOYEE);
        $person->forceFill(['account_scope_mode' => 'restricted'])->save();

        return $person->fresh();
    }

    /** @param array<string,int> $columns */
    private function grantRow(User $user, array $columns): void
    {
        $grant = new UserScopeGrant;
        $grant->forceFill($columns + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }
}
