<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingDailyBreakdown;
use App\Modules\Accounts\Services\ProviderBilling\ProviderInvoiceEvidenceService;
use App\Modules\Accounts\ValueObjects\ProviderBillingPeriod;
use App\Modules\StarlinkHelper\Http\Requests\UploadInvoiceEvidenceRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;
use Throwable;

/**
 * The supplier's day: what they paid, and the invoices proving it.
 *
 * Two routes beside the per-account capture, both about the DAY rather than an
 * account — which is how the supplier actually works. They pay a mailbox family
 * in a sitting (`bg-18`, `bg-18-01`, `bg-18-02` are all billing day 18), check
 * the total against the invoices, and keep the screenshots once for the sitting.
 *
 * ## What a supplier may see here
 *
 * Their own mailboxes' money, and a COUNT of the day's images. Not a list of
 * images, not an id, not a filename, and no download — this is a capture tool
 * with a status line, and turning it into a file browser is the failure mode the
 * evidence routes are kept out of the extension to avoid.
 *
 * ## Nothing is calculated here or in the browser
 *
 * The breakdown arrives as exact decimal strings the extension renders. Money
 * summed in JavaScript is money summed in binary floating point, and a
 * reconciliation total that disagrees with the ledger by a cent is worse than no
 * total at all.
 */
final class ProviderBillingDailyController extends Controller
{
    public function __construct(
        private readonly ProviderBillingAuthorizer $authorizer,
        private readonly ProviderBillingDailyBreakdown $breakdown,
        private readonly ProviderInvoiceEvidenceService $evidence,
    ) {}

    /** حسبة اليوم — the day's totals, grouped by amount and by mailbox. */
    public function summary(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayCapture($user)) {
            return $this->json(ProviderBillingAuthorizer::ERR_FORBIDDEN, 403);
        }

        $data = $request->validate([
            'due_date' => ['required', 'date_format:Y-m-d'],
            'provider_billing_email' => ['required', 'string', 'max:190'],
        ]);

        $key = $this->authorizer->resolveMailboxKey($user, $data['provider_billing_email']);
        if ($key === null) {
            return $this->json(ProviderBillingAuthorizer::ERR_NOT_ASSIGNED, 403);
        }

        try {
            $period = ProviderBillingPeriod::forCapture($data['due_date']);
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 422);
        }

        /*
         * Bounded to the caller's own mailboxes, for the same reason the context
         * endpoint is: a supplier asking about a date must not be told what a
         * different supplier paid that day.
         */
        $mailboxes = $this->authorizer->assignedMailboxes($user)->all();
        $scope = ProviderBillingEntry::query()->whereIn('billing_account', $mailboxes);

        $summary = $this->breakdown->forDate($scope, $period->dueDate);

        /*
         * The date's own family, and the gate for the evidence block.
         *
         * `upload()` already refuses a date outside the caller's family, so
         * every row sharing an `evidence_date` belongs to ONE family — which
         * means an ungated count is not "some of somebody else's data", it is
         * all of it. This read used to compute exactly this check and spend it
         * on a display flag, handing a `bg.6` supplier the number of invoices
         * the day-18 supplier uploaded, enumerable across the whole window.
         *
         * Fail closed: a foreign date answers `0` / `false`, which is what a
         * date nobody has ever used answers too. Distinguishing them would put
         * the oracle back in the refusal.
         */
        $ownsDate = $this->authorizer->dateBelongsToBillingDay($period->dueDate, $key->day);

        return response()->json($summary + [
            'billing_day' => $key->day,
            'evidence' => [
                // A COUNT and a boolean. The supplier needs to know whether
                // today's invoices are in, not what is in them.
                'count' => $ownsDate ? $this->evidence->countForDate($period->dueDate) : 0,
                'uploadable' => $ownsDate,
            ],
        ]);
    }

    /**
     * صور فواتير اليوم — one upload for the day's work, several files at once.
     *
     * Three gates before a byte is written: the person may capture, the claimed
     * mailbox is one they hold, and the date belongs to that mailbox's billing
     * family. The billing day is taken from the resolved key and never from the
     * request.
     */
    public function upload(
        UploadInvoiceEvidenceRequest $request,
        ProviderInvoiceEvidenceService $evidence,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayCapture($user)) {
            return $this->json(ProviderBillingAuthorizer::ERR_FORBIDDEN, 403);
        }

        $key = $this->authorizer->resolveMailboxKey($user, $request->validated('provider_billing_email'));
        if ($key === null) {
            return $this->json(ProviderBillingAuthorizer::ERR_NOT_ASSIGNED, 403);
        }

        try {
            $period = ProviderBillingPeriod::forCapture((string) $request->validated('evidence_date'));
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 422);
        }

        if (! $this->authorizer->dateBelongsToBillingDay($period->dueDate, $key->day)) {
            return $this->json('evidence_date_outside_billing_day', 403);
        }

        $stored = 0;
        $duplicates = 0;
        $failed = [];

        foreach ($request->file('images', []) as $index => $file) {
            try {
                $result = $evidence->store($user, $period->dueDate, $key->day, $file);
                $result['outcome'] === 'duplicate' ? $duplicates++ : $stored++;
            } catch (InvalidArgumentException $e) {
                /*
                 * Per file, and the upload continues.
                 *
                 * A selection of twenty screenshots with one screen-recording
                 * among them must store the nineteen. Refusing the batch would
                 * make the supplier re-pick and re-send everything, and a
                 * financial upload that is annoying to retry is one that stops
                 * happening.
                 */
                $failed[] = ['index' => (int) $index, 'code' => $e->getMessage()];
            } catch (Throwable) {
                $failed[] = ['index' => (int) $index, 'code' => 'internal_error'];
            }
        }

        return response()->json([
            'outcome' => $stored > 0 || $duplicates > 0 ? 'uploaded' : 'failed',
            'stored' => $stored,
            'duplicates' => $duplicates,
            'failed' => $failed,
            'evidence_date' => $period->dueDate->toDateString(),
            'total_for_date' => $evidence->countForDate($period->dueDate),
        ], $stored > 0 || $duplicates > 0 ? 201 : 422);
    }

    private function json(string $code, int $status): JsonResponse
    {
        return response()->json([
            'code' => $code,
            'message' => $status === 403 ? __('platform.admin.forbidden') : __('platform.validation_error'),
        ], $status);
    }
}
