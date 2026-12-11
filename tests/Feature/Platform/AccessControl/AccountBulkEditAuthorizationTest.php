<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\AccessControl;

use App\Models\User;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkEditService;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkOperation;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService as P;
use InvalidArgumentException;

/**
 * Who may run which bulk edit, decided on the server for every call.
 *
 * Each operation asks `starlink-accounts.view` plus the permission the same
 * change asks on one row, of the person as stored now and on the full
 * projection, and every selected row through the person's scope. The table's `bulk_operations` is a hint for
 * drawing checkboxes; every assertion below also calls the API directly,
 * because a hidden control is not a refusal.
 */
final class AccountBulkEditAuthorizationTest extends AccessControlTestCase
{
    private const FILTERS = '/api/accounts/starlink-accounts/filters';

    private const PREVIEW = '/api/accounts/starlink-accounts/bulk/preview';

    private const APPLY = '/api/accounts/starlink-accounts/bulk/apply';

    private const SELECTION = '/api/accounts/starlink-accounts/bulk/selection';

    /** Every operation but the one that also asks the sensitive-field key. */
    private const WITHOUT_SENSITIVE = ['service_status', 'location', 'ownership_type', 'account_type', 'notes', 'due_date'];

    /**
     * Every operation but the plan, which also asks `starlink-plans.manage` —
     * EXPLICIT_ONLY, so no role confers it, not even admin's
     * (AccountBulkDueBillingPlanTest names it to a person).
     */
    private const WITHOUT_PLAN = ['service_status', 'location', 'ownership_type', 'account_type', 'financial_status', 'notes', 'due_date', 'billing_account'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    public function test_an_administrator_may_run_every_operation(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));

