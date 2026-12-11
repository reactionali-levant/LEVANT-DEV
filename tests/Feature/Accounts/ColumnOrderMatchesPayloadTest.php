<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Models\User;
use App\Modules\Accounts\Http\Resources\StarlinkAccountResource;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The columns the client is told to draw must exist in the rows it is sent.
 *
 * This is not a style rule. `columnOrder()` handed a classification supervisor
 * the full column list while the API sent the restricted projection, so the
 * table tried to render `service_status` for a row that has no such field and
 * the cell renderer called `.trim()` on undefined. The accounts page went white
 * for every scoped user — not a missing column, a crash.
 *
 * `visibleColumns()` had the rule right and said so in its own comment: "the
 * two lists have to describe the same payload". `columnOrder()` never asked.
 * A comment cannot enforce agreement between two methods; this can.
 *
 * The mapping between a column key and a payload field is not always the
 * identity — the hierarchy columns are named for the level and delivered as
 * `*_name` — so the test carries that translation rather than pretending the
 * two vocabularies are one.
 */
final class ColumnOrderMatchesPayloadTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Column keys whose data arrives under a different field name.
     *
     * @var array<string,string>
     */
    private const DELIVERED_AS = [
        'classification' => 'classification_name',
        'entity' => 'entity_name',
        'distribution_place' => 'distribution_place_name',
        // Same pattern one more time. The column is named for the thing, the
        // field for its label — found by this test, and not a defect: the cell
        // renderer reads `intake_party_name` and always has.
        'intake_party' => 'intake_party_name',
        // The column is named for the cell, the field for what fills it.
        // This pair used to exist because the cell showed `95.00 EUR` from two
        // payload fields; currency was removed from the account financial
        // value, so the cell now shows the amount alone and the mapping is
        // simply column-name to field-name.
        'financial_value' => 'financial_value_amount',
    ];

    /**
     * Columns the table draws from something other than a row field.
     *
     * `operations` is the row menu, built from capabilities. `row_color` and
     * `is_active` decorate the row rather than filling a cell.
     *
     * @var list<string>
     */
    private const NOT_A_FIELD = ['operations', 'row_color', 'is_active'];

    /**
     * @return array<string,array{0:string}>
     */
    public static function roles(): array
    {
        return [
            'admin' => [User::ROLE_ADMIN],
            'employee' => [User::ROLE_EMPLOYEE],
            'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR],
            'sender' => [User::ROLE_SENDER],
        ];
    }

    #[DataProvider('roles')]
    public function test_every_column_a_role_is_offered_is_present_in_its_rows(string $role): void
    {
        $user = $this->user($role);
        $capabilities = app(AccountCapabilities::class);

        // Built through the real resource, with the real user on the request,
        // because the projection branches on `$request->user()`. Calling a
        // helper here would test a second implementation of the payload rather
        // than the one the browser receives.
        $row = $this->payloadFor($this->account(), $user);
        $missing = [];

        foreach ($capabilities->columnOrder($user) as $column) {
            if (in_array($column, self::NOT_A_FIELD, true)) {
                continue;
            }

            $field = self::DELIVERED_AS[$column] ?? $column;
            if (! array_key_exists($field, $row)) {
                $missing[] = $column;
            }
        }

        $this->assertSame([], $missing,
            "the {$role} table is told to draw columns the payload does not carry: "
            .implode(', ', $missing).' — every one of these renders undefined in a cell');
    }

    #[DataProvider('roles')]
    public function test_the_offered_and_orderable_column_lists_agree(string $role): void
    {
        // Two methods answer "which columns", and they disagreeing is what
        // caused the crash. Neither is a subset by accident: the order is the
        // presentation and the visible set is the permission, and they must
        // cover the same ground.
        $user = $this->user($role);
        $capabilities = app(AccountCapabilities::class);

        $ordered = array_diff($capabilities->columnOrder($user), self::NOT_A_FIELD);
        $visible = array_diff($capabilities->visibleColumns($user), self::NOT_A_FIELD);

        $this->assertSame([], array_values(array_diff($ordered, $visible)),
            "the {$role} column order contains columns visibleColumns() withholds");
    }

    /**
     * Replaces the half of this that named `service_status`.
     *
     * The list was `service_status`, `allocation_status`, `availability_status`
     * and `inventory_service_status` until Activation V2 retired the last three
     * from the table for every role; asserting a scoped viewer is not offered a
     * column nobody is offered would be a check that cannot fail, so it was
     * narrowed to the ones a role still decides.
     *
     * The owner has now decided `service_status` IS one a scoped viewer sees —
     * they could tell which devices were theirs and not whether one was
     * running. So it moves to the sibling below, and what stays here is the
     * column whose absence is still a decision.
     *
     * The invariant this file is named for is untouched: a column is offered
     * only when the payload actually carries it, and the test below proves the
     * three new ones do.
     */
    public function test_a_supervisor_is_not_offered_an_internal_column(): void
    {
        $columns = app(AccountCapabilities::class)
            ->columnOrder($this->user(User::ROLE_CLASSIFICATION_SUPERVISOR));

        foreach (['origin', 'row_color', 'intake_party', 'active_activation'] as $column) {
            $this->assertNotContains($column, $columns,
                "a scoped viewer was offered `{$column}`, which its rows do not carry");
        }
    }

    public function test_a_supervisor_is_offered_the_three_operational_columns(): void
    {
        // The control, and the owner's change stated positively: a column a
        // scoped viewer's payload now carries has to be offerable, or the field
        // is present in the API and invisible on the page.
        $columns = app(AccountCapabilities::class)
            ->columnOrder($this->user(User::ROLE_CLASSIFICATION_SUPERVISOR));

        foreach (['service_status', 'package', 'activated_at'] as $column) {
            $this->assertContains($column, $columns,
                "a scoped viewer was not offered `{$column}`, which its rows carry");
        }
    }

    public function test_an_administrator_still_sees_the_operational_columns(): void
    {
        // Guards the guard: the cheapest way to pass everything above is to
        // return nothing for everybody. `origin` replaced `allocation_status`
        // here when the queue's columns left the table — it is an operational
        // column an admin still gets and a scoped viewer still does not.
        $columns = app(AccountCapabilities::class)->columnOrder($this->user(User::ROLE_ADMIN));

        $this->assertContains('service_status', $columns);
        $this->assertContains('origin', $columns);
        $this->assertGreaterThan(15, count($columns), 'the admin column set collapsed');
    }

    // -- helpers ---------------------------------------------------------------

    /**
     * The row exactly as the API would send it to this user.
     *
     * @return array<string,mixed>
     */
    private function payloadFor(StarlinkAccount $account, User $user): array
    {
        $request = Request::create('/api/accounts');
        $request->setUserResolver(fn (): User => $user);

        return (new StarlinkAccountResource($account))->toArray($request);
    }

    private function account(): StarlinkAccount
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'المدير محمد'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();

        $account = new StarlinkAccount;
        $account->forceFill([
            'account_number' => 'ST-7001',
            'device_type' => 'standard',
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'availability_status' => 'available',
            'is_active' => true,
            'origin' => 'test',
        ])->save();

        return $account->fresh();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create([
            'email' => $role.'-'.uniqid().'@columns.test',
        ]);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();

        // The scoped roles resolve to an empty scope without an assignment, and
        // this test is about the shape of the answer rather than its contents.
        if (in_array($role, [User::ROLE_CLASSIFICATION_SUPERVISOR, User::ROLE_SENDER], true)) {
            $classification = Classification::create(['name' => 'شركة '.uniqid()]);
            $target = $role === User::ROLE_CLASSIFICATION_SUPERVISOR
                ? ['classification_id' => $classification->id]
                : ['entity_id' => $this->entityIn($classification)];

            (new UserScopeGrant)->forceFill($target + [
                'user_id' => $user->id, 'granted_at' => now(),
            ])->save();
        }

        return $user->fresh();
    }

    private function entityIn(Classification $classification): int
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة-'.uniqid()])->save();

        return (int) $entity->id;
    }
}
