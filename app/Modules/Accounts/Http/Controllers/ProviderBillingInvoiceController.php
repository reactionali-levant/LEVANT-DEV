<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingInvoiceBatch;
use App\Modules\Accounts\Models\ProviderBillingInvoiceMonth;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceArtifactBuilder;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerationResult;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoiceGenerator;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePeriodPolicy;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePeriodPolicyConflictException;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulation;
use App\Modules\Accounts\Services\ProviderBilling\Invoicing\InvoicePopulationIncompleteException;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Platform\Support\ErrorMessage;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Generating, inspecting and downloading a classification invoice period.
 *
 * ## Three responses, and the difference between them matters
 *
 * A generation either CREATED a revision or REUSED the one that already says
 * the same thing, and the caller is told which. Rendering "generated" for a
 * reuse would have an operator believe they had produced a second document.
 *
 * ## A first generation is not a pile of late entries
 *
 * With no previous batch the diff legitimately reports every row as new — that
 * is what drives Rev 1. `has_previous_revision` is what stops a page announcing
 * seven hundred «إضافات متأخرة» on an invoice that has never existed before.
 *
 * ## The undated warning is GLOBAL and says so
 *
 * `global_undated_count` is current entries with no `paid_on` across the whole
 * ledger, not this month's. `billing_month` is `Y-m` of `paid_on` by
 * construction, so on an undated row it is legacy filing metadata rather than
 * evidence about the month being invoiced. The name carries the scope because a
 * bare "undated" beside a period invites exactly the wrong reading.
 *
 * ## Contention is not a server error
 *
 * Two people generating the same month is ordinary, and the loser waits on a
 * named lock. A ten-second timeout is a retryable condition and answers 409 with
 * `invoice_month_lock_timeout`, never a 500 — an operator told "something went
 * wrong" retries blindly or files a bug, and neither is what the situation
 * wants.
 */
final class ProviderBillingInvoiceController
{
    public function __construct(
        private readonly ProviderBillingAuthorizer $authorizer,
        private readonly InvoicePeriodPolicy $policy,
        private readonly InvoicePopulation $population,
        private readonly InvoiceGenerator $generator,
    ) {}

