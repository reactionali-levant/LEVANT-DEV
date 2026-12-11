<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingCorrectionService;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingDailyBreakdown;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingDaySettlementService;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingDeletionService;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingExportService;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingFullCorrectionService;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingLedger;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingViewScope;
use App\Modules\Accounts\Services\ProviderBilling\ProviderInvoiceEvidenceService;
use App\Modules\Accounts\ValueObjects\MoneyCents;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Modules\Accounts\ValueObjects\SelectedPaymentDays;
use App\Modules\Accounts\ValueObjects\UsdAmount;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Support\ErrorMessage;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The monthly reconciliation workspace.
 *
 * Gated on `provider-billing.view`, which is EXPLICIT_ONLY — no role confers it,
 * `admin` included. This page shows what the company pays its supplier across
 * every classification at once, unscoped by branch, which is why it is a
 * decision about a named person rather than a consequence of holding a role.
 *
 * `AccountScopeResolver` is deliberately NOT applied here, and that is worth
 * stating because its absence usually is a bug. A billing mailbox spans about
 * seventy-five accounts belonging to many different classifications; a
 * branch-scoped view of a supplier invoice would show a fraction of a payment
 * and total to a number that matches nothing. The permission is the boundary
 * instead, and it is granted to the few people whose job is the whole estate's
 * cost.
 */
