<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

use App\Modules\Accounts\Services\SpreadsheetSafeCell;
use App\Modules\Accounts\ValueObjects\ArabicMonth;
use App\Modules\Accounts\ValueObjects\InvoicePeriod;
use App\Modules\Accounts\ValueObjects\InvoiceWorkbookName;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

/**
 * The ZIP for one revision: one workbook per classification, in one archive.
 *
 * ## It is built from the population, not from the database
 *
 * Everything here comes out of the `InvoicePopulationResult` the caller already
 * holds — the same object that drove the diff, the batch membership, the
 * fingerprints and the totals. It never re-queries.
 *
 * That is the whole design constraint. Re-reading accounts after the generation
 * transaction committed would let a classification, an Ameen code or a financial
 * value change in between, so the stored fingerprints would describe one
 * document and the ZIP would contain another — with nothing anywhere saying they
 * disagreed. Taking the population as an argument makes that failure
 * unexpressible rather than merely avoided.
 *
 * ## One workbook per classification, entity is a column
 *
 * The owner bills per classification. An entity is information ON the row, never
 * a separate file, because a branch's invoice is the classification's invoice.
 *
 * Rows whose account could not be resolved, or whose account has no
 * classification, go to `غير_مصنف.xlsx`. They are never dropped: money with no
 * owner staying visible is the point, and an unmatched row silently missing from
 * every file is the one outcome worse than an ugly archive.
 *
 * ## `مجاني.xlsx` — one file, for every free row in the period
 *
 * A device the owner marked مجاني is billed at 0.00 and is filed here instead of
 * under its classification, whatever that classification is. ONE file for the
 * whole period, not one per branch: Finance reads it as the list of devices
 * nobody is being charged for, and a list split across twelve workbooks is not a
 * list.
 *
 * Its rows are otherwise ordinary — same seven columns, same order, same style,
 * and التصنيف and الجهة still carry the branch — so the file answers "which
 * branch is this free device in" without anybody opening another one. Only
 * القيمة المستحقة differs, and it is `0.00` because that is what is owed.
 *
 * ## Exactly one bucket per row, decided by the row
 *
 * The three buckets are mutually exclusive and `InvoiceRow::workbookBucket()` is
 * the only thing that picks between them, so no entry can be written to two
 * workbooks or to none. The grouping below asks the row; it does not re-derive
 * the rule, which is how the ZIP and the `unclassified_count` beside it would
 * drift apart.
 *
 * ## The seven columns come from the owner's template
 *
 * Read from the supplied invoice template with the owner's authorization: the
 * order, the widths, Arial 11 non-bold, centred, sheet right-to-left. Nothing
 * here is invented and nothing is styled beyond what that file supplies.
 *
 * Two headers deliberately DIFFER from it, and both were settled before it was
 * read. The template holds a lowercase `acc` and a trailing space in
 * `رمز الأمين `; the business specification says `ACC` and no trailing space.
 * Case and stray whitespace in a header are data cleanliness rather than design
 * — a trailing space is a typo somebody would otherwise reproduce forever — so
 * the specification wins, and this note records that the file differs.
 *
 * ## «رقم الجهاز» is `starlink_accounts.account_number`
 *
 * The template could not settle this — it is headers and formatting only, every
 * row across every sheet empty, verified. The REPOSITORY settles it, and this is
 * the product's own Arabic vocabulary rather than an inference from English
 * names:
 *
 *   - `IntakeMessageCatalog::askAccountNumber()` — the method's own name — sends
 *     «أرسل رقم الجهاز المطلوب (مثل 1300 أو M1514)», and `1300` / `M1514` is
 *     exactly the `account_number` grammar, `^\d+$` and `^M\d+$`;
 *   - the prompt continues «يمكنك أيضاً إرسال Serial أو UT أو KIT أو ACC» —
 *     those are alternatives TO رقم الجهاز. If the phrase meant the dish serial,
 *     Serial could not be listed as something you may send instead of it;
 *   - `invalidDeviceIdentifier()` lists them apart again: «رقم الجهاز (1300 أو
 *     M1514)، أو Serial أو UT أو KIT أو ACC»;
 *   - `ar.ts` labels the new-request identifier field رقم الجهاز, and the mail
 *     extension warns «لا تستخدم رقم الجهاز» when it wants a mailbox alias.
 *
 * So the column is the business number LEVANT files a device under — what the
 * ledger page calls «الرقم» — and it is genuinely distinct from ACC beside it.
 * The two columns exist because they are two different identifiers, which is
 * exactly why `acc_snapshot` would have been the wrong answer.
 *
 * It is resolved through `ProviderBillingAccountNumberResolver`, so an entry
 * whose account arrived after the capture still shows its number, and it is
 * already part of the master-data fingerprint — moving a payment onto a
 * different account changes this cell and reports as MASTER DATA CHANGED.
 */
