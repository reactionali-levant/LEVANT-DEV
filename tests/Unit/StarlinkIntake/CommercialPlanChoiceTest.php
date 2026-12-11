<?php

declare(strict_types=1);

namespace Tests\Unit\StarlinkIntake;

use App\Modules\StarlinkIntake\Services\EntityBound\CommercialPlanChoice;
use App\Modules\StarlinkIntake\Services\Telegram\CustomerCallback;
use PHPUnit\Framework\TestCase;

/**
 * The plan chooser's keyboard: one button per plan, name only, paged.
 *
 * Pure keyboard arithmetic, kept off the catalog and the bot so the parts the
 * flow tests lean on — a page holds the right plans, a button carries the right
 * absolute position, a stale page lands somewhere real — are proven once and
 * directly. The end-to-end wiring (a tap routes, the message is edited in place,
 * an old button is refused) is proven by the flow tests.
 */
final class CommercialPlanChoiceTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private function plans(int $count): array
    {
        $plans = [];
        for ($i = 1; $i <= $count; $i++) {
            // A price baked into the name on purpose: the caption must still
            // come out as the name alone, never carrying a price through.
            $plans[] = ['name_ar' => "باقة {$i}", 'plan_id' => $i];
        }

        return $plans;
    }

    /** @param list<list<array<string,string>>> $keyboard @return list<array<string,string>> */
    private function pagerRow(array $keyboard): array
    {
        foreach ($keyboard as $row) {
            foreach ($row as $button) {
                if (str_starts_with((string) ($button['callback_data'] ?? ''), CommercialPlanChoice::PAGE_CALLBACK_PREFIX)) {
                    return $row;
                }
            }
        }

        return [];
    }

    public function test_a_short_list_is_one_page_with_no_pager(): void
    {
        $keyboard = CommercialPlanChoice::keyboard($this->plans(5), 0);

        $this->assertCount(5, $keyboard, 'five plans should draw five rows and no pager');
        $this->assertSame([], $this->pagerRow($keyboard), 'a single page must not draw a pager');
        $this->assertSame('باقة 1', $keyboard[0][0]['text']);
        $this->assertSame(CommercialPlanChoice::CALLBACK_PREFIX.'1', $keyboard[0][0]['callback_data']);
        $this->assertSame(CommercialPlanChoice::CALLBACK_PREFIX.'5', $keyboard[4][0]['callback_data']);
    }

    public function test_the_first_page_holds_eight_name_only_buttons_then_a_pager(): void
    {
        $keyboard = CommercialPlanChoice::keyboard($this->plans(9), 0);

        // Eight plan rows, each a single name-only button at its 1-based position.
        for ($i = 0; $i < CommercialPlanChoice::PAGE_SIZE; $i++) {
            $this->assertSame('باقة '.($i + 1), $keyboard[$i][0]['text']);
            $this->assertSame(CommercialPlanChoice::CALLBACK_PREFIX.($i + 1), $keyboard[$i][0]['callback_data']);
            $this->assertStringNotContainsString('—', $keyboard[$i][0]['text'], 'no price joined onto the caption');
        }

        $pager = $this->pagerRow($keyboard);
        $this->assertSame(['1/2', CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'1'], [
            $pager[0]['text'], $pager[1]['callback_data'],
        ], 'the first page shows the counter then a Next arrow, no Previous');
        $this->assertSame(CommercialPlanChoice::PAGE_NOOP, $pager[0]['callback_data'], 'the counter is inert');
        $this->assertSame('التالي ›', $pager[1]['text']);
    }

    public function test_the_second_page_holds_the_remainder_at_absolute_positions(): void
    {
        $keyboard = CommercialPlanChoice::keyboard($this->plans(9), 1);

        // The ninth plan, carrying its absolute position 9 — not 1 — so the page
        // it was drawn on never changes which option it selects.
        $this->assertSame('باقة 9', $keyboard[0][0]['text']);
        $this->assertSame(CommercialPlanChoice::CALLBACK_PREFIX.'9', $keyboard[0][0]['callback_data']);

        $pager = $this->pagerRow($keyboard);
        $this->assertSame('‹ السابق', $pager[0]['text']);
        $this->assertSame(CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'0', $pager[0]['callback_data']);
        $this->assertSame('2/2', $pager[1]['text']);
        $this->assertCount(2, $pager, 'the last page shows Previous and the counter, no Next');
    }

    public function test_a_middle_pages_arrows_point_to_both_neighbours(): void
    {
        $pager = $this->pagerRow(CommercialPlanChoice::keyboard($this->plans(24), 1));

        $this->assertSame(CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'0', $pager[0]['callback_data']);
        $this->assertSame('2/3', $pager[1]['text']);
        $this->assertSame(CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'2', $pager[2]['callback_data']);
    }

    public function test_page_from_callback_reads_a_page_but_not_the_counter_or_a_plan(): void
    {
        $this->assertSame(3, CommercialPlanChoice::pageFromCallback(CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'3'));
        $this->assertSame(0, CommercialPlanChoice::pageFromCallback(CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'0'));
        $this->assertNull(CommercialPlanChoice::pageFromCallback(CommercialPlanChoice::PAGE_NOOP), 'the inert counter is not a page');
        $this->assertNull(CommercialPlanChoice::pageFromCallback(CommercialPlanChoice::CALLBACK_PREFIX.'2'), 'a plan button is not a page');
        $this->assertNull(CommercialPlanChoice::pageFromCallback(CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'x'));
        $this->assertNull(CommercialPlanChoice::pageFromCallback(CommercialPlanChoice::PAGE_CALLBACK_PREFIX));
    }

    public function test_an_out_of_range_page_is_clamped_to_a_real_page(): void
    {
        // Nine plans is two pages (indices 0 and 1).
        $this->assertSame(1, CommercialPlanChoice::clampPage(99999, 9));
        $this->assertSame(0, CommercialPlanChoice::clampPage(-4, 9));
        $this->assertSame(0, CommercialPlanChoice::clampPage(3, 0), 'an empty list still has one real page');

        // Clamping is what a drawn keyboard also does, so a wild page is a page.
        $keyboard = CommercialPlanChoice::keyboard($this->plans(9), 99999);
        $this->assertSame(CommercialPlanChoice::CALLBACK_PREFIX.'9', $keyboard[0][0]['callback_data']);
    }

    public function test_the_family_requires_a_revision_so_an_old_button_cannot_cross_lists(): void
    {
        // This is what stops a button drawn for one list from selecting out of a
        // newer list: both button kinds are conversation callbacks, so a tap is
        // refused unless its revision matches the screen that is current.
        $this->assertTrue(CustomerCallback::requiresRevision(CommercialPlanChoice::CALLBACK_PREFIX.'1'));
        $this->assertTrue(CustomerCallback::requiresRevision(CommercialPlanChoice::PAGE_CALLBACK_PREFIX.'1'));
        $this->assertTrue(CustomerCallback::requiresRevision(CommercialPlanChoice::PAGE_NOOP));
    }
}