final class ProviderBillingLedgerController extends Controller
{
    public function __construct(
        private readonly ProviderBillingAuthorizer $authorizer,
        private readonly ProviderBillingLedger $ledger,
        private readonly ProviderBillingExportService $exports,
        private readonly ProviderBillingDailyBreakdown $breakdown,
        private readonly ProviderInvoiceEvidenceService $evidence,
        private readonly ProviderBillingDaySettlementService $settlements,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $this->authorizer->viewScopeFor($user);
        if ($scope === null) {
            return $this->deny();
        }

        try {
            $query = $this->ledger->query([
                ...$this->filters($request, $scope),
                /*
                 * TABLE-ONLY, and structurally so: these two are read HERE
                 * and never inside `filters()`, so `summary()`, `daily()` and
                 * `export()` cannot see them at all rather than each being
                 * trusted to ignore them.
                 *
                 * They are the queue drilldowns behind the KPI cards. If a card
                 * click also recomputed the strip, «إجمالي المبلغ» would stop
                 * being the month's total the moment somebody clicked it — the
                 * «$230 card opens a $690 day» mismatch, rebuilt.
                 */
                'needs_review' => $this->needsReviewOnly($request),
                'settlement_status' => $request->query('settlement_status'),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 422);
        }

        $page = $query->with('recordedBy')
            ->paginate($this->perPage($request));

        return response()->json([
            'data' => $this->ledger->presentMany($page->items(), $this->showsAmeen($user)),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Rows per page, from a short allow-list.
     *
     * Bounded rather than clamped: a caller asking for 5000 gets the default,
     * not five thousand rows. An unbounded `per_page` on a financial table is a
     * one-parameter way to make the server assemble the whole ledger, and the
     * page-size control in the SPA offers exactly these three.
     */
    private function perPage(Request $request): int
    {
        $default = (int) config('accounts.provider_billing.page_size', 50);
        $requested = $request->query('per_page');

        return in_array($requested, ['20', '50', '100'], true)
            ? (int) $requested
            : $default;
    }

    public function summary(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $this->authorizer->viewScopeFor($user);
        if ($scope === null) {
            return $this->deny();
        }

        try {
            /*
             * The four KPIs and the day strip describe the whole month under
             * the ordinary filters, whatever the table is narrowed to — see
             * `needsReviewOnly()`. `needs_review_count` inside them is what
             * says how much of that month needs attention.
             */
            $filters = $this->filters($request, $scope);
            /*
             * A page opening with no month gets the CURRENT business month —
             * the server's calendar (Europe/Istanbul), which `billing_month`
             * is filed in, never the browser's clock. The answer names the
             * month it used, and the page adopts it.
             */
            if (! is_string($filters['month']) || $filters['month'] === '') {
                $filters['month'] = ProviderBillingBusinessTime::currentMonth();
            }

            $totals = $this->ledger->summary($filters);

            /*
             * The month's days, so the workspace can offer them without asking
             * for thirty-one empty breakdowns to find the three that have money.
             * Computed over the SAME filtered query as the totals above, so a
             * mailbox filter narrows both and the day list can never describe
             * rows the summary excluded.
             */
            $days = $this->breakdown->daysInMonth(
                $this->ledger->query($filters),
                (string) $filters['month'],
            );

            /*
             * Which of those days LEVANT has already paid the supplier for.
             *
             * Attached to the day list rather than fetched per card, so a month
             * is scannable in one request — and keyed by the SAME `paid_on`
             * date the cards are grouped by, never by a provider date.
             */
            $paid = $this->settlements->paidDaysInMonth((string) $filters['month']);
            $days = array_map(
                static fn (array $day): array => $day + ['is_paid' => isset($paid[$day['date']])],
                $days,
            );

            return response()->json($totals + [
                'days' => $days,
                'month' => (string) $filters['month'],
                'timezone' => ProviderBillingBusinessTime::zone(),
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 422);
        }
    }

    public function export(Request $request): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $this->authorizer->viewScopeFor($user);
        if ($scope === null) {
            return $this->deny();
        }

        try {
            $file = $this->exports->export($user, $this->exportFilters($request, $scope));
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 422);
        }

        return response()->streamDownload(function () use ($file): void {
            $handle = fopen($file['path'], 'rb');
            fpassthru($handle);
            fclose($handle);
            // The temp file is the whole payload; leaving it behind would fill
            // the disk one export at a time.
            @unlink($file['path']);
        }, $file['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * One billing date: the amount breakdown, the mailbox breakdown, the images.
     *
     * The finance half of حسبة اليوم. Same arithmetic the supplier sees, over a
     * wider scope — every mailbox rather than the caller's own — because this
     * reader reconciles the whole estate's cost and the supplier reconciles
     * their sitting.
     *
     * The filters carry through, so a mailbox filter narrows the day exactly as
     * it narrows the ledger; `month` is derived from the date rather than asked
     * for twice, since two fields that must agree are a bug waiting for a
     * mismatch.
     */
    public function daily(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $this->authorizer->viewScopeFor($user);
        if ($scope === null) {
            return $this->deny();
        }

        $raw = $request->query('date');
        $date = $this->calendarDate($raw);
        if ($date === null) {
            return $this->json('invalid_evidence_date', 422);
        }

        $filters = $this->dailyFilters($request, $scope, $date);

        try {
            // Named for what it is. It used to be `$scope` as well, shadowing the
            // authorization scope one line above it — the money stayed correctly
            // filtered because `$filters` had already captured it, but the two
            // meanings sharing a name is how the next edit gets it wrong.
            $query = $this->ledger->query($filters);
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 422);
        }

        /*
         * The day's images follow the same boundary as the day's money.
         *
         * Evidence belongs to a billing DATE, and the family that owns a date is
         * its day — so a supplier sees a date's images only when one of their
         * assigned mailboxes bills on it. Without this the totals beside them
         * would be correctly scoped while the images were not.
         */
        $showsEvidence = $scope->coversBillingDay(
            $this->authorizer->billingDayForDate($date),
        );

        $breakdown = $this->breakdown->forDate($query, $date);

        /*
         * The settlement, but only for a day this caller can actually see.
         *
         * The state is day-level and the day exists for everybody, so answering
         * it unconditionally is the obvious thing — and it would tell a supplier
         * that LEVANT settled a day on which only somebody else billed, which
         * confirms the existence of billing they have no access to. A day with
         * no rows in scope discloses nothing.
         */
        $settlement = $breakdown['entry_count'] > 0
            ? $this->settlements->present($this->settlements->forDay($date))
            : ['is_paid' => null, 'paid_at' => null, 'paid_by' => null];

        return response()->json($breakdown + [
            'settlement' => $settlement,
            'evidence' => [
                'count' => $showsEvidence ? $this->evidence->countForDate($date) : 0,
                'items' => $showsEvidence ? $this->evidence->listForDate($date) : [],
            ],
        ]);
    }

    /**
     * Declare that LEVANT has paid the supplier for this day.
     *
     * Admin-level on the SERVER, not by hiding a button: Finance and the
     * supplier both read this state and both get 403 here, and Finance in
     * particular already holds correction and deletion on the same page.
     *
     * The client names only the DAY. The total and the count it showed in its
     * confirmation dialog are not sent and would not be read — settlement
     * evidence is the authoritative breakdown this server computes, and a
     * browser-supplied figure has no standing in it.
     */
    public function settleDay(Request $request, string $date): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $day = $this->calendarDate($date);
        if ($day === null) {
            return $this->json('invalid_evidence_date', 422);
        }

        if (! $this->authorizer->maySettleDays($user)) {
            // Audited as a refusal: an attempt to declare a payment is the
            // interesting event, and a 403 alone leaves no trace of it.
            $this->audit->denied('accounts', 'provider_billing.day_marked_paid', $user, [
                'paid_on' => $day->toDateString(),
            ]);

            return $this->deny();
        }

        return response()->json([
            'settlement' => $this->settlements->present($this->settlements->markPaid($user, $day)),
        ]);
    }

    /**
     * Undo an accidental settlement.
     *
     * The row survives with its markers; `audit_events` carries the sequence.
     * Same authority as marking — correcting a financial declaration is the
     * same act in the other direction.
     */
    public function revertDaySettlement(Request $request, string $date): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $day = $this->calendarDate($date);
        if ($day === null) {
            return $this->json('invalid_evidence_date', 422);
        }

        if (! $this->authorizer->maySettleDays($user)) {
            $this->audit->denied('accounts', 'provider_billing.day_payment_reverted', $user, [
                'paid_on' => $day->toDateString(),
            ]);

            return $this->deny();
        }

        return response()->json([
            'settlement' => $this->settlements->present($this->settlements->revert($user, $day)),
        ]);
    }

    /**
     * The filter set BOTH day surfaces are built from.
     *
     * Shared rather than written twice, because the breakdown and the rows
     * behind one of its buckets have to describe the same records. A chip
     * saying «$115 × 20» that opens nineteen rows is worse than no chip, and
     * two copies of this construction is exactly how that happens.
     *
     * The month is the date's month ONLY as a query bound, and it has to be
     * wide enough to hold the answer. A day here is a provider PAYMENT day
     * while a month is the CAPTURE month, and Starlink bills ahead — so an
     * entry can legitimately sit a month either side of the day it was paid on.
     * Setting the month to the date's own month would filter an entry out of
     * its own day, which is precisely the coupling this feature has been bitten
     * by twice.
     *
     * @return array<string,mixed>
     */
    private function dailyFilters(
        Request $request,
        ?ProviderBillingViewScope $scope,
        CarbonImmutable $date,
    ): array {
        $filters = $this->filters($request, $scope);

        $filters['month'] = null;
        $filters['months'] = [
            $date->subMonth()->format('Y-m'),
            $date->format('Y-m'),
            $date->addMonth()->format('Y-m'),
        ];

        return $filters;
    }

    /**
     * The rows behind one amount bucket of one billing mailbox on one day.
     *
     * «bg.10 — 66 جهاز» is an aggregate nobody can act on; the composition is
     * what the supplier reconciles against, and the twenty rows behind
     * «$115 × 20» are what they check when it looks wrong.
     *
     * Paginated and answered by the server, deliberately. Filtering the ledger
     * table in the browser would filter whichever page happened to be loaded —
     * twenty-five of sixty-six rows, presented as the whole account.
     *
     * Same scope, same filters and the same `presentMany()` shape as the ledger
     * itself. The mailbox and the amount are LOCAL to this call: they narrow
     * inside `ProviderBillingViewScope` and inside the page's own filters, and
     * no other route reads them.
     */
    public function dailyEntries(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $this->authorizer->viewScopeFor($user);
        if ($scope === null) {
            return $this->deny();
        }

        $date = $this->calendarDate($request->query('date'));
        if ($date === null) {
            return $this->json('invalid_evidence_date', 422);
        }

        /*
         * PRESENT, even when empty — `''` is the direct-capture bucket.
         *
         * An absent parameter must never read as "every mailbox": a chip on one
         * account would then silently open the whole day, which is the one
         * thing a per-account drill-down must not do.
         */
        if (! $request->has('billing_account')) {
            return $this->json('validation_error', 422);
        }

        $rawMailbox = $request->query('billing_account');
        if (is_array($rawMailbox)) {
            return $this->json('validation_error', 422);
        }

        /*
         * `null` here is the EMPTY string, not an absent parameter.
         *
         * `ConvertEmptyStringsToNull` runs globally and replaces the query bag,
         * so `?billing_account=` reaches this as null and is indistinguishable
         * from a parameter nobody sent. `has()` above is what separates them —
         * the key survives the rewrite even though its value does not — and the
         * two cases must stay separated, because absent has to be refused while
         * empty is the direct-capture bucket.
         */
        $mailbox = (string) ($rawMailbox ?? '');

        $amount = self::bucketAmount($request->query('amount_usd'));
        if ($amount === null) {
            return $this->json('invalid_amount_usd', 422);
        }

        try {
            $filters = $this->dailyFilters($request, $scope, $date);
            // The same day predicate the breakdown uses, through the same
            // filter key the export narrows with — `whereDate` on `paid_on`.
            $filters['paid_on_dates'] = [$date->toDateString()];
            $filters['bucket_billing_account'] = $mailbox;
            $filters['bucket_amount_usd'] = $amount;

            $query = $this->ledger->query($filters);
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 422);
        }

        $page = $query->with('recordedBy')->paginate($this->perPage($request));

        return response()->json([
            'data' => $this->ledger->presentMany($page->items(), $this->showsAmeen($user)),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                /*
                 * What was actually opened, as the server resolved it.
                 *
                 * The client sent a spelling; this is the canonical one, and it
                 * is the same form the breakdown prints on the chip. Echoing it
                 * lets the page confirm the panel it is showing belongs to the
                 * chip the operator pressed rather than to a stale click.
                 */
                'bucket' => [
                    'billing_account' => $mailbox === '' ? null : $mailbox,
                    'amount_usd' => $amount,
                ],
            ],
        ]);
    }

    /**
     * A positive money value, canonicalised to the spelling the chip displays.
     *
     * Deliberately NOT `UsdAmount`: that is the WRITE contract and accepts
     * integer syntax only, while this reads back a value the breakdown emitted
     * as `115.00`. Refusing it here would make every chip unopenable.
     *
     * Tolerant about the spelling and strict about the shape — `115`, `115.0`
     * and `115.00` are one amount and all canonicalise to `115.00`, while
     * `1e5`, `-5`, `115.005` and `0` are refused rather than coerced into
     * selecting some other set of money.
     *
     * The canonicalisation is belt-and-braces and worth keeping: both engines
     * compare DECIMAL numerically today, so `115` would select the same rows
     * untouched — but a driver assumption exactly like that is what made
     * `whereIn` on the DATE column silently empty in one of them. Normalising
     * to the stored spelling means the comparison is string-identical too, and
     * the resolved value is echoed back in `meta.bucket` so it is observable
     * rather than a transformation nothing can see.
     */
    private static function bucketAmount(mixed $raw): ?string
    {
        if (! is_string($raw) || preg_match('/^\d{1,9}(\.\d{1,2})?$/', $raw) !== 1) {
            return null;
        }

        $cents = MoneyCents::fromDecimalString($raw);

        return $cents > 0 ? MoneyCents::toDecimalString($cents) : null;
    }

    /** A calendar date, or null. Never a partial parse and never `now()`. */
    private function calendarDate(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $raw);
        } catch (Throwable) {
            return null;
        }

