<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The generic scope surfaces never write an intake identity's assignment.
 *
 * A sender's and a classification supervisor's `user_scope_grants` rows ARE
 * their intake assignment — a sender's Entities, a supervisor's one
 * Classification — and the Sender / Supervisor management flows own them. The
 * access page showed them read-only, but the API behind it refused only an
 * exact-account grant: a caller holding `starlink-accounts.scope-grants.manage`
 * could add a Classification to a sender or delete a supervisor's assignment
 * by calling it directly. The master-data users tab reached the same service.
 *
 * Every refusal here is checked against a snapshot of the person's rows and
 * mode, and each case has a control proving the legitimate path still works:
 * the dedicated flows still edit these same rows, and an ordinary person still
 * takes and loses generic grants at all four levels.
 */
final class IntakeAssignmentScopeBoundaryTest extends AccessControlTestCase
{
    private const SCOPE = '/api/accounts/access/users/';

    private IntakeSender $senderRecord;

    private IntakePartySupervisor $supervisorRecord;

    /** @return array<string,array{0:string}> */
    public static function identities(): array
    {
        return [
            'sender' => [User::ROLE_SENDER],
            'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR],
        ];
    }

    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function identitiesAndLevels(): array
    {
        $cases = [];
        foreach (self::identities() as $name => [$role]) {
            // The Entity is inside the identity's own Classification: the
            // "helpful" second branch an administrator would reach for here,
            // and exactly the change that belongs to the Sender flow.
            foreach ([
                'classification' => 'south',
                'entity' => 'northSecondEntity',
                'distribution_place' => 'southPlace',
                'account' => 's1',
            ] as $level => $fixture) {
                $cases["{$name}, {$level} grant"] = [$role, $level, $fixture];
            }
        }

        return $cases;
    }

    // ---- refusals: the access page's API ------------------------------------------------

    #[DataProvider('identities')]
    public function test_the_generic_api_refuses_every_scope_mode(string $role): void
    {
        $identity = $this->identity($role);
        $before = $this->snapshot($identity);
        $visible = $this->visibleNumbers($identity);
        $this->login($this->manager());

        foreach (['all', 'restricted', 'inherit'] as $mode) {
            $this->putJson(self::SCOPE.$identity->id.'/scope/mode', ['mode' => $mode])
                ->assertStatus(409)->assertJsonPath('code', 'assignment_role_scope');
        }

        $this->assertSame($before, $this->snapshot($identity));
        $this->assertSame($visible, $this->visibleNumbers($identity));
        $this->assertDatabaseHas('audit_events', ['action' => 'scope-mode.change_denied', 'result' => 'denied']);
    }

    #[DataProvider('identitiesAndLevels')]
    public function test_the_generic_api_refuses_a_grant_at_every_level(string $role, string $level, string $fixture): void
    {
        $identity = $this->identity($role);
        $before = $this->snapshot($identity);
        $visible = $this->visibleNumbers($identity);
        $this->login($this->manager());

        $this->postJson(self::SCOPE.$identity->id.'/scope/grants', ['level' => $level, 'id' => $this->{$fixture}->id])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_role_scope');

        $this->assertSame($before, $this->snapshot($identity), "a generic {$level} grant reached a {$role}");
        $this->assertSame($visible, $this->visibleNumbers($identity));
        $this->assertDatabaseHas('audit_events', ['action' => 'scope-grant.grant_denied', 'result' => 'denied']);
    }

    #[DataProvider('identities')]
    public function test_the_generic_api_refuses_to_revoke_the_assignment(string $role): void
    {
        $identity = $this->identity($role);
        [$level, $id] = $role === User::ROLE_SENDER
            ? ['entity', $this->northEntity->id]
            : ['classification', $this->north->id];
        $before = $this->snapshot($identity);
        $visible = $this->visibleNumbers($identity);
        $this->assertContains('101', $visible, 'control: the assignment works before the attempt');
        $this->login($this->manager());

        $this->deleteJson(self::SCOPE.$identity->id.'/scope/grants', ['level' => $level, 'id' => $id])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_role_scope');

        $this->assertSame($before, $this->snapshot($identity), 'the generic API deleted an intake assignment');
        $this->assertSame($visible, $this->visibleNumbers($identity));
        $this->assertDatabaseHas('audit_events', ['action' => 'scope-grant.revoke_denied', 'result' => 'denied']);
    }