final readonly class InvoiceArtifactBuilder
{
    public const DISK = 'classification_invoices';

    /**
     * The contract: header text, and the template's own column width.
     *
     * The ORDER is the template's and is not negotiable — somebody reconciles
     * this file against a printed invoice by position.
     *
     * @var list<array{0:string,1:float}>
     */
    private const COLUMNS = [
        // `account_number` — see the class note for the evidence.
        ['رقم الجهاز', 12.16],
        // `ACC`, not the template's lowercase `acc`.
        ['ACC', 24.0],
        ['القيمة المستحقة', 16.66],
        ['شهر التفعيل او التجديد', 18.58],
        // No trailing space, unlike the template's `رمز الأمين `.
        ['رمز الأمين', 11.83],
        ['التصنيف', 10.41],
        ['الجهة', 10.75],
    ];

    /** The template's own, applied to the header and every written row. */
    private const FONT = 'Arial';

    private const FONT_SIZE = 11;

    /**
     * @throws RuntimeException when the archive cannot be written — which the
     *                          caller MUST let propagate, so the surrounding
     *                          transaction rolls back and no revision is
     *                          committed claiming a document that never existed.
     */
    public function build(InvoicePeriod $period, int $revision, InvoicePopulationResult $result): InvoiceArtifact
    {
        $groups = $this->groupByClassification($result);
        $names = $this->filenamesFor($result);

        $workDirectory = $this->temporaryDirectory();

        try {
            $written = [];
            foreach ($groups as $key => $rows) {
                $stem = $names[$key];
                $file = $workDirectory.DIRECTORY_SEPARATOR.$stem.'.xlsx';
                $this->writeWorkbook($file, $rows);
                $written[$stem.'.xlsx'] = $file;
            }

            $archive = $workDirectory.DIRECTORY_SEPARATOR.'invoice.zip';
            $this->writeArchive($archive, $written);

            $digest = hash_file('sha256', $archive);
            if ($digest === false) {
                throw new RuntimeException('invoice_artifact_digest_failed');
            }

            /*
             * A unique path per attempt. A rolled-back generation may leave the
             * file behind, and an orphan FILE is acceptable — an orphan
             * REVISION is not — but it must never sit where the next attempt
             * wants to write, or a failure would start corrupting its successor.
             */
            $path = sprintf(
                '%s/%s/rev-%d-%s.zip',
                $period->billingMonth,
                $period->index,
                $revision,
                Str::lower((string) Str::ulid()),
            );

            $stream = fopen($archive, 'rb');
            if ($stream === false) {
                throw new RuntimeException('invoice_artifact_unreadable');
            }

            try {
                Storage::disk(self::DISK)->put($path, $stream);
            } finally {
                fclose($stream);
            }

            return new InvoiceArtifact($path, $digest, count($written));
        } finally {
            $this->deleteDirectory($workDirectory);
        }
    }

    /**
     * @return array<int|string,list<InvoiceRow>> classification id, or one of
     *                                            the reserved bucket keys
     */
    private function groupByClassification(InvoicePopulationResult $result): array
    {
        $groups = [];
        foreach ($result->rows as $row) {
            // The row decides. See the class note on exactly one bucket.
            $groups[$row->workbookBucket()][] = $row;
        }

        /*
         * Sorted so a regenerated revision of unchanged data produces the files
         * in the same order. It is not required for correctness — the digest is
         * over the archive, and entry order would change it — but a ZIP whose
         * contents shuffle between runs is one nobody can diff by hand.
         */
        ksort($groups, SORT_STRING);

        return $groups;
    }

    /** @return array<int|string,string> group key => filename stem */
    private function filenamesFor(InvoicePopulationResult $result): array
    {
        $namesById = [];
        foreach ($result->rows as $row) {
            /*
             * A FREE row's classification is deliberately not collected.
             *
             * It has one, and it is printed in the row's التصنيف cell, but it
             * never names a file — the row is in مجاني.xlsx. Registering it here
             * would reserve a classification workbook for a branch that may have
             * no billable row at all, and the archive would carry an empty file
             * whose name promises an invoice.
             */
            if ($row->classificationId !== null && ! $row->isFree) {
                $namesById[$row->classificationId] = $row->classificationName;
            }
        }

        $names = InvoiceWorkbookName::forClassifications($namesById);
        $names[InvoiceWorkbookName::UNCLASSIFIED] = InvoiceWorkbookName::unclassified()->value;
        $names[InvoiceWorkbookName::FREE] = InvoiceWorkbookName::free()->value;

        return $names;
    }

    /** @param  list<InvoiceRow>  $rows */
    private function writeWorkbook(string $path, array $rows): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        // The template's own: Arabic, read right to left.
        $sheet->setRightToLeft(true);

        $column = 1;
        foreach (self::COLUMNS as [$header, $width]) {
            SpreadsheetSafeCell::put($sheet, $column, 1, $header, 'xlsx');
            $sheet->getColumnDimensionByColumn($column)->setWidth($width);
            $column++;
        }

        $line = 2;
        foreach ($rows as $row) {
            $values = [
                /*
                 * «رقم الجهاز» — the business number, NOT `acc_snapshot`.
                 *
                 * ACC has its own column immediately to the right and they are
                 * two different identifiers; writing the ACC here would state
                 * one fact twice and call one of them the device.
                 */
                $row->accountNumber,
                $row->entry->acc_snapshot,
                $row->customerDue->toDecimalString(),
                // «سبتمبر 2026», not `2026-09`. Empty when the cycle never
                // resolved — never filled from `billing_month`, which is a
                // different fact.
                ArabicMonth::format($row->entry->billing_period_month),
                $row->ameenCode,
                $row->classificationName,
                $row->entityName,
            ];

            $column = 1;
            foreach ($values as $value) {
                // Every cell, including the ones that look safe: an ACC or a
                // classification name can carry a leading `=` from an import.
                SpreadsheetSafeCell::put($sheet, $column++, $line, $value, 'xlsx');
            }
            $line++;
        }

        /*
         * Arial 11, not bold, centred — the template's presentation, and
         * nothing beyond it. No fill, no borders, no bold header, because none
         * of those are in the file the owner supplied.
         */
        $used = $sheet->calculateWorksheetDimension();
        $sheet->getStyle($used)->getFont()->setName(self::FONT)->setSize(self::FONT_SIZE)->setBold(false);
        $sheet->getStyle($used)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);

        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
    }

    /** @param  array<string,string>  $files  entry name => absolute source path */
    private function writeArchive(string $path, array $files): void
    {
        if ($files === []) {
            /*
             * A period with no payments is legitimate — generate 16-31 when the
             * supplier paid nothing after the 15th and there is simply nothing
             * to bill. It still gets a real revision and a real archive, because
             * "no payments" is an answer and the operator asked the question.
             *
             * Written by hand because ZipArchive will not do it: with no entries
             * `close()` returns TRUE and silently creates no file, which then
             * surfaces far away as an unreadable archive. This is the canonical
             * 22-byte end-of-central-directory record — a valid, empty ZIP.
             */
            if (file_put_contents($path, $this->emptyArchiveBytes()) === false) {
                throw new RuntimeException('invoice_artifact_archive_failed');
            }

            return;
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('invoice_artifact_archive_failed');
        }

        foreach ($files as $entryName => $source) {
            // The entry name is already normalised by InvoiceWorkbookName; it
            // cannot contain a separator or a traversal segment.
            if ($zip->addFile($source, $entryName) === false) {
                $zip->close();
                throw new RuntimeException('invoice_artifact_entry_failed');
            }
        }

        if ($zip->close() === false) {
            throw new RuntimeException('invoice_artifact_archive_failed');
        }
    }

    /**
     * A valid ZIP containing nothing: the 22-byte end-of-central-directory
     * record, which for an empty archive is the entire file.
     *
     * Built with `pack()` rather than written as a string literal. The literal
     * embeds raw NUL and control bytes in the SOURCE — it made this a binary
     * file to git and to every editor, and any tool that normalises line endings
     * or strips control characters would corrupt it silently, surfacing far away
     * as an archive nobody can open. The field names below are the ZIP
     * specification's own.
     */
    private function emptyArchiveBytes(): string
    {
        return pack(
            'VvvvvVVv',
            0x06054B50, // end-of-central-directory signature
            0,          // this disk number
            0,          // disk holding the central directory
            0,          // entries in the central directory on this disk
            0,          // entries in the central directory in total
            0,          // size of the central directory, in bytes
            0,          // offset of the central directory
            0,          // archive comment length
        );
    }

    private function temporaryDirectory(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'levent-invoice-'.Str::lower((string) Str::ulid());
        if (! mkdir($path, 0o700, true) && ! is_dir($path)) {
            throw new RuntimeException('invoice_artifact_workspace_failed');
        }

        return $path;
    }

    private function deleteDirectory(string $path): void
    {
        foreach ((array) glob($path.DIRECTORY_SEPARATOR.'*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }
        @rmdir($path);
    }
}
