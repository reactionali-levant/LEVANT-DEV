<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Services\ExcelSync\ExcelAccountSyncService;
use App\Modules\Accounts\Services\SmartImport\Workbook\WorkbookContract;
use PHPUnit\Framework\TestCase;

/**
 * The VBA pack, asserted as a contract rather than trusted as a folder.
 *
 * `integrations/levent-excel-sync/` is source code that runs inside somebody's
 * Excel on a laptop. Nothing here can execute it — that is done by hand against
 * a disposable copy — but almost every way this pack has broken has been a
 * TEXTUAL disagreement that a reader could have caught: a header spelled one
 * way in PHP and another in VBA, a module added to the pack and forgotten in
 * the installer, a UserForm shipped without the `.frx` that holds its controls.
 *
 * Those are exactly what this file checks. It is deliberately blunt: it reads
 * the .bas, .frm and .ps1 files as text and compares them to the PHP contracts
 * they have to agree with.
 *
 * ## The defect that made it worth writing
 *
 * رمز الأمين was inserted at column B, moving every column to its right one
 * place. The sync survived that untouched because it finds every column by its
 * header. The pasted-report macro did not: it addressed cells by physical
 * position, so it would have written the account name into النوع and the serial
 * into اسم الحساب, silently, into real accounts. Its destinations now come from
 * the same header mapping, and the test below is what keeps them there.
 */
final class LeventVbaPackContractTest extends TestCase
{
    /** Modules the installer must import, in the order it imports them. */
    private const MODULES = [
        'LeventText', 'LeventJson', 'LeventFinancial', 'LeventCredentialStore',
        'LeventApiClient', 'LeventAccountMapper', 'LeventSync', 'LeventReport',
        'LeventReferenceData',
    ];

    private static function pack(string $relative = ''): string
    {
        return dirname(__DIR__, 3).'/integrations/levent-excel-sync'.($relative === '' ? '' : '/'.$relative);
    }

    private static function read(string $relative): string
    {
        $path = self::pack($relative);
        self::assertFileExists($path, "pack file missing: {$relative}");

        // The modules are written in the ANSI codepage Excel exports them in;
        // every character this file inspects is ASCII, so reading raw is right.
        return (string) file_get_contents($path);
    }

    /**
     * `LeventU("0627 0644 ...")` back into the string it produces.
     *
     * The pack spells Arabic as code points because a .bas is written and read
     * in the machine's ANSI codepage, which destroys Arabic on the way through.
     * That makes the headers unreadable to a human and — until this test —
     * uncheckable against the server contract they must match exactly.
     */
    private static function decodeLeventU(string $codePoints): string
    {
        $out = '';
        foreach (preg_split('/\s+/', trim($codePoints)) ?: [] as $point) {
            if ($point === '') {
                continue;
            }
            $out .= mb_chr((int) hexdec($point), 'UTF-8');
        }

        return $out;
    }

    /**
     * The mapper's header map, in insertion order: api field => workbook header.
     *
     * @return array<string,string>
     */
    private static function mapperHeaders(): array
    {
        $source = self::read('modules/LeventAccountMapper.bas');
        preg_match_all('/^\s*Map\.Add\s+"([a-z_]+)",\s*(?:LeventU\("([0-9A-F ]+)"\)|"([^"]*)")/m', $source, $matches, PREG_SET_ORDER);

        $result = [];
        foreach ($matches as $match) {
            $result[$match[1]] = ($match[2] ?? '') !== ''
                ? self::decodeLeventU($match[2])
                : $match[3];
        }

        return $result;
    }

    // -- the column contract --------------------------------------------------

    public function test_the_mapper_carries_the_ameen_header_and_carries_it_first(): void
    {
        $headers = self::mapperHeaders();

        $this->assertSame('رمز الأمين', $headers['ameen_code'] ?? null);
        $this->assertSame('ameen_code', array_key_first($headers), 'رمز الأمين is column B, so it is mapped first');
    }

    /**
     * The workbook order, VBA and PHP, column for column.
     *
     * الرقم is prepended because the mapper deliberately does not map it: it is
     * the row SELECTOR, not a field, and giving it a payload key is how a client
     * would come to think it may rewrite an account number.
     *
     * Compared exactly, every column, with no exception.
     *
     * There used to be one: the business renamed the sub-entity column to
     * `الجهة الفرعية`, the VBA accepted it from that day, and `WorkbookContract`
     * still named only the older `مكان التوزيع` — so the very workbook the sync
     * button writes to was refused by the web importer as
     * `workbook_structure_invalid`. Two Excel surfaces disagreeing about whether
     * a correct file is correct is not a tolerance; it is a bug with a tolerance
     * in front of it. There is one canonical spelling now and the old one is an
     * explicit alias, so this comparison has nothing left to excuse.
     */
    public function test_the_vba_and_php_column_orders_are_the_same_workbook(): void
    {
        $vba = array_merge(['الرقم'], array_values(self::mapperHeaders()));
        $php = WorkbookContract::headers();

        $this->assertSame(
            count($php),
            count($vba),
            'the two sides describe a different number of columns',
        );

        foreach ($php as $index => $expected) {
            $this->assertSame(
                WorkbookContract::normalizeHeader($expected),
                WorkbookContract::normalizeHeader($vba[$index]),
                "column {$index} disagrees between VBA and PHP",
            );
        }
    }

