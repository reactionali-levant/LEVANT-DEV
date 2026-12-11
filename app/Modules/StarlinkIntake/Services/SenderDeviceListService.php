<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\NaturalAccountNumberOrder;
use Illuminate\Database\Eloquent\Builder;

/**
 * One page of the devices a requester is allowed to see.
 *
 * ## The scope is the canonical one, and nothing else
 *
 * `AccountScopeResolver` is the single authority for which rows anybody sees —
 * the same object the web list, the export and the lookup bot resolve through.
 * This asks it and adds no filter of its own.
 *
 * That matters more here than it reads. The obvious implementation of "show a
 * sender their branch" is `where entity_id = <the sender's entity>`, and it is
 * wrong twice over: a sender may hold grants on SEVERAL entities, and a grant
 * may be at classification level, in which case there is no single entity to
 * compare against. Asking the resolver gives the union for free and keeps the
 * activation-ready pool hidden, because that exclusion lives inside it.
 *
 * No entity id ever arrives from Telegram. The chat identifies a PERSON; the
 * person's grants identify the rows.
 *
 * ## Re-resolved on every call, deliberately
 *
 * The caller hands over a `User` it has just resolved from the chat, and this
 * re-runs the scope query. Page two is therefore a fresh authorisation, not a
 * continuation of page one — a grant revoked between the two takes effect
 * immediately, and a stale callback from somebody who has since been
 * offboarded returns nothing.
 *
 * The alternative — remembering page one's account ids and paging through them
 * — would have been cheaper and would have turned a revoked scope into a list
 * that kept working.
 */
final readonly class SenderDeviceListService
{
    /**
     * Devices per page.
     *
     * Fifteen rows of four fields sits well inside Telegram's 4,096-character
     * message limit with the heading and the buttons, and fits a phone screen
     * without scrolling past the pager. `DeviceListPageFitsTelegramTest` pins
     * the limit against a worst case rather than trusting the arithmetic.
     */
    public const PAGE_SIZE = 15;

    public function __construct(private AccountScopeResolver $scope) {}

    /**
     * @param  int  $page  zero-based; out-of-range values clamp to a real page
     */
    public function page(User $user, int $page = 0): SenderDeviceListPage
    {
        $total = $this->scoped($user)->count();

        $pageCount = max(1, (int) ceil($total / self::PAGE_SIZE));
        // Clamped rather than refused. A stale button from a list that has
        // since shrunk is an ordinary thing to tap, and the honest answer is
        // the last page that exists.
        $page = max(0, min($page, $pageCount - 1));

        /** @var list<StarlinkAccount> $accounts */
        $accounts = NaturalAccountNumberOrder::apply($this->scoped($user))
            ->offset($page * self::PAGE_SIZE)
            ->limit(self::PAGE_SIZE)
            ->get()
            ->all();

        return new SenderDeviceListPage(
            accounts: $accounts,
            page: $page,
            pageCount: $pageCount,
            total: $total,
            offset: $page * self::PAGE_SIZE,
        );
    }

    /**
     * The scoped query, built fresh each time it is needed.
     *
     * Two calls per page — one to count, one to fetch — and both go through
     * the resolver. Building it once and reusing the builder would be one
     * query fewer and would let a mutation that skipped the resolver on the
     * second call go unnoticed.
     *
     * `entityRecord.classification` is eager-loaded because the heading may
     * name the branch when the Classification opted in
     * (`EntityTelegramNamePolicy`), and a lazy read per row is the N+1 this
     * command would otherwise introduce into the one surface that is a list.
     * Only the columns the policy needs — the classification NAME is never
     * loaded, because it never reaches Telegram under any setting.
     *
     * @return Builder<StarlinkAccount>
     */
    private function scoped(User $user): Builder
    {
        return $this->scope->apply(
            StarlinkAccount::query()->with([
                'entityRecord:id,name,classification_id',
                'entityRecord.classification:id,telegram_show_entity_names',
            ]),
            $user,
        );
    }
}
