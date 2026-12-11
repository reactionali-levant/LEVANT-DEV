<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use Throwable;
use ZipArchive;

/**
 * Writes a one-sheet XLSX a row at a time, holding no more than one row.
 *
 * PhpSpreadsheet keeps every cell of a workbook as an object until it saves,
 * so its memory grows with the row count and the account export died rather
 * than slowing down: +52 MB at 2,000 rows, +91 MB at 5,000, fatal at 3,000
 * rows inside a 128M test process. A cap could only keep that path small,
 * never make it safe, which is the same conclusion the streamed CSV reached.
 *
 * An XLSX is a ZIP of XML parts, and the only large part is the sheet. So rows
 * go straight to a temporary file and `save()` puts the parts together.
 * Nothing here holds more than the row being written, a width per column and
 * one style per colour.
 *
 * No new dependency. `ZipArchive` (ext-zip) is a platform requirement of
 * PhpSpreadsheet, and the provider-billing archive and the extension release
 * build already use it directly; it streams each part from disk, outside PHP's
 * memory limit. PhpSpreadsheet's own helpers do the text normalisation, so a
 * value is written exactly as the previous writer wrote it.
 *
 * ## A cell can never be a formula
 *
 * Every string is written as an inline-string cell (`t="inlineStr"`), and
 * there is no code path that writes `<f>`. An account name of `=HYPERLINK(...)`
 * is text in the file, byte for byte, with nothing prefixed — the XLSX half of
 * `SpreadsheetSafeCell`'s contract, now enforced by the format of the output
 * rather than by a per-cell setting.
 *
 * ## Text is written in its cell, not in a shared-string table
 *
 * A shared-string table lists each DISTINCT string once, and cells refer to
 * it by index. Building one means a map of every distinct value, which grows
 * with the estate — the very thing this class exists to avoid. The first
 * version appended every string once per use instead and declared each one
 * unique, which is not the table the format describes: a status, a
 * classification and a package repeat on nearly every row. An inline string
 * carries its text in the cell itself and needs no table at all. The ZIP
 * compresses the repeats away, and Excel builds a table if the file is saved.
 */
final class StreamedXlsxWriter
{
    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** Excel's own ceiling on a column width, in characters. */
    private const MAX_WIDTH = 255;

    /** @var resource */
    private $cells;

    private int $rowCount = 0;

    private int $columnCount = 0;

    /** @var array<int,int> column index => the longest value written there, in characters */
    private array $widths = [];

    /** @var array<string,int> ARGB colour => its cell-format index */
    private array $fillStyles = [];

    /** @var list<string> */
    private array $letters = [];

    /** The first row's values — the Excel Table's column names. @var ?list<string> */
    private ?array $headers = null;

    private function __construct(private readonly string $cellsPath)
    {
        $cells = fopen($cellsPath, 'wb');
        if ($cells === false) {
            throw new InvalidArgumentException('export_failed');
        }
        $this->cells = $cells;
    }

    public static function open(): self
    {
        $cellsPath = tempnam(sys_get_temp_dir(), 'acc-xlsx-');
        if ($cellsPath === false) {
            throw new InvalidArgumentException('export_failed');
        }

        try {
            return new self($cellsPath);
        } catch (Throwable $e) {
            @unlink($cellsPath);
            throw $e;
        }
    }

    /**
     * Appends one row.
     *
     * A null or empty value leaves its cell out, as PhpSpreadsheet did, unless
     * the cell is filled — a coloured cell is still drawn when it is blank.
     *
     * @param  list<string|int|float|null>  $values
     * @param  array<int,string>  $fills  zero-based column => ARGB colour
     */
    public function addRow(array $values, array $fills = []): void
    {
        $row = ++$this->rowCount;
        $this->columnCount = max($this->columnCount, count($values));
        // The first row is the header — it names the Excel Table's columns.
        if ($this->headers === null) {
            $this->headers = array_map(static fn ($v): string => (string) $v, $values);
        }

        $xml = '<row r="'.$row.'">';
        foreach ($values as $index => $value) {
            $style = isset($fills[$index]) ? $this->fillStyle($fills[$index]) : 0;
            $reference = $this->letter($index).$row;
            $attributes = ' r="'.$reference.'"'.($style === 0 ? '' : ' s="'.$style.'"');

            if ($value === null || $value === '') {
                if ($style !== 0) {
                    $xml .= '<c'.$attributes.'/>';
                }

                continue;
            }

            if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
                // A real number stays a number, written the way PhpSpreadsheet
                // wrote one: a point as the separator, and a float keeps one.
                $number = str_replace(',', '.', (string) $value);
                if (is_float($value) && ! str_contains($number, '.')) {
                    $number .= '.0';
                }
                $xml .= '<c'.$attributes.'><v>'.$number.'</v></c>';
                $this->measure($index, $number);

                continue;
            }

            $xml .= '<c'.$attributes.' t="inlineStr"><is><t xml:space="preserve">'
                .self::text((string) $value).'</t></is></c>';
            $this->measure($index, (string) $value);
        }

