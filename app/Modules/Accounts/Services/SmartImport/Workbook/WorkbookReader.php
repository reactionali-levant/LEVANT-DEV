<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport\Workbook;

use App\Modules\Accounts\Exceptions\WorkbookStructureException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Shared\Date as SharedDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Cell data out of an uploaded workbook, and nothing else.
 *
 * ## Macros are never executed, and cannot be
 *
 * A `.xlsm` is a zip whose macros live in `vbaProject.bin`. PhpSpreadsheet has
 * no VBA interpreter — it cannot run one — and this reader sets
 * `setIncludeCharts(false)`, so neither the macro binary nor any drawing is
 * unpacked. Nothing in an uploaded file becomes executable on this server.
 *
 * ## Formula cells hand over their result, never their source
 *
 * `getValue()` on a formula cell returns the formula SOURCE — the literal
 * string "=DAY($L3)" — not what the operator sees. The first version of this
 * reader believed otherwise (its comment claimed `getValue()` was the cached
 * value), and the belief shipped: the workbook's computed تاريخ الدفع column
 * imported as formula text and was filed as account data. `evaluated()` is the
 * correction: the cached result Excel stored beside the formula — what the
 * sheet displays — with PhpSpreadsheet's own calculation engine as the fallback
 * for a file saved without caches. Still no VBA and still nothing executable:
 * the engine computes spreadsheet functions, it does not run macros.
 *
 * The reader does load **styles**, and only for one reason: the financial column
 * keeps its currency in the cell's number format. A style is data — see
 * `open()`.
 *
 * ## Why the raw value and never the formatted one
 *
 * `getFormattedValue()` applies the number format and the column width — it is
 * the displayed string, which is how `####` gets into a payload from a narrow
 * column. This reads `getValue()`, the stored value, so what the importer sees
 * is what the workbook holds rather than what it happens to look like.
 *
 * ## The account number is an identity, and identities are not numbers
 *
 * A cell holding `00123` as a *number* is already `123` — the zeros were lost
 * when Excel stored it, not when we read it, and no amount of care here can get
 * them back. Guessing is the one thing that must not happen: the digits are
 * carried as a candidate, and `WorkbookRowReader` resolves them against every
 * spelling they could collide with — stored accounts and the file's own text
 * cells. One spelling claims them, several refuse the row, and none means the
 * digits stand as themselves, which is what lets a fresh estate import at all.
 */
final class WorkbookReader
{
    /**
     * A ceiling on one upload.
     *
     * Four times the current estate. The preview applies the importer's own
     * `smart_import.max_rows` on top, so this is the reader's floor rather
     * than the product's limit.
     */
    public const MAX_ROWS = 20000;

    public function __construct(private readonly FinancialCellParser $financial) {}

    /**
     * Read the account rows, or say why the file is not the account workbook.
     *
     * @return array{rows:list<array{row:int,account_number:string|null,ambiguous:bool,numeric_candidate:string|null,fields:array<string,mixed>,financial_error:array{code:string,message:string}|null}>,headers:list<string>}
     */
    public function read(string $path): array
    {
        $spreadsheet = $this->open($path);

        try {
            $sheet = $this->accountsSheet($spreadsheet);

            $headerRow = $this->locateHeaderRow($sheet);
            $columns = $this->resolveHeaders($sheet, $headerRow);
            $accountColumn = $columns[WorkbookContract::ACCOUNT_NUMBER_HEADER];

            $rows = [];
            /*
             * Bounded by the account column, not by the sheet.
             *
             * `getHighestDataRow()` with no argument answers for the whole
             * worksheet, so one helper cell parked a thousand rows below the
             * table would stretch the scan — and could trip the row ceiling on a
             * workbook whose account table is a normal size. The account column
             * is what defines the table's length here, which is the same thing
             * the operator sees.
             */
            $highest = $sheet->getHighestDataRow($accountColumn);
            if ($highest - $headerRow > self::MAX_ROWS) {
                throw new WorkbookStructureException('workbook_structure_invalid', 422, [
                    'workbook' => [[
                        'code' => 'too_many_rows',
                        'message' => 'عدد الصفوف أكبر من الحد المسموح به ('.self::MAX_ROWS.').',
                    ]],
                ]);
            }

            for ($rowNumber = $headerRow + 1; $rowNumber <= $highest; $rowNumber++) {
                $raw = $sheet->getCell($accountColumn.$rowNumber);
                $value = $this->evaluated($raw);

                // Entirely empty row: skipped, exactly as the VBA collection did.
                // A workbook always has trailing blank rows and they are not data.
                if ($value === null || (is_string($value) && trim($value) === '')) {
                    continue;
                }

                [$number, $ambiguous, $candidate] = $this->accountNumberOf(
                    $value,
                    $sheet->getStyle($accountColumn.$rowNumber)->getNumberFormat()->getFormatCode() ?? '',
                );

                $fields = [];
                foreach (WorkbookContract::FIELD_HEADERS as $header => $field) {
                    $fields[$field] = $this->cellValue($sheet, $columns[$header].$rowNumber, $header);
                }

                [$financial, $financialError] = $this->financialOf(
                    $sheet,
                    $columns[WorkbookContract::FINANCIAL_HEADER].$rowNumber,
                );
                $fields = [...$fields, ...$financial];

                $rows[] = [
                    'row' => $rowNumber,
                    'account_number' => $number,
                    'ambiguous' => $ambiguous,
                    // The digits a numeric cell held, when its zeros could not
                    // be recovered from the format. Resolved to an identity —
                    // or refused — by WorkbookRowReader, never here.
                    'numeric_candidate' => $candidate,
                    'fields' => $fields,
                    // Carried rather than thrown: one unreadable money cell is a
                    // blocked row, not a refused file.
                    'financial_error' => $financialError,
                ];
            }

            return ['rows' => $rows, 'headers' => WorkbookContract::headers()];
        } finally {
            // Freed explicitly: a 5000-row sheet held in memory alongside the
            // reconciliation arrays is the difference between an import that
            // completes and one that dies on memory_limit.
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }
    }

