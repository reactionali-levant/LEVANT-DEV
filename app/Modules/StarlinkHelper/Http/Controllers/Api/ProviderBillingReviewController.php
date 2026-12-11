<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAttention;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingCycleCorrectionService;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingLedger;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Modules\Accounts\ValueObjects\BillingCycleReasonText;
use App\Platform\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * The rows a supplier still has to act on, and the path to resolving one.
 *
 * ## Why the supplier and not only the website
 *
 * The cycle that resolves a review item can only be read from a logged-in
 * Starlink session, and this server has none. So the surface that can FIX an
 * unresolved cycle is the one sitting inside the provider's page. LEVANT still
 * decides: the extension forwards evidence, the server re-runs the resolver and
 * computes the values, and nothing is written without an explicit apply.
 *
 * ## Scope is the supplier's existing one, reused verbatim
 *
 * No new authorization is written here. `viewScopeFor()` already answers "which
 * rows may this person see" for the ledger, the export and the daily breakdown,
 * and `entryInScopeFor()` already collapses unknown, not-yours and
 * already-deleted into one null so an id cannot probe another supplier's
 * payments. A second implementation would be a second thing to get wrong.
 *
 * ## Three routes, and only one of them writes
 *
 * `review` lists. `cycleProposal` computes and returns a difference, touching
 * nothing. `cycleCorrection` is the only write, and it re-runs the resolver
 * server-side rather than trusting anything the client computed.
 */