    /**
     * The property that matters to an operator: a workbook the SYNC accepts is
     * a workbook the IMPORTER accepts.
     *
     * Built from the VBA's own header list — every spelling the mapper resolves,
     * including the legacy sub-entity one it has always taken — and put through
     * the importer's structure check. Nineteen columns, in order.
     *
     * This is the regression that shipped: the two surfaces read the same
     * physical file and disagreed about whether it was the account workbook.
     */
    public function test_every_header_row_the_vba_accepts_is_accepted_by_the_importer(): void
    {
        $canonical = array_map(
            WorkbookContract::normalizeHeader(...),
            array_merge(['الرقم'], array_values(self::mapperHeaders())),
        );

        $this->assertTrue(
            WorkbookContract::headerRowMatches($canonical),
            'the importer refuses the header row the VBA mapper resolves',
        );

        // And with the sub-entity column under its older spelling, which the VBA
        // accepts through LeventPlaceHeaderLegacy.
        $legacy = $canonical;
        $legacy[array_search('الجهة الفرعية', $canonical, true)] = 'مكان التوزيع';

        $this->assertTrue(
            WorkbookContract::headerRowMatches($legacy),
            'the importer refuses a header row the VBA accepts under the legacy sub-entity spelling',
        );

        // The control: aliasing is per-column and does not make the check lax.
        $renamed = $canonical;
        $renamed[array_search('KIT', $canonical, true)] = 'KITS';
        $this->assertFalse(WorkbookContract::headerRowMatches($renamed), 'a renamed column must still be refused');

        $short = $canonical;
        array_pop($short);
        $this->assertFalse(WorkbookContract::headerRowMatches($short), 'a missing column must still be refused');

        $reordered = $canonical;
        [$reordered[2], $reordered[3]] = [$reordered[3], $reordered[2]];
        $this->assertFalse(WorkbookContract::headerRowMatches($reordered), 'a reordered row must still be refused');
    }

    public function test_the_vba_accepts_both_sub_entity_spellings_and_the_contract_names_the_canonical_one(): void
    {
        $mapper = self::read('modules/LeventAccountMapper.bas');

        // Both spellings live in the VBA, as functions rather than literals.
        $this->assertStringContainsString('LeventPlaceHeaderCurrent', $mapper);
        $this->assertStringContainsString('LeventPlaceHeaderLegacy', $mapper);

        // And the contract names the current one, with the old one as an alias.
        $this->assertSame('source_distribution_place', WorkbookContract::FIELD_HEADERS['الجهة الفرعية']);
        $this->assertContains('الجهة الفرعية', WorkbookContract::headers());
        $this->assertNotContains('مكان التوزيع', WorkbookContract::headers());
        $this->assertSame(['مكان التوزيع'], WorkbookContract::HEADER_ALIASES['الجهة الفرعية']);
    }

    /**
     * The accounts sheet's two names are one contract in two languages. The
     * VBA resolved «الصفحة الرئيسية» and «عام» from the rename on, while the
     * web importer knew only «عام» and refused the live workbook (ACC-04).
     */
    public function test_the_vba_and_the_importer_accept_the_same_two_sheet_names(): void
    {
        $mapper = self::read('modules/LeventAccountMapper.bas');
        $name = static function (string $function) use ($mapper): string {
            preg_match('/Function '.$function.'\(\) As String\s+'.$function.' = LeventU\("([0-9A-F ]+)"\)/', $mapper, $match);

            return isset($match[1]) ? self::decodeLeventU($match[1]) : '';
        };

        $this->assertSame(
            [$name('LeventSheetNameCurrent'), $name('LeventSheetNameLegacy')],
            WorkbookContract::SHEETS,
            'the importer and the VBA disagree about the accounts sheet',
        );
        $this->assertSame(['الصفحة الرئيسية', 'عام'], WorkbookContract::SHEETS);
    }

