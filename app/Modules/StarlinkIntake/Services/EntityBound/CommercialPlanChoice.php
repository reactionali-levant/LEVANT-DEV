<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

/**
 * The buttons for «اختر الباقة» — one per published plan, name only, paged.
 *
 * ## Why buttons, and why the name alone
 *
 * The plan question used to be a numbered text list with the price on every
 * line. The owner's rule (2026-11-08) is a button per plan showing only the
 * plan name — the price is still computed and frozen at filing, just never
 * shown in the chooser. A button carries the plan's 1-based POSITION in the
 * options the wizard stored for this screen, not a plan id: the sender can only
 * pick from what was offered, and the filing re-prices and re-checks eligibility
 * from the stored ids regardless of what was tapped. The position is also the
 * number a typed reply uses, so a tap and a typed choice reach one handler.
 *
 * ## Why a position stays bound to the list the sender saw
 *
 * A tapped button is only acted on when its revision matches the conversation's
 * current one (`CustomerCallback` + `IntakeBotService::staleCallbackReason()`).
 * The options list is stored on the screen that drew the buttons and is only
 * ever replaced by a screen that bumps the revision, so a button whose revision
 * is current resolves its position against exactly the list it was drawn from.
 * An old button from a different list carries an old revision and is refused
 * before it reaches a handler — it can never pick a plan out of a newer list.
 *
 * Modelled on `EntityChoice` + `RoutesRequestDestination::pagerRow()`; a
 * separate callback family so the two choosers' buttons are never confused.
 */
final class CommercialPlanChoice
{
    /** A plan button: this prefix + the plan's 1-based position in the stored options. */
    public const CALLBACK_PREFIX = 'cp:plan:';

    /** The pager arrows: this prefix + the destination page index. */
    public const PAGE_CALLBACK_PREFIX = 'cp:page:';

    /** The inert page counter between the arrows. */
    public const PAGE_NOOP = 'cp:page:noop';

    /** Plans per page, matching the Entity chooser. */
    public const PAGE_SIZE = 8;

    /**
     * The keyboard for one page: a button per plan on the page (name only),
     * then the prev/next row when there is more than one page.
     *
     * @param  list<array<string,mixed>>  $options  the stored options, in order
     * @return list<list<array<string,string>>>
     */
    public static function keyboard(array $options, int $page): array
    {
        $options = array_values($options);
        $pages = self::pageCount($options);
        $page = self::clampPage($page, count($options));

        $rows = [];
        foreach (array_slice($options, $page * self::PAGE_SIZE, self::PAGE_SIZE, true) as $index => $option) {
            $rows[] = [[
                'text' => is_string($option['name_ar'] ?? null) ? $option['name_ar'] : '',
                // The 1-based position, the same number a typed reply carries,
                // so a tap and a typed choice reach the same handler. Written
                // class-qualified rather than self:: so the source scan in
                // CustomerCallbackRoutingTest resolves the prefix it must route.
                'callback_data' => CommercialPlanChoice::CALLBACK_PREFIX.($index + 1),
            ]];
        }

        if ($pages > 1) {
            $rows[] = self::pagerRow($page, $pages);
        }

        return $rows;
    }

    /**
     * A page index from a pager callback, or null when it is not one.
     *
     * The inert counter is deliberately not a page: tapping it does nothing, so
     * it must not read as "go to page …".
     */
    public static function pageFromCallback(string $data): ?int
    {
        if ($data === self::PAGE_NOOP || ! str_starts_with($data, self::PAGE_CALLBACK_PREFIX)) {
            return null;
        }
        $tail = substr($data, strlen(self::PAGE_CALLBACK_PREFIX));
        if (preg_match('/^\d{1,4}$/', $tail) !== 1) {
            return null;
        }

        return (int) $tail;
    }

    /**
     * Clamp a page index to a real page.
     *
     * A page number arrives from a callback a sender may have kept on screen
     * while the list shrank; a stale one must land on a real page instead of an
     * empty screen.
     */
    public static function clampPage(int $page, int $total): int
    {
        return max(0, min($page, self::pageCountFor($total) - 1));
    }

    /** @param list<mixed> $options */
    public static function pageCount(array $options): int
    {
        return self::pageCountFor(count($options));
    }

    private static function pageCountFor(int $total): int
    {
        return max(1, (int) ceil($total / self::PAGE_SIZE));
    }

    /**
     * Previous / Next with the position between them.
     *
     * @return list<array<string,string>>
     */
    private static function pagerRow(int $page, int $pages): array
    {
        $row = [];
        if ($page > 0) {
            $row[] = ['text' => '‹ السابق', 'callback_data' => CommercialPlanChoice::PAGE_CALLBACK_PREFIX.($page - 1)];
        }
        // Western digits: a position, not a quantity anybody reads aloud.
        $row[] = ['text' => ($page + 1).'/'.$pages, 'callback_data' => CommercialPlanChoice::PAGE_NOOP];
        if ($page < $pages - 1) {
            $row[] = ['text' => 'التالي ›', 'callback_data' => CommercialPlanChoice::PAGE_CALLBACK_PREFIX.($page + 1)];
        }

        return $row;
    }
}