    #[DataProvider('identities')]
    public function test_a_malformed_extra_row_is_not_removable_through_the_generic_api_either(string $role): void
    {
        // Historical data can leave a stray row beside the assignment. Removing
        // it is still a change to the assignment, and it goes through the
        // flow that owns it — shown below — not through a side door.
        $identity = $this->identity($role);
        $this->grantRow($identity, ['distribution_place_id' => $this->southPlace->id]);
        $before = $this->snapshot($identity);
        $this->login($this->manager());

        $this->deleteJson(self::SCOPE.$identity->id.'/scope/grants', ['level' => 'distribution_place', 'id' => $this->southPlace->id])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_role_scope');

        $this->assertSame($before, $this->snapshot($identity));

        // Control: the owning flow repairs it, by replacing the assignment.
        if ($role === User::ROLE_SENDER) {
            $this->postJson('/api/platform/intake/senders/'.$this->senderRecord->id.'/entity', ['entity_id' => $this->northEntity->id])->assertOk();
            $this->assertSame([['entity_id' => $this->northEntity->id]], $this->assignmentRows($identity));
        } else {
            $this->putJson('/api/platform/admin/intake/supervisor-identities/'.$this->supervisorRecord->id.'/classification', ['classification_id' => $this->north->id])->assertOk();
            $this->assertSame([['classification_id' => $this->north->id]], $this->assignmentRows($identity));
        }
    }

    // ---- refusals: the master-data users tab, the other caller of the service ---------------

    #[DataProvider('identities')]
    public function test_the_master_data_users_tab_refuses_them_too(string $role): void
    {
        $identity = $this->identity($role);
        $before = $this->snapshot($identity);
        $this->login($this->manager());

        $this->postJson('/api/accounts/master-data/admin/classifications/'.$this->south->id.'/users', ['user_id' => $identity->id])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_role_scope');
        [$level, $id] = $role === User::ROLE_SENDER
            ? ['entities', $this->northEntity->id]
            : ['classifications', $this->north->id];
        $this->deleteJson("/api/accounts/master-data/admin/{$level}/{$id}/users", ['user_id' => $identity->id])
            ->assertStatus(409)->assertJsonPath('code', 'assignment_role_scope');

        $this->assertSame($before, $this->snapshot($identity));
    }