    public function test_the_old_report_macro_name_still_works(): void
    {
        /*
         * Data Entry types `ShowUserForm` into Alt+F8 without reading the list —
         * it is what the macro was called for years before it was adopted into
         * this pack. Renaming it was right for the source and wrong for them.
         *
         * A wrapper, and the assertions are that it IS one: it calls the
         * canonical entry point and contains nothing else, so there is one
         * implementation and the alias cannot slowly become a second.
         */
        $source = self::read('modules/LeventReport.bas');

        $this->assertStringContainsString('Public Sub ShowUserForm()', $source);

        $body = substr($source, (int) strpos($source, 'Public Sub ShowUserForm()'));
        $body = substr($body, 0, (int) strpos($body, 'End Sub'));

        $this->assertStringContainsString('LeventReportShow', $body);
        // No parsing, no form, no logic of its own.
        $this->assertStringNotContainsString('LeventReportApply', $body);
        $this->assertStringNotContainsString('.Show', $body);
        $this->assertLessThan(4, substr_count(trim($body), '
'), 'the wrapper must stay one line');
    }

    public function test_every_payload_field_the_workbook_sends_is_one_the_server_writes(): void
    {
        $source = self::read('modules/LeventSync.bas');
        preg_match_all('/^\s*Map\.Add\s+"([a-z_]+)",\s*"([a-z_]+)"/m', $source, $matches, PREG_SET_ORDER);

        $sent = [];
        foreach ($matches as $match) {
            $sent[$match[1]] = $match[2];
        }

        $this->assertSame('ameen_code', $sent['ameen_code'] ?? null);

        $accepted = array_merge(
            array_keys(ExcelAccountSyncService::WRITABLE),
            array_keys(ExcelAccountSyncService::HIERARCHY_FIELDS),
        );
        foreach ($sent as $workbookField => $apiField) {
            $this->assertContains(
                $apiField,
                $accepted,
                "the workbook sends `{$apiField}` (from `{$workbookField}`) and the server would ignore it",
            );
        }
    }

    // -- the identifier must never take a numeric path ------------------------

    public function test_the_ameen_cell_is_read_as_text_and_never_converted(): void
    {
        $source = self::read('modules/LeventAccountMapper.bas');

        $this->assertStringContainsString('Private Function ReadTextValue', $source);
        $this->assertMatchesRegularExpression(
            '/LEVENT_AMEEN_FIELD Then.*?ReadTextValue\(/s',
            $source,
            'the Ameen branch must read through ReadTextValue',
        );

        // The conversions that would turn 00012345 into 12345.
        $body = (string) preg_replace('/^\s*\x27.*$/m', '', substr(
            $source,
            (int) strpos($source, 'Private Function ReadTextValue'),
        ));
        $body = substr($body, 0, (int) strpos($body, 'End Function'));
        foreach (['CLng(', 'CInt(', 'CDbl(', 'Val('] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $body, "ReadTextValue must not call {$forbidden}");
        }
    }

    public function test_the_pack_can_format_the_ameen_column_as_text(): void
    {
        $source = self::read('modules/LeventAccountMapper.bas');

        $this->assertStringContainsString('Public Function LeventEnsureAmeenTextFormat', $source);
        $this->assertStringContainsString('Public Function LeventEnsureAmeenColumn', $source);
        $this->assertStringContainsString('NumberFormat = "@"', $source);
    }

    // -- the adopted report macro ---------------------------------------------

    /**
     * @return array<string,string> report key => mapper field
     */
    private static function reportDestinations(): array
    {
        $source = self::read('modules/LeventReport.bas');
        $block = substr($source, (int) strpos($source, 'Private Function LeventReportDestinations'));
        $block = substr($block, 0, (int) strpos($block, 'End Function'));

        preg_match_all('/^\s*Map\.Add\s+(KEY_[A-Z_]+),\s*"([a-z_]+)"/m', $block, $matches, PREG_SET_ORDER);

        $constants = [];
        preg_match_all('/^Private Const (KEY_[A-Z_]+) As String = "([A-Z_]+)"/m', $source, $constMatches, PREG_SET_ORDER);
        foreach ($constMatches as $match) {
            $constants[$match[1]] = $match[2];
        }

        $result = [];
        foreach ($matches as $match) {
            $result[$constants[$match[1]]] = $match[2];
        }

        return $result;
    }

    /**
     * Every report field lands in the column it has always landed in.
     *
     * This is the table the inserted column could have silently rewritten, so it
     * is written out in full rather than derived. Two entries look wrong and are
     * not, and both are the original macro's behaviour preserved exactly:
     * ACCOUNT_ID is the provider's ACC-* identifier and belongs in ACC, not in
     * الرقم; and FINANCIAL_STATUS carries "<plan> - <price>", which is the shape
     * القيمة المالية parses, not the payment state in الحالة المالية.
     */
    public function test_every_report_key_still_maps_to_its_own_semantic_column(): void
    {
        $this->assertSame([
            'ACCOUNT_NAME' => 'account_name',
            'DEVICE_SN' => 'device_serial_number',
            'DEVICE_KIT' => 'device_kit',
            'DEVICE_UT' => 'device_ut_identifier',
            'ACCOUNT_ID' => 'acc_identifier',
            'FINANCIAL_STATUS' => 'financial_amount',
            'BILLING' => 'billing_account',
            'STATUS' => 'service_status',
            'DUE_DATE' => 'due_date',
        ], self::reportDestinations());
    }

    public function test_the_report_never_writes_the_ameen_column(): void
    {
        // The Levant OPS report has no Ameen field and must not invent one:
        // this is Finance data, entered on the website or in the workbook.
        $this->assertNotContains('ameen_code', self::reportDestinations());
        $this->assertArrayNotHasKey('AMEEN_CODE', self::reportDestinations());
        $this->assertStringNotContainsString('AMEEN_CODE', self::read('modules/LeventReport.bas'));
    }

    public function test_every_report_destination_is_a_field_the_mapper_resolves(): void
    {
        $resolvable = array_keys(self::mapperHeaders());

        foreach (self::reportDestinations() as $reportKey => $field) {
            $this->assertContains(
                $field,
                $resolvable,
                "{$reportKey} writes to `{$field}`, which the mapper cannot resolve to a column",
            );
        }
    }

    /**
     * The whole point of adopting this macro: no physical column numbers.
     *
     * A literal `Cells(row, 12)` or `ListColumns(17)` is the defect that made
     * inserting a column dangerous. Row numbers and single-cell offsets are
     * fine and are not what this looks for.
     */
    public function test_the_report_addresses_no_column_by_its_position(): void
    {
        $source = self::read('modules/LeventReport.bas');
        $code = (string) preg_replace('/^\s*\x27.*$/m', '', $source);

        $this->assertDoesNotMatchRegularExpression(
            '/ListColumns\(\s*\d+\s*\)/',
            $code,
            'a table column addressed by number',
        );
        $this->assertDoesNotMatchRegularExpression(
            '/Cells\([^,)]+,\s*\d+\s*\)/',
            $code,
            'a cell addressed by a literal column number',
        );
        // And it must get its columns from the one authority.
        $this->assertStringContainsString('LeventMapperColumns(', $code);
    }

    public function test_a_report_value_that_looks_like_a_formula_is_written_as_text(): void
    {
        $source = self::read('modules/LeventReport.bas');

        $this->assertMatchesRegularExpression(
            '/If Left\$\(Value, 1\) = "=" Then/',
            $source,
            'a value beginning with = must not be stored as a formula',
        );
    }

    public function test_the_report_parser_is_key_driven_not_positional(): void
    {
        $source = self::read('modules/LeventReport.bas');

        // Fields are found by name anywhere in the block, so a reordered report,
        // a missing optional key and an unknown extra key are all harmless.
        $this->assertStringContainsString('Prefix = FieldName & ":"', $source);
        $this->assertStringContainsString('Left$(Line, Len(Prefix)) = Prefix', $source);
        // Only the FIRST colon separates: a value may contain more.
        $this->assertStringContainsString('Mid$(Line, Len(Prefix) + 1)', $source);
    }

    // -- creating the branches a selection names ------------------------------

    /**
     * The workflow is preview -> confirm -> apply, and the confirmation is not
     * a formality.
     *
     * Creating master data on sight is the failure this exists to avoid:
     * `shirkat al-shama'l` is a typo, and a sync that created it would file
     * accounts under a branch nobody meant. So the module must call preview,
     * must put a cancellable dialog between preview and apply, and must not
     * reach apply by any other route.
     */
    public function test_reference_data_is_never_created_without_a_confirmation(): void
    {
        $source = self::read('modules/LeventReferenceData.bas');

        $this->assertStringContainsString('LeventApiReferenceDataPreview(', $source);
        $this->assertStringContainsString('LeventApiReferenceDataApply(', $source);

        // Exactly one call to apply, and it is downstream of a cancellable
        // dialog. Two would mean a path that skips the question.
        $this->assertSame(1, substr_count($source, 'LeventApiReferenceDataApply('));
        $this->assertMatchesRegularExpression(
            '/vbOKCancel.*?<>\s*vbOK.*?LeventApiReferenceDataApply\(/s',
            $source,
            'apply must be reachable only past a cancellable confirmation',
        );
    }

    public function test_the_reference_workflow_asks_the_server_rather_than_deciding(): void
    {
        $source = self::read('modules/LeventReferenceData.bas');

        // No second matching engine in VBA: no name normalisation, no existence
        // checks, no parent inference. It reads three cells and posts them.
        foreach (['name_normalized', 'Classification.Find', 'LCase$(Classification)'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }

        // And it reuses the sync's selection rule rather than copying it - the
        // hidden-row exclusion there is a production fix.
        $this->assertStringContainsString('LeventSelectedAccountRows(', $source);
    }

    public function test_the_reference_workflow_reads_only_the_three_hierarchy_columns(): void
    {
        $source = self::read('modules/LeventReferenceData.bas');
        $resolvable = array_keys(self::mapperHeaders());

        foreach (['classification_name', 'entity_name', 'distribution_place_name'] as $field) {
            $this->assertContains($field, $resolvable, "the mapper cannot resolve {$field}");
            $this->assertStringContainsString('"'.$field.'"', $source);
        }

        // It creates branches, never accounts. The account number is the row
        // selector for the SYNC and has no business in this payload.
        $this->assertStringNotContainsString('"account_number"', $source);
        $this->assertStringNotContainsString('__account_number', $source);
    }

    public function test_the_reference_button_has_its_own_macro_in_the_installer(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        $this->assertStringContainsString("ReferenceMacro = 'LeventCreateMissingReferenceData'", $installer);
        $this->assertStringContainsString("ReferenceButtonName = 'LeventReferenceButton'", $installer);

        /*
         * Each button is found by the macro it calls.
         *
         * The old code re-bound ANY shape whose OnAction mentioned "Levent" to
         * the sync macro. With one button that was a useful tolerance; with two
         * it would point the reference-data button at the sync on the next run,
         * and an operator pressing the reference-data button would silently
         * sync accounts instead.
         */
        $this->assertStringContainsString('Set-LeventButton', $installer);
        // The old catch-all binding, gone: it pointed every Levent button at
        // the sync macro, which with two buttons is a silent mis-bind.
        $this->assertStringNotContainsString('$found += $shape', $installer);
    }

    // -- the compile canary, and the buttons ----------------------------------

    /**
     * Every shipped module is named in the whole-project compile canary.
     *
     * `LeventCompileCheck` is only as good as its list. A module missing from it
     * is a module the compiler is never asked about — which is exactly how
     * `LeventApiClient` shipped unable to compile while the installer printed
     * "self-check ok": VBA compiles on demand, and nothing invoked it.
     */
    public function test_the_compile_canary_names_every_shipped_module(): void
    {
        $canary = self::read('modules/LeventText.bas');
        $body = substr($canary, (int) strpos($canary, 'Public Function LeventCompileCheck'));
        $body = substr($body, 0, (int) strpos($body, 'End Function'));

        $this->assertStringContainsString('If False Then', $body, 'the canary must compile without executing');

        foreach (self::MODULES as $module) {
            if ($module === 'LeventText') {
                continue; // the canary's own module
            }
            $this->assertStringContainsString(
                "' {$module}",
                $body,
                "{$module} is not referenced by LeventCompileCheck, so the compiler is never asked about it",
            );
        }

        // The module the regression was in, named explicitly.
        $this->assertStringContainsString('LeventApiReferenceDataPreview(', $body);
        $this->assertStringContainsString('LeventApiSyncRows(', $body);
    }

    public function test_the_installer_gates_on_the_whole_project_compiling(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        // `LeventSelfCheck` alone returned "levent-vba-ok" from a workbook whose
        // LeventApiClient could not compile. Both gates now run, and the second
        // is the one that means something.
        $this->assertStringContainsString("Run('LeventSelfCheck')", $installer);
        $this->assertStringContainsString("Run('LeventCompileCheck')", $installer);
        $this->assertStringContainsString('levent-compile-ok', $installer);
    }

    /**
     * Two buttons, two macros, and neither may be assumed.
     *
     * The owner installed a package that printed "button created" and produced
     * no visible button. Printing is not verifying, so the installer now counts
     * the shapes bound to each macro and throws if the answer is not exactly
     * one, visible, and distinct.
     */
    public function test_the_installer_verifies_both_buttons_after_creating_them(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        // Each button is resolved by NAME and then judged on its own. This
        // replaced "collect every shape, then count the ones whose OnAction
        // matches" — see the COM test below for why that shape of check could
        // not survive a worksheet in daily use. What is asserted is unchanged:
        // present, visible, bound to the right macro, and not the same shape.
        $this->assertStringContainsString('$syncVerify = Get-LeventShapeNamed $sheet $ButtonName', $installer);
        $this->assertStringContainsString('$refVerify = Get-LeventShapeNamed $sheet $ReferenceButtonName', $installer);
        $this->assertStringContainsString('is not on the sheet after install', $installer);
        $this->assertStringContainsString('$syncAction -ne $Macro', $installer);
        $this->assertStringContainsString('$refAction -ne $ReferenceMacro', $installer);
        $this->assertStringContainsString("throw 'the sync button is hidden'", $installer);
        $this->assertStringContainsString("throw 'the reference-data button is hidden'", $installer);
        $this->assertStringContainsString("throw 'both macros are bound to the same shape'", $installer);

        // Duplicates are still refused — that check survived the rewrite, it
        // just counts through `.OnAction` alone now.
        $this->assertStringContainsString('shapes call {1}; exactly one must', $installer);

        // Visibility is set, not hoped for: a hidden shape is the failure the
        // operator reports as "the button is missing".
        $this->assertStringContainsString('.Visible = $true', $installer);
    }

    /**
     * Reading a shape that is not ours must not be able to fail the install.
     *
     * The owner's run replaced every module, compiled the project and re-bound
     * both buttons, and then died:
     *
     *     INSTALL FAILED.
     *     You cannot call a method on a null-valued expression.
     *
     * The post-install check walked every shape on the sheet and read
     * `TopLeftCell.Address(0,0)` off each one. One shape on that worksheet —
     * not one of ours — reports no anchor cell, and `.Address()` is a method
     * call, so it threw. `.Name` and `.Visible` are property reads and yield
     * null quietly, which is exactly why the loop twenty lines earlier walked
     * the same collection and survived: it never asked a question that could
     * throw. A cosmetic value nobody verifies took down a correct install.
     *
     * The anchor is still printed — an operator wants to know where to look —
     * but only through a guard, and it decides nothing.
     */
    public function test_the_installer_never_dereferences_a_shape_anchor_unguarded(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        // The defect was the CHAIN: `$shape.TopLeftCell.Address(0,0)` in one
        // expression, with nothing between the null and the method call. Every
        // read now lands in a local that is null-checked first, so the count of
        // reads is not the invariant — the absence of a chain is.
        $this->assertSame(
            0,
            preg_match_all('/\$\w+\.TopLeftCell\./', $installer),
            'A chained TopLeftCell dereference is what killed the install; assign it to a local and null-check it.',
        );
        $this->assertSame(
            2,
            preg_match_all('/\$cell = \$shape\.TopLeftCell/', $installer),
            'Both TopLeftCell reads belong in the guarded helpers.',
        );
        $this->assertMatchesRegularExpression(
            '/function Get-LeventCellAddress\([^)]*\)\s*\{.*?catch\s*\{\s*return\s*\S\?\S\s*\}/s',
            $installer,
            'Get-LeventCellAddress must answer with a placeholder rather than throw.',
        );
        $this->assertMatchesRegularExpression(
            '/\$cell = \$shape\.TopLeftCell\s*\R\s*if \(\$null -eq \$cell\) \{ return \S\?\S \}/',
            $installer,
            'A null anchor must be answered, not dereferenced.',
        );

        // No implicit COM enumeration of the shape collection anywhere: every
        // walk is indexed, so one unreadable item is skipped rather than
        // stopping the walk.
        $this->assertSame(
            0,
            preg_match_all('/foreach \(\$\w+ in \$sheet\.Shapes\)/', $installer),
            'Shapes must be walked by index, not by implicit COM enumeration.',
        );
        $this->assertStringContainsString('try { $shape = $sheet.Shapes.Item($i) } catch { }', $installer);

        // A shape that will not answer is counted and SAID, never swallowed:
        // both LEVENT buttons are proven, but a duplicate hiding behind a
        // silent shape is not, and the transcript has to admit that.
        $this->assertStringContainsString('$unreadable++', $installer);
        $this->assertStringContainsString('did not report a macro', $installer);

        // And the named lookup answers null instead of raising, because
        // Shapes.Item() raises for a name that is not there.
        $this->assertMatchesRegularExpression(
            '/function Get-LeventShapeNamed\([^)]*\)\s*\{.*?catch\s*\{\s*return\s*\$null\s*\}/s',
            $installer,
        );
    }

    /**
     * A refusal with no `code` says which layer answered instead.
     *
     * Our API always replies `application/json` carrying a machine `code`. A
     * proxy or a request-body firewall replies `text/html`, names itself in
     * `Server`, and on Cloudflare leaves a `CF-Ray`. Both reach the operator as
     * "forbidden", and until now the dialog could not tell them apart — which
     * is exactly the question a content-dependent 403 raises.
     *
     * Three headers, each read under `Resume Next` because `GetResponseHeader`
     * raises when the header is absent. None is a secret and none is row data,
     * and the block PAGE is never printed: it is HTML nobody can read in a
     * message box and it may echo the request back.
     */
    public function test_a_reply_without_a_machine_code_names_the_layer_that_answered(): void
    {
        $client = self::read('modules/LeventApiClient.bas');

        foreach (['Content-Type', 'Server', 'CF-Ray'] as $header) {
            $this->assertStringContainsString(
                'Http.GetResponseHeader("'.$header.'")',
                $client,
                "{$header} is not captured, so a non-JSON refusal cannot be attributed",
            );
        }

        // The envelope test, and the branch that uses it.
        $this->assertMatchesRegularExpression('/Private Function HasCode\(/', $client);
        $this->assertStringContainsString('HasCode = Body.Exists("code")', $client);
        $this->assertStringContainsString('If Not HasCode(Response) Then', $client);

        // A header is printed only when present.
        $this->assertStringContainsString('If Len(CStr(Response(Key))) = 0 Then Exit Function', $client);

        // And the raw body is never shown.
        $this->assertStringNotContainsString('CStr(Response("body"))', $client);
    }

    /**
     * A whole-request failure keeps the HTTP status AND the server's reason.
     *
     * The status used to be overwritten by the server's message. That reads
     * better and costs the one fact that separates two very different
     * failures: a refusal this API produced, which always carries a `code` in
     * the envelope, and a refusal from something in FRONT of it — a proxy, a
     * filter — which carries no JSON at all. Both reach the operator as
     * "forbidden", and the operator is the only person who can see the dialog.
     *
     * Per-row refusals were never affected: those arrive inside a 200 and are
     * already listed as `صف N (رقم): <سبب>` by `ReasonText`.
     */
    public function test_a_request_failure_reports_the_status_and_the_reason(): void
    {
        $client = self::read('modules/LeventApiClient.bas');

        // The status line is built, then appended to — never replaced.
        $this->assertMatchesRegularExpression(
            '/Result = LeventU\("[0-9A-F ]+"\) & CStr\(Response\("http_status"\)\) & "\)\."/',
            $client,
        );
        $this->assertStringContainsString(
            'If Body.Exists("message") Then Result = Result & vbCrLf & CStr(Body("message"))',
            $client,
            'the server message must be appended to the status, not replace it',
        );
        $this->assertStringContainsString(
            'If Body.Exists("code") Then Result = Result & vbCrLf & "Code: " & CStr(Body("code"))',
            $client,
        );

        // And the per-row path still translates its own reasons.
        $sync = self::read('modules/LeventSync.bas');
        foreach (['account_outside_scope', 'permission_denied', 'account_not_found'] as $reason) {
            $this->assertStringContainsString('"'.$reason.'"', $sync, "{$reason} is not translated for the operator");
        }
        // An untranslated code is shown as itself rather than swallowed.
        $this->assertStringContainsString('ReasonText = Code', $sync);
    }

    /**
     * A frozen pane, not a coordinate, is what makes a button findable.
     *
     * The accounts sheet is frozen at row 2. The sync button's anchor is row 2,
     * so it sits in the frozen pane and stays on screen wherever the operator
     * has scrolled — and the workbook is saved scrolled to row 59. That is the
     * whole reason it has always been findable.
     *
     * Placing the reference button "one button-height below" put its anchor in
     * row 4: across the split, in the scrolling pane, fifty-odd rows above the
     * viewport. `Visible` was true, `TopLeftCell` was a real cell, the macro ran
     * from Alt+F8, and no human ever saw the button. Every property-level check
     * passed while the defect was live, which is why the check that matters is
     * comparative — the two buttons must be in the SAME pane — and why the
     * geometry is taken from the sync button rather than from a cell address.
     */
    public function test_the_reference_button_shares_the_sync_buttons_pane(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        // Beside it, sharing Top and Height — not below it.
        $this->assertMatchesRegularExpression(
            '/\$refLeft = \$syncShape\.Left \+ \$syncShape\.Width \+ \$ReferenceButtonGap/',
            $installer,
        );
        $this->assertMatchesRegularExpression('/\$refTop = \$syncShape\.Top\s*$/m', $installer);
        $this->assertDoesNotMatchRegularExpression(
            '/\$refTop\s*=\s*\$syncShape\.Top \+ \$syncShape\.Height/',
            $installer,
            'Below the sync button is across the frozen split on this workbook.',
        );

        // The pane comparison itself, and that it refuses rather than warns.
        $this->assertStringContainsString('$excel.ActiveWindow.SplitRow', $installer);
        $this->assertStringContainsString('$excel.ActiveWindow.SplitColumn', $installer);
        $this->assertStringContainsString('is in a different pane from the sync button', $installer);
        $this->assertStringContainsString('It would scroll out of sight.', $installer);

        // A shape too small to see is the other way Visible lies.
        $this->assertStringContainsString('a shape that size is invisible whatever Visible says', $installer);
        $this->assertStringContainsString("throw 'the reference-data button is stacked on top of the sync button'", $installer);
    }

    /**
     * Re-running the installer repairs a workbook that already has the button
     * in the wrong place.
     *
     * Re-binding used to set `OnAction` and `Visible` and nothing else, so every
     * re-run left the owner's button exactly where it could not be seen and
     * reported success. The installer owns this button's layout on a re-bind as
     * much as on a create; it does NOT own the sync button's, which is where the
     * operator already looks.
     */
    public function test_rerunning_the_installer_moves_a_misplaced_reference_button(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        $this->assertStringContainsString('$refPlace = Get-LeventShapeNamed $sheet $ReferenceButtonName', $installer);
        $this->assertStringContainsString('$syncPlace = Get-LeventShapeNamed $sheet $ButtonName', $installer);
        $this->assertStringContainsString('$refPlace.Top = [double]$syncPlace.Top', $installer);
        $this->assertStringContainsString('$refPlace.Left = [double]$syncPlace.Left + [double]$syncPlace.Width', $installer);
        $this->assertStringContainsString('(beside the sync button)', $installer);

        // The sync button's own geometry is never written.
        $this->assertDoesNotMatchRegularExpression(
            '/\$sync(Place|Shape)\.(Left|Top|Width|Height)\s*=[^=]/',
            $installer,
            'The sync button belongs to the operator; the installer must not move it.',
        );

        // Width pinned so repeated runs cannot shrink the control, and the
        // geometry confirmed rather than assumed.
        $this->assertStringContainsString('$ReferenceButtonWidth = 170', $installer);
        $this->assertMatchesRegularExpression('/for \(\$pass = 1; \$pass -le \d+; \$pass\+\+\)/', $installer);
        $this->assertStringContainsString('catch [System.InvalidCastException] { continue }', $installer);

        // Brought to front: behind another shape is as invisible as off-screen.
        $this->assertStringContainsString('$refPlace.ZOrder(0)', $installer);
    }

    /**
     * The reference button's position comes from the sync button, never a cell.
     *
     * This test used to assert the opposite half of the rule — `$refTop =
     * $syncShape.Top + $syncShape.Height`, one button-height BELOW. That fixed
     * the first version of the defect (a hard-coded `T4`, which on this
     * right-to-left sheet with a used range out to column AC landed several
     * screens from where the workbook opens) and introduced the second: row 4
     * is across the frozen split at row 2, so the button sat in the scrolling
     * pane and the operator, parked at row 59, never saw it.
     *
     * Beside, sharing Top, is what survives both. The part that never changed is
     * the reason: the sync button is the only thing on the sheet KNOWN to be
     * findable, so its geometry — not any coordinate we choose — is the
     * authority. See test_the_reference_button_shares_the_sync_buttons_pane for
     * the check that enforces the outcome.
     */
    public function test_the_reference_button_is_anchored_to_the_sync_button(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        $this->assertMatchesRegularExpression(
            '/\$refLeft\s*=\s*\$syncShape\.Left \+ \$syncShape\.Width \+ \$ReferenceButtonGap/',
            $installer,
            'The reference button is placed beside the sync button.',
        );
        $this->assertMatchesRegularExpression(
            '/\$refTop\s*=\s*\$syncShape\.Top\s*$/m',
            $installer,
            'It shares the sync button pane by sharing its Top.',
        );

        // The fallback when there is no sync button to anchor to is the only
        // place a cell address may still decide anything.
        $this->assertStringContainsString('$refLeft = $sheet.Range('."'T2'".').Left', $installer);
    }

    /**
     * Both buttons are actually CREATED, not merely mentioned.
     *
     * The gap this closes was found by sabotage: deleting the reference
     * button's creation call left every other assertion in this file passing,
     * because they all read constants and messages rather than the one line
     * that does the work.
     */
    public function test_the_installer_creates_both_buttons(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        $this->assertMatchesRegularExpression(
            '/\$syncShape\s*=\s*Set-LeventButton\s+\$sheet\s+\$buttons\s+\$ButtonName\s+\$Macro\b/',
            $installer,
            'the installer never calls Set-LeventButton for the sync button',
        );
        $this->assertMatchesRegularExpression(
            '/\$refShape\s*=\s*Set-LeventButton\s+\$sheet\s+\$buttons\s+\$ReferenceButtonName\s+\$ReferenceMacro\b/',
            $installer,
            'the installer never calls Set-LeventButton for the reference button',
        );

        // And the helper it calls does add a shape when none matched.
        $this->assertStringContainsString('$sheet.Buttons().Add(', $installer);
    }

    public function test_each_button_is_bound_to_exactly_one_macro(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        $this->assertStringContainsString("\$Macro = 'LeventSyncSelection'", $installer);
        $this->assertStringContainsString("\$ReferenceMacro = 'LeventCreateMissingReferenceData'", $installer);
        $this->assertStringContainsString("\$ButtonName = 'LeventSyncButton'", $installer);
        $this->assertStringContainsString("\$ReferenceButtonName = 'LeventReferenceButton'", $installer);

        // The catch-all that would bind every Levent shape to the sync macro.
        $this->assertStringNotContainsString('$found += $shape', $installer);
    }

    // -- the package -----------------------------------------------------------

    public function test_the_report_form_ships_as_a_complete_pair(): void
    {
        $frm = self::read('modules/forms/LeventReportForm.frm');
        $this->assertFileExists(self::pack('modules/forms/LeventReportForm.frx'));

        // The .frm names its .frx by file name; a rename on either side imports
        // a dialog with no controls on it.
        $this->assertStringContainsString('OleObjectBlob   =   "LeventReportForm.frx"', $frm);
        $this->assertStringContainsString('Attribute VB_Name = "LeventReportForm"', $frm);

        // The button the operator presses, and what it calls.
        $this->assertStringContainsString('Private Sub Add_Click()', $frm);
        $this->assertStringContainsString('LeventReportApply Me.TextBox1.Text', $frm);

        $this->assertGreaterThan(0, (int) filesize(self::pack('modules/forms/LeventReportForm.frx')));
    }

    public function test_the_report_entry_point_the_operator_types_exists(): void
    {
        $source = self::read('modules/LeventReport.bas');

        $this->assertStringContainsString('Public Sub LeventReportShow()', $source);
        $this->assertStringContainsString('LeventReportForm.Show', $source);
        $this->assertStringContainsString('Public Sub LeventReportApply(', $source);
    }

    public function test_the_installer_installs_exactly_the_modules_the_pack_ships(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        preg_match('/\$Modules = @\((.*?)\)/s', $installer, $match);
        $this->assertNotEmpty($match, 'the installer declares no module list');
        preg_match_all("/'([A-Za-z]+)'/", $match[1], $names);

        $this->assertSame(self::MODULES, $names[1]);

        foreach (self::MODULES as $module) {
            $this->assertFileExists(self::pack("modules/{$module}.bas"));
        }

        // And nothing in the folder is left behind uninstalled.
        $shipped = array_map(
            static fn (string $path): string => basename($path, '.bas'),
            (array) glob(self::pack('modules/*.bas')),
        );
        sort($shipped);
        $expected = self::MODULES;
        sort($expected);
        $this->assertSame($expected, $shipped, 'a module is in the pack but not in the installer, or the reverse');
    }

    public function test_the_installer_retires_the_pre_adoption_report_module(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        // Two copies of the same procedures is an ambiguous-name compile error,
        // which VBA reports as "macro not found" for every macro in the project.
        $this->assertMatchesRegularExpression("/\\\$Retired\s*=\s*@\([^)]*'Module1'/", $installer);

        // UserForm1 is RENAMED rather than removed, so the owner's designer
        // survives the upgrade.
        $this->assertStringContainsString('$LegacyReportForm = \'UserForm1\'', $installer);
        $this->assertStringContainsString('$target.Name = $ReportForm', $installer);
    }

    public function test_the_installer_carries_the_report_form_and_the_ameen_column(): void
    {
        $installer = self::read('Install-Into-Workbook-OWNER-ONLY.ps1');

        // Both halves must actually be RESOLVED, not merely mentioned. A
        // comment naming the .frx satisfied a `contains` check while the code
        // had stopped looking for it, which is the check-that-cannot-fail
        // this file exists to avoid.
        $this->assertStringContainsString("Resolve-PackFile 'LeventReportForm.frm'", $installer);
        $this->assertStringContainsString("Resolve-PackFile 'LeventReportForm.frx'", $installer);
        // And neither may ship without the other.
        $this->assertStringContainsString('must ship together', $installer);
        $this->assertStringContainsString('LeventEnsureAmeenColumn', $installer);
        $this->assertStringContainsString('LeventEnsureAmeenTextFormat', $installer);
        // A form without its handler is a dialog whose button does nothing.
        $this->assertStringContainsString('did not receive its handler', $installer);
    }

    /**
     * A sideloaded pack holds no shared secret.
     *
     * The token lives in Windows Credential Manager, per person, and this pack
     * never contains one. Same rule as the Chrome extensions — see
     * `.claude/rules/chrome-extension.md`.
     */
    public function test_the_pack_carries_no_credential(): void
    {
        $suspicious = '/\b(bot[0-9]{8,}:[A-Za-z0-9_-]{30,}|sk-[A-Za-z0-9]{20,}|eyJ[A-Za-z0-9_-]{20,}\.[A-Za-z0-9_-]{20,})\b/';

        foreach ((array) glob(self::pack('modules/*.bas')) as $path) {
            $this->assertDoesNotMatchRegularExpression($suspicious, (string) file_get_contents($path), basename($path));
        }
        foreach (['modules/forms/LeventReportForm.frm', 'Install-Into-Workbook-OWNER-ONLY.ps1'] as $relative) {
            $this->assertDoesNotMatchRegularExpression($suspicious, self::read($relative), $relative);
        }
    }

    /**
     * The pack's own manifest, so a file that changed on the way to a laptop is
     * noticed before it is imported into a workbook full of real accounts.
     */
    public function test_every_shipped_file_matches_the_recorded_hash(): void
    {
        $manifest = self::read('SHA256SUMS.txt');
        $recorded = [];
        foreach (preg_split('/\R/', trim($manifest)) ?: [] as $line) {
            if (trim($line) === '' || str_starts_with(trim($line), '#')) {
                continue;
            }
            [$hash, $file] = preg_split('/\s+/', trim($line), 2) ?: ['', ''];
            $recorded[$file] = $hash;
        }

        $this->assertNotEmpty($recorded, 'SHA256SUMS.txt lists nothing');

        foreach ($recorded as $file => $hash) {
            $path = self::pack($file);
            $this->assertFileExists($path, "SHA256SUMS.txt lists a file the pack does not ship: {$file}");
            $this->assertSame($hash, hash_file('sha256', $path), "{$file} does not match its recorded hash");
        }

        // And nothing shipped is missing from the manifest.
        // Both sides normalised to forward slashes: __DIR__ is back-slashed on
        // Windows and the manifest is not, and a path comparison that quietly
        // never matched would make this half of the check useless.
        $root = str_replace('\\', '/', self::pack()).'/';
        foreach (array_merge(
            (array) glob(self::pack('modules/*.bas')),
            (array) glob(self::pack('modules/forms/*')),
        ) as $path) {
            $relative = str_replace($root, '', str_replace('\\', '/', $path));
            $this->assertArrayHasKey($relative, $recorded, "{$relative} is shipped but not hashed");
        }
    }
}