        $this->getJson(self::FILTERS)->assertOk()
            ->assertJsonPath('bulk_operations', self::WITHOUT_PLAN)
            ->assertJsonPath('bulk_max_rows', 100);
        foreach ($this->operations() as $kind => $value) {
            if ($kind === 'plan') {
                // The admin role does not confer the plan's named key.
                $this->postJson(self::PREVIEW, $this->body([$this->n1->id], $kind, $value))->assertStatus(403);

                continue;
            }
            $body = $this->body([$this->n1->id, $this->s1->id], $kind, $value);
            if ($kind === 'notes') {
                // An append applies only what its preview read (AccountBulkNotesBasis).
                $body['preview_token'] = $this->postJson(self::PREVIEW, $body)->assertOk()->json('preview_token');
            }
            $this->postJson(self::APPLY, $body)->assertOk();
        }
    }

    /** View only: no checkbox, and every call refused before anything is read. */
    public function test_a_viewer_runs_none(): void
    {
        $this->customRole('viewer', [P::ACCOUNTS_VIEW], scopeAll: true);
        $this->login($this->user('viewer'));

        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_operations', []);
        $this->assertEveryOperationRefused([$this->n1->id]);
        // Nor is a selection read back for somebody offered no bulk edit.
        $this->postJson(self::SELECTION, ['ids' => [$this->n1->id]])->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    /** A classification supervisor reads its branch, restricted, and edits nothing in bulk. */
    public function test_a_classification_supervisor_runs_none(): void
    {
        $supervisor = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR);
        $this->grant($supervisor, ['classification_id' => $this->north->id]);
        $this->login($supervisor);

        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_operations', []);
        $this->assertEveryOperationRefused([$this->n1->id]);
        // The restricted projection reads no selection back either.
        $this->postJson(self::SELECTION, ['ids' => [$this->n1->id]])->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    /**
     * A kept selection read back by a scoped editor: an id outside the scope
     * is listed exactly as an id that does not exist, and never named.
     */
    public function test_a_selection_read_names_nothing_outside_the_scope(): void
    {
        $editor = $this->restrictedEmployee();
        $this->grant($editor, ['classification_id' => $this->north->id]);
        $this->login($editor);

        $outside = $this->postJson(self::SELECTION, ['ids' => [$this->n1->id, $this->s1->id]])->assertOk();
        $missing = $this->postJson(self::SELECTION, ['ids' => [$this->n1->id, 987654]])->assertOk();
        $outside->assertJsonPath('accounts.0.id', $this->n1->id)->assertJsonCount(1, 'accounts')->assertJsonPath('unavailable', [$this->s1->id]);
        $missing->assertJsonPath('accounts.0.id', $this->n1->id)->assertJsonCount(1, 'accounts')->assertJsonPath('unavailable', [987654]);
        $this->assertStringNotContainsString((string) $this->s1->account_number, $outside->getContent());
    }

    /**
     * A scoped editor: everything inside the scope, nothing outside it — and
     * an id outside answers exactly as an id that does not exist.
     */
    public function test_a_scoped_editor_edits_only_inside_the_scope(): void
    {
        $editor = $this->restrictedEmployee();
        $this->grant($editor, ['classification_id' => $this->north->id]);
        $this->login($editor);

        // An employee: no sensitive-field key, so no financial status.
        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_operations', self::WITHOUT_SENSITIVE);
        $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->n2->id], 'ownership_type', 'ملك'))->assertOk();

        $outside = $this->postJson(self::APPLY, $this->body([$this->n1->id, $this->s1->id], 'ownership_type', 'إيجار'));
        $missing = $this->postJson(self::APPLY, $this->body([$this->n1->id, 987654], 'ownership_type', 'إيجار'));
        $outside->assertStatus(404);
        $this->assertSame($missing->getContent(), $outside->getContent(), 'an out-of-scope id answers differently from a missing one');
        $this->postJson(self::PREVIEW, $this->body([$this->s1->id], 'ownership_type', 'إيجار'))->assertStatus(404);
        $this->assertSame('ملك', $this->n1->fresh()->ownership_type, 'the in-scope row moved with a refused request');
        $this->assertNull($this->s1->fresh()->ownership_type);

        // Nor may a move take an in-scope row somewhere outside the scope.
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'location', [
            'classification_id' => $this->south->id, 'entity_id' => $this->southEntity->id, 'distribution_place_id' => $this->southPlace->id,
        ]))->assertStatus(403)->assertJsonPath('code', 'hierarchy_outside_scope');
        $this->assertSame($this->north->id, (int) $this->n1->fresh()->classification_id);
    }

    public function test_location_without_service_status(): void
    {
        $person = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($person, P::ACCOUNTS_SERVICE_STATUS_UPDATE, P::EFFECT_DENY);
        $this->login($person);

        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_operations', ['location', 'ownership_type', 'account_type', 'notes', 'due_date']);
        $this->postJson(self::PREVIEW, $this->body([$this->n1->id], 'service_status', 'إيقاف مؤقت'))->assertStatus(403);
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'service_status', 'إيقاف مؤقت'))
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->assertSame('فعال', $this->n1->fresh()->service_status);

        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'location', $this->operations()['location']))->assertOk();
    }

    public function test_service_status_without_location(): void
    {
        $person = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($person, P::ACCOUNTS_UPDATE_LOCATION, P::EFFECT_DENY);
        $this->login($person);

        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_operations', ['service_status', 'ownership_type', 'account_type', 'notes', 'due_date']);
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'location', $this->operations()['location']))
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->assertSame($this->northPlace->id, (int) $this->n1->fresh()->distribution_place_id);

        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'service_status', 'إيقاف مؤقت'))->assertOk();
    }

    /**
     * Every field key without the right to view accounts at all: refused by
     * name, not answered as rows that happen to be out of scope — and the
     * table's hint offers nothing.
     */
    public function test_the_field_keys_without_view_run_nothing(): void
    {
        $person = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($person, P::ACCOUNTS_VIEW, P::EFFECT_DENY);
        // Every field key — the sensitive key, and the plan's named one — so
        // the refusal can only be the missing view.
        $this->rowOverride($person, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_ALLOW);
        $this->grantNamed($person, P::PLANS_MANAGE);
        foreach (array_merge(...array_values(AccountBulkOperation::PERMISSIONS)) as $key) {
            $this->assertTrue($this->allows($person, $key), "the control lost {$key}");
        }
        $this->assertSame([], app(AccountCapabilities::class)->bulkOperationsFor($person->fresh()));
        $this->login($person);

        $this->assertEveryOperationRefused([$this->n1->id]);
    }

    /** Ownership is the general edit's field, so it follows `starlink-accounts.update`. */
    public function test_ownership_follows_the_general_edit_key(): void
    {
        $person = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($person, P::ACCOUNTS_UPDATE, P::EFFECT_DENY);
        $this->login($person);

        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'ownership_type', 'ملك'))->assertStatus(403);
        $this->assertNull($this->n1->fresh()->ownership_type);
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'service_status', 'إيقاف مؤقت'))->assertOk();
    }

    /**
     * A financial status asks what the one-row edit asks for any financial
     * column: the edit key AND the sensitive-field key. The edit key alone —
     * an ordinary employee — gets no offer, a refused preview that counts
     * nothing, and a refused apply; granting the sensitive key is the control.
     */
    public function test_a_financial_status_needs_the_sensitive_key_beside_the_edit_key(): void
    {
        $person = $this->user(User::ROLE_EMPLOYEE);
        $this->assertTrue($this->allows($person, P::ACCOUNTS_UPDATE), 'the control lost the edit key');
        $this->assertFalse($this->allows($person, P::ACCOUNTS_SENSITIVE_VIEW), 'an employee holds the sensitive key by default');
        $this->login($person);

        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_operations', self::WITHOUT_SENSITIVE);
        foreach ([self::PREVIEW, self::APPLY] as $route) {
            $this->postJson($route, $this->body([$this->n1->id], 'financial_status', 'مجاني'))
                ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        }
        $this->assertNull($this->n1->fresh()->financial_status);

        $this->rowOverride($person, P::ACCOUNTS_SENSITIVE_VIEW, P::EFFECT_ALLOW);
        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_operations', self::WITHOUT_PLAN);
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'financial_status', 'مجاني'))->assertOk();
        $this->assertSame('مجاني', $this->n1->fresh()->financial_status);
    }

    /** Notes follow their own key, as the one-row notes edit does — not the general edit key. */
    public function test_notes_follow_the_notes_key(): void
    {
        $person = $this->user(User::ROLE_EMPLOYEE);
        $this->rowOverride($person, P::ACCOUNTS_NOTES_UPDATE, P::EFFECT_DENY);
        $this->login($person);

        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_operations', ['service_status', 'location', 'ownership_type', 'account_type', 'due_date']);
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'notes', ['mode' => 'replace', 'text' => 'لا']))
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->assertNull($this->n1->fresh()->notes);

        // The general edit key without the notes key still sets the account type.
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'account_type', 'نوع'))->assertOk();
        $this->assertSame('نوع', $this->n1->fresh()->type);
    }

    /**
     * Row colour followed its own key, `starlink-accounts.row-color.update`,
     * until 2026-11-14. Nobody sets a row's colour by hand any more (owner):
     * holding the key reaches no bulk edit, and withholding it costs none of
     * the others. An employee holds no sensitive-field key by default, so the
     * financial status is the one operation the bar does not offer them.
     */
    public function test_the_retired_row_colour_key_reaches_no_bulk_edit(): void
    {
        $holder = $this->user(User::ROLE_EMPLOYEE);
        $this->assertTrue($this->allows($holder, P::ACCOUNTS_ROW_COLOR_UPDATE), 'the control does not hold the key, so its refusal would prove nothing');
        $this->n2->forceFill(['row_color' => '#c0392b'])->save();
        $this->login($holder);

        $this->getJson(self::FILTERS)->assertOk()->assertJsonPath('bulk_operations', self::WITHOUT_SENSITIVE);
        $this->assertNotContains('row_color', AccountBulkOperation::KINDS);
        $this->postJson(self::APPLY, $this->body([$this->n2->id], 'row_color', '#1e8449'))
            ->assertStatus(422)->assertJsonValidationErrors('operation');
        $this->assertSame('#c0392b', $this->n2->fresh()->row_color);

        // Withholding the key now costs nothing else.
        $this->rowOverride($holder, P::ACCOUNTS_ROW_COLOR_UPDATE, P::EFFECT_DENY);
        $this->assertFalse($this->allows($holder, P::ACCOUNTS_ROW_COLOR_UPDATE));
        $this->postJson(self::APPLY, $this->body([$this->n2->id], 'ownership_type', 'ملك'))->assertOk();
    }

    /**
     * Applying is a sensitive write: a second factor older than fifteen
     * minutes is asked again. Reading the preview is not.
     */
    public function test_apply_asks_a_fresh_second_factor_and_the_preview_does_not(): void
    {
        $this->login($this->user(User::ROLE_ADMIN));
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson(self::PREVIEW, $this->body([$this->n1->id], 'ownership_type', 'ملك'))->assertOk();
        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'ownership_type', 'ملك'))
            ->assertStatus(403)->assertJsonPath('code', '2fa_fresh_required');
        $this->assertNull($this->n1->fresh()->ownership_type);
    }

    /**
     * Disabled or deleted since the page loaded: the session's copy of the
     * person is not asked, the stored one is — at the door, and in the service
     * for any caller that reaches it.
     */
    public function test_a_disabled_or_deleted_actor_runs_nothing(): void
    {
        $person = $this->login($this->user(User::ROLE_EMPLOYEE));
        $person->forceFill(['disabled_at' => now()])->save();

        $this->postJson(self::APPLY, $this->body([$this->n1->id], 'ownership_type', 'ملك'))
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        $this->assertNull($this->n1->fresh()->ownership_type);

        $service = app(AccountBulkEditService::class);
        $deleted = $this->user(User::ROLE_EMPLOYEE);
        // The copy a caller loaded before the deletion: it still reads as live.
        $stale = $deleted->replicate();
        $stale->id = $deleted->id;
        $deleted->forceFill(['deleted_at' => now(), 'disabled_at' => now()])->save();
        foreach ([$person, $stale] as $actor) {
            try {
                $service->apply($actor, [$this->n1->id], AccountBulkOperation::from('ownership_type', 'ملك'));
                $this->fail('a disabled or deleted actor applied a bulk edit');
            } catch (InvalidArgumentException $refused) {
                $this->assertSame('permission_denied', $refused->getMessage());
            }
        }
        // The preview has no one-row writer behind it to ask again, so the
        // stored person is the only thing that refuses here.
        try {
            $service->preview($stale, [$this->n1->id], AccountBulkOperation::from('ownership_type', 'ملك'));
            $this->fail('a deleted actor read a preview through a stale copy');
        } catch (InvalidArgumentException $refused) {
            $this->assertSame('permission_denied', $refused->getMessage());
        }
        // Nor does either read a selection back, through the session or a stale copy.
        foreach ([$person, $stale] as $actor) {
            try {
                $service->selection($actor, [$this->n1->id]);
                $this->fail('a disabled or deleted actor read a selection');
            } catch (InvalidArgumentException $refused) {
                $this->assertSame('permission_denied', $refused->getMessage());
            }
        }
        $this->assertNull($this->n1->fresh()->ownership_type);
        $this->assertSame(3, AuditEvent::where('action', AccountBulkEditService::AUDIT_REFUSED)->count());
    }

    /** @param list<int> $ids */
    private function assertEveryOperationRefused(array $ids): void
    {
        foreach ($this->operations() as $kind => $value) {
            $this->postJson(self::PREVIEW, $this->body($ids, $kind, $value))
                ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
            // An append's apply carries a token; this one is no real token, so
            // the permission is shown to be asked before the token is read.
            $this->postJson(self::APPLY, $this->body($ids, $kind, $value) + (in_array($kind, ['notes', 'plan'], true) ? ['preview_token' => 'not.a-token'] : []))
                ->assertStatus(403)->assertJsonPath('code', 'permission_denied');
        }
        $this->assertSame('فعال', $this->n1->fresh()->service_status);
        $this->assertNull($this->n1->fresh()->ownership_type);
        $this->assertNull($this->n1->fresh()->type);
        $this->assertNull($this->n1->fresh()->financial_status);
        $this->assertNull($this->n1->fresh()->notes);
        $this->assertSame($this->northPlace->id, (int) $this->n1->fresh()->distribution_place_id);
        $this->assertSame(count($this->operations()), AuditEvent::where('action', AccountBulkEditService::AUDIT_REFUSED)->count());
    }

    /** @return array<string,mixed> one valid value per operation */
    private function operations(): array
    {
        return [
            'service_status' => 'إيقاف مؤقت',
            'location' => [
                'classification_id' => $this->north->id,
                'entity_id' => $this->northSecondEntity->id,
                'distribution_place_id' => $this->northSecondPlace->id,
            ],
            'ownership_type' => 'ملك',
            'account_type' => 'نوع اختباري',
            'financial_status' => 'مجاني',
            'notes' => ['mode' => 'append', 'text' => 'ملاحظة جماعية'],
            'due_date' => '2026-11-20',
            'billing_account' => 'bg.20',
            // Any id: the permission is asked before the plan is looked up.
            'plan' => 1,
        ];
    }

    private function restrictedEmployee(): User
    {
        $person = $this->user(User::ROLE_EMPLOYEE);
        $person->forceFill(['account_scope_mode' => 'restricted'])->save();

        return $person->fresh();
    }

    /** @param array<string,int> $columns */
    private function grant(User $user, array $columns): void
    {
        $grant = new UserScopeGrant;
        $grant->forceFill($columns + ['user_id' => $user->id, 'granted_at' => now()])->save();
    }

    /**
     * @param  list<int>  $ids
     * @return array<string,mixed>
     */
    private function body(array $ids, string $operation, mixed $value): array
    {
        return ['ids' => $ids, 'operation' => $operation, 'value' => $value];
    }
}
