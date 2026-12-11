<#
    Install-Into-Workbook-OWNER-ONLY.ps1

    Installs — or REPAIRS — the approved LEVENT sync in a workbook.

    RUN THIS YOURSELF. It has no workbook path built into it and never guesses
    one: it asks, shows the file back, and waits for you to confirm.

    ## Idempotent by design

    Safe to run against any of these, and they all converge to the same
    installation:

      A. an untouched V5-compatible workbook;
      B. a workbook carrying OLD LEVENT modules;
      C. a PARTIALLY installed workbook — modules imported but no button and
         no credential UserForm (the state a previous version of this script
         left behind when it refused to continue without the form);
      D. a workbook that is already fully installed.

    Running it twice changes nothing the second time: modules are replaced
    rather than added, the button is found and re-bound rather than duplicated,
    and nothing accumulates.

    ## The credential UserForm is OPTIONAL

    It used to be required, and that was the defect. The approved modules no
    longer reference it at all, so a workbook without it installs and runs
    normally; `LeventSetupCredential` asks through Windows' own masked,
    Unicode-capable credential prompt instead. If the form IS present, its
    code-behind is refreshed and its designer is left untouched.

    ## Two macros, not one

    From 2026-09 this pack also installs the pasted-report macro the owner has
    been running since long before the sync existed. It used to live only inside
    one workbook as `Module1` + `UserForm1`; it now ships here as `LeventReport`
    + `LeventReportForm` and is maintained, exported and hashed with everything
    else. The operator's Alt+F8 entry point changes name with it:

        ShowUserForm   ->   LeventReportShow

    The dialog, the paste box and the button are unchanged, and an existing
    UserForm1 is RENAMED rather than replaced so the owner's own designer
    survives.

    ## What it never does

      * read, write, delete or display your token. The credential lives in
        Windows Credential Manager under LEVENT/ExcelAccountSync and this
        script never calls the credential store;
      * send anything to the server — it never runs LeventSyncSelection;
      * touch a cell, a formula, a style, a chart, a defined name, or any VBA
        component outside the approved list.

    ## If anything fails

    A timestamped backup is written before the workbook is opened, and on any
    failure the workbook is closed WITHOUT saving — so the file on disk is
    exactly as it was, and a failed run cannot leave a worse intermediate
    state behind.

    Requires: Excel -> File -> Options -> Trust Center -> Trust Center
    Settings -> Macro Settings -> "Trust access to the VBA project object
    model". Turn it back off afterwards if you prefer.
#>
[CmdletBinding()]
param(
    # Optional. Omit it and you will be asked.
    [string]$Workbook = '',

    # Where the .bas files are. Defaults to the folder this script sits in.
    [string]$Pack = '',

    # Skip the confirmation prompt. Only for a second, deliberate run.
    [switch]$Yes
)

$ErrorActionPreference = 'Stop'
if ($Pack -eq '') { $Pack = Split-Path -Parent $MyInvocation.MyCommand.Path }

<#
    Find a pack file wherever the pack happens to be laid out.

    In the repository the modules live under `modules/` and the form files under
    `modules/forms/`; a pack handed to the owner as a zip is usually flattened.
    Both work, and neither has to be explained on the phone.
#>
function Resolve-PackFile([string]$name) {
    foreach ($dir in @($Pack, (Join-Path $Pack 'modules'), (Join-Path $Pack 'forms'), (Join-Path $Pack (Join-Path 'modules' 'forms')))) {
        $candidate = Join-Path $dir $name
        if (Test-Path -LiteralPath $candidate) { return $candidate }
    }
    return ''
}

$Modules = @(
    'LeventText', 'LeventJson', 'LeventFinancial', 'LeventCredentialStore',
    'LeventApiClient', 'LeventAccountMapper', 'LeventSync', 'LeventReport',
    'LeventReferenceData'
)

<#
    `Module1` and `UserForm1` are the pasted-report macro as it lived before it
    was adopted into this pack. They are RETIRED rather than left alone: the
    same procedures now ship as LeventReport, and two copies of ProcessAccounts
    in one project is an ambiguous-name compile error, which VBA reports as
    "macro not found" for everything.

    UserForm1 is handled separately below -- it is RENAMED, not removed, so the
    owner's own designer survives.
#>
$Retired  = @('LeventBatch', 'LeventBatchReviewForm', 'Module1')
$FormName = 'LeventCredentialSetupForm'
$FormCode = Resolve-PackFile 'LeventCredentialSetupForm.vba.txt'

# The adopted report form. `.frm` + `.frx` travel together: the .frx IS the
# designer -- the text box and the button the operator uses -- and a .frm
# without it imports an empty dialog.
$ReportForm       = 'LeventReportForm'
$LegacyReportForm = 'UserForm1'
$ReportFormFrm    = Resolve-PackFile 'LeventReportForm.frm'
$ReportFormFrx    = Resolve-PackFile 'LeventReportForm.frx'
$ButtonName = 'LeventSyncButton'
$Macro = 'LeventSyncSelection'

# The second button: "إنشاء البيانات المرجعية الناقصة".
#
# Its own shape, not a mode of the first one. Creating a branch and syncing an
# account are different acts with different consequences, and a single button
# that did both depending on state is how an operator creates master data while
# believing they pressed sync.
$ReferenceButtonName = 'LeventReferenceButton'
$ReferenceMacro = 'LeventCreateMissingReferenceData'

# Points between the two buttons. Wide enough to read as two controls, narrow
# enough that they stay one group at the operator's zoom level.
$ReferenceButtonGap = 8

