<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Models\User;
use App\Modules\Accounts\Http\Requests\UploadFinanceInvoiceEvidenceRequest;
use App\Modules\Accounts\Models\ProviderInvoiceEvidence;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\Services\ProviderBilling\ProviderInvoiceArchive;
use App\Modules\Accounts\Services\ProviderBilling\ProviderInvoiceEvidenceService;
use App\Platform\Audit\AuditLogger;
use App\Platform\Support\ErrorMessage;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Finance's access to the supplier's invoice images.
 *
 * ## Every read is a lookup, never a path
 *
 * A caller names a DATE or a ULID. The bytes come from a `disk_path` this server
 * wrote into a row; no request value is ever concatenated into a filesystem
 * path, joined to a disk root, or passed to `file_get_contents`. Traversal is
 * not filtered here — there is nothing to filter, which is the only version of
 * that defence worth having.
 *
 * ## Private, with no URL to leak
 *
 * The `provider_invoices` disk has no `url` key, so `Storage::url()` throws on
 * it. There is no signed link, no public path and no symlink: the only way to
 * these bytes is this controller, and the first thing it does is resolve the
 * caller's `ProviderBillingAuthorizer::viewScopeFor()`.
 *
 * ## What the supplier may do here
 *
 * Read their own dates, never write. Finance's `provider-billing.view` is the
 * unrestricted scope; a supplier's scope is capture PLUS an active mailbox
 * assignment, and covers only the dates those mailboxes bill on (opened in
 * fb4b84b1 — capture alone is still not a file-read authority). Withdrawal is
 * internal only: see `withdraw()`.
 */
final class ProviderInvoiceEvidenceController extends Controller
{
    public function __construct(
        private readonly ProviderBillingAuthorizer $authorizer,
        private readonly ProviderInvoiceEvidenceService $evidence,
        private readonly AuditLogger $audit,
    ) {}

    /** The images for one billing date. Metadata only; bytes come one at a time. */
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $this->authorizer->viewScopeFor($user);
        if ($scope === null) {
            return $this->json('permission_denied', 403);
        }

        $date = $this->date($request->query('date'));
        if ($date === null) {
            return $this->json('invalid_evidence_date', 422);
        }

        /*
         * A date outside the caller's billing scope lists nothing, and lists it
         * the same way an empty date does.
         *
         * Evidence belongs to a billing DATE, and the family that owns a date is
         * its day, so a supplier sees a date's images only when one of their
         * assigned mailboxes bills on it. Answering "not yours" differently from
         * "none yet" would turn the endpoint into a probe for which days another
         * supplier is working.
         */
        $items = $scope->coversBillingDay($this->authorizer->billingDayForDate($date))
            ? $this->evidence->listForDate($date)
            : [];

