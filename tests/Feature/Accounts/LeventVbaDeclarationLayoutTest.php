<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a VBA module-level declaration is allowed to be.
 *
 * ## The regression that made this necessary
 *
 * `LeventApiClient` shipped with two `Private Const` lines placed AFTER
 * `End Function`. VBA permits module-level declarations only in the
 * declarations section, before the first procedure, and the VBE answers a
 * violation with:
 *
 *     Compile error:
 *     Only comments may appear after End Sub, End Function, or End Property
 *
 * A compile error is not local to its module. VBA refuses to run ANY macro in a
 * project that will not compile, and reports it as "macro not found" — so the
 * account sync button, which has nothing to do with the reference-data feature,
 * stopped working too. One misplaced line took down the whole workbook.
 *
 * ## This test is the gate. Not a cheap stand-in for one.
 *
 * The obvious stronger check is to install into a disposable workbook and force
 * the whole project through the VBA compiler over COM. That was built and
 * measured, and it does NOT catch this defect:
 *
 *   - `Application.Run` resolves procedures lazily. It compiles the procedure it
 *     was asked for and its call graph, nothing else. Every probe the installer
 *     already ran — `LeventSelfCheck` and five others — returned its happy value
 *     on a workbook whose `LeventApiClient` the VBE refused to compile, because
 *     not one of them named anything in that module. That is exactly how this
 *     shipped.
 *   - `LeventCompileCheck` (the canary in `LeventText`) closes half of that: it
 *     names a procedure from every module inside `If False Then`, so the compiler
 *     must resolve all of them. It catches an undefined symbol across modules.
 *     It does not catch this, because the misplaced constants still RESOLVE.
 *   - The VBE's own compiler (`CommandBars.FindControl(1, 578)`, "Compile
 *     VBAProject") was driven against a deliberately broken workbook and against
 *     a good one, and reported both as clean. `VBComponents.Import` is more
 *     tolerant of this than the VBE is when a human opens the file — which is
 *     why the owner's editor showed the error and no automated check did.
 *
 * So the strongest available runtime gates are both still in the installer, and
 * neither is trusted to see THIS. The source is judged before it is ever
 * imported, here, where the rule is unambiguous and the offending line and its
 * number can be named. Sabotage A — putting the constants back below
 * `End Function` — fails this test and nothing else.
 */
final class LeventVbaDeclarationLayoutTest extends TestCase
{
    private static function pack(string $relative): string
    {
        return dirname(__DIR__, 3).'/integrations/levent-excel-sync/'.$relative;
    }

    /** @return array<string,array{string}> */
    public static function modules(): array
    {
        $out = [];
        foreach ((array) glob(dirname(__DIR__, 3).'/integrations/levent-excel-sync/modules/*.bas') as $path) {
            $out[basename((string) $path)] = [basename((string) $path)];
        }
        // The UserForm's code-behind is a code module too and obeys the same rule.
        $out['LeventReportForm.frm'] = ['forms/LeventReportForm.frm'];

        return $out;
    }

    #[DataProvider('modules')]
    public function test_no_module_level_declaration_appears_after_the_first_procedure(string $relative): void
    {
        $path = self::pack('modules/'.$relative);
        $this->assertFileExists($path);

        $offenders = self::declarationsAfterFirstProcedure((string) file_get_contents($path));

        $this->assertSame(
            [],
            $offenders,
            "module-level declarations after the first procedure in {$relative}:\n  ".implode("\n  ", $offenders)
            ."\nVBA allows these only in the declarations section; below a procedure the whole PROJECT stops compiling.",
        );
    }

