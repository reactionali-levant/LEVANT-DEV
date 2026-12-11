<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Platform\Auth\Services\PlatformPermissionService as P;

/**
 * The Place is optional on an account (owner, 2026-11): an account may belong
 * to its Entity as a whole. What the empty Place must never become is a way to
 * file an account its own author cannot open afterwards.
 *
 * The scope this guards: `AccountScopeResolver::apply()` shows a row by its
 * Classification, Entity OR Place. A user granted one Place sees that Place's
 * rows and nothing else of its Entity, yet the hierarchy pickers lift that
 * Place grant to its Entity (so the cascade can reach the Place). Each level
 * passing on its own let such a user file at (Entity, no Place) — and, before
 * this change, in a sibling Place of the same Entity — and lose the account.
 */
final class OptionalDistributionPlaceTest extends AccessControlTestCase
{
    private const STORE = '/api/accounts/starlink-accounts';

    private DistributionPlace $siblingPlace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Referer' => 'http://localhost/']);
        // A second Place of the north Entity, for the sibling case.
        $this->siblingPlace = $this->place($this->northEntity, 'نقطة الشمال الشقيقة');
    }

    // ---- create -------------------------------------------------------------

    public function test_an_unrestricted_user_files_an_account_at_the_entity_with_no_place(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $this->postJson(self::STORE, $this->body('M901', null))
            ->assertCreated()
            ->assertJsonPath('account.distribution_place_id', null);

        $row = StarlinkAccount::query()->where('account_number', 'M901')->sole();
        $this->assertSame([(int) $this->north->id, (int) $this->northEntity->id, null], $this->trio($row));
        $this->assertDatabaseHas('audit_events', ['action' => 'account.created', 'result' => 'success']);
    }

    public function test_an_entity_scoped_user_files_without_a_place_and_still_sees_the_account(): void
    {
        $user = $this->login($this->scoped('entity_id', (int) $this->northEntity->id));

        $this->postJson(self::STORE, $this->body('M902', null))->assertCreated();

        $this->assertContains('M902', $this->visibleNumbers($user));
    }

    public function test_a_place_scoped_user_cannot_file_above_their_place(): void
    {
        $user = $this->login($this->scoped('distribution_place_id', (int) $this->northPlace->id));

        $this->postJson(self::STORE, $this->body('M903', null))
            ->assertStatus(422)
            ->assertJsonPath('code', 'distribution_place_required');
        $this->assertDatabaseMissing('starlink_accounts', ['account_number' => 'M903']);

        // Control: the same person, the same Entity, their own Place.
        $this->postJson(self::STORE, $this->body('M903', (int) $this->northPlace->id))->assertCreated();
        $this->assertContains('M903', $this->visibleNumbers($user));
    }

    public function test_a_place_scoped_user_cannot_file_in_a_sibling_place(): void
    {
        $this->login($this->scoped('distribution_place_id', (int) $this->northPlace->id));

        $this->postJson(self::STORE, $this->body('M904', (int) $this->siblingPlace->id))
            ->assertForbidden()
            ->assertJsonPath('code', 'hierarchy_outside_scope');
        $this->assertDatabaseMissing('starlink_accounts', ['account_number' => 'M904']);
    }

    public function test_classification_and_entity_are_still_required(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $this->postJson(self::STORE, [
            'account_number' => 'M905',
            'device_type' => 'mini',
            'classification_id' => (int) $this->north->id,
            'entity_id' => null,
            'distribution_place_id' => null,
        ])->assertStatus(422);
        $this->assertDatabaseMissing('starlink_accounts', ['account_number' => 'M905']);
    }

    // ---- move ----------------------------------------------------------------

    public function test_a_place_scoped_user_cannot_move_their_account_above_their_place(): void
    {
        $this->login($this->scoped('distribution_place_id', (int) $this->northPlace->id));

        $this->patchJson(self::STORE.'/'.$this->n1->id, [
            'classification_id' => (int) $this->north->id,
            'entity_id' => (int) $this->northEntity->id,
            'distribution_place_id' => null,
        ])->assertStatus(422)->assertJsonPath('code', 'distribution_place_required');

        $this->assertSame((int) $this->northPlace->id, (int) $this->n1->fresh()->distribution_place_id);
    }

    public function test_an_entity_scoped_user_moves_an_account_to_the_entity_and_keeps_it(): void
    {
        $user = $this->login($this->scoped('entity_id', (int) $this->northEntity->id));

        $this->patchJson(self::STORE.'/'.$this->n1->id, [
            'classification_id' => (int) $this->north->id,
            'entity_id' => (int) $this->northEntity->id,
            'distribution_place_id' => null,
        ])->assertOk()->assertJsonPath('account.distribution_place_id', null);

        $this->assertSame([(int) $this->north->id, (int) $this->northEntity->id, null], $this->trio($this->n1->fresh()));
        $this->assertContains('101', $this->visibleNumbers($user));
        $this->assertDatabaseHas('audit_events', ['action' => 'account.location_changed', 'result' => 'success']);
    }

    public function test_a_scoped_user_cannot_detach_an_account_they_would_then_lose(): void
    {
        // Three nulls detach an account from the hierarchy entirely; only
        // somebody who sees the whole estate still sees it then. The detach
        // itself still works for them (AccountEditWorkflowTest).
        $this->login($this->scoped('entity_id', (int) $this->northEntity->id));

        $this->patchJson(self::STORE.'/'.$this->n1->id, [
            'classification_id' => null,
            'entity_id' => null,
            'distribution_place_id' => null,
        ])->assertForbidden()->assertJsonPath('code', 'hierarchy_outside_scope');

        $this->assertSame((int) $this->northEntity->id, (int) $this->n1->fresh()->entity_id);
        $this->assertDatabaseHas('audit_events', ['action' => 'account.change_denied', 'result' => 'denied']);
    }

    public function test_a_bulk_move_may_leave_the_place_empty_but_must_say_so(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));
        $target = ['classification_id' => (int) $this->north->id, 'entity_id' => (int) $this->northEntity->id];

        // The key left out is refused, never read as "no Place".
        $this->postJson(self::STORE.'/bulk/apply', ['ids' => [$this->n1->id], 'operation' => 'location', 'value' => $target])
            ->assertStatus(422);
        $this->assertSame((int) $this->northPlace->id, (int) $this->n1->fresh()->distribution_place_id);

        $this->postJson(self::STORE.'/bulk/apply', [
            'ids' => [$this->n1->id, $this->n2->id],
            'operation' => 'location',
            'value' => $target + ['distribution_place_id' => null],
        ])->assertOk()->assertJsonPath('changed', 2);

        foreach ([$this->n1, $this->n2] as $account) {
            $this->assertSame([(int) $this->north->id, (int) $this->northEntity->id, null], $this->trio($account->fresh()));
        }

        // Re-sending the same place-less destination is not a change.
        $this->postJson(self::STORE.'/bulk/preview', [
            'ids' => [$this->n1->id],
            'operation' => 'location',
            'value' => $target + ['distribution_place_id' => null],
        ])->assertOk()->assertJsonPath('unchanged', 1);
    }

    // ---- what the pickers offer ------------------------------------------------

    public function test_the_entity_options_tell_a_place_scoped_user_to_name_a_place(): void
    {
        $this->login($this->scoped('distribution_place_id', (int) $this->northPlace->id));
        $this->getJson('/api/accounts/master-data/entities/options?classification_id='.$this->north->id)
            ->assertOk()
            ->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.id', (int) $this->northEntity->id)
            ->assertJsonPath('options.0.requires_place', true);
    }

    public function test_the_entity_options_leave_the_place_optional_for_the_entitys_holder(): void
    {
        $this->login($this->scoped('entity_id', (int) $this->northEntity->id));
        $this->getJson('/api/accounts/master-data/entities/options?classification_id='.$this->north->id)
            ->assertOk()
            ->assertJsonPath('options.0.id', (int) $this->northEntity->id)
            ->assertJsonPath('options.0.requires_place', false);
    }

    public function test_a_place_scoped_user_is_offered_only_their_own_places(): void
    {
        $this->login($this->scoped('distribution_place_id', (int) $this->northPlace->id));
        $ids = collect($this->getJson('/api/accounts/master-data/distribution-places/options?entity_id='.$this->northEntity->id)
            ->assertOk()->json('options'))->pluck('id')->all();
        $this->assertSame([(int) $this->northPlace->id], $ids);
    }

    public function test_the_entitys_holder_is_offered_all_of_its_places(): void
    {
        $this->login($this->scoped('entity_id', (int) $this->northEntity->id));
        $ids = collect($this->getJson('/api/accounts/master-data/distribution-places/options?entity_id='.$this->northEntity->id)
            ->assertOk()->json('options'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([(int) $this->northPlace->id, (int) $this->siblingPlace->id])->sort()->values()->all(), $ids);
    }

    // ---- the destination check agrees with the row filter ---------------------

    /**
     * `wouldSee()` answers for a destination what `apply()` answers for a
     * stored row. If the two drift, the validator either refuses filings the
     * author could see or allows ones they could not; both are the defect this
     * change exists to close, so they are held to each other on real rows.
     */
    public function test_the_destination_check_agrees_with_the_row_filter_for_every_scope_shape(): void
    {
        $placeless = StarlinkAccount::createWithNumber(['account_number' => '150']);
        $placeless->forceFill([
            'classification_id' => $this->north->id,
            'entity_id' => $this->northEntity->id,
            'distribution_place_id' => null,
        ])->save();
        $classificationOnly = StarlinkAccount::createWithNumber(['account_number' => '151']);
        $classificationOnly->forceFill(['classification_id' => $this->south->id])->save();
        $this->account('152', $this->siblingPlace);

        $mixed = $this->scoped('distribution_place_id', (int) $this->northPlace->id);
        (new UserScopeGrant)->forceFill(['user_id' => $mixed->id, 'entity_id' => $this->southEntity->id, 'granted_at' => now()])->save();
        // A Classification Supervisor is scoped by its intake assignment, not
        // by a scope mode — the other branch of resolve().
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        (new UserScopeGrant)->forceFill(['user_id' => $supervisor->id, 'classification_id' => $this->north->id, 'granted_at' => now()])->save();

        $users = [
            'unrestricted' => $this->user(User::ROLE_ADMIN),
            'classification' => $this->scoped('classification_id', (int) $this->north->id),
            'entity' => $this->scoped('entity_id', (int) $this->northEntity->id),
            'place' => $this->scoped('distribution_place_id', (int) $this->northPlace->id),
            'place + another entity' => $mixed,
            'classification supervisor' => $supervisor,
            'no grants' => $this->scoped(null, 0),
        ];
        $resolver = app(AccountScopeResolver::class);
        $checked = 0;

        foreach ($users as $label => $user) {
            $user = $user->fresh();
            $resolver->forget($user);
            $visible = $resolver->apply(StarlinkAccount::query(), $user)->pluck('id')->all();
            foreach (StarlinkAccount::query()->get() as $row) {
                [$c, $e, $p] = $this->trio($row);
                $this->assertSame(
                    in_array($row->id, $visible, true),
                    $resolver->wouldSee($user, $c, $e, $p),
                    "{$label} on account {$row->account_number}",
                );
                $checked++;
            }
        }
        // Not vacuous: seven scope shapes over every row, visible and not.
        $this->assertSame(7 * StarlinkAccount::query()->count(), $checked);
        $this->assertGreaterThan(0, count($resolver->apply(StarlinkAccount::query(), $supervisor->fresh())->get()));
        $this->assertGreaterThan(0, count($resolver->apply(StarlinkAccount::query(), $users['place']->fresh())->get()));
    }

    // ---- helpers -------------------------------------------------------------

    /** A restricted filer holding exactly one grant (or none). */
    private function scoped(?string $column, int $id): User
    {
        static $n = 0;
        $role = 'scoped_filer_'.(++$n);
        $this->customRole($role, [P::ACCOUNTS_VIEW, P::ACCOUNTS_CREATE, P::ACCOUNTS_UPDATE, P::ACCOUNTS_UPDATE_LOCATION]);
        $user = $this->user($role);
        if ($column !== null) {
            $grant = new UserScopeGrant;
            $grant->forceFill(['user_id' => $user->id, $column => $id, 'granted_at' => now()])->save();
        }
        app(AccountScopeResolver::class)->forget($user);

        return $user->fresh();
    }

    /** @return array<string,mixed> */
    private function body(string $number, ?int $placeId): array
    {
        return [
            'account_number' => $number,
            'device_type' => 'mini',
            'classification_id' => (int) $this->north->id,
            'entity_id' => (int) $this->northEntity->id,
            'distribution_place_id' => $placeId,
        ];
    }

    /** @return array{0:?int,1:?int,2:?int} */
    private function trio(StarlinkAccount $row): array
    {
        $int = static fn ($v): ?int => $v === null ? null : (int) $v;

        return [$int($row->classification_id), $int($row->entity_id), $int($row->distribution_place_id)];
    }
}