        return response()->json([
            'date' => $date->toDateString(),
            'evidence' => $items,
        ]);
    }

    /**
     * One image.
     *
     * `inline` so the workspace can render a thumbnail with a plain `<img>`; the
     * session cookie carries the authorization exactly as it does for the page
     * around it. `?download=1` switches to an attachment.
     */
    public function download(Request $request, string $evidence): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $this->authorizer->viewScopeFor($user);
        if ($scope === null) {
            return $this->json('permission_denied', 403);
        }

        $row = ProviderInvoiceEvidence::query()
            ->available()
            ->where('public_id', $evidence)
            ->first();

        // A withdrawn image, a ULID that never existed and a malformed id all
        // answer the same 404. A download handle must not confirm that a file
        // exists any more than a reservation id confirms an account does.
        //
        // An image outside the caller's billing scope joins them, deliberately:
        // a supplier who could tell "not yours" from "not there" could walk the
        // id space to learn which days another supplier is invoicing.
        if ($row === null || ! $scope->coversBillingDay((int) $row->billing_day)) {
            return $this->json('invoice_evidence_not_found', 404);
        }

        $disk = Storage::disk(ProviderInvoiceEvidence::DISK);
        if (! $disk->exists($row->disk_path)) {
            return $this->json('invoice_evidence_not_found', 404);
        }

        $this->audit->success('accounts', 'provider_billing.evidence.downloaded', $user, [
            'evidence_public_id' => $row->public_id,
            'evidence_date' => $row->evidence_date->toDateString(),
        ]);

        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return $disk->response($row->disk_path, $row->original_name, [
            // The stored MIME, which the validator proved against the bytes —
            // never a header the uploader sent. `nosniff` stops a browser
            // second-guessing it.
            'Content-Type' => $row->mime,
            'X-Content-Type-Options' => 'nosniff',
            // Belt and braces on a page that renders user-supplied images.
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; sandbox",
        ], $disposition);
    }

    /** Every image for one billing date, as `provider-invoices-2026-09-18.zip`. */
    public function archive(Request $request, ProviderInvoiceArchive $archive): StreamedResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $this->authorizer->viewScopeFor($user);
        if ($scope === null) {
            return $this->json('permission_denied', 403);
        }

        $date = $this->date($request->query('date'));
        if ($date === null) {
            return $this->json('invalid_evidence_date', 422);
        }

        // Same boundary as the single download, same answer as an empty day:
        // a ZIP is only a bulk version of the images beside it.
        if (! $scope->coversBillingDay($this->authorizer->billingDayForDate($date))) {
            return $this->json('invoice_evidence_empty', 404);
        }

        try {
            $built = $archive->build($user, $date);
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 404);
        } catch (Throwable) {
            return $this->json('internal_error', 500);
        }

        return response()->streamDownload(function () use ($built): void {
            $handle = fopen($built['path'], 'rb');
            if ($handle !== false) {
                fpassthru($handle);
                fclose($handle);
            }
            @unlink($built['path']);
        }, $built['filename'], ['Content-Type' => 'application/zip']);
    }

    /**
     * Finance adding invoice images from the workspace.
     *
     * The supplier's extension was the only way a screenshot could reach the
     * ledger, which made a supplier who forgot — or who has stopped working
     * with us — a permanent hole in the month's evidence. Finance can now fill
     * it from the page they are already reconciling on.
     *
     * Same service, same private disk, same content validation, same
     * deduplication and same audit as the supplier path. The only difference is
     * where the billing day comes from: the supplier's authority IS a mailbox,
     * so their day is taken from the mailbox key; Finance has no mailbox and
     * their authority is a permission over the whole estate, so the day comes
     * from the date. Both file `2026-09-18` under day 18, which is what lets the
     * two sources share one daily evidence set.
     *
     * `provider-billing.evidence.manage`, never `.view`: this writes.
     */
    public function store(
        UploadFinanceInvoiceEvidenceRequest $request,
        ProviderInvoiceEvidenceService $evidence,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        /*
         * Two people upload a day's invoice images, and they are authorised
         * differently.
         *
         * Finance holds `provider-billing.evidence.manage` and may file any
         * date — they hold no mailbox and their authority is over the estate.
         * The SUPPLIER holds neither that key nor a date-free authority: their
         * scope is the mailboxes they are assigned, so they may file a date only
         * when one of those mailboxes bills on it.
         *
         * Both land in the same table through the same service, with the same
         * content sniffing, per-file isolation and server-generated paths. Only
         * the question "may you write this date" differs.
         */
        $mayManageAnyDate = $this->authorizer->mayManageEvidence($user);

        /*
         * Only a RESTRICTED scope is a supplier write authority.
         *
         * `viewScopeFor()` returns an unrestricted scope for anybody holding
         * `provider-billing.view`, and an unrestricted scope covers every
         * billing day — so accepting it here would have let a view-only holder
         * upload, quietly undoing the rule that reading the ledger is not
         * writing to it. Finance uploads on `provider-billing.evidence.manage`;
         * the supplier uploads on their assignments. Nothing uploads on view.
         */
        $scope = $this->authorizer->viewScopeFor($user);
        $supplierScope = ($scope !== null && ! $scope->isUnrestricted) ? $scope : null;

        if (! $mayManageAnyDate && $supplierScope === null) {
            return $this->json('permission_denied', 403);
        }

        $date = $this->date($request->validated('evidence_date'));
        if ($date === null) {
            return $this->json('invalid_evidence_date', 422);
        }

        $billingDay = $this->authorizer->billingDayForDate($date);

        /*
         * The date must be inside the caller's own billing families.
         *
         * Derived from the assignments, never from anything the client sent —
         * a crafted `evidence_date` is exactly the request this refuses. Finance
         * skips it because an unrestricted scope covers every day by definition.
         */
        if (! $mayManageAnyDate && ! $supplierScope->coversBillingDay($billingDay)) {
            return $this->json('evidence_date_outside_billing_day', 403);
        }

        $stored = 0;
        $duplicates = 0;
        $failed = [];

        foreach ($request->file('images', []) as $index => $file) {
            try {
                $result = $evidence->store($user, $date, $billingDay, $file);
                $result['outcome'] === 'duplicate' ? $duplicates++ : $stored++;
            } catch (InvalidArgumentException $e) {
                // Per file, as on the supplier path: a folder of nineteen good
                // screenshots must not be lost to one stray screen recording.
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
            'date' => $date->toDateString(),
            'evidence' => $evidence->listForDate($date),
        ], $stored > 0 || $duplicates > 0 ? 201 : 422);
    }

    /**
     * Withdraw one image: the bytes go, the record stays.
     *
     * A POST rather than a DELETE, and that is not cosmetic. Nothing under
     * `/provider-billing` may be deleted or overwritten — a structural rule a
     * test asserts against the route table — and this does not break it: the row
     * survives with its uploader, its timestamp and its digest, so the removal
     * is itself part of the record.
     *
     * `provider-billing.correct`, the same internal authority that corrects a
     * ledger amount, AND the internal view scope. A supplier uploads and cannot
     * unsend.
     *
     * `.correct` alone stopped meaning "internal" when the `billing` role — the
     * external supplier — was given it by default for scope-bounded ledger
     * corrections. This endpoint asked for nothing else and then looked the
     * image up by id with no scope, so a supplier could delete the bytes of any
     * image whose id they held: their own day's, which the listing shows them,
     * or another billing family's. An image belongs to a whole billing date
     * shared by every mailbox on it, so no restricted scope is a withdrawal
     * authority; only the unrestricted Finance view is, the same rule that
     * leaves an administrator's role-held `.correct` reaching no ledger row
     * without a named `.view`. Decided before the lookup, so the answer says
     * nothing about whether an id exists.
     */
    public function withdraw(Request $request, string $evidence): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $scope = $this->authorizer->viewScopeFor($user);
        if (! $this->authorizer->mayCorrect($user) || $scope === null || ! $scope->isUnrestricted) {
            return $this->json('permission_denied', 403);
        }

        $data = $request->validate(['reason' => ['required', 'string', 'min:1', 'max:500']]);
        if (trim($data['reason']) === '') {
            return $this->json('validation_error', 422);
        }

        $row = ProviderInvoiceEvidence::query()->where('public_id', $evidence)->first();
        if ($row === null) {
            return $this->json('invoice_evidence_not_found', 404);
        }

        try {
            $this->evidence->withdraw($user, $row, trim($data['reason']));
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 409);
        }

        return response()->json(['outcome' => 'withdrawn', 'evidence_id' => $row->public_id]);
    }

    /** A calendar date, or null. Never a partial parse and never `now()`. */
    private function date(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', $raw);
        } catch (Throwable) {
            return null;
        }

        // Round-tripped, because `createFromFormat` turns `2026-02-31` into
        // March 3rd rather than refusing it.
        return ($date instanceof CarbonImmutable && $date->format('Y-m-d') === $raw)
            ? $date->startOfDay()
            : null;
    }

    private function json(string $code, int $status): JsonResponse
    {
        return response()->json([
            'code' => $code,
            'message' => ErrorMessage::forStatus($status),
        ], $status);
    }
}