        self::put($this->cells, $xml.'</row>');
    }

    /**
     * Writes the workbook to `$path` and removes the working files.
     *
     * On any failure every working file is removed and the exception rethrown.
     * `$path` is the caller's: the export removes it on a failure anywhere, in
     * the rows or here, so it is removed in one place.
     */
    public function save(string $path): void
    {
        $sheetPath = null;
        try {
            fclose($this->cells);

            $sheetPath = $this->assemble($this->sheetHead(), $this->cellsPath, '</sheetData>'.$this->tableParts().'</worksheet>');
            $this->zip($path, $sheetPath);
        } finally {
            if ($sheetPath !== null) {
                @unlink($sheetPath);
            }
            $this->discard();
        }
    }

    /** Removes the working files without writing anything. Safe to call twice. */
    public function discard(): void
    {
        if (is_resource($this->cells)) {
            fclose($this->cells);
        }
        @unlink($this->cellsPath);
    }

    /**
     * Writes all of `$data`, or fails. A short write — a full disk — would
     * otherwise end the XML mid-element and deliver a file Excel cannot open.
     *
     * @param  resource  $handle
     */
    private static function put($handle, string $data): void
    {
        if (fwrite($handle, $data) !== strlen($data)) {
            throw new InvalidArgumentException('export_failed');
        }
    }

    /**
     * A value as XML text, normalised exactly as PhpSpreadsheet's writer did:
     * truncated to Excel's 32,767-character cell limit, line breaks as `\n`,
     * control characters in Excel's `_xHHHH_` form, then escaped. A value that
     * is not valid UTF-8 is repaired rather than allowed to corrupt the file.
     */
    private static function text(string $value): string
    {
        // Each repair only where it can apply: these run once per cell, and
        // nearly every cell needs none of them. A value no longer in bytes
        // than the limit cannot be longer in characters.
        if (strlen($value) > DataType::MAX_STRING_LENGTH || str_contains($value, "\r")) {
            $value = (string) DataType::checkString($value);
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/', $value) === 1) {
            $value = StringHelper::controlCharacterPHP2OOXML(
                str_replace(["\u{FFFE}", "\u{FFFF}"], "\u{FFFD}", $value),
            );
        }

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * The width a column needs, from the longest value in it.
     *
     * Stands in for PhpSpreadsheet's auto-size, which estimated the same thing
     * from the same character counts — it measured text, not rendered glyphs.
     */
    private function measure(int $index, string $value): void
    {
        $longest = str_contains($value, "\n")
            ? max(...array_map('mb_strlen', explode("\n", $value)))
            : mb_strlen($value);
        if ($longest > ($this->widths[$index] ?? 0)) {
            $this->widths[$index] = $longest;
        }
    }

    private function fillStyle(string $argb): int
    {
        // Cell format 0 is the default; each colour after it is one format.
        return $this->fillStyles[$argb] ??= count($this->fillStyles) + 1;
    }

    private function letter(int $index): string
    {
        if (! isset($this->letters[$index])) {
            $letters = '';
            for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
                $letters = chr(65 + ($n - 1) % 26).$letters;
            }
            $this->letters[$index] = $letters;
        }

        return $this->letters[$index];
    }

    private function sheetHead(): string
    {
        $last = $this->columnCount > 0 ? $this->letter($this->columnCount - 1) : 'A';
        $rows = max(1, $this->rowCount);

        $columns = '';
        for ($index = 0; $index < $this->columnCount; $index++) {
            $width = min(self::MAX_WIDTH, ($this->widths[$index] ?? 0) + 3);
            $columns .= '<col min="'.($index + 1).'" max="'.($index + 1).'" width="'.$width.'" customWidth="1"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
            .'<worksheet xmlns="'.self::MAIN.'" xmlns:r="'.self::RELATIONSHIPS.'">'
            .'<dimension ref="A1:'.$last.$rows.'"/>'
            // The table reads right to left, as the page it came from does.
            .'<sheetViews><sheetView rightToLeft="1" workbookViewId="0"/></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="15"/>'
            .($columns === '' ? '' : '<cols>'.$columns.'</cols>')
            .'<sheetData>';
    }

    private function hasTable(): bool
    {
        return $this->headers !== null && $this->columnCount > 0;
    }

    /** The A1:lastColxlastRow range the table (and its filter) cover. */
    private function tableRef(): string
    {
        return 'A1:'.$this->letter($this->columnCount - 1).max(1, $this->rowCount);
    }

    /** The worksheet's reference to the table part (empty when there is none). */
    private function tableParts(): string
    {
        return $this->hasTable() ? '<tableParts count="1"><tablePart r:id="rId1"/></tableParts>' : '';
    }

    /**
     * A real Excel Table over the exported rows: one contiguous table with a
     * header row and a filter covering every row — not a worksheet autofilter
     * and not merely styled cells. Column names are taken from the header row,
     * made unique and non-empty because Excel refuses a table otherwise.
     */
    private function tableXml(): string
    {
        $headers = $this->headers ?? [];
        $seen = [];
        $columns = '';
        for ($index = 0; $index < $this->columnCount; $index++) {
            $name = trim((string) ($headers[$index] ?? ''));
            if ($name === '') {
                $name = 'Column'.($index + 1);
            }
            $key = mb_strtolower($name);
            if (isset($seen[$key])) {
                $name .= ' ('.(++$seen[$key]).')';
            } else {
                $seen[$key] = 1;
            }
            $columns .= '<tableColumn id="'.($index + 1).'" name="'.self::text($name).'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
            .'<table xmlns="'.self::MAIN.'" id="1" name="Accounts" displayName="Accounts" ref="'.$this->tableRef().'" totalsRowShown="0">'
            .'<autoFilter ref="'.$this->tableRef().'"/>'
            .'<tableColumns count="'.$this->columnCount.'">'.$columns.'</tableColumns>'
            .'<tableStyleInfo name="TableStyleMedium2" showFirstColumn="0" showLastColumn="0" showRowStripes="1" showColumnStripes="0"/>'
            .'</table>';
    }

    private function styles(): string
    {
        $fills = '<fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>';
        $formats = '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>';
        foreach (array_keys($this->fillStyles) as $position => $argb) {
            $fills .= '<fill><patternFill patternType="solid"><fgColor rgb="'.$argb.'"/><bgColor indexed="64"/></patternFill></fill>';
            // The two fills every stylesheet must begin with come first, so
            // this colour's fill is two places further along.
            $formats .= '<xf numFmtId="0" fontId="0" fillId="'.($position + 2).'" borderId="0" xfId="0" applyFill="1"/>';
        }
        $count = count($this->fillStyles);

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
            .'<styleSheet xmlns="'.self::MAIN.'">'
            // No theme part is written, so nothing here may refer to one.
            .'<fonts count="1"><font><sz val="11"/><name val="Calibri"/><family val="2"/></font></fonts>'
            .'<fills count="'.($count + 2).'">'.$fills.'</fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="'.($count + 1).'">'.$formats.'</cellXfs>'
            .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            .'</styleSheet>';
    }

    /** Writes `$head`, the whole of `$bodyPath` and `$tail` to a new file, streaming the body. */
    private function assemble(string $head, string $bodyPath, string $tail): string
    {
        $path = tempnam(sys_get_temp_dir(), 'acc-xlsx-');
        if ($path === false) {
            throw new InvalidArgumentException('export_failed');
        }

        $out = fopen($path, 'wb');
        $body = fopen($bodyPath, 'rb');
        try {
            if ($out === false || $body === false) {
                throw new InvalidArgumentException('export_failed');
            }
            self::put($out, $head);
            // Copied through put() rather than stream_copy_to_stream, so a
            // short write here fails the same way as everywhere else.
            while (! feof($body)) {
                $chunk = fread($body, 65536);
                if ($chunk === false) {
                    throw new InvalidArgumentException('export_failed');
                }
                self::put($out, $chunk);
            }
            self::put($out, $tail);
            fclose($body);
            fclose($out);
        } catch (Throwable $e) {
            foreach ([$out, $body] as $handle) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
            @unlink($path);
            throw $e;
        }

        return $path;
    }

    private function zip(string $path, string $sheetPath): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new InvalidArgumentException('export_failed');
        }

        $added = $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                .($this->hasTable() ? '<Override PartName="/xl/tables/table1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.table+xml"/>' : '')
                .'</Types>')
            && $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="'.self::RELATIONSHIPS.'/officeDocument" Target="xl/workbook.xml"/>'
                .'</Relationships>')
            && $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
                .'<workbook xmlns="'.self::MAIN.'" xmlns:r="'.self::RELATIONSHIPS.'">'
                // Named as PhpSpreadsheet named it, so nothing that looked for
                // the sheet by name stops finding it.
                .'<sheets><sheet name="Worksheet" sheetId="1" r:id="rId1"/></sheets>'
                .'</workbook>')
            && $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="'.self::RELATIONSHIPS.'/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="'.self::RELATIONSHIPS.'/styles" Target="styles.xml"/>'
                .'</Relationships>')
            && $zip->addFromString('xl/styles.xml', $this->styles())
            && $zip->addFile($sheetPath, 'xl/worksheets/sheet1.xml')
            // The real Excel Table part and the worksheet's relationship to it.
            && (! $this->hasTable() || (
                $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
                    .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                    .'<Relationship Id="rId1" Type="'.self::RELATIONSHIPS.'/table" Target="../tables/table1.xml"/>'
                    .'</Relationships>')
                && $zip->addFromString('xl/tables/table1.xml', $this->tableXml())
            ));

        // ZipArchive reads the added file only now, in close(), which is why
        // the sheet is deleted after it and not before. A failed close also
        // warns; the false it returns is what is acted on, so the warning is
        // not left to become a second, less useful error.
        if (! $added || ! @$zip->close()) {
            throw new InvalidArgumentException('export_failed');
        }
    }
}