    /**
     * A line-by-line walk with procedure depth, not a whole-file regex.
     *
     * The distinction that matters is scope, and a regex cannot see it: `Dim x
     * As Long` is ordinary and correct inside a procedure and a defect outside
     * one. So this tracks whether it is currently inside a Sub / Function /
     * Property and only judges lines that are not.
     *
     * @return list<string> `line N: <source>` for each offender
     */
    public static function declarationsAfterFirstProcedure(string $source): array
    {
        // Module-level declaration keywords, anchored at the start of the line.
        // `Declare` is included: a Win32 declaration is module-level too, and
        // `LeventAccountMapper` carries several.
        $declaration = '/^\s*(?:'
            .'(?:Private|Public|Global)\s+(?:Const|Type|Enum|WithEvents|Declare)\b'
            .'|Const\b'
            .'|Dim\b'
            .'|(?:Private|Public)\s+Declare\b'
            .'|(?:Private|Public|Global)\s+[A-Za-z_][A-Za-z0-9_]*\s*(?:\([^)]*\))?\s+As\b'
            .'|(?:Type|Enum)\s+[A-Za-z_]'
            .')/i';

        // A procedure header. `Static` and the Property variants included.
        $procedure = '/^\s*(?:(?:Private|Public|Friend|Global)\s+)?(?:Static\s+)?'
            .'(?:Sub|Function|Property\s+(?:Get|Let|Set))\s+[A-Za-z_]/i';

        $end = '/^\s*End\s+(?:Sub|Function|Property)\b/i';

        $inProcedure = false;
        $seenProcedure = false;
        $offenders = [];
        $continued = false;

        foreach (preg_split('/\R/', $source) ?: [] as $index => $raw) {
            $line = rtrim($raw);
            $number = $index + 1;

            // A line continued from the one above is not a new statement.
            $isContinuation = $continued;
            $continued = str_ends_with(rtrim($line), ' _');

            $trimmed = ltrim($line);
            if ($isContinuation || $trimmed === '' || str_starts_with($trimmed, "'")) {
                continue;
            }

            // Conditional compilation wraps declarations legitimately.
            if (preg_match('/^\s*#(If|Else|ElseIf|End)\b/i', $line) === 1) {
                continue;
            }

            if ($inProcedure) {
                if (preg_match($end, $line) === 1) {
                    $inProcedure = false;
                }

                continue;
            }

            if (preg_match($procedure, $line) === 1) {
                $inProcedure = true;
                $seenProcedure = true;

                continue;
            }

            if ($seenProcedure && preg_match($declaration, $line) === 1) {
                $offenders[] = "line {$number}: ".trim($line);
            }
        }

        return $offenders;
    }

    // ---- the walker itself, proved against known-good and known-bad source ----

    public function test_the_walker_flags_the_exact_shape_that_shipped(): void
    {
        $broken = <<<'VBA'
        Attribute VB_Name = "Probe"
        Option Explicit
        Private Const GOOD As String = "ok"

        Public Function First() As String
            First = GOOD
        End Function

        ' a comment is fine here
        Private Const BAD_ONE As String = "/preview"
        Private Const BAD_TWO As String = "/apply"

        Public Function Second() As String
            Second = BAD_ONE
        End Function
        VBA;

        $offenders = self::declarationsAfterFirstProcedure($broken);

        $this->assertCount(2, $offenders);
        $this->assertStringContainsString('BAD_ONE', $offenders[0]);
        $this->assertStringContainsString('BAD_TWO', $offenders[1]);
    }

    public function test_the_walker_does_not_flag_ordinary_locals(): void
    {
        // The false positive that would make this test useless: `Dim` inside a
        // procedure is correct and extremely common.
        $fine = <<<'VBA'
        Attribute VB_Name = "Probe"
        Option Explicit
        Private Const GOOD As String = "ok"

        Public Function First() As String
            Dim Local As String
            Const InnerConst As Long = 3
            Local = GOOD
            First = Local
        End Function

        Private Sub Second()
            Dim Another As Object
            Set Another = Nothing
        End Sub
        VBA;

        $this->assertSame([], self::declarationsAfterFirstProcedure($fine));
    }

    public function test_the_walker_tolerates_continuations_and_conditional_compilation(): void
    {
        // Both appear in the real pack: `LeventAccountMapper` declares Win32
        // entry points under `#If VBA7`, and several signatures wrap lines.
        $fine = <<<'VBA'
        Attribute VB_Name = "Probe"
        Option Explicit
        #If VBA7 Then
            Private Declare PtrSafe Function Api Lib "x" () As Long
        #Else
            Private Declare Function Api Lib "x" () As Long
        #End If

        Public Function First( _
            ByVal A As String, _
            ByVal B As String _
        ) As String
            First = A & B
        End Function
        VBA;

        $this->assertSame([], self::declarationsAfterFirstProcedure($fine));
    }
}
