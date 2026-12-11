<#
    Install the LEVENT sync pack into a workbook.

    Works on a COPY. The source workbook is never opened for writing, so the V5
    baseline stays exactly as it was found.

    What it does, in order:
      1. copy the workbook to -Target (unless -InPlace);
      2. remove the retired modules (LeventBatch, LeventBatchReviewForm);
      3. replace/import the pack modules;
      4. replace the LeventCredentialSetupForm CODE behind the existing V5
         form designer (pushed through CodeModule, never a .frm file -- a .frm
         is read in the ANSI codepage and destroys Arabic at export);
      5. compile-check via LeventSelfCheck, which is why that canary exists:
         VBA reports a project that fails to compile as "macro not found" on
         whatever you tried to run, which reads like a missing module rather
         than a syntax error two files away;
      6. scan every module of the installed project for literal "??" runs in
         executable string literals -- the fingerprint of Arabic destroyed by
         an ANSI codepage -- and FAIL the install if a pack-owned module
         carries one;
      7. bind the sheet button to LeventSyncSelection with a LOCAL OnAction --
         no workbook name, no path, so the button keeps working after the file
         is renamed, moved or reopened;
      8. save and close.
#>
param(
    [Parameter(Mandatory = $true)][string]$Source,
    [Parameter(Mandatory = $true)][string]$Pack,
    [string]$Target = '',
    [string]$SheetName = '',
    [string]$ButtonCell = 'T2',
    [switch]$SkipButton
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path $Source)) { throw "source workbook not found: $Source" }
if ($Target -eq '') { $Target = [IO.Path]::ChangeExtension($Source, $null) + '-sync.xlsm' }

Copy-Item -LiteralPath $Source -Destination $Target -Force
Write-Output "copied -> $Target"

# The modules the pack replaces or adds, and the ones it retires.
$Retire = @('LeventBatch', 'LeventBatchReviewForm')
$Import = @(
    'LeventText.bas', 'LeventJson.bas', 'LeventFinancial.bas',
    'LeventCredentialStore.bas', 'LeventApiClient.bas',
    'LeventAccountMapper.bas', 'LeventSync.bas'
)

$excel = New-Object -ComObject Excel.Application
$excel.Visible = $false
$excel.DisplayAlerts = $false
$excel.EnableEvents = $false
$book = $null

