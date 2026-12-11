<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\NaturalAccountNumberOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The shared natural order sorts by NUMERIC VALUE — so a zero-padded number
 * lands in its true place, not after a shorter one — keeps standard before
 * mini, breaks ties on equal values deterministically, and never rewrites the
 * stored account-number text.
 */
final class NaturalAccountNumberOrderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<string>  $numbers
     * @return list<string> the account_numbers in applied order
     */
    private function ordered(array $numbers): array
    {
        foreach ($numbers as $n) {
            StarlinkAccount::createWithNumber(['account_number' => $n]);
        }

        return NaturalAccountNumberOrder::apply(StarlinkAccount::query())
            ->pluck('account_number')->all();
    }

    public function test_zero_padded_numbers_sort_by_value_not_digit_count(): void
    {
        // 00123 is 123 — it belongs between 10 and 500, NOT after 500 (the bug
        // the digit-count key had: five digits sorted after three).
        $this->assertSame(
            ['2', '10', '00123', '500'],
            $this->ordered(['500', '00123', '2', '10']),
        );
    }

    public function test_mini_zero_padded_sorts_by_value_and_stays_after_standard(): void
    {
        $this->assertSame(
            ['7', '500', 'M00123', 'M500'],
            $this->ordered(['M500', '500', 'M00123', '7']),
            'standard before mini, and M00123 (123) before M500',
        );
    }

    public function test_the_stored_text_is_returned_verbatim(): void
    {
        // Leading zeros are preserved in the output; only the ORDER uses the value.
        $this->assertSame(['007', '42'], $this->ordered(['42', '007']));
    }

    public function test_equivalent_numbers_order_deterministically(): void
    {
        // 00123 and 123 are the same value; the padded spelling comes first by
        // the lexicographic tiebreak — insertion-order-independent — so a
        // paginated list never repeats a row on one page and drops it on the next.
        $this->assertSame(['00123', '123'], $this->ordered(['123', '00123']));
    }
}