final class ProviderBillingReviewController extends Controller
{
    public function __construct(
        private readonly ProviderBillingAuthorizer $authorizer,
        private readonly ProviderBillingLedger $ledger,
        private readonly ProviderBillingCycleCorrectionService $corrections,
        private readonly ProviderBillingAttention $attention,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Every row in the caller's own workspace whose cycle the supplier can
     * recheck here.
     *
     * Deliberately the whole authorized workspace rather than only rows this
     * user recorded: a review item nobody can see is a review item nobody does,
     * and the supplier's scope is already the boundary an administrator set.
     *
     * ## Only what this queue can act on
     *
     * The queue used to carry every review reason, and this panel's one action
     * — the cycle recheck — answers only one of them. A row here for an ACC
     * with no LEVANT account, or a mailbox that disagrees, sat under a disabled
     * button, worded like a task the supplier could not do: only LEVANT can
     * create the account or move it. Those rows now stay on the website's
     * workspace, where «مشاكل تحتاج متابعة» shows them to the people who can.
     * A queued row that ALSO carries one of them still says so, as LEVANT's
     * follow-up rather than the supplier's.
     *
     * ## Paginated, because "every row" has to mean it
     *
     * This first shipped as a bare `limit(200)` with no metadata and no way to
     * ask for more — so a workspace with more than two hundred review items
     * silently hid the rest while the comment above claimed otherwise. That
     * dataset can realistically exceed 200, so it was a real gap rather than a
     * theoretical one, and a truncation nobody can see is worse than a refusal.
     *
     * The ledger's own pagination shape is reused verbatim — `current_page`,
     * `last_page`, `total` — rather than a cursor or an infinite scroll: the
     * page the supplier reads and the page finance reads should page the same
     * way.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $scope = $this->authorizer->viewScopeFor($user);
        if ($scope === null || $scope->isEmpty()) {
            return $this->denied($user, 'review.list');
        }

        $page = ProviderBillingAttention::narrowToSupplierActionable(
            $this->ledger->scopeQuery($scope)->current(),
        )
            ->orderByDesc('recorded_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        $entries = $page->items();
        $reasons = $this->attention->forMany($entries);

        return response()->json([
            'entries' => array_map(
                fn ($entry): array => $this->reviewRow($entry, $reasons[(int) $entry->id] ?? null),
                $entries,
            ),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Rows per page, from the same short allow-list the ledger uses.
     *
     * Bounded rather than clamped: a caller asking for 5000 gets the default
     * rather than five thousand rows, so `per_page` is not a one-parameter way
     * to make the server assemble the whole queue.
     */
    private function perPage(Request $request): int
    {
        $requested = $request->input('per_page');

        return in_array($requested, ['20', '50', '100', 20, 50, 100], true)
            ? (int) $requested
            : (int) config('accounts.provider_billing.page_size', 50);
    }

    /**
     * What fresh provider evidence WOULD do to one row. Writes nothing.
     *
     * A POST because it carries an evidence body, not because it changes
     * anything — the service it calls has no path to the database.
     */
    public function cycleProposal(Request $request, string $entry): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $row = $this->authorizer->entryInScopeFor($user, $entry, $this->ledger);
        if ($row === null) {
            return $this->json('provider_billing_entry_not_found', 404);
        }

        return response()->json([
            'proposal' => $this->corrections->propose(
                $row,
                $request->input('provider_current_cycle'),
            ),
        ]);
    }

    /**
     * Apply the cycle the evidence proves, to ONE entry, explicitly.
     *
     * There is no bulk form and none is wanted. One ACC can carry several
     * historical rows, and today's cycle is evidence about today — it cannot
     * reconstruct what was true when a row from three months ago was recorded.
     * Applying it across them would be the broad historical write this project
     * has already been burned by.
     */
    public function cycleCorrection(Request $request, string $entry): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $row = $this->authorizer->entryInScopeFor($user, $entry, $this->ledger);
        if ($row === null) {
            return $this->json('provider_billing_entry_not_found', 404);
        }

        /*
         * The supplier's correction authority, checked on the PERSON at the
         * time of the write rather than assumed from the paired device.
         */
        if (! $this->authorizer->mayCorrect($user)) {
            return $this->denied($user, 'entry.cycle_corrected');
        }

        $expected = $request->input('expected');

        try {
            $corrected = $this->corrections->apply(
                $user,
                $row,
                $request->input('provider_current_cycle'),
                is_array($expected) ? $expected : [],
            );
        } catch (InvalidArgumentException $e) {
            /*
             * A malformed REQUEST and a genuine CONFLICT answer differently, and
             * the distinction is the client's next move: fix the payload, or
             * re-read the row and offer the operator a fresh proposal. An
             * incomplete snapshot is the former; a complete but outdated one is
             * the latter.
             */
            return $this->json($e->getMessage(), match ($e->getMessage()) {
                ProviderBillingCycleCorrectionService::ERR_UNRESOLVED,
                ProviderBillingCycleCorrectionService::ERR_INCOMPLETE_EXPECTED => 422,
                default => 409,
            });
        }

        return response()->json(['entry' => $this->reviewRow($corrected, null)]);
    }

    /**
     * One review row, in the supplier's vocabulary.
     *
     * Deliberately NOT the full ledger payload. That carries رمز الأمين, the
     * resolved business number, invoice evidence and the account's own mailbox
     * — none of which a supplier needs to fix a cycle, and the first of which
     * `deniedToBilling()` refuses outright. A narrower shape here is one fewer
     * place for a sensitive field to arrive by accident.
     *
     * @param  ProviderBillingEntry  $entry
     * @param  list<string>|null  $reasons  the current reasons, when a page already resolved them
     * @return array<string,mixed>
     */
    private function reviewRow($entry, ?array $reasons): array
    {
        $reasons ??= $this->attention->forMany([$entry])[(int) $entry->id] ?? [];

        return [
            'entry_id' => $entry->public_id,
            'acc' => $entry->acc_snapshot,
            'amount_usd' => $entry->amount_usd,
            'billing_account' => $entry->billing_account,
            'operation_type' => $entry->operation_type,
            'recorded_at' => $entry->recorded_at?->toIso8601String(),
            'billing_period_month' => $entry->billing_period_month,
            'billing_due_date' => $entry->billing_due_date?->toDateString(),
            'billing_period_state' => $entry->billing_period_state,
            'billing_period_source' => $entry->billing_period_source,
            // The CURRENT reasons, from the same authority as the website's
            // workspace — never the capture-time `match_state`.
            'review_reasons' => $reasons,
            /*
             * One sentence per reason, in the same order as the codes beside
             * them. A row can be here for more than one thing, and showing the
             * first while hiding the rest is how the second job gets forgotten.
             * Worded for the supplier: the reasons only LEVANT can resolve say
             * so, so none reads as a task the supplier has to do.
             */
            'review_reason_texts' => ProviderBillingAttention::texts($entry, $reasons, ProviderBillingAttention::AUDIENCE_SUPPLIER),
            // Kept: the CYCLE sentence on its own, which the cycle panel reads.
            // Never a provider string, and never a bare reason code.
            'billing_period_reason_text' => $entry->billing_period_state === BillingCycle::UNRESOLVED
                ? BillingCycleReasonText::arabic($entry->billing_period_reason)
                : null,
        ];
    }

    private function denied(User $user, string $what): JsonResponse
    {
        $this->audit->denied('accounts', 'provider_billing.'.$what, $user, []);

        return $this->json('forbidden', 403);
    }

    private function json(string $code, int $status): JsonResponse
    {
        return response()->json([
            'code' => $code,
            'message' => __('platform.'.($status === 403 ? 'forbidden' : 'validation_error')),
        ], $status);
    }
}