try {
    $book = $excel.Workbooks.Open($Target)
    $project = $book.VBProject

    foreach ($name in $Retire) {
        $c = $project.VBComponents | Where-Object { $_.Name -eq $name }
        if ($c) { $project.VBComponents.Remove($c); Write-Output "retired  $name" }
    }

    foreach ($file in $Import) {
        $path = Join-Path $Pack $file
        if (-not (Test-Path $path)) { throw "pack file missing: $path" }
        $name = [IO.Path]::GetFileNameWithoutExtension($file)
        $existing = $project.VBComponents | Where-Object { $_.Name -eq $name }
        if ($existing) { $project.VBComponents.Remove($existing) }
        $null = $project.VBComponents.Import((Resolve-Path $path).Path)
        Write-Output "imported $name"
    }

    # The credential form's CODE, behind the designer V5 already installed.
    # The controls (txtToken, lblPrompt, btnSave, btnCancel) live in the
    # form's binary designer and are untouched; only the module text is
    # replaced, so its dialogs go through LeventMsg like everything else.
    $formCode = Join-Path $Pack 'forms\LeventCredentialSetupForm.vba.txt'
    $form = $project.VBComponents | Where-Object { $_.Name -eq 'LeventCredentialSetupForm' }
    if ($form) {
        if (-not (Test-Path $formCode)) { throw "pack file missing: $formCode" }
        $cm = $form.CodeModule
        if ($cm.CountOfLines -gt 0) { $cm.DeleteLines(1, $cm.CountOfLines) }
        $cm.AddFromString([IO.File]::ReadAllText((Resolve-Path $formCode).Path))
        Write-Output "form code LeventCredentialSetupForm"
    } else {
        # Without the form the mapper does not compile, and the canary below
        # fails loudly -- this line just names the real cause first.
        Write-Warning "LeventCredentialSetupForm not found in the workbook; is this the V5-derived file?"
    }

    # Compile canary. A broken project must fail HERE, loudly, rather than be
    # handed over as a workbook whose button silently does nothing.
    $probe = $excel.Run("LeventSelfCheck")
    if ($probe -ne 'levent-vba-ok') { throw "self-check returned '$probe'" }
    Write-Output "self-check ok"

    # Arabic canary. A "??" run inside an executable string literal is what
    # Arabic looks like after an ANSI codepage ate it -- the exact defect the
    # LeventU encoding exists to prevent. Every component is scanned; a hit in
    # a module this pack owns fails the install, a hit anywhere else is warned
    # about, because the workbook's own legacy modules are not ours to break
    # the install over.
    $owned = @($Import | ForEach-Object { [IO.Path]::GetFileNameWithoutExtension($_) }) + 'LeventCredentialSetupForm'
    $mojibake = @()
    foreach ($component in $project.VBComponents) {
        $cm = $component.CodeModule
        if ($cm.CountOfLines -lt 1) { continue }
        $lines = $cm.Lines(1, $cm.CountOfLines) -split "`r`n"
        for ($i = 0; $i -lt $lines.Count; $i++) {
            $line = $lines[$i]
            if ($line.TrimStart().StartsWith("'")) { continue }   # comment line
            if ($line -match '"[^"]*\?\?[^"]*"') {
                $mojibake += ('{0}:{1}: {2}' -f $component.Name, ($i + 1), $line.Trim())
            }
        }
    }
    if ($mojibake.Count -gt 0) {
        $fatal = $mojibake | Where-Object { ($_ -split ':')[0] -in $owned }
        $mojibake | ForEach-Object { Write-Warning "mojibake string: $_" }
        if ($fatal.Count -gt 0) { throw "install produced '??' strings in pack modules -- Arabic was destroyed" }
    }
    Write-Output "arabic scan ok"

    if (-not $SkipButton) {
        $sheet = $null
        if ($SheetName -ne '') {
            $sheet = $book.Worksheets.Item($SheetName)
        } else {
            # The sheet the mapper itself resolves, so the button lands on the
            # same sheet the sync reads rather than on one that merely looks
            # right. Asked by NAME: LeventMapperSheet raises when no accounts
            # sheet exists, and an unhandled VBA error crossing COM can take
            # the Excel instance down with it.
            $resolved = [string]$excel.Run("LeventMapperSheetName")
            if ($resolved -eq '') {
                # Built from code points: a literal Arabic string in a .ps1 is read
                # in the console codepage and becomes mojibake, or a parse error.
                $accepted = ([char]0x0627 + [char]0x0644 + [char]0x0635 + [char]0x0641 + [char]0x062D + [char]0x0629 + [char]0x0020 + [char]0x0627 + [char]0x0644 + [char]0x0631 + [char]0x0626 + [char]0x064A + [char]0x0633 + [char]0x064A + [char]0x0629) + ', ' + ([char]0x0639 + [char]0x0627 + [char]0x0645)
                throw "no accounts sheet found. Accepted names: $accepted"
            }
            $sheet = $book.Worksheets.Item($resolved)
        }

        $existing = @()
        foreach ($shape in $sheet.Shapes) {
            if ($shape.Name -like 'LeventSyncButton*') { $existing += $shape.Name }
        }
        foreach ($n in $existing) { $sheet.Shapes.Item($n).Delete() }

        $anchor = $sheet.Range($ButtonCell)
        $btn = $sheet.Buttons().Add($anchor.Left, $anchor.Top, 120, 30)
        $btn.Name = 'LeventSyncButton'
        $btn.Caption = [char]0x0645 + [char]0x0632 + [char]0x0627 + [char]0x0645 + [char]0x0646 + [char]0x0629 + ' LEVENT'
        # LOCAL binding: the macro name alone. A binding written as
        # "'Book.xlsm'!Macro" points at whichever workbook installed it and
        # breaks the moment this file is renamed or that one is absent.
        $btn.OnAction = 'LeventSyncSelection'
        Write-Output ("button   {0} -> {1}" -f $ButtonCell, $btn.OnAction)
    }

    $book.Save()
    Write-Output "saved"
}
finally {
    if ($book) { $book.Close($true) }
    $excel.Quit()
    [System.Runtime.InteropServices.Marshal]::ReleaseComObject($excel) | Out-Null
}