# Pinned, because `xlMoveAndSize` reshapes a button every time it moves: the
# width came back 167.2 then 166.5 on consecutive runs, and an installer the
# owner may run many times must not slowly shrink its own control. Wide enough
# for the Arabic caption at the default font.
$ReferenceButtonWidth = 170

# ---- 0. the pack itself must be complete before anything is touched ---------
foreach ($m in $Modules) {
    if ((Resolve-PackFile "$m.bas") -eq '') { throw "pack file missing: $m.bas (looked under $Pack)" }
}
# The report form ships as a pair. One without the other installs a dialog with
# no controls, or controls with no code, and both fail at the operator.
if ($ReportFormFrm -eq '' -xor $ReportFormFrx -eq '') {
    throw 'the report form is incomplete in this pack: LeventReportForm.frm and LeventReportForm.frx must ship together'
}

<#
    Stage the pack at a pure-ASCII path before importing.

    VBComponents.Import() passes its path to Excel's VBA importer through a
    non-Unicode layer. A folder whose name contains Arabic -- the Desktop on
    this machine is "سطح المكتب" -- arrives there as "??? ??????" and the
    import fails with "Path/File access error", naming a path that does not
    exist. Measured, not assumed: importing the identical files from an ASCII
    folder succeeds.
#>
function Test-AsciiPath([string]$path) {
    return -not ($path.ToCharArray() | Where-Object { [int]$_ -gt 127 })
}
$stageRoot = $env:TEMP
if (-not (Test-AsciiPath $stageRoot)) { $stageRoot = "$env:SystemDrive\" }
if (-not (Test-AsciiPath $stageRoot)) { $stageRoot = 'C:\' }
$Stage = Join-Path $stageRoot ('levent-pack-' + [Guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Path $Stage -Force | Out-Null
foreach ($m in $Modules) { Copy-Item -LiteralPath (Resolve-PackFile "$m.bas") -Destination $Stage -Force }
$StagedFormCode = ''
if ($FormCode -ne '' -and (Test-Path -LiteralPath $FormCode)) {
    Copy-Item -LiteralPath $FormCode -Destination $Stage -Force
    $StagedFormCode = Join-Path $Stage 'LeventCredentialSetupForm.vba.txt'
}
# Staged side by side and under their own names: the .frm names its .frx by
# file name, so renaming either one on the way in breaks the import.
$StagedReportFrm = ''
if ($ReportFormFrm -ne '') {
    Copy-Item -LiteralPath $ReportFormFrm -Destination $Stage -Force
    Copy-Item -LiteralPath $ReportFormFrx -Destination $Stage -Force
    $StagedReportFrm = Join-Path $Stage 'LeventReportForm.frm'
}
if (-not (Test-AsciiPath $Stage)) {
    Remove-Item -LiteralPath $Stage -Recurse -Force -ErrorAction SilentlyContinue
    throw "could not create an ASCII staging folder (tried under '$stageRoot'). Copy this pack to C:\LEVENT-pack and run it from there."
}

# ---- 1. which workbook -------------------------------------------------------
if ($Workbook -eq '') {
    Write-Host ''
    Write-Host 'Which workbook should receive the approved LEVENT sync code?'
    Write-Host 'Paste the full path (you can drag the file onto this window).'
    $Workbook = (Read-Host 'Workbook').Trim().Trim('"')
}
if ($Workbook -eq '') { throw 'no workbook given' }
if (-not (Test-Path -LiteralPath $Workbook)) { throw "workbook not found: $Workbook" }

$item = Get-Item -LiteralPath $Workbook
if ($item.Extension -notin @('.xlsm', '.xlsb')) {
    throw "not a macro-enabled workbook: $($item.Extension). A .xlsx cannot hold VBA."
}
$lock = Join-Path $item.DirectoryName ('~$' + $item.Name)
if (Test-Path -LiteralPath $lock) {
    throw 'that workbook looks open in Excel. Close it and run this again.'
}

Write-Host ''
Write-Host '  file    : ' -NoNewline; Write-Host $item.FullName -ForegroundColor Yellow
Write-Host ('  size    : {0:N0} bytes' -f $item.Length)
Write-Host ('  modified: {0}' -f $item.LastWriteTime)
Write-Host ''
Write-Host '  This file will be MODIFIED in place, after a backup is written beside it.'
Write-Host '  Running this on an already-installed or half-installed workbook is safe.'
Write-Host ''
if (-not $Yes) {
    $answer = Read-Host 'Type YES to continue'
    if ($answer -cne 'YES') { Write-Host 'Nothing was changed.'; Remove-Item -LiteralPath $Stage -Recurse -Force -ErrorAction SilentlyContinue; return }
}

# ---- 2. backup ---------------------------------------------------------------
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$backup = Join-Path $item.DirectoryName `
    ('{0}-PRE-LEVENT-SYNC-BACKUP-{1}{2}' -f $item.BaseName, $stamp, $item.Extension)
Copy-Item -LiteralPath $item.FullName -Destination $backup -Force
if (-not (Test-Path -LiteralPath $backup)) { throw 'the backup could not be written; stopping' }
Write-Host "backup   -> $backup" -ForegroundColor Green

# ---- 3. install --------------------------------------------------------------
$excel = New-Object -ComObject Excel.Application
$excel.Visible = $false
$excel.DisplayAlerts = $false
$excel.EnableEvents = $false
$book = $null
$committed = $false
try {
    $book = $excel.Workbooks.Open($item.FullName)

    try { $project = $book.VBProject }
    catch {
        throw @'
Cannot reach the VBA project.

Turn on: Excel -> File -> Options -> Trust Center -> Trust Center Settings ->
Macro Settings -> "Trust access to the VBA project object model", then run
this again. Nothing has been changed.
'@
    }

    # Retired first, so a stale module cannot shadow a new one.
    foreach ($name in $Retired) {
        $c = $project.VBComponents | Where-Object { $_.Name -eq $name }
        if ($c) { $project.VBComponents.Remove($c); Write-Host "retired  $name" }
    }

    # Remove-then-import, every time. Deterministic, and the only way to be
    # sure an old module is gone rather than merged with.
    foreach ($name in $Modules) {
        $existing = @($project.VBComponents | Where-Object { $_.Name -eq $name })
        foreach ($dupe in $existing) { $project.VBComponents.Remove($dupe) }
        $null = $project.VBComponents.Import((Resolve-Path (Join-Path $Stage "$name.bas")).Path)
        $verb = if ($existing.Count -gt 0) { 'replaced' } else { 'added   ' }
        Write-Host "$verb $name"
    }

    # ---- the credential UserForm: OPTIONAL ----------------------------------
    # Present -> refresh its code, leave its designer and .frx alone.
    # Absent  -> say so and carry on. The approved modules do not reference it,
    #            so nothing depends on it existing.
    $form = $project.VBComponents | Where-Object { $_.Name -eq $FormName }
    if ($form -and $StagedFormCode -ne '') {
        $cm = $form.CodeModule
        if ($cm.CountOfLines -gt 0) { $cm.DeleteLines(1, $cm.CountOfLines) }
        $cm.AddFromString([IO.File]::ReadAllText((Resolve-Path $StagedFormCode).Path))
        Write-Host "form     $FormName code refreshed (designer untouched)"
    }
    elseif ($form) {
        Write-Host "form     $FormName present; no code file in pack, left as is"
    }
    else {
        Write-Host "form     $FormName not present - not required" -ForegroundColor DarkGray
        Write-Host "         LeventSetupCredential will use the Windows credential prompt."
    }

    <#
        ---- the adopted report form ------------------------------------------

        The pasted-report macro's dialog. Three states, and the order matters
        because the FIRST one that applies is the one that preserves the most:

          1. `LeventReportForm` already exists  -> refresh its code only. The
             designer, and therefore whatever the owner has adjusted about the
             box and the button, is untouched.
          2. the legacy `UserForm1` exists      -> RENAME it, then refresh its
             code. Same outcome: the owner's own designer survives, it simply
             stops being called UserForm1. This is the upgrade path for every
             workbook that has been running the macro so far.
          3. neither exists                     -> import the .frm/.frx pair
             this pack ships, which is that same designer, exported.

        The code pushed in cases 1 and 2 is read out of the .frm itself rather
        than kept in a second file, so there is exactly one copy of it in the
        pack and it cannot drift. Everything after the last `Attribute VB_` line
        is the code-behind; the .frm is pure ASCII, so no codepage can hurt it.
    #>
    if ($StagedReportFrm -ne '') {
        $reportCode = ''
        $seenAttribute = $false
        foreach ($line in [IO.File]::ReadAllLines($StagedReportFrm)) {
            if ($line -like 'Attribute VB_*') { $seenAttribute = $true; continue }
            if ($seenAttribute) { $reportCode += $line + "`r`n" }
        }
        if ($reportCode.Trim() -eq '') { throw 'LeventReportForm.frm carries no code-behind' }

        $existingReportForm = @($project.VBComponents | Where-Object { $_.Name -eq $ReportForm })
        $legacy = @($project.VBComponents | Where-Object { $_.Name -eq $LegacyReportForm })

        if ($existingReportForm.Count -gt 0) {
            $target = $existingReportForm[0]
            Write-Host "form     $ReportForm present; refreshing its code (designer untouched)"
        }
        elseif ($legacy.Count -gt 0) {
            $target = $legacy[0]
            $target.Name = $ReportForm
            Write-Host "form     $LegacyReportForm renamed to $ReportForm (designer untouched)"
        }
        else {
            $target = $project.VBComponents.Import((Resolve-Path $StagedReportFrm).Path)
            Write-Host "form     $ReportForm imported (.frm + .frx)"
        }

        $cm = $target.CodeModule
        if ($cm.CountOfLines -gt 0) { $cm.DeleteLines(1, $cm.CountOfLines) }
        $cm.AddFromString($reportCode)

        # The button's handler must exist, and it must call this pack's entry
        # point. A form whose code did not land is a dialog that does nothing
        # when the operator presses the only button on it.
        $installed = $target.CodeModule.Lines(1, $target.CodeModule.CountOfLines)
        if ($installed -notmatch 'Add_Click' -or $installed -notmatch 'LeventReportApply') {
            throw "$ReportForm did not receive its handler"
        }
    }
    else {
        Write-Warning 'This pack carries no report form; the pasted-report macro will have no dialog.'
    }

    # ---- compile canary ------------------------------------------------------
    # A project that will not compile answers "macro not found" to everything,
    # which reads like a missing module rather than a syntax error.
    $probe = $excel.Run('LeventSelfCheck')
    if ($probe -ne 'levent-vba-ok') { throw "self-check returned '$probe'" }
    Write-Host 'self-check ok' -ForegroundColor Green

    <#
        And now the WHOLE project, which the line above does not prove.

        VBA compiles on demand: running a macro compiles that procedure and what
        it calls. `LeventSelfCheck` lives in LeventText and calls nothing, so it
        returned "levent-vba-ok" from a workbook whose LeventApiClient could not
        compile at all. The installer believed it, saved, and the operator got
        "Compile error: Only comments may appear after End Sub" — and, because
        VBA refuses every macro in a project that will not compile, the account
        sync button stopped working too.

        `LeventCompileCheck` names a procedure from every module inside
        `If False Then`. VBA compiles that body regardless of the condition, so
        the compiler must resolve all of them; nothing executes.
    #>
    $compiled = $excel.Run('LeventCompileCheck')
    if ($compiled -ne 'levent-compile-ok') { throw "whole-project compile check returned '$compiled'" }
    Write-Host 'compile   cross-module references ok' -ForegroundColor Green

    <#
        And the VBE's own compiler, which is a different thing again.

        "Compile VBAProject" greys out once the project is fully compiled and up
        to date, so its Enabled flag after Execute is the answer. This catches
        what `Application.Run` cannot: the runtime resolves procedures lazily and
        will happily run a project the editor refuses.

        Honest about its limits: measured on this machine, `VBComponents.Import`
        is MORE tolerant of a misplaced module-level declaration than the VBE is
        when a human opens it, so neither this nor the canary above is the gate
        that catches that particular defect — `LeventVbaDeclarationLayoutTest`
        is, before anything is ever imported. This is a second net, not the
        first one.
    #>
    try {
        $compileControl = $excel.VBE.CommandBars.FindControl(1, 578)
        if ($null -eq $compileControl) {
            Write-Warning 'The VBE compile command was not reachable; relying on the source and canary checks.'
        }
        else {
            $compileControl.Execute()
            if ($excel.VBE.CommandBars.FindControl(1, 578).Enabled) {
                throw 'the VBA project did not compile cleanly (VBE still offers Compile VBAProject)'
            }
            Write-Host 'compile   VBE project compile ok' -ForegroundColor Green
        }
    }
    catch [System.Runtime.InteropServices.COMException] {
        # Access to the VBE can be refused by policy. That is not a pass and not
        # a silent failure: say so, and let the other two gates stand.
        Write-Warning ('The VBE compiler could not be driven ({0}); source and canary checks still applied.' -f $_.Exception.Message)
    }

    # ---- Arabic scan ---------------------------------------------------------
    $owned = $Modules + @($FormName)
    $mojibake = @()
    foreach ($component in $project.VBComponents) {
        $code = $component.CodeModule
        if ($code.CountOfLines -lt 1) { continue }
        $lines = $code.Lines(1, $code.CountOfLines) -split "`r`n"
        for ($i = 0; $i -lt $lines.Count; $i++) {
            $line = $lines[$i]
            if ($line.TrimStart().StartsWith("'")) { continue }
            if ($line -match '"[^"]*\?\?[^"]*"') {
                $mojibake += ('{0}:{1}' -f $component.Name, ($i + 1))
            }
        }
    }
    if ($mojibake.Count -gt 0) {
        $fatal = $mojibake | Where-Object { ($_ -split ':')[0] -in $owned }
        $mojibake | ForEach-Object { Write-Warning "mojibake string: $_" }
        if ($fatal.Count -gt 0) { throw 'install produced "??" strings in pack modules -- Arabic was destroyed' }
    }
    Write-Host 'arabic scan ok' -ForegroundColor Green

    # ---- the button ----------------------------------------------------------
    # The sheet comes from the mapping contract itself, so the button lands on
    # the sheet the sync actually reads rather than one that merely looks right.
    # Asked by NAME, not by object. `LeventMapperSheet` raises when no accounts
    # sheet exists, and an unhandled VBA error crossing COM can take the Excel
    # instance down with it — the next call then answers "RPC server is
    # unavailable" and the install dies on a workbook it had already fixed.
    # `LeventMapperSheetName` answers "" instead.
    $sheet = $null
    $sheetName = ''
    try { $sheetName = [string]$excel.Run('LeventMapperSheetName') } catch { }
    if ($sheetName -ne '') {
        try { $sheet = $book.Worksheets.Item($sheetName) } catch { }
    }

    if ($null -eq $sheet) {
        Write-Warning 'No accounts sheet was found, so no button was placed.'
        # Code points, not a literal: a .ps1 is read in the console codepage.
        $accepted = ([char]0x0627 + [char]0x0644 + [char]0x0635 + [char]0x0641 + [char]0x062D + [char]0x0629 + [char]0x0020 + [char]0x0627 + [char]0x0644 + [char]0x0631 + [char]0x0626 + [char]0x064A + [char]0x0633 + [char]0x064A + [char]0x0629) + ' / ' + ([char]0x0639 + [char]0x0627 + [char]0x0645)
        Write-Warning "Accepted sheet names: $accepted"
        Write-Warning 'The code is installed. Fix the sheet name/headers, then run this again.'
    }
    else {
        <#
            Two buttons now, and each is found by its OWN macro.

            This used to re-bind ANY shape whose OnAction merely mentioned
            "Levent" to the sync macro. With one button that was a useful
            tolerance — a button somebody renamed was still recognised. With
            two it is a bug: the second run would point the reference-data
            button at the sync, and an operator pressing "إنشاء البيانات
            المرجعية الناقصة" would silently sync accounts instead.

            So a button is identified by the macro it calls, falling back to its
            name. A pre-existing button that names neither is treated as the
            sync button, which is what it was before this pack had a second one.
        #>
        <#
            Reading a shape that is not ours must never be able to fail the run.

            A worksheet in daily use accumulates shapes this installer knows
            nothing about, and some of them do not answer every question. So
            each is read on its own, by index, and a shape that will not talk is
            skipped rather than allowed to take down an install that has already
            replaced every module and compiled the project.

            Nothing here releases a COM object. The script's lifecycle releases
            the Excel application at the end and owns nothing else; adding a
            per-shape release would be the only place that does, and a
            double-release is a worse failure than the one being fixed.
        #>
        function Get-LeventCellAddress($shape) {
            # Cosmetic only: it names the cell in the transcript so the operator
            # can find the button. A shape that will not report its anchor must
            # not be able to fail an install that is otherwise correct -- that
            # exact dereference is what killed a successful run on the owner's
            # workbook.
            try {
                $cell = $shape.TopLeftCell
                if ($null -eq $cell) { return '?' }
                return [string]$cell.Address(0, 0)
            }
            catch { return '?' }
        }

        function Get-LeventGeometry($shape) {
            # One guarded read of everything the visibility checks compare, so a
            # shape that stops answering mid-check cannot half-fail an install.
            $g = [ordered]@{ Left = 0.0; Top = 0.0; Width = 0.0; Height = 0.0; Row = 0; Column = 0 }
            try { $g.Left = [double]$shape.Left } catch { }
            try { $g.Top = [double]$shape.Top } catch { }
            try { $g.Width = [double]$shape.Width } catch { }
            try { $g.Height = [double]$shape.Height } catch { }
            try {
                $cell = $shape.TopLeftCell
                if ($null -ne $cell) { $g.Row = [int]$cell.Row; $g.Column = [int]$cell.Column }
            }
            catch { }
            return [pscustomobject]$g
        }

        function Get-LeventCaption($shape) {
            # A Forms button carries its text on TextFrame; other shape kinds use
            # TextFrame2. Try both rather than assume which one this workbook's
            # control turned out to be.
            try {
                $text = [string]$shape.TextFrame.Characters().Text
                if ($text -ne '') { return $text }
            }
            catch { }
            try { return [string]$shape.TextFrame2.TextRange.Text } catch { }
            return ''
        }

        function Get-LeventShapeNamed($sheet, [string]$name) {
            # Shape names are unique within a worksheet, so the two buttons this
            # installer owns are a direct lookup. `Shapes.Item` raises for a name
            # that is not there rather than returning null, hence the catch.
            try {
                $found = $sheet.Shapes.Item($name)
                if ($null -eq $found) { return $null }
                return $found
            }
            catch { return $null }
        }

        $buttons = @()
        $shapeCount = 0
        try { $shapeCount = [int]$sheet.Shapes.Count } catch { }
        for ($i = 1; $i -le $shapeCount; $i++) {
            $shape = $null
            try { $shape = $sheet.Shapes.Item($i) } catch { }
            if ($null -eq $shape) { continue }
            $action = ''
            try { $action = [string]$shape.OnAction } catch { }
            $buttons += [pscustomobject]@{ Shape = $shape; Action = $action }
        }

        function Set-LeventButton($sheet, $buttons, $name, $macro, $caption, $fallback, $anchorLeft, $anchorTop, $isLegacyDefault) {
            $matched = @($buttons | Where-Object {
                $_.Action -match [regex]::Escape($macro) -or $_.Shape.Name -like "$name*"
            })

            # The pre-two-button workbook: one button, bound to something
            # Levent-ish, and it was always the sync.
            if ($matched.Count -eq 0 -and $isLegacyDefault) {
                $matched = @($buttons | Where-Object {
                    $_.Action -match 'Levent' -and $_.Action -notmatch 'ReferenceData'
                })
            }

            if ($matched.Count -gt 0) {
                foreach ($entry in $matched) {
                    $entry.Shape.OnAction = $macro
                    # A button somebody hid, or that an earlier run left hidden,
                    # is a button the operator reports as missing.
                    $entry.Shape.Visible = $true
                    Write-Host ("button   re-bound {0} at {1} -> {2}" -f $entry.Shape.Name, (Get-LeventCellAddress $entry.Shape), $macro)
                }
                if ($matched.Count -gt 1) {
                    Write-Warning ("{0} buttons now call {1}. Delete the spares by hand if you want just one." -f $matched.Count, $macro)
                }
                return $matched[0].Shape
            }

            $btn = $sheet.Buttons().Add($anchorLeft, $anchorTop, 170, 30)
            $btn.Name = $name

            # Arabic first, then proved by reading it back: if the control path
            # mangled it on this locale, fall back to a caption that always
            # renders. The macro binding is identical either way.
            $btn.Caption = $caption
            if ([string]$btn.Caption -ne $caption) {
                $btn.Caption = $fallback
                Write-Warning ("The Arabic caption did not survive this locale; the button reads '{0}'." -f $fallback)
            }
            $btn.OnAction = $macro
            $btn.Visible = $true
            Write-Host ("button   created {0} at {1} -> {2}" -f $btn.Name, (Get-LeventCellAddress $btn), $macro)

            return $btn
        }

        # Code points, not literals: a .ps1 is read in the console codepage.
        $syncCaption = [string]([char]0x0645 + [char]0x0632 + [char]0x0627 + [char]0x0645 + [char]0x0646 + [char]0x0629) + ' LEVENT'
        $refCaption = -join @(
            [char]0x0625,[char]0x0646,[char]0x0634,[char]0x0627,[char]0x0621,[char]0x0020,
            [char]0x0627,[char]0x0644,[char]0x0628,[char]0x064A,[char]0x0627,[char]0x0646,[char]0x0627,[char]0x062A,[char]0x0020,
            [char]0x0627,[char]0x0644,[char]0x0645,[char]0x0631,[char]0x062C,[char]0x0639,[char]0x064A,[char]0x0629,[char]0x0020,
            [char]0x0627,[char]0x0644,[char]0x0646,[char]0x0627,[char]0x0642,[char]0x0635,[char]0x0629
        )

        <#
            Where the buttons go.

            The sync button keeps its position: it is where the operator already
            looks for it, and moving a control somebody uses daily is its own
            kind of breakage. Its historical anchor is T2, used only when no
            button exists yet.

            The reference button is placed BESIDE the sync button, sharing its
            Top and Height exactly. Not below it, and not at a cell address.

            This worksheet is frozen at row 2 (`ActiveWindow.SplitRow`), and a
            frozen band is why the sync button has always been findable: its
            anchor is row 2, so it sits in the frozen pane and stays on screen
            wherever the operator has scrolled. The workbook is saved scrolled to
            row 59.

            "One button-height below" put the reference button's anchor in row 4
            — across the split, in the SCROLLING pane, fifty-odd rows above the
            viewport. `Visible` was true, the macro worked from Alt+F8, and no
            human ever saw it. A cell address cannot express "in the same pane as
            that button"; only the sync button's own Top can.

            So the sync button's geometry is the authority: same Top, same
            Height, immediately alongside. Whatever makes the sync button visible
            now makes this one visible for the same reason. The sync button is
            never moved — it is where the operator already looks, and it works.
        #>
        $syncShape = Set-LeventButton $sheet $buttons $ButtonName $Macro $syncCaption 'LEVENT Sync' $sheet.Range('T2').Left $sheet.Range('T2').Top $true

        $refLeft = $sheet.Range('T2').Left
        $refTop = $sheet.Range('T2').Top
        if ($null -ne $syncShape) {
            $refLeft = $syncShape.Left + $syncShape.Width + $ReferenceButtonGap
            $refTop = $syncShape.Top
        }

        $refShape = Set-LeventButton $sheet $buttons $ReferenceButtonName $ReferenceMacro $refCaption 'Create missing reference data' $refLeft $refTop $false

        <#
            The installer owns this button's LAYOUT, on a re-bind as much as on a
            create.

            The owner's workbook already carries a reference button that an
            earlier release parked below the split. Re-binding only ever set
            `OnAction` and `Visible`, so every re-run left it exactly where it
            could not be seen and reported success. Repairing the workbook means
            moving it; the owner is not asked to drag a shape.

            The sync button is deliberately excluded: its position is the
            operator's, not ours.
        #>
        # Resolved straight from the collection rather than reused from the
        # helper's return value: this is the object the sheet actually holds, and
        # the positioning below is the one place that writes geometry.
        $refPlace = Get-LeventShapeNamed $sheet $ReferenceButtonName
        $syncPlace = Get-LeventShapeNamed $sheet $ButtonName

        if ($null -ne $refPlace -and $null -ne $syncPlace) {
            $wasAt = Get-LeventCellAddress $refPlace

            <#
                Applied, then read back, then corrected — up to three passes.

                This is not defensive padding. These buttons carry Excel's
                default `xlMoveAndSize` placement, so a shape RESIZES when it
                moves between cells of different widths, and on a right-to-left
                sheet setting one dimension re-mirrors the others: measured here,
                assigning Height alone moved Left from 3368 to 6703. One pass of
                three assignments therefore does not land where it was told, and
                the observed drift was a button 29.2 points tall where 30 was
                asked for.

                So the geometry is confirmed rather than assumed, and the loop
                exits as soon as it agrees. The post-install pane check below is
                the gate; this is what makes it pass honestly.
            #>
            for ($pass = 1; $pass -le 4; $pass++) {
                try {
                    # [double] on every value: Excel's COM layer on this sheet
                    # intermittently refuses a Single write to these properties
                    # with "Specified cast is not valid". Seen on both the
                    # install and the seeding path, and a repeat has always
                    # taken. The pane check below is what decides whether the
                    # geometry really landed -- this loop only tries.
                    $refPlace.Height = [double]$syncPlace.Height
                    $refPlace.Width = [double]$ReferenceButtonWidth
                    $refPlace.Top = [double]$syncPlace.Top
                    $refPlace.Left = [double]$syncPlace.Left + [double]$syncPlace.Width + [double]$ReferenceButtonGap
                }
                catch [System.InvalidCastException] { continue }

                $settled = $true
                try {
                    if ([math]::Abs([double]$refPlace.Top - [double]$syncPlace.Top) -gt 0.5) { $settled = $false }
                    if ([math]::Abs([double]$refPlace.Height - [double]$syncPlace.Height) -gt 0.5) { $settled = $false }
                    if ([math]::Abs([double]$refPlace.Width - [double]$ReferenceButtonWidth) -gt 0.5) { $settled = $false }
                }
                catch { $settled = $true }
                if ($settled) { break }
            }

            # msoBringToFront: a button hidden behind another shape is a button
            # the operator reports as missing, same as one off-screen.
            try { $refPlace.ZOrder(0) } catch { }

            $nowAt = Get-LeventCellAddress $refPlace
            if ($wasAt -ne $nowAt) {
                Write-Host ("button   moved {0} {1} -> {2} (beside the sync button)" -f $ReferenceButtonName, $wasAt, $nowAt)
            }
        }

        <#
            ---- post-install button verification ------------------------------

            Asserted, not assumed. The previous version printed "button created"
            and stopped there; the operator then reported no visible button and
            there was nothing in the transcript to contradict them.

            Every one of these has been a real failure mode: a shape that exists
            but is hidden, two shapes bound to the same macro, a shape bound to
            nothing, a shape parked outside the sheet.

            Each button is resolved BY NAME. The first version of this check
            walked every shape on the sheet and read `TopLeftCell.Address()` off
            each one, and that killed an install on the owner's workbook AFTER
            every module had been replaced, the project had compiled and both
            buttons had been re-bound:

                INSTALL FAILED.
                You cannot call a method on a null-valued expression.

            One of the shapes on that sheet -- not one of ours -- reports no
            anchor cell. The loop twenty lines above survived the identical
            collection moments earlier because it only ever asked for `.OnAction`
            inside a try and for `.Name`, which is a property and yields null
            quietly; `.Address(0,0)` is a method call, and a method call on
            nothing throws. A cosmetic value nobody verifies took down a correct
            install.

            Shape names are unique within a worksheet, so proving our two buttons
            needs no enumeration at all. The anchor is still printed, because an
            operator wants to know where to look, but it is printed through a
            guard and never decides anything.
        #>
        $syncVerify = Get-LeventShapeNamed $sheet $ButtonName
        $refVerify = Get-LeventShapeNamed $sheet $ReferenceButtonName

        if ($null -eq $syncVerify) { throw ("the sync button '{0}' is not on the sheet after install" -f $ButtonName) }
        if ($null -eq $refVerify) { throw ("the reference-data button '{0}' is not on the sheet after install" -f $ReferenceButtonName) }

        # These two are ours, so an unreadable OnAction here IS a failure -- it
        # is not the tolerance the foreign-shape scan below needs.
        $syncAction = ''
        try { $syncAction = [string]$syncVerify.OnAction } catch { throw ("the sync button '{0}' would not report its macro: {1}" -f $ButtonName, $_.Exception.Message) }
        $refAction = ''
        try { $refAction = [string]$refVerify.OnAction } catch { throw ("the reference-data button '{0}' would not report its macro: {1}" -f $ReferenceButtonName, $_.Exception.Message) }

        if ($syncAction -ne $Macro) { throw ("the sync button calls '{0}', expected '{1}'" -f $syncAction, $Macro) }
        if ($refAction -ne $ReferenceMacro) { throw ("the reference-data button calls '{0}', expected '{1}'" -f $refAction, $ReferenceMacro) }
        if (-not [bool]$syncVerify.Visible) { throw 'the sync button is hidden' }
        if (-not [bool]$refVerify.Visible) { throw 'the reference-data button is hidden' }
        if ([string]$syncVerify.Name -eq [string]$refVerify.Name) { throw 'both macros are bound to the same shape' }

        <#
            Duplicates are still a real failure: two copies of a button means an
            operator can press the one that was never rebound. Counting them
            needs `.OnAction` and nothing else -- no anchor, no caption -- and
            each shape is read on its own so one silent shape cannot hide a
            duplicate sitting behind it in the collection.
        #>
        $verifyCount = 0
        try { $verifyCount = [int]$sheet.Shapes.Count } catch { }
        $syncBound = 0
        $refBound = 0
        $unreadable = 0
        for ($i = 1; $i -le $verifyCount; $i++) {
            $item = $null
            try { $item = $sheet.Shapes.Item($i) } catch { }
            if ($null -eq $item) { $unreadable++; continue }
            $itemAction = $null
            try { $itemAction = [string]$item.OnAction } catch { $unreadable++; continue }
            if ($itemAction -eq $Macro) { $syncBound++ }
            elseif ($itemAction -eq $ReferenceMacro) { $refBound++ }
        }

        if ($syncBound -gt 1) { throw ("{0} shapes call {1}; exactly one must" -f $syncBound, $Macro) }
        if ($refBound -gt 1) { throw ("{0} shapes call {1}; exactly one must" -f $refBound, $ReferenceMacro) }

        # Said out loud rather than swallowed: both LEVENT buttons are proven,
        # but a duplicate hiding among shapes that would not answer is not.
        if ($unreadable -gt 0) {
            Write-Warning ("{0} shape(s) on this sheet did not report a macro. Both LEVENT buttons are verified; a duplicate among those shapes could not be ruled out." -f $unreadable)
        }

        <#
            ---- and now the part that actually decides whether a human sees it -

            `Visible` is a property of the shape, not a statement about the
            viewport. Both buttons reported Visible=True through every release in
            which the operator could not find one of them.

            What made the sync button findable is that its anchor row is inside
            the frozen band, so it never scrolls away. So the invariant is
            comparative, and it is the only one worth asserting: the reference
            button must be in the SAME PANE as the sync button. If the sync
            button is in the frozen rows, so is this one; if the workbook has no
            frozen panes, the test is vacuous and says nothing, which is honest —
            with no split there is nothing to fall off the wrong side of.
        #>
        $syncGeom = Get-LeventGeometry $syncVerify
        $refGeom = Get-LeventGeometry $refVerify

        if ($refGeom.Width -le 1 -or $refGeom.Height -le 1) {
            throw ("the reference-data button measures {0}x{1}; a shape that size is invisible whatever Visible says" -f $refGeom.Width, $refGeom.Height)
        }

        # Overlap is the other way a present button is not a visible one.
        $overlaps = -not (
            ($syncGeom.Left + $syncGeom.Width -le $refGeom.Left) -or
            ($refGeom.Left + $refGeom.Width -le $syncGeom.Left) -or
            ($syncGeom.Top + $syncGeom.Height -le $refGeom.Top) -or
            ($refGeom.Top + $refGeom.Height -le $syncGeom.Top)
        )
        if ($overlaps) { throw 'the reference-data button is stacked on top of the sync button' }

        $splitRow = 0
        $splitColumn = 0
        try {
            $sheet.Activate()
            $splitRow = [int]$excel.ActiveWindow.SplitRow
            $splitColumn = [int]$excel.ActiveWindow.SplitColumn
        }
        catch { }

        if ($splitRow -gt 0 -or $splitColumn -gt 0) {
            $syncFrozenRow = ($syncGeom.Row -le $splitRow)
            $refFrozenRow = ($refGeom.Row -le $splitRow)
            $syncFrozenCol = ($syncGeom.Column -le $splitColumn)
            $refFrozenCol = ($refGeom.Column -le $splitColumn)

            if ($syncFrozenRow -ne $refFrozenRow -or $syncFrozenCol -ne $refFrozenCol) {
                throw ("the reference-data button is in a different pane from the sync button (split at row {0}, column {1}: sync anchors at row {2} col {3}, reference at row {4} col {5}). It would scroll out of sight." -f `
                    $splitRow, $splitColumn, $syncGeom.Row, $syncGeom.Column, $refGeom.Row, $refGeom.Column)
            }
            Write-Host ("verify   both buttons share the frozen pane (split row {0})" -f $splitRow) -ForegroundColor Green
        }

        # The caption is what the operator reads. The shape NAME is not it.
        $refCaptionActual = Get-LeventCaption $refVerify
        if ($refCaptionActual -ne $refCaption -and $refCaptionActual -ne 'Create missing reference data') {
            Write-Warning ("The reference button reads '{0}', expected '{1}'." -f $refCaptionActual, $refCaption)
        }

        Write-Host ("verify   sync button      {0} at {1} visible -> {2}" -f $syncVerify.Name, (Get-LeventCellAddress $syncVerify), $syncAction) -ForegroundColor Green
        Write-Host ("verify   reference button {0} at {1} visible -> {2}" -f $refVerify.Name, (Get-LeventCellAddress $refVerify), $refAction) -ForegroundColor Green
        Write-Host ("verify   reference caption '{0}'" -f $refCaptionActual) -ForegroundColor Green
        Write-Host ("verify   geometry sync L={0} T={1} {2}x{3} | reference L={4} T={5} {6}x{7}" -f `
            [math]::Round($syncGeom.Left, 1), [math]::Round($syncGeom.Top, 1), [math]::Round($syncGeom.Width, 1), [math]::Round($syncGeom.Height, 1),
            [math]::Round($refGeom.Left, 1), [math]::Round($refGeom.Top, 1), [math]::Round($refGeom.Width, 1), [math]::Round($refGeom.Height, 1)) -ForegroundColor DarkGray
    }


    <#
        ---- رمز الأمين: the column, then its number format --------------------

        The workbook and the server share ONE column contract:
        `WorkbookContract.php` validates an uploaded file against exactly these
        headers in exactly this order, so a workbook missing this column is
        refused by Smart Import as structurally wrong even though nothing else
        about it is. Adding it by hand means getting the spelling, the position,
        the table membership and the number format all right; this does it the
        same way every time, and says so when it was already there.

        Text format is not cosmetic. Excel decides a cell's type on ENTRY: type
        001234 into a General cell and the file stores the number 1234 -- the
        zeros are gone from the data, not merely from the display, and no
        care taken later can recover them.
    #>
    $ameen = ''
    try { $ameen = [string]$excel.Run('LeventEnsureAmeenColumn') } catch { $ameen = 'FAIL ' + $_.Exception.Message }
    Write-Host "ameen    column: $ameen"
    if ($ameen -notlike 'ok*') {
        Write-Warning 'The Ameen column could not be added. The code is installed, but Smart Import will refuse this workbook until the column exists.'
    }
    else {
        $ameenFormat = ''
        try { $ameenFormat = [string]$excel.Run('LeventEnsureAmeenTextFormat') } catch { $ameenFormat = 'FAIL ' + $_.Exception.Message }
        Write-Host "ameen    format: $ameenFormat"
        if ($ameenFormat -notlike 'ok*') {
            Write-Warning 'The Ameen column is not formatted as Text; a code typed with leading zeros will lose them.'
        }
    }

    # ---- mapping report (reads only) -----------------------------------------
    $verify = ''
    try { $verify = [string]$excel.Run('LeventVerifyMapping') } catch { $verify = 'FAIL ' + $_.Exception.Message }
    Write-Host "mapping  $verify"
    if ($verify -notlike 'ok*') {
        Write-Warning 'The mapping did not resolve. The code is installed, but the sheet headers do not match.'
        Write-Warning 'Nothing will sync until that is fixed -- see VERIFY-AFTER-INSTALL.md step 3.'
    }

    $book.Save()
    $committed = $true
    Write-Host 'saved' -ForegroundColor Green
}
catch {
    Write-Host ''
    Write-Host 'INSTALL FAILED.' -ForegroundColor Red
    Write-Host $_.Exception.Message -ForegroundColor Red
    Write-Host ''
    Write-Host 'The workbook was closed WITHOUT saving, so the file on disk is unchanged.' -ForegroundColor Yellow
    Write-Host "A backup of it was also written: $backup" -ForegroundColor Yellow
    throw
}
finally {
    # Save on the way out ONLY if everything above succeeded. Closing without
    # saving is what guarantees a failed run cannot leave a half-installed
    # workbook behind.
    if ($book) { try { $book.Close($committed) } catch { } }
    try { $excel.Quit() } catch { }
    [Runtime.InteropServices.Marshal]::ReleaseComObject($excel) | Out-Null
    Remove-Item -LiteralPath $Stage -Recurse -Force -ErrorAction SilentlyContinue
}

Write-Host ''
Write-Host 'Done. Now work through VERIFY-AFTER-INSTALL.md before using the file.' -ForegroundColor Green
Write-Host "Backup kept at: $backup"