    public function test_the_master_data_picker_offers_only_people_it_would_accept(): void
    {
        $sender = $this->identity(User::ROLE_SENDER);
        $supervisor = $this->identity(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $employee = $this->user(User::ROLE_EMPLOYEE);
        $this->login($this->manager());

        $offered = array_column($this->getJson('/api/accounts/master-data/admin/users/options')->assertOk()->json('options'), 'id');

        $this->assertContains($employee->id, $offered, 'control: an ordinary person is offered');
        $this->assertNotContains($sender->id, $offered);
        $this->assertNotContains($supervisor->id, $offered);
    }

    // ---- controls: the owning flows still work -----------------------------------------

    public function test_the_sender_flow_still_adds_syncs_and_removes_entities(): void
    {
        $sender = $this->identity(User::ROLE_SENDER);
        $this->login($this->manager());
        $base = '/api/platform/intake/senders/'.$this->senderRecord->id;

        $this->postJson($base.'/entities', ['entity_id' => $this->northSecondEntity->id])->assertOk();
        $this->assertSame(
            [['entity_id' => $this->northEntity->id], ['entity_id' => $this->northSecondEntity->id]],
            $this->assignmentRows($sender),
            'a second authorised Entity',
        );
        $this->assertSame(['101', '102'], $this->visibleNumbers($sender));

        $this->putJson($base.'/entities', ['entity_ids' => [$this->northSecondEntity->id]])->assertOk();
        $this->assertSame([['entity_id' => $this->northSecondEntity->id]], $this->assignmentRows($sender));

        $this->putJson($base.'/entities', ['entity_ids' => [$this->northEntity->id, $this->northSecondEntity->id]])->assertOk();
        $this->deleteJson($base.'/entities/'.$this->northSecondEntity->id)->assertOk();
        $this->assertSame([['entity_id' => $this->northEntity->id]], $this->assignmentRows($sender));
        $this->assertSame(['101'], $this->visibleNumbers($sender));
    }

    public function test_the_supervisor_flow_still_moves_the_one_classification(): void
    {
        $supervisor = $this->identity(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->login($this->manager());

        $this->putJson('/api/platform/admin/intake/supervisor-identities/'.$this->supervisorRecord->id.'/classification', [
            'classification_id' => $this->south->id,
        ])->assertOk();

        $this->assertSame([['classification_id' => $this->south->id]], $this->assignmentRows($supervisor));
        $this->assertSame(['201', '202'], $this->visibleNumbers($supervisor));
    }

    /** @return array<string,array{0:bool}> */
    public static function ordinaryPeople(): array
    {
        return ['employee' => [false], 'custom role' => [true]];
    }

    #[DataProvider('ordinaryPeople')]
    public function test_an_ordinary_person_still_takes_and_loses_grants_at_all_four_levels(bool $customRole): void
    {
        if ($customRole) {
            $this->customRole('field_team', [P::ACCOUNTS_VIEW]);
        }
        $person = $this->user($customRole ? 'field_team' : User::ROLE_EMPLOYEE);
        $this->login($this->manager());
        $url = self::SCOPE.$person->id.'/scope';

        $this->putJson($url.'/mode', ['mode' => 'restricted'])->assertOk();
        $grants = [
            ['classification', $this->south->id],
            ['entity', $this->northEntity->id],
            ['distribution_place', $this->northSecondPlace->id],
            ['account', $this->s1->id],
        ];
        foreach ($grants as [$level, $id]) {
            $this->postJson($url.'/grants', ['level' => $level, 'id' => $id])->assertOk();
        }
        $this->assertSame(4, UserScopeGrant::query()->where('user_id', $person->id)->count());
        $this->assertSame(['101', '102', '201', '202'], $this->visibleNumbers($person));

        foreach ($grants as [$level, $id]) {
            $this->deleteJson($url.'/grants', ['level' => $level, 'id' => $id])->assertOk();
        }
        $this->assertSame(0, UserScopeGrant::query()->where('user_id', $person->id)->count());
        $this->assertSame([], $this->visibleNumbers($person));
    }

    // ---- fixtures ------------------------------------------------------------------------

    /**
     * A sender on the first North Entity, or a supervisor of North, each with
     * the compatibility row its management flow edits.
     */
    private function identity(string $role): User
    {
        $user = $this->user($role);
        if ($role === User::ROLE_SENDER) {
            $this->grantRow($user, ['entity_id' => $this->northEntity->id]);
            $record = new IntakeSender;
            $record->forceFill([
                'telegram_id' => '700'.$user->id,
                'label' => 'مرسل',
                'classification_id' => $this->north->id,
                'entity_id' => $this->northEntity->id,
                'user_id' => $user->id,
                'is_active' => true,
            ])->save();
            $this->senderRecord = $record;
        } else {
            $this->grantRow($user, ['classification_id' => $this->north->id]);
            $this->supervisorRecord = IntakePartySupervisor::create([
                'classification_id' => $this->north->id,
                'name' => 'مشرف',
                'telegram_id' => '800'.$user->id,
                'is_active' => true,
            ]);
            $this->supervisorRecord->forceFill(['user_id' => $user->id])->save();
        }

        return $user->fresh();
    }

    /** @param array<string,int> $columns */
    private function grantRow(User $user, array $columns): void
    {
        $grant = new UserScopeGrant;
        $grant->forceFill($columns + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    /**
     * Every row and the mode, exactly — ids included, so a delete-and-reinsert
     * reads as the change it is.
     *
     * @return array{mode:?string,rows:list<array<string,mixed>>}
     */
    private function snapshot(User $user): array
    {
        return [
            'mode' => $user->fresh()->account_scope_mode,
            'rows' => UserScopeGrant::query()->where('user_id', $user->id)->orderBy('id')
                ->get(['id', 'classification_id', 'entity_id', 'distribution_place_id', 'starlink_account_id'])
                ->map(fn (UserScopeGrant $row): array => $row->only(['id', 'classification_id', 'entity_id', 'distribution_place_id', 'starlink_account_id']))
                ->all(),
        ];
    }

    /** @return list<array<string,int>> */
    private function assignmentRows(User $user): array
    {
        return UserScopeGrant::query()->where('user_id', $user->id)->orderBy('entity_id')->orderBy('classification_id')->get()
            ->map(fn (UserScopeGrant $row): array => array_filter([
                'classification_id' => $row->classification_id === null ? null : (int) $row->classification_id,
                'entity_id' => $row->entity_id === null ? null : (int) $row->entity_id,
                'distribution_place_id' => $row->distribution_place_id === null ? null : (int) $row->distribution_place_id,
                'starlink_account_id' => $row->starlink_account_id === null ? null : (int) $row->starlink_account_id,
            ], fn (?int $value): bool => $value !== null))
            ->all();
    }
}
