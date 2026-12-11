<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderInvoiceEvidence;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * One billing date's images, as a ZIP.
 *
 * ## What goes in is a query, not a list the caller supplied
 *
 * The route takes a DATE. The files come from
 * `WHERE evidence_date = ? AND withdrawn_at IS NULL`, read off stored
 * `disk_path` values this server wrote. No client ever names a file, a path or
 * an id here, so "download somebody else's evidence" and "download an arbitrary
 * file" are not filtered attacks — there is no parameter to attack.
 *
 * ## Entry names are rebuilt, not copied
 *
 * A zip entry name is a path. `../../etc/passwd.jpg` as an entry extracts
 * outside the target directory in more tools than have been fixed, and a CR/LF
 * in a name breaks the listing of others. So the entry is composed here from a
 * counter, the already-sanitised original label and the type's own extension —
 * the stored name is a label inside a name this code builds, never the name
 * itself.
 */
final readonly class ProviderInvoiceArchive
{
    public const ERR_EMPTY = 'invoice_evidence_empty';

    public const ERR_ARCHIVE_FAILED = 'invoice_evidence_archive_failed';

    public function __construct(private AuditLogger $audit) {}

    /**
     * @return array{path:string,filename:string,count:int}
     *
     * @throws InvalidArgumentException ERR_EMPTY
     */
    public function build(User $actor, CarbonImmutable $date): array
    {
        $items = ProviderInvoiceEvidence::query()
            ->available()
            ->whereDate('evidence_date', $date->toDateString())
            ->orderBy('uploaded_at')
            ->get();

        if ($items->isEmpty()) {
            throw new InvalidArgumentException(self::ERR_EMPTY);
        }

        $path = tempnam(sys_get_temp_dir(), 'pbzip');
        if ($path === false) {
            throw new RuntimeException(self::ERR_ARCHIVE_FAILED);
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            throw new RuntimeException(self::ERR_ARCHIVE_FAILED);
        }

        $disk = Storage::disk(ProviderInvoiceEvidence::DISK);
        $index = 0;
        $added = 0;

        foreach ($items as $item) {
            $index++;

            if (! $disk->exists($item->disk_path)) {
                // A row whose bytes are gone is skipped rather than fatal: the
                // archive is evidence delivery, and one missing file must not
                // cost finance the other fifty.
                continue;
            }

            $zip->addFile($disk->path($item->disk_path), $this->entryName($index, $item));
            $added++;
        }

        if ($zip->close() !== true || $added === 0) {
            @unlink($path);
            throw new InvalidArgumentException(self::ERR_EMPTY);
        }

        $filename = 'provider-invoices-'.$date->toDateString().'.zip';

        $this->audit->success('accounts', 'provider_billing.evidence.archived', $actor, [
            'evidence_date' => $date->toDateString(),
            'file_count' => $added,
        ]);

        return ['path' => $path, 'filename' => $filename, 'count' => $added];
    }

    /**
     * `01-invoice_screenshot.jpg`.
     *
     * The counter comes first so the archive opens in upload order whatever the
     * extractor sorts by, and it guarantees uniqueness — two phones both
     * producing `IMG_0001.jpg` would otherwise collide and one would be lost.
     *
     * The label is re-sanitised here even though `original_name` was sanitised
     * on the way in. It is two lines, and it means a row written by some future
     * path that skipped the validator still cannot put a separator in a zip
     * entry.
     */
    private function entryName(int $index, ProviderInvoiceEvidence $item): string
    {
        $label = preg_replace('/[^A-Za-z0-9._-]/', '_', $item->original_name) ?? '';
        $label = ltrim($label, '.');
        $label = mb_substr($label, 0, 80);
        if ($label === '') {
            $label = 'invoice';
        }

        $extension = match ($item->mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'bin',
        };

        // The label may already end in its extension; the suffix is appended
        // only when it does not, so names stay readable.
        if (! str_ends_with(mb_strtolower($label), '.'.$extension)) {
            $label .= '.'.$extension;
        }

        return str_pad((string) $index, 2, '0', STR_PAD_LEFT).'-'.$label;
    }
}
