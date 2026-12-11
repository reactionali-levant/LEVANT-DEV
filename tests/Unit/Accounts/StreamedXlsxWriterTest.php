<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Services\StreamedXlsxWriter;
use DOMDocument;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ZipArchive;

/**
 * The streamed writer produces a workbook a spreadsheet opens and reads back
 * exactly, whatever text an account carries.
 *
 * Read back with PhpSpreadsheet — a separate implementation of the format, not
 * this writer's — and each XML part parsed on its own, because a part that is
 * not well-formed is what makes Excel offer to "repair" a file. The cells are
 * also checked against the structure the format defines: a tolerant reader
 * reads a wrong structure back without complaint, which is how the first
 * version's shared-string table — every entry declared unique, the same status
 * repeated on every row — passed every read-back here.
 */
final class StreamedXlsxWriterTest extends TestCase
{
    /** @var list<string> */
    private array $outputs = [];

    protected function tearDown(): void
    {
        foreach ($this->outputs as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_every_part_is_well_formed_whatever_the_text(): void
    {
        $path = $this->write([['رقم', 'نص'], ['1', $this->hostileText()]]);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $parts = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $parts[] = $name;
            $xml = new DOMDocument;
            $this->assertTrue(@$xml->loadXML((string) $zip->getFromIndex($i)), "[{$name}] is not well-formed XML");
        }
        $zip->close();

        sort($parts);
        $this->assertSame([
            '[Content_Types].xml', '_rels/.rels', 'xl/_rels/workbook.xml.rels',
            'xl/styles.xml', 'xl/tables/table1.xml', 'xl/workbook.xml',
            'xl/worksheets/_rels/sheet1.xml.rels', 'xl/worksheets/sheet1.xml',
        ], $parts);
    }

    public function test_the_workbook_carries_a_real_excel_table_over_all_the_rows(): void
    {
        $path = $this->write([['رقم', 'الباقة', 'التصنيف'], ['1', '100 GB', 'الشمال'], ['M2', 'Local Priority', 'الجنوب']]);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $types = (string) $zip->getFromName('[Content_Types].xml');
        $sheetRels = (string) $zip->getFromName('xl/worksheets/_rels/sheet1.xml.rels');
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $table = (string) $zip->getFromName('xl/tables/table1.xml');
        $zip->close();

        // The content type, the worksheet→table relationship and the worksheet's
        // tablePart reference are all present — a real table, not an autofilter.
        $this->assertStringContainsString('/xl/tables/table1.xml', $types);
        $this->assertStringContainsString('spreadsheetml.table+xml', $types);
        $this->assertStringContainsString('tables/table1.xml', $sheetRels);
        $this->assertStringContainsString('<tableParts count="1"><tablePart r:id="rId1"/></tableParts>', $sheet);
        $this->assertStringNotContainsString('<autoFilter', $sheet, 'the filter belongs to the table, not a worksheet autofilter');

        // The table spans header + both data rows, over all three columns, and
        // its filter covers the same range.
        $this->assertMatchesRegularExpression('/<table[^>]*\bref="A1:C3"/', $table);
        $this->assertStringContainsString('<autoFilter ref="A1:C3"/>', $table);
        $this->assertStringContainsString('<tableColumns count="3">', $table);
        foreach (['رقم', 'الباقة', 'التصنيف'] as $header) {
            $this->assertStringContainsString('name="'.$header.'"', $table);
        }
        // It parses as well-formed XML on its own.
        $doc = new DOMDocument;
        $this->assertTrue(@$doc->loadXML($table));
    }

    public function test_a_header_only_export_still_has_a_valid_one_row_table(): void
    {
        $path = $this->write([['رقم', 'الباقة']]);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $table = (string) $zip->getFromName('xl/tables/table1.xml');
        $zip->close();

        $this->assertMatchesRegularExpression('/\bref="A1:B1"/', $table);
        $this->assertStringContainsString('<tableColumns count="2">', $table);
    }

    public function test_there_is_no_shared_string_table_and_nothing_points_at_one(): void
    {
        $path = $this->write([['حالة', 'حالة'], ['فعال', 'فعال']]);

        $this->assertFalse($this->part($path, 'xl/sharedStrings.xml'), 'the package still has a shared-string table');
        // A relationship or a content type naming a part that is not there is
        // a package Excel repairs.
        foreach (['[Content_Types].xml', 'xl/_rels/workbook.xml.rels', 'xl/workbook.xml', '_rels/.rels'] as $name) {
            $xml = $this->part($path, $name);
            $this->assertIsString($xml, "[{$name}] is missing");
            $this->assertStringNotContainsStringIgnoringCase('sharedStrings', $xml, "[{$name}] still names a shared-string table");
        }
        // The control: the package names its other parts, so the absence above
        // is the table's, not an empty file's.
        $this->assertStringContainsString('/xl/worksheets/sheet1.xml', (string) $this->part($path, '[Content_Types].xml'));
        $this->assertStringContainsString('styles.xml', (string) $this->part($path, 'xl/_rels/workbook.xml.rels'));
    }

    public function test_every_cell_is_an_inline_string_or_a_number_and_none_is_a_formula(): void
    {
        $path = $this->write([
            ['رقم', 'نص', 'عدد'],
            ['0500', '=HYPERLINK("http://attacker.test","x")', 42],
            ['@SUM(A1)', '+1', 1.5],
        ]);
        $sheet = new DOMDocument;
        $sheet->loadXML((string) $this->part($path, 'xl/worksheets/sheet1.xml'));

        // The order the schema requires of a worksheet's children; Excel
        // refuses one out of sequence.
        $this->assertSame(
            ['dimension', 'sheetViews', 'sheetFormatPr', 'cols', 'sheetData', 'tableParts'],
            array_map(fn ($node) => $node->localName, iterator_to_array($sheet->documentElement->childNodes)),
        );
        $this->assertSame(0, $sheet->getElementsByTagName('f')->length, 'a cell was written as a formula');

        $kinds = [];
        foreach ($sheet->getElementsByTagName('c') as $cell) {
            $children = array_map(fn ($node) => $node->localName, iterator_to_array($cell->childNodes));
            if ($cell->getAttribute('t') === 'inlineStr') {
                // The text in the cell itself, in one plain run: <is><t>…</t></is>.
                $this->assertSame(['is'], $children, $cell->getAttribute('r'));
                $runs = array_map(fn ($node) => $node->localName, iterator_to_array($cell->firstChild->childNodes));
                $this->assertSame(['t'], $runs, $cell->getAttribute('r'));
                $this->assertSame('preserve', $cell->firstChild->firstChild->getAttribute('xml:space'));
                $kinds[$cell->getAttribute('r')] = 'text';
            } else {
                $this->assertFalse($cell->hasAttribute('t'), $cell->getAttribute('r').' has a type no reader expects');
                $this->assertSame(['v'], $children, $cell->getAttribute('r'));
                $this->assertTrue(is_numeric($cell->textContent), $cell->getAttribute('r'));
                $kinds[$cell->getAttribute('r')] = 'number';
            }
        }

        $this->assertSame([
            'A1' => 'text', 'B1' => 'text', 'C1' => 'text',
            'A2' => 'text', 'B2' => 'text', 'C2' => 'number',
            'A3' => 'text', 'B3' => 'text', 'C3' => 'number',
        ], $kinds);
    }

    public function test_a_value_repeated_on_every_row_reads_back_in_every_cell(): void
    {
        // The export's real shape: a status, a classification and a package
        // repeat down the sheet, beside values that do not.
        $rows = [['الرقم', 'الحالة', 'التصنيف', 'الباقة']];
        for ($i = 1; $i <= 60; $i++) {
            $rows[] = [(string) (1000 + $i), $i % 3 === 0 ? 'إيقاف مؤقت' : 'فعال', 'شركة الشام', 'غير محدود'];
        }

        $path = $this->write($rows);
        $sheet = IOFactory::load($path)->getActiveSheet();

        $this->assertSame($rows, $sheet->toArray());
        // Each cell carries its own copy, so nothing refers to another cell's text.
        $xml = (string) $this->part($path, 'xl/worksheets/sheet1.xml');
        $this->assertSame(60, substr_count($xml, '<t xml:space="preserve">شركة الشام</t>'));
        $this->assertSame(40, substr_count($xml, '<t xml:space="preserve">فعال</t>'));
        $this->assertSame(61 * 4, substr_count($xml, 't="inlineStr"'));
    }

    public function test_text_reads_back_as_written(): void
    {
        $values = [
            'markup' => 'a & b < c > d "e" \'f\'',
            'arabic' => 'شركة الشام — مدرسة الزهور',
            'marks' => "\u{200F}RTL\u{200E} and 😀",
            'spaces' => '  padded  ',
            'tabs' => "\tindented\t",
            'formula' => '=HYPERLINK("http://attacker.test","x")',
            'zeros' => '0500',
            'control' => "bell\x07here",
            'newline' => "one\ntwo",
        ];
        $sheet = $this->sheet([array_keys($values), array_values($values)]);

        foreach (array_values($values) as $index => $expected) {
            $cell = $sheet->getCell([$index + 1, 2]);
            // An inline string reads back as text of type inlineStr — never a
            // number, never a formula.
            $this->assertSame($expected, $cell->getValueString(), 'column '.array_keys($values)[$index]);
            $this->assertSame(DataType::TYPE_INLINE, $cell->getDataType());
        }
    }

    public function test_text_is_normalised_as_the_previous_writer_normalised_it(): void
    {
        $path = $this->write([[
            "line\r\nbreak",
            "bad \xC3\x28 utf8",
            str_repeat('ق', 40000),
        ]]);
        $sheet = IOFactory::load($path)->getActiveSheet();

        // A CRLF is stored as LF, invalid UTF-8 is repaired rather than
        // corrupting the file, and a value past Excel's cell limit is cut there.
        $this->assertSame("line\nbreak", $sheet->getCell('A1')->getValueString());
        $this->assertSame("bad \u{FFFD}( utf8", $sheet->getCell('B1')->getValueString());
        $this->assertSame(32767, mb_strlen($sheet->getCell('C1')->getValueString()));

        // Asserted on the stored part as well. PhpSpreadsheet's reader applies
        // the same two repairs as it loads, and XML parsing folds CRLF into LF,
        // so read back alone those two would pass whether or not the file
        // needed them — and Excel is not PhpSpreadsheet.
        $cells = (string) $this->part($path, 'xl/worksheets/sheet1.xml');
        $this->assertStringNotContainsString("\r", $cells);
        $this->assertStringContainsString('<t xml:space="preserve">'.str_repeat('ق', 32767).'</t>', $cells);
    }

    public function test_numbers_stay_numbers_and_blanks_stay_blank(): void
    {
        $sheet = $this->sheet([[42, 1.5, null, '', 'after']]);

        $this->assertSame(42, $sheet->getCell('A1')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('A1')->getDataType());
        $this->assertSame(1.5, $sheet->getCell('B1')->getValue());
        $this->assertFalse($sheet->cellExists('C1'));
        $this->assertFalse($sheet->cellExists('D1'));
        $this->assertSame('after', $sheet->getCell('E1')->getValueString());
    }

    public function test_the_sheet_reads_right_to_left_and_fills_exactly_the_cells_asked(): void
    {
        $sheet = $this->sheet([
            ['header', 'header'],
            ['filled', 'plain', null],
        ], [1 => [0 => 'FFBF8F00', 2 => 'FF00B050']]);

        $this->assertTrue($sheet->getRightToLeft());
        $this->assertSame(Fill::FILL_SOLID, $sheet->getStyle('A2')->getFill()->getFillType());
        $this->assertSame('FFBF8F00', $sheet->getStyle('A2')->getFill()->getStartColor()->getARGB());
        $this->assertSame(Fill::FILL_NONE, $sheet->getStyle('B2')->getFill()->getFillType());
        // A filled cell is drawn even when it holds nothing.
        $this->assertSame('FF00B050', $sheet->getStyle('C2')->getFill()->getStartColor()->getARGB());
        $this->assertSame(Fill::FILL_NONE, $sheet->getStyle('A1')->getFill()->getFillType());
    }

    public function test_columns_are_sized_to_their_longest_value(): void
    {
        $sheet = $this->sheet([['id', 'notes'], ['1', str_repeat('ملاحظة ', 10)]]);

        $this->assertGreaterThan(
            $sheet->getColumnDimension('A')->getWidth() * 4,
            $sheet->getColumnDimension('B')->getWidth(),
        );
    }

    public function test_no_working_file_outlives_a_save_or_a_discard(): void
    {
        $before = $this->workingFiles();

        $discarded = StreamedXlsxWriter::open();
        $discarded->addRow(['a']);
        $discarded->discard();
        $discarded->discard();
        $this->assertSame($before, $this->workingFiles(), 'discard() left a working file');

        $this->write([['a'], ['b']]);
        $this->assertSame($before, $this->workingFiles(), 'save() left a working file');
    }

    public function test_a_save_that_fails_removes_everything_and_says_so(): void
    {
        // Every part is assembled before the archive is opened, so a save
        // that fails at the archive has the most working files to lose.
        $before = $this->workingFiles();
        $writer = StreamedXlsxWriter::open();
        $writer->addRow(['a']);

        try {
            $writer->save(sys_get_temp_dir().'/no-such-directory-'.bin2hex(random_bytes(4)).'/out.xlsx');
            $this->fail('a save that could not write was reported as done');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('export_failed', $e->getMessage());
        }

        $this->assertSame($before, $this->workingFiles(), 'a failed save left a working file');
    }

    public function test_a_write_the_disk_refused_is_an_error_not_a_shorter_file(): void
    {
        // Every byte the writer produces goes through one guarded write. A
        // short write — a full disk — must stop the export; ignored, it ends
        // the XML mid-element and delivers a file Excel cannot open. The disk
        // cannot be filled from a test, so the guard is driven directly, with
        // a handle that refuses every write.
        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx-test-');
        $this->outputs[] = $path;
        $readOnly = fopen($path, 'rb');
        $put = new ReflectionMethod(StreamedXlsxWriter::class, 'put');

        try {
            @$put->invoke(null, $readOnly, '<row r="1"/>');
            $this->fail('a refused write was taken as written');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('export_failed', $e->getMessage());
        } finally {
            fclose($readOnly);
        }
    }

    /**
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array<int,array<int,string>>  $fills  row index => column => ARGB
     */
    private function write(array $rows, array $fills = []): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx-test-');
        $this->outputs[] = $path;

        $writer = StreamedXlsxWriter::open();
        foreach ($rows as $index => $row) {
            $writer->addRow($row, $fills[$index] ?? []);
        }
        $writer->save($path);

        return $path;
    }

    /** One part of the package as stored, or false when the package has no such part. */
    private function part(string $path, string $name): string|false
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $contents = $zip->getFromName($name);
        $zip->close();

        return $contents;
    }

    /**
     * @param  list<list<string|int|float|null>>  $rows
     * @param  array<int,array<int,string>>  $fills
     */
    private function sheet(array $rows, array $fills = []): Worksheet
    {
        return IOFactory::load($this->write($rows, $fills))->getActiveSheet();
    }

    /** Every character class that has broken an XML writer somewhere. */
    private function hostileText(): string
    {
        return "<&>\"' \x01\x08\x0B\x0C\x1F \u{FFFE}\u{FFFF} \xC3\x28 \r\n\t ]]> <![CDATA[ x ]]> 😀 \u{202E}";
    }

    /** @return list<string> */
    private function workingFiles(): array
    {
        $files = glob(sys_get_temp_dir().'/acc-xlsx-*') ?: [];
        sort($files);

        return $files;
    }
}
