<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Models\StarlinkAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `account_number` is the immutable business key, and an ordinary array can no
 * longer move it.
 *
 * It sat in `$fillable`, so any `fill()`, `update()` or `create()` handed an
 * array carrying the key could renumber an account without a word — while the
 * update request, the API contract and every screen treated the number as
 * permanent. A number is set once, on insert, through `createWithNumber()`; a
 * correction will be its own audited admin action.
 */
final class AccountNumberMassAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_number_is_not_mass_assignable(): void
    {
        $this->assertFalse((new StarlinkAccount)->isFillable('account_number'));
    }

    public function test_update_cannot_renumber_an_existing_account(): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => '1301', 'type' => 'legacy']);

        $account->update(['account_number' => '1300', 'account_name' => 'CUSTOMER 1300']);

        $fresh = $account->fresh();
        $this->assertSame('1301', $fresh->account_number, 'update() renumbered the account');
        // The control: the same call still writes an ordinary fillable column,
        // so the refusal is about the number and not a dead update().
        $this->assertSame('CUSTOMER 1300', $fresh->account_name);
    }

    public function test_fill_cannot_renumber_an_existing_account(): void
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => '1301', 'type' => 'legacy']);

        $account->fill(['account_number' => '1300'])->save();

        $this->assertSame('1301', $account->fresh()->account_number);
    }

    public function test_plain_create_cannot_set_a_number(): void
    {
        // `create()` drops the key like any other guarded column, so the insert
        // has no number and the NOT NULL column refuses it. Loud, never a row
        // with a number nobody explicitly set.
        $this->expectException(QueryException::class);

        StarlinkAccount::create(['account_number' => '1302', 'type' => 'legacy']);
    }

    public function test_the_explicit_path_opens_a_numbered_account_and_fills_the_rest_normally(): void
    {
        $account = StarlinkAccount::createWithNumber([
            'account_number' => 'M1514',
            'type' => 'legacy',
            'account_name' => 'CUSTOMER M1514',
            // Guarded, exactly as under create(): the explicit path widens the
            // number and nothing else.
            'billing_account' => 'bg.14',
        ]);

        $fresh = $account->fresh();
        $this->assertSame('M1514', $fresh->account_number);
        $this->assertSame('CUSTOMER M1514', $fresh->account_name);
        $this->assertNull($fresh->billing_account);
    }
}