    /**
     * Generate one period, or hand back the revision that already says it.
     *
     * The split day is NOT accepted from the client. The month's anchor decides
     * it, and a caller able to name a boundary could invoice days 11-15 twice by
     * disagreeing with the anchor — which is the whole reason the anchor exists.
     */
    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayGenerateInvoices($user)) {
            return $this->deny();
        }

        // The generate ACTION has no inputs: the month and the period are the
        // server's decision, not the caller's. The month is the CURRENT business
        // month, pinned HERE at request start (Europe/Istanbul) so a click at a
        // boundary cannot straddle two months, and the period is always the
        // whole month. A client that still sends `billing_month` or
        // `period_index` (a stale browser tab carrying the ledger's selected
        // month, an old half-month picker, or a direct API caller) is refused BY
        // NAME — never honoured — so the new action can never generate an old
        // month or a new half-month invoice. Historical a/b batches are read and
        // downloaded through `show()` and the download route, not regenerated.
        $request->validate([
            'billing_month' => ['prohibited'],
            'period_index' => ['prohibited'],
        ]);

        try {
            // One instant chooses the month and tells the generator when it was
            // chosen: an issue that waits past midnight for the month lock still
            // prices the month it chose as the month still running.
            $chosenAt = CarbonImmutable::now();
            $period = InvoicePeriod::month(ProviderBillingBusinessTime::currentMonth($chosenAt));

            $result = $this->generator->generate($period, $user, $chosenAt);
        } catch (InvoicePopulationIncompleteException $e) {
            // A non-free row with no resolvable fixed plan, no supplier baseline
            // in force or no agreed sell stops the WHOLE ZIP — the operator gets
            // the accounts to fix, and nothing is billed on a guessed price.
            return response()->json([
                'code' => 'invoice_population_incomplete',
                'message' => 'تعذّر إصدار الفواتير: في حسابات غير مجانية ما إلها سعر مورّد فعّال أو باقة واضحة. صحّح الحسابات المذكورة ثم أعد التصدير.',
                'rejections' => $e->rejections,
            ], 422);
        } catch (InvoicePeriodPolicyConflictException $e) {
            // The month already has invoices under the other period policy
            // (whole-month vs the two halves). Billing it the other way would
            // re-bill the overlap, so it is refused; already-issued invoices
            // stay downloadable unchanged.
            return response()->json([
                'code' => 'invoice_period_policy_conflict',
                'message' => 'هذا الشهر صدرت له فواتير بنظام فترة مختلف (شهر كامل مقابل نصفَي الشهر). الفواتير السابقة تبقى قابلة للتنزيل، ولا يُعاد تصديره بنظام آخر حتى لا تُحتسب المدفوعات مرتين.',
            ], 422);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === InvoicePeriodPolicy::ERR_MONTH_LOCK_TIMEOUT) {
                // Somebody else holds this month. Ordinary, and retryable.
                return $this->json(InvoicePeriodPolicy::ERR_MONTH_LOCK_TIMEOUT, 409);
            }

            throw $e;
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 422);
        }

        return response()->json($this->present($result));
    }

    /** What the latest revision of a period says, without generating one. */
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayGenerateInvoices($user)) {
            return $this->deny();
        }

        $data = $request->validate([
            'billing_month' => ['sometimes', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'period_index' => ['sometimes', 'string', 'in:'.InvoicePeriod::INDEX_A.','.InvoicePeriod::INDEX_B.','.InvoicePeriod::INDEX_MONTH],
        ]);

        $billingMonth = $data['billing_month'] ?? ProviderBillingBusinessTime::currentMonth();
        $index = $data['period_index'] ?? InvoicePeriod::INDEX_MONTH;

        $batch = $this->latest($billingMonth, $index);
        $splitDay = $this->policy->splitDayFor($billingMonth);
        $period = match ($index) {
            InvoicePeriod::INDEX_MONTH => InvoicePeriod::month($billingMonth),
            InvoicePeriod::INDEX_A => InvoicePeriod::a($billingMonth, $splitDay),
            default => InvoicePeriod::b($billingMonth, $splitDay),
        };

        return response()->json([
            'billing_month' => $billingMonth,
            'period_index' => $index,
            'period_start' => $period->start->toDateString(),
            'period_end' => $period->end->toDateString(),
            'split_day' => $splitDay,
            // The id is what the download route needs; null when never generated.
            // It lets the UI download an already-issued (historical a/b) batch
            // without regenerating it.
            'batch_id' => $batch?->id,
            // Null rather than a zeroed shape: "never generated" and "generated
            // and empty" are different answers and the page says different things.
            'revision' => $batch?->revision,
            'generated_at' => $batch?->generated_at?->toDateTimeString(),
            'entry_count' => $batch?->entry_count,
            'unclassified_count' => $batch?->unclassified_count,
            'classification_file_count' => $batch?->classification_file_count,
            'total_customer_due_usd' => $batch === null ? null : (string) $batch->total_customer_due_usd,
            'global_undated_count' => $this->population->globalUndatedCount(),
        ]);
    }

    /**
     * The ZIP for one revision.
     *
     * Streamed from a private disk through this controller. The bytes are named
     * by a `zip_disk_path` THIS SERVER wrote, so no request value ever reaches a
     * filesystem path.
     */
    public function download(Request $request, int $batch): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayGenerateInvoices($user)) {
            return $this->deny();
        }

        $row = ProviderBillingInvoiceBatch::query()->find($batch);
        if ($row === null) {
            return $this->json('invoice_batch_not_found', 404);
        }

        $disk = Storage::disk(InvoiceArtifactBuilder::DISK);
        if (! $disk->exists($row->zip_disk_path)) {
            /*
             * The revision committed, so the archive was written — a missing
             * file here means something removed it afterwards. Said plainly
             * rather than as a 404, which would read as "no such revision".
             */
            return $this->json('invoice_artifact_missing', 410);
        }

        return $disk->download(
            $row->zip_disk_path,
            sprintf('invoices-%s-%s-rev%d.zip', $row->billingMonth(), $row->period_index, $row->revision),
        );
    }

    /**
     * What the split policy currently says, and what changing it would do.
     *
     * Returns the NEXT effective month explicitly, because the single thing an
     * operator gets wrong here is when a change starts applying. Showing only
     * "the split day is 15" invites somebody to change it on the 20th and
     * expect this month's invoice to move.
     */
    public function settings(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayConfigureInvoices($user)) {
            return $this->deny();
        }

        return response()->json($this->settingsPayload());
    }

    /**
     * Change the split day, effective next month.
     *
     * `split_day` is the ONLY accepted key. The month is derived from the
     * server clock exactly as the service derives it — a caller able to name it
     * could schedule an arbitrary future policy, which is a feature nobody asked
     * for and a way to redefine a month somebody is already invoicing.
     */
    public function updateSettings(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayConfigureInvoices($user)) {
            return $this->deny();
        }

        $data = $request->validate([
            'split_day' => ['required', 'integer'],
        ]);

        try {
            $this->policy->changeSplitDay((int) $data['split_day'], $user);
        } catch (InvalidArgumentException $e) {
            /*
             * Both of these are intentional business refusals, not failures.
             * ERR_MONTH_ALREADY_ANCHORED means the month this would govern has
             * already been fixed by a generation and cannot be moved — 409, and
             * the panel explains it rather than showing an error.
             */
            $status = $e->getMessage() === InvoicePeriodPolicy::ERR_MONTH_ALREADY_ANCHORED ? 409 : 422;

            return $this->json($e->getMessage(), $status);
        } catch (RuntimeException $e) {
            if ($e->getMessage() === InvoicePeriodPolicy::ERR_MONTH_LOCK_TIMEOUT) {
                // Somebody is generating that month right now. Retryable.
                return $this->json(InvoicePeriodPolicy::ERR_MONTH_LOCK_TIMEOUT, 409);
            }

            throw $e;
        }

        return response()->json($this->settingsPayload());
    }

    /** @return array<string,mixed> */
    private function settingsPayload(): array
    {
        $currentMonth = InvoicePeriodPolicy::currentMonth();
        $nextMonth = InvoicePeriodPolicy::nextEffectiveMonth();

        return [
            'current_month' => $currentMonth,
            'current_split_day' => $this->policy->splitDayFor($currentMonth),
            'next_effective_month' => $nextMonth,
            'next_split_day' => $this->policy->splitDayFor($nextMonth),
            /*
             * Whether next month can still be changed at all. Once it has been
             * generated its boundary is fixed, and a panel that offered the edit
             * anyway would be promising something the server will refuse.
             */
            'next_month_anchored' => ProviderBillingInvoiceMonth::query()
                ->where('billing_month', $nextMonth)->exists(),
        ];
    }

    /** @return array<string,mixed> */
    private function present(InvoiceGenerationResult $result): array
    {
        $batch = $result->batch;

        return [
            'created' => $result->created,
            // False on a first generation, so a caller cannot render Rev 1's
            // rows as additions since a predecessor that never existed.
            'has_previous_revision' => $result->hasPreviousRevision,
            'batch_id' => (int) $batch->id,
            'billing_month' => $batch->billingMonth(),
            'period_index' => $batch->period_index,
            'period_start' => $batch->period_start->toDateString(),
            'period_end' => $batch->period_end->toDateString(),
            'split_day_used' => (int) $batch->split_day_used,
            'revision' => (int) $batch->revision,
            'entry_count' => (int) $batch->entry_count,
            'unclassified_count' => (int) $batch->unclassified_count,
            'classification_file_count' => (int) $batch->classification_file_count,
            'total_customer_due_usd' => (string) $batch->total_customer_due_usd,
            'zip_sha256' => $batch->zip_sha256,
            'global_undated_count' => $this->population->globalUndatedCount(),
            /*
             * Four categories, kept apart. Finance acts differently on each: a
             * NEW row is a late supplier payment, a BILLING change is a
             * conversation with the supplier about money, and a MASTER DATA
             * change is an ownership question for whoever moved the device —
             * the money did not move at all.
             */
            'diff' => [
                'new' => $result->diff->newEntryIds,
                'removed' => $result->diff->removedEntryIds,
                'billing_changed' => $result->diff->billingChangedEntryIds,
                'master_data_changed' => $result->diff->masterDataChangedEntryIds,
                'total_changes' => $result->diff->totalChanges(),
            ],
        ];
    }

    private function latest(string $billingMonth, string $periodIndex): ?ProviderBillingInvoiceBatch
    {
        return ProviderBillingInvoiceBatch::query()
            ->whereHas('invoiceMonth', fn ($query) => $query->where('billing_month', $billingMonth))
            ->where('period_index', $periodIndex)
            ->orderByDesc('revision')
            ->first();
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
