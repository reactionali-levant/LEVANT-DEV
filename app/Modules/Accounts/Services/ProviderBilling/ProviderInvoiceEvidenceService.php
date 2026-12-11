<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderInvoiceEvidence;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Storing and withdrawing the day's invoice images.
 *
 * ## The path is never influenced by the client
 *
 * `provider-invoices/2026/09/2026-09-18/<ulid>.jpg`. Every segment is either a
 * server-formatted date or a server-minted ULID; the uploaded filename is kept
 * in a column for humans and is never part of a path. That is what makes
 * traversal structurally impossible rather than filtered — there is no client
 * string in the path to filter.
 *
 * ## Deduplication is the unique index
 *
 * A supplier double-tapping upload sends the same bytes twice. UNIQUE
 * (evidence_date, sha256) makes the second one a no-op; the insert is attempted
 * and the violation read back, rather than checked first, because two
 * concurrent requests both pass a check-then-insert and only one survives an
 * index. The caller is told `duplicate`, not an error — the day already has the
 * image, which is what they wanted.
 *
 * ## Withdrawal removes bytes, never the row
 *
 * Who uploaded what, when, and with which digest survives — which is the point
 * of an audit trail for a file somebody decided should not have been sent.
 */
final readonly class ProviderInvoiceEvidenceService
{
    public const ERR_TOO_MANY = 'invoice_evidence_daily_limit_reached';

    public const ERR_ALREADY_WITHDRAWN = 'state_conflict';

    public function __construct(
        private ProviderInvoiceImageValidator $images,
        private AuditLogger $audit,
    ) {}

    /**
     * Store one image for a billing date the caller is already authorised for.
     *
     * @return array{outcome:string,evidence:ProviderInvoiceEvidence}
     *
     * @throws InvalidArgumentException
     */
    public function store(
        User $actor,
        CarbonImmutable $evidenceDate,
        int $billingDay,
        UploadedFile $file,
    ): array {
        $inspected = $this->images->inspect($file);

        /*
         * The per-day ceiling, checked against what the DAY holds rather than
         * what this request carries. A limit on the request alone is no limit
         * at all — the same client sends a second request.
         */
        $existingCount = ProviderInvoiceEvidence::query()
            ->available()
            ->whereDate('evidence_date', $evidenceDate->toDateString())
            ->count();
        if ($existingCount >= (int) config('accounts.provider_billing.evidence.max_files_per_day', 60)) {
            throw new InvalidArgumentException(self::ERR_TOO_MANY);
        }

        // The dedup fast path. The index below is what actually enforces it.
        $duplicate = ProviderInvoiceEvidence::query()
            ->whereDate('evidence_date', $evidenceDate->toDateString())
            ->where('sha256', $inspected['sha256'])
            ->first();
        if ($duplicate !== null) {
            return ['outcome' => 'duplicate', 'evidence' => $duplicate];
        }

        $publicId = (string) Str::ulid();
        $path = sprintf(
            'provider-invoices/%s/%s/%s.%s',
            $evidenceDate->format('Y/m'),
            $evidenceDate->toDateString(),
            $publicId,
            $inspected['extension'],
        );

        // Bytes first: a row pointing at a file that was never written is worse
        // than a file with no row, which the retention sweep can find.
        Storage::disk(ProviderInvoiceEvidence::DISK)->put($path, file_get_contents((string) $file->getRealPath()));

        $evidence = new ProviderInvoiceEvidence;
        $evidence->public_id = $publicId;
        $evidence->evidence_date = $evidenceDate;
        $evidence->billing_day = $billingDay;
        $evidence->disk_path = $path;
        $evidence->original_name = $this->images->safeName($file->getClientOriginalName());
        $evidence->mime = $inspected['mime'];
        $evidence->bytes = $inspected['bytes'];
        $evidence->sha256 = $inspected['sha256'];
        $evidence->uploaded_by_user_id = $actor->id;
        $evidence->uploaded_at = now();

        try {
            $evidence->save();
        } catch (QueryException $e) {
            // Lost the dedup race. Drop the bytes this request wrote and hand
            // back the row that won, so the outcome is the same either way.
            Storage::disk(ProviderInvoiceEvidence::DISK)->delete($path);

            $won = ProviderInvoiceEvidence::query()
                ->whereDate('evidence_date', $evidenceDate->toDateString())
                ->where('sha256', $inspected['sha256'])
                ->first();
            if ($won === null) {
                throw $e;
            }

            return ['outcome' => 'duplicate', 'evidence' => $won];
        }

        $this->audit->success('accounts', 'provider_billing.evidence.uploaded', $actor, [
            // No provider session, no cookie, no header, no image content — a
            // digest and a size are what an investigation needs, and neither is
            // a credential.
            'evidence_public_id' => $evidence->public_id,
            'evidence_date' => $evidenceDate->toDateString(),
            'billing_day' => $billingDay,
            'mime' => $evidence->mime,
            'bytes' => $evidence->bytes,
            'sha256' => $evidence->sha256,
        ]);

        return ['outcome' => 'stored', 'evidence' => $evidence];
    }

    /**
     * Remove an image's bytes, keeping its record.
     *
     * Restricted to `provider-billing.correct` at the controller — the same
     * internal authority that corrects a ledger amount. A supplier uploads and
     * cannot unsend, which is deliberate: append-oriented evidence that its
     * author can quietly remove is not evidence.
     *
     * @throws InvalidArgumentException ERR_ALREADY_WITHDRAWN
     */
    public function withdraw(User $actor, ProviderInvoiceEvidence $evidence, string $reason): ProviderInvoiceEvidence
    {
        if (! $evidence->isAvailable()) {
            throw new InvalidArgumentException(self::ERR_ALREADY_WITHDRAWN);
        }

        Storage::disk(ProviderInvoiceEvidence::DISK)->delete($evidence->disk_path);

        $evidence->forceFill([
            'withdrawn_at' => now(),
            'withdrawn_by_user_id' => $actor->id,
            'withdrawal_reason' => $reason,
        ])->save();

        $this->audit->success('accounts', 'provider_billing.evidence.withdrawn', $actor, [
            'evidence_public_id' => $evidence->public_id,
            'evidence_date' => $evidence->evidence_date->toDateString(),
            'sha256' => $evidence->sha256,
            'reason' => $reason,
        ]);

        return $evidence;
    }

    /**
     * How many images one billing date holds. The only evidence fact a supplier
     * is told.
     */
    public function countForDate(CarbonImmutable $date): int
    {
        return ProviderInvoiceEvidence::query()
            ->available()
            ->whereDate('evidence_date', $date->toDateString())
            ->count();
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listForDate(CarbonImmutable $date): array
    {
        return ProviderInvoiceEvidence::query()
            ->available()
            ->whereDate('evidence_date', $date->toDateString())
            ->with('uploadedBy')
            ->orderBy('uploaded_at')
            ->get()
            ->map(static fn (ProviderInvoiceEvidence $e): array => [
                'evidence_id' => $e->public_id,
                'original_name' => $e->original_name,
                'mime' => $e->mime,
                'bytes' => $e->bytes,
                // The digest is the reconciliation handle finance uses to say
                // "this is the same screenshot". It is not a secret.
                'sha256' => $e->sha256,
                'uploaded_at' => $e->uploaded_at?->toIso8601String(),
                'uploaded_by' => $e->uploadedBy?->name,
            ])
            ->all();
    }
}