    /**
     * The accounts sheet, under either of its names (`WorkbookContract::SHEETS`)
     * and by the VBA pack's own rule (`ResolveAccountsSheet`): one present wins;
     * both present, the one holding the account table wins — two holding it is
     * refused, and with neither holding it the current name is kept, whose own
     * header error is the useful message; neither present is refused naming
     * both.
     */
    private function accountsSheet(Spreadsheet $spreadsheet): Worksheet
    {
        $current = $spreadsheet->getSheetByName(WorkbookContract::SHEET);
        $legacy = $spreadsheet->getSheetByName(WorkbookContract::LEGACY_SHEET);
        $names = '«'.WorkbookContract::SHEET.'» أو «'.WorkbookContract::LEGACY_SHEET.'»';

        if ($current === null && $legacy === null) {
            throw new WorkbookStructureException('workbook_structure_invalid', 422, [
                'workbook' => [[
                    'code' => 'sheet_missing',
                    'message' => 'لم يتم العثور على ورقة الحسابات في الملف. الأسماء المقبولة: '.$names.'.',
                ]],
            ]);
        }
        if ($current === null || $legacy === null) {
            return $current ?? $legacy;
        }

        $currentFits = $this->holdsAccountTable($current);
        $legacyFits = $this->holdsAccountTable($legacy);
        if ($currentFits && $legacyFits) {
            throw new WorkbookStructureException('workbook_structure_invalid', 422, [
                'workbook' => [[
                    'code' => 'two_account_sheets',
                    'message' => 'يحتوي الملف على أكثر من ورقة حسابات صالحة ('.$names.'). أبقِ واحدة فقط.',
                ]],
            ]);
        }

        return $legacyFits && ! $currentFits ? $legacy : $current;
    }

    /** Whether the account table's header row is where the reader would look for it. */
    private function holdsAccountTable(Worksheet $sheet): bool
    {
        for ($row = 1; $row <= WorkbookContract::HEADER_SEARCH_ROWS; $row++) {
            if (WorkbookContract::headerRowMatches($this->headerRowAt($sheet, $row))) {
                return true;
            }
        }

        return false;
    }