        // Round-tripped: `createFromFormat` turns `2026-02-31` into March 3rd.
        return ($date instanceof CarbonImmutable && $date->format('Y-m-d') === $raw)
            ? $date->startOfDay()
            : null;
    }

    /**
     * Correct a committed entry.
     *
     * Gated on `provider-billing.correct` — a separate key from `.view`, because
     * reading the ledger and rewriting it are different acts.
     *
     * This used to add that "the supplier holds neither". That has been false
     * since the 2026-09-09 migration made `.correct` a `billing` role default,
     * which is exactly why the lookup below is scoped rather than by bare id.
     * Restating an AMOUNT is a supplier act; restating which payment a row IS
     * belongs to `correctFully()` below, behind `provider-billing.correct-full`
     * and an unrestricted view scope.
     */
    public function correct(
        Request $request,
        string $entry,
        ProviderBillingCorrectionService $corrections,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayCorrect($user)) {
            return $this->deny();
        }

        $data = $request->validate([
            'amount_usd' => ['required'],
            'reason' => ['required', 'string', 'min:1', 'max:500'],
        ]);

        // The same whole-dollar contract the supplier writes under. A correction
        // that could introduce cents would leave the ledger holding two shapes
        // of money depending on who last touched a row.
        $amount = UsdAmount::tryParse($data['amount_usd']);
        if ($amount === null || trim($data['reason']) === '') {
            return $this->json('validation_error', 422);
        }

        /*
         * Resolved INSIDE the caller's own view scope, not by bare `public_id`.
         *
         * This lookup used to be unscoped, which was survivable only while
         * `provider-billing.correct` was EXPLICIT_ONLY. It is now a role default
         * for `billing`, so an unscoped lookup would let any supplier restate
         * any other supplier's payment by pasting an id.
         *
         * A missing id, one outside the scope, and one already deleted all
         * answer 404 — the same answer on purpose, because a caller that can
         * tell them apart can enumerate other suppliers' payments.
         */
        $original = $this->authorizer->entryInScopeFor($user, $entry, $this->ledger);
        if ($original === null) {
            return $this->json('provider_billing_entry_not_found', 404);
        }

        try {
            $corrected = $corrections->correct(
                $user, $original, $amount->forStorage(), trim($data['reason']),
            );
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 409);
        }

        // 200, not 201: nothing was created. The id the client already holds is
        // still the id of this payment.
        return response()->json([
            'outcome' => 'corrected',
            'entry_id' => $corrected->public_id,
            'amount_usd' => $corrected->amount_usd,
        ]);
    }

    /**
     * تصحيح كامل — correct a row's BUSINESS fields by hand.
     *
     * ## A different authority from the amount correction above
     *
     * `provider-billing.correct-full` AND an unrestricted view scope AND fresh
     * 2FA. Restating an amount is a supplier act; restating which payment a row
     * IS is not.
     *
     * It used to authorise on `.correct` plus the scope, on the reasoning that
     * a supplier cannot hold an unrestricted scope and so the pair meant
     * Finance-or-Admin. That was a reasonable shorthand and was still wrong: it
     * made "may see every mailbox" silently confer "may rewrite which payment
     * this row is", which are different authorities. The key is now its own and
     * EXPLICIT_ONLY, so no role confers it. The scope check stays — a permission
     * is not a scope bypass.
     *
     * ## What a client may say
     *
     * Only the named business fields, and only ones it actually wants changed.
     * `billing_month` and `billing_period_month` are absent from the accepted
     * set on purpose: they are DERIVED from `paid_on` and the cycle start, so a
     * form cannot post a month that disagrees with the day it belongs to.
     */
    public function correctFully(
        Request $request,
        string $entry,
        ProviderBillingFullCorrectionService $corrections,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayCorrectFully($user)) {
            return $this->deny();
        }

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:1', 'max:500'],
            'changes' => ['required', 'array', 'min:1'],
            'changes.acc' => ['sometimes', 'string', 'max:64'],
            // Nullable: a row can legitimately have no mailbox — a direct
            // capture against a standalone account has none and must not be
            // given a fabricated one.
            'changes.billing_account' => ['sometimes', 'nullable', 'string', 'max:32'],
            'changes.operation_type' => ['sometimes', 'nullable', 'string', 'max:32'],
            'changes.amount_usd' => ['sometimes', 'string', 'max:16'],
            'changes.supplier_note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'changes.recorded_at' => ['sometimes', 'string', 'max:40'],
            'changes.paid_on' => ['sometimes', 'string', 'max:32'],
            'changes.due_date' => ['sometimes', 'string', 'max:32'],
            'changes.billing_cycle_start' => ['sometimes', 'string', 'max:32'],
        ]);

        /*
         * Validation drops every sub-key that is not in the rule set above, so
         * a payload of nothing but unknown fields arrives here with `changes`
         * absent entirely — which is the correct outcome and must not be a
         * fatal. It falls through to the refusal below.
         */
        $changes = array_intersect_key(
            is_array($data['changes'] ?? null) ? $data['changes'] : [],
            array_flip(ProviderBillingFullCorrectionService::CORRECTABLE),
        );

        if ($changes === [] || trim($data['reason']) === '') {
            return $this->json('validation_error', 422);
        }

        /*
         * An operation type has a closed vocabulary, and a free string here
         * would put a word nothing recognises into a column the export renders
         * and the account-number resolver branches on.
         */
        if (array_key_exists('operation_type', $changes)
            && $changes['operation_type'] !== null
            && ! in_array($changes['operation_type'], ProviderBillingEntry::OPERATIONS, true)) {
            return $this->json('validation_error', 422);
        }

        if (array_key_exists('amount_usd', $changes)
            && UsdAmount::tryParse($changes['amount_usd']) === null) {
            return $this->json('invalid_amount_usd', 422);
        }

        // The same scoped lookup as every other entry-addressed route, so
        // unknown, not-yours and already-removed keep sharing one answer.
        $original = $this->authorizer->entryInScopeFor($user, $entry, $this->ledger);
        if ($original === null) {
            return $this->json('provider_billing_entry_not_found', 404);
        }

        try {
            $corrected = $corrections->correct($user, $original, $changes, trim($data['reason']));
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), match ($e->getMessage()) {
                ProviderBillingFullCorrectionService::ERR_NO_CHANGES => 422,
                default => 409,
            });
        }

        return response()->json([
            'outcome' => 'corrected',
            'entry' => $this->ledger->present($corrected, null, null, null),
        ]);
    }

    /**
     * Remove one entry from the active ledger.
     *
     * `DELETE`, because that is what it means to every client — the row leaves
     * the table, the totals, the daily view and the export. What actually
     * happens is a logical removal: the row stays, marked with who removed it,
     * when and why, because a financial record that vanished would take its own
     * audit trail with it.
     *
     * Same scoped lookup as correction, and the same deliberate 404 for
     * "unknown", "not yours" and "already removed".
     */
    public function destroy(
        Request $request,
        string $entry,
        ProviderBillingDeletionService $deletions,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayDelete($user)) {
            return $this->deny();
        }

        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $target = $this->authorizer->entryInScopeFor($user, $entry, $this->ledger);
        if ($target === null) {
            return $this->json('provider_billing_entry_not_found', 404);
        }

        try {
            $marked = $deletions->delete($user, $target, trim((string) ($data['reason'] ?? '')));
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 409);
        }

        return response()->json([
            'outcome' => 'deleted',
            'entry_id' => $target->public_id,
            // More than one when a legacy correction chain went with it, which
            // the page can say out loud rather than leaving the operator to
            // wonder why two lines disappeared.
            'rows_removed' => $marked,
        ]);
    }

    /**
     * Only the workspace keys the ledger understands.
     *
     * Taken by name rather than passed through, so a query string cannot reach
     * the query builder with something it was never meant to filter on.
     *
     * @return array<string,mixed>
     */
    private function filters(Request $request, ?ProviderBillingViewScope $scope = null): array
    {
        return [
            'scope' => $scope,
            'month' => $request->query('month'),
            'billing_account' => $request->query('billing_account'),
            'acc' => $request->query('acc'),
            /*
             * WORKSPACE filters: they describe which slice of the month the
             * operator is looking at, so they narrow the KPIs, the day strip
             * and the export exactly as the mailbox filter does. A figure that
             * stopped agreeing with the table beside it is the defect this page
             * already has scar tissue from.
             */
            'operation_type' => $request->query('operation_type'),
            'search' => $request->query('search'),
        ];
    }

    /**
     * The Needs Review queue, as a narrowing filter on the TABLE alone.
     *
     * Deliberately NOT in `filters()`, for the same structural reason
     * `paid_on_dates` is not: keeping it here means `summary()`, `daily()`,
     * `dailyEntries()` and `export()` cannot see the parameter at all, rather
     * than each being trusted to ignore it.
     *
     * It sat in `filters()` once and the consequences were exactly that. The
     * day strip and the four KPIs were computed over review rows only, so a
     * chip could read «$230 · 2» and open — through a `/daily` call that never
     * carried the parameter — to «$690 · 6»; and the manager's XLSX silently
     * became a review-only file because a toggle on the page was on. A figure
     * that stops describing what it names is the defect; an export that does it
     * without saying so is the worse half.
     *
     * Only `1` turns it on, so a stray parameter cannot half-enable it.
     */
    private function needsReviewOnly(Request $request): bool
    {
        return $request->query('needs_review') === '1';
    }

    /**
     * The same workspace keys, plus the payment days this one file is narrowed to.
     *
     * Only the export reads them, deliberately. Picking days on the page is an
     * EXPORT scope and nothing else — the table, the four KPIs and the day
     * strip keep describing the whole month, because a total that moved every
     * time somebody ticked a card would stop being the month's total and
     * nothing on screen would say so.
     *
     * Keeping it off `filters()` is what makes that structural rather than a
     * promise about what the SPA sends: `index()`, `summary()` and `daily()`
     * cannot see the parameter at all.
     *
     * @return array<string,mixed>
     */
    private function exportFilters(Request $request, ?ProviderBillingViewScope $scope): array
    {
        $filters = $this->filters($request, $scope);

        $filters['paid_on_dates'] = SelectedPaymentDays::fromRequest(
            $request->query('paid_on_dates'),
            is_string($filters['month'] ?? null) ? $filters['month'] : '',
        )->dates;

        return $filters;
    }

    /**
     * Whether this reader may see رمز الأمين.
     *
     * `ameen_code` is a SENSITIVE field on the account table and
     * `starlink-accounts.sensitive-fields.view` was deliberately revoked from
     * the `billing` role — the supplier's — because it exposes the estate's
     * financial columns. The manager's column exists for everybody; only its
     * contents are gated, so the page has one shape whoever opens it.
     */
    private function showsAmeen(User $user): bool
    {
        return app(PlatformPermissionService::class)
            ->allows($user, PlatformPermissionService::ACCOUNTS_SENSITIVE_VIEW);
    }

    private function deny(): JsonResponse
    {
        return $this->json('permission_denied', 403);
    }

    private function json(string $code, int $status): JsonResponse
    {
        return response()->json([
            'code' => $code,
            'message' => ErrorMessage::forStatus($status),
        ], $status);
    }
}