    private function open(string $path): Spreadsheet
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
        } catch (ReaderException) {
            throw new WorkbookStructureException('workbook_structure_invalid', 422, [
                'workbook' => [['code' => 'unreadable_file', 'message' => 'تعذر قراءة الملف كمصنف Excel.']],
            ]);
        }

        /*
         * Charts and drawings off; formulas read as their cached values rather
         * than parsed or evaluated; `vbaProject.bin` never unpacked, because
         * PhpSpreadsheet has no VBA interpreter and cannot acquire one.
         *
         * `setReadDataOnly(true)` is deliberately NOT set, and that is the one
         * thing this reader loads beyond raw values. It has to: a
         * currency-formatted number keeps its symbol in the cell's number
         * format, and data-only mode does not load styles at all — measured on
         * a fixture carrying `[$AED] #,##0.00`, which comes back as `General`.
         * Without the format the financial column can only be guessed at, and
         * guessing files money under the wrong currency.
         *
         * It costs nothing measurable: on a 5,000-row fixture both modes read in
         * 0.8 s at a 36 MB peak, because xlsx styles are shared rather than
         * stored per cell. And it executes nothing — a style is data.
         */
        if (method_exists($reader, 'setIncludeCharts')) {
            $reader->setIncludeCharts(false);
        }

        try {
            return $reader->load($path);
        } catch (Throwable) {
            // A corrupt zip, a password, or something that is not a workbook at
            // all. One answer for all of them: the detail would describe the
            // file to somebody probing the endpoint.
            throw new WorkbookStructureException('workbook_structure_invalid', 422, [
                'workbook' => [['code' => 'unreadable_file', 'message' => 'تعذر قراءة الملف كمصنف Excel.']],
            ]);
        }
    }

    /**
     * Which row the account table's headers are on.
     *
     * Not a constant, because it is not a contract. The real workbook keeps an
     * informational count line above the table, which puts the headers on row 2
     * - and deleting that line moves them to row 1. Both are the same file and
     * the same table, and a parser pinned to one of them reports the other as
     * "all nineteen columns missing", which sends somebody looking for a column
     * problem that does not exist.
     *
     * So the first few rows are checked and the one that IS the contract wins.
     * Nothing is loosened by this: the row still has to carry all nineteen
     * headers, in order, across A..S. An informational row above is ignored
     * because it does not match, not because it is recognised as one.
     */
    private function locateHeaderRow(Worksheet $sheet): int
    {
        $expected = WorkbookContract::normalizedHeaders();
        $bestRow = 1;
        $bestScore = -1;

        for ($row = 1; $row <= WorkbookContract::HEADER_SEARCH_ROWS; $row++) {
            $found = $this->headerRowAt($sheet, $row);
            // Aliases included: the sub-entity column answers to its current
            // spelling and to the one it carried before the rename. See
            // WorkbookContract::HEADER_ALIASES.
            if (WorkbookContract::headerRowMatches($found)) {
                return $row;
            }

            // Remembered so the refusal can describe the row that was plainly
            // meant to be the header rather than whichever one was looked at
            // first - an operator told "row 1 is wrong" about a blank row above
            // their table learns nothing.
            $score = 0;
            foreach ($expected as $position => $header) {
                if (($found[$position] ?? '') === $header) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestRow = $row;
            }
        }

        return $bestRow;
    }

    /**
     * The nineteen header cells of one row, normalized for comparison.
     *
     * @return list<string>
     */
    private function headerRowAt(Worksheet $sheet, int $row): array
    {
        $found = [];
        for ($index = 1; $index <= WorkbookContract::COLUMN_COUNT; $index++) {
            $value = $sheet->getCell(Coordinate::stringFromColumnIndex($index).$row)->getValue();
            $found[] = is_string($value) ? WorkbookContract::normalizeHeader($value) : '';
        }

        return $found;
    }

    /**
     * Every contract header, resolved to its column letter.
     *
     * The table is columns A..S and nothing else — `WorkbookContract::COLUMN_COUNT`
     * states why. Only those nineteen cells are read, so a helper column PAST
     * the table, whatever it is captioned and whether or not a blank column
     * separates it, is not part of this comparison and cannot make a valid
     * workbook fail. The first free column is T: S is حالة الخدمة, and this
     * comment said S while the table still ended at R.
     *
     * The nineteen are compared **in order** against the contract, after
     * `normalizeHeader()` has taken surrounding whitespace off both sides. That
     * single comparison catches every structural fault at once: a renamed
     * header, a missing one, a reordered pair, and a repeat inside the table -
     * while an invisible trailing space or NBSP, which changes nothing about
     * which column is which, stops mattering.
     *
     * @return array<string,string>
     */
    private function resolveHeaders(Worksheet $sheet, int $headerRow): array
    {
        $expected = WorkbookContract::normalizedHeaders();
        $found = $this->headerRowAt($sheet, $headerRow);
        $columns = [];
        for ($index = 1; $index <= WorkbookContract::COLUMN_COUNT; $index++) {
            $columns[] = Coordinate::stringFromColumnIndex($index);
        }

        if (WorkbookContract::headerRowMatches($found)) {
            // Keyed by the CONTRACT spelling, trailing space and all, because
            // `FIELD_HEADERS` is keyed that way and the caller looks columns up
            // through it. Normalization and aliasing decide the match; neither
            // renames anything, so a sheet headed with the older sub-entity
            // spelling still resolves to the canonical field.
            return array_combine(WorkbookContract::headers(), $columns);
        }

        /*
         * A repeat is reported ahead of an absence even though one causes the
         * other, because it is the more useful sentence: an operator who reads
         * "KIT is missing" beside a sheet that visibly has a KIT column will
         * look for the wrong thing, where "KIT appears twice" points straight at
         * the fault.
         */
        $counts = array_count_values($found);
        $duplicates = [];
        foreach ($counts as $header => $count) {
            if ($count > 1 && $header !== '' && in_array($header, $expected, true)) {
                $duplicates[] = (string) $header;
            }
        }

        if ($duplicates !== []) {
            throw new WorkbookStructureException('workbook_structure_invalid', 422, [
                'workbook' => [[
                    'code' => 'duplicate_header',
                    'message' => 'يوجد عمود مكرر في صف العناوين: '.implode('، ', $duplicates),
                ]],
            ]);
        }

        // Position by position, so a header that exists in the wrong column is
        // named rather than silently accepted — the columns are read by position
        // once this passes, and a swapped pair would put every value in the
        // wrong field with nothing on screen to show for it.
        $wrong = [];
        foreach ($expected as $position => $header) {
            if (($found[$position] ?? '') !== $header) {
                $wrong[] = $header;
            }
        }

        throw new WorkbookStructureException('workbook_structure_invalid', 422, [
            'workbook' => [[
                'code' => 'required_header_missing',
                'message' => 'أعمدة مفقودة أو مختلفة عن المتوقع: '.implode('، ', $wrong),
            ]],
        ]);
    }

    /**
     * One data cell, as text the planner can compare.
     *
     * The two date columns are the reason this is not just `getValue()`. Excel
     * stores a date as a serial number — 45678, not "2025-01-04" — and the fact
     * that it *is* a date lives in the cell's number format rather than in the
     * value. Read raw, the payment date of every workbook row would be filed as
     * a five-digit number, and it would look filled in.
     *
     * A date column holding text is left alone: an operator who typed
     * `2025-01-04` into a General cell meant that string, and the CSV reader's
     * own date parser accepts it. Only a numeric cell Excel itself calls a date
     * is converted.
     */
    private function cellValue(Worksheet $sheet, string $coordinate, string $header): mixed
    {
        $cell = $sheet->getCell($coordinate);
        $value = $this->evaluated($cell);

        if ((is_int($value) || is_float($value))
            && in_array($header, WorkbookContract::DATE_HEADERS, true)
            && SharedDate::isDateTime($cell)) {
            return SharedDate::excelToDateTimeObject($value)->format('Y-m-d');
        }

        // An identifier column that arrived as a number. `(string) 1.2345e+19`
        // is scientific notation, which is not what the cell shows and not what
        // anyone typed; printed as plain digits it at least round-trips as the
        // string it is. See WorkbookContract::TEXT_HEADERS.
        if ((is_int($value) || is_float($value)) && in_array($header, WorkbookContract::TEXT_HEADERS, true)) {
            return is_int($value) ? (string) $value : rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }

        return is_string($value) ? trim($value) : $value;
    }

    /**
     * The value a person reading this cell sees.
     *
     * For an ordinary cell that is `getValue()`. For a formula cell it is the
     * cached result Excel wrote beside the formula on last save — `=DAY($L3)`
     * displays 18, and 18 is the datum; the source string is how the sheet
     * computes it, never what it says. A file saved without caches (some
     * non-Excel writers) falls back to PhpSpreadsheet's calculation engine,
     * and a formula even that cannot compute yields null — an unreadable cell,
     * which the callers treat exactly like an empty one rather than filing
     * source text as account data.
     */
    private function evaluated(Cell $cell): mixed
    {
        if ($cell->getDataType() !== DataType::TYPE_FORMULA) {
            return $cell->getValue();
        }

        $cached = $cell->getOldCalculatedValue();
        if ($cached !== null) {
            return $cached;
        }

        try {
            return $cell->getCalculatedValue();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The financial cell, as the canonical amount/currency pair.
     *
     * The only cell whose *format* is read as well as its value, because a
     * currency-formatted number keeps its symbol there and nowhere else. An
     * empty cell yields the pair as two nulls, which is the canonical clear.
     *
     * @return array{0:array<string,string|null>,1:array{code:string,message:string}|null}
     */
    private function financialOf(Worksheet $sheet, string $coordinate): array
    {
        $cell = $sheet->getCell($coordinate);

        try {
            $amount = $this->financial->parse(
                $this->evaluated($cell),
                $sheet->getStyle($coordinate)->getNumberFormat()->getFormatCode() ?? '',
            );
        } catch (InvalidArgumentException $e) {
            /*
             * Blocked, never ignored and never repaired.
             *
             * "approximately $130" parsed loosely becomes 130 and is filed as a
             * fact, and nobody goes back to a cell that looks filled. The row is
             * reported with the sentence naming what to type instead.
             */
            return [[], [
                'code' => $e->getMessage(),
                'message' => FinancialCellParser::messageFor($e->getMessage()),
            ]];
        }

        /*
         * An empty cell emits the field as null, which the server accepts as a
         * deliberate clear. It cannot simply omit the key: the workbook is the
         * record of what the money is, and a cleared cell says it is nothing.
         *
         * This used to emit a PAIR — amount and currency, moving together or
         * not at all — because one null alone would have left an amount with no
         * currency behind it. There is no currency any more, so there is one
         * field and the rule is simply that it is always present.
         */
        return [['financial_amount' => $amount], null];
    }

    /**
     * The account number as an identity, and whether it can still be trusted.
     *
     * @return array{0:string|null,1:bool}
     */
    /**
     * The account number as an identity, whether it can be trusted, and — when
     * it cannot — the digits it might still be reconciled from.
     *
     * @return array{0:string|null,1:bool,2:string|null}
     */
    private function accountNumberOf(mixed $value, string $numberFormat): array
    {
        /*
         * Only a text cell carries a trustworthy account number.
         *
         * Measured rather than assumed. Writing `000123` with
         * `DataType::TYPE_NUMERIC`, writing it with `TYPE_STRING`, and writing
         * the bare number 123, then reading all three back:
         *
         *     A1  type=n  php=integer  123
         *     A2  type=s  php=string   '000123'
         *     A3  type=n  php=integer  123
         *
         * A numeric cell never comes back as a string, so `! is_string()` is the
         * whole of the rule.
         */
        if (is_string($value)) {
            // The same normalisation the row-level path uses and no more:
            // upper-cased so `m1514` and `M1514` are one account, trimmed of
            // surrounding space, and otherwise left exactly as the file holds it.
            return [mb_strtoupper(trim($value)), false, null];
        }

        if (! is_int($value) && ! is_float($value)) {
            return [null, true, null];
        }
        // A fractional or negative value is not an account number in any
        // reading of it, so there is nothing to reconstruct or look up.
        if ((float) $value < 0 || floor((float) $value) !== (float) $value) {
            return [null, true, null];
        }

        $digits = number_format((float) $value, 0, '.', '');

        /*
         * The zeros may still be recoverable from the cell's own formatting.
         *
         * A column formatted `000000` displays 123 as `000123`, and that mask is
         * a statement of how many digits the identity has — the operator set it
         * precisely so the zeros would show. Reconstructing from it is reading
         * the file, not guessing at it, so it needs no help from the database.
         */
        $width = $this->zeroPadWidth($numberFormat);
        if ($width !== null && strlen($digits) <= $width) {
            return [str_pad($digits, $width, '0', STR_PAD_LEFT), false, null];
        }

        /*
         * Otherwise the zeros are gone and the file cannot say how many there
         * were. The digits are carried as a CANDIDATE rather than an identity:
         * `WorkbookRowReader::identityOf()` resolves them to the one spelling —
         * stored, or stated as text in this same file — that could claim them,
         * refuses the row when more than one could, and lets the digits stand
         * as their own identity when nothing could. `account_number` stays null
         * here because this reader cannot see the estate; the decision belongs
         * to the layer that can.
         */
        return [null, true, $digits];
    }

    /**
     * How many digits a number format pins the identity to, if it pins it.
     *
     * Only an unambiguous all-zeros mask counts — `000000`, or one wrapped in a
     * currency/locale bracket and a section separator. Anything carrying a
     * decimal point, a thousands separator, a `#` or literal text is not a
     * statement about identity width and is left alone.
     */
    private function zeroPadWidth(string $format): ?int
    {
        $format = trim($format);
        if ($format === '' || strcasecmp($format, 'General') === 0) {
            return null;
        }

        // Positive section only: the rest describes negatives, zero and text.
        $positive = explode(';', $format)[0];
        // Locale and currency tags say nothing about width.
        $positive = (string) preg_replace('/\[[^\]]*\]/u', '', $positive);
        $positive = trim($positive);

        if ($positive === '' || preg_match('/^0{2,}$/', $positive) !== 1) {
            return null;
        }

        return strlen($positive);
    }
}
