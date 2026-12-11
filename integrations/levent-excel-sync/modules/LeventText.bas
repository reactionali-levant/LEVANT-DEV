Attribute VB_Name = "LeventText"
Option Explicit

' Unicode text for a codepage-bound language.
'
' A VBA code module is stored in the VBA project's ANSI codepage. On a
' Windows-1252 machine every Arabic character written into VBA source is stored
' as a literal "?" - the loss happens in storage, not in transit, so no import
' mechanism avoids it. The pack files are therefore pure ASCII and carry every
' Arabic runtime string as LeventU("<code points>").
'
' LeventU restores the STRING correctly - and that alone is not enough, which
' is the second half of this module. VBA's own MsgBox is an ANSI API: it
' down-converts the (correct) Unicode string through the system codepage at
' display time, so on a non-Arabic Windows locale every Arabic dialog renders
' as "?????" even though the string in memory is right. That is why the
' workbook kept showing question marks after the encoding was fixed. LeventMsg
' below calls MessageBoxW - the wide-character API - which displays the string
' as it is, on any locale. Every user-facing dialog in this pack goes through
' it; nothing calls raw MsgBox.

#If VBA7 Then
    Private Declare PtrSafe Function MessageBoxW Lib "user32" ( _
        ByVal hWnd As LongPtr, ByVal lpText As LongPtr, _
        ByVal lpCaption As LongPtr, ByVal uType As Long) As Long
#Else
    Private Declare Function MessageBoxW Lib "user32" ( _
        ByVal hWnd As Long, ByVal lpText As Long, _
        ByVal lpCaption As Long, ByVal uType As Long) As Long
#End If

' Install-time canary. VBA reports a project that fails to compile as
' "macro not found" on whatever you tried to run, which reads like a missing
' module rather than a syntax error two files away. The installer runs this
' immediately after saving: if the project is broken, the install fails loudly
' instead of handing over a workbook whose button does nothing.
Public Function LeventSelfCheck() As String
    LeventSelfCheck = "levent-vba-ok"
End Function

' ---------------------------------------------------------------------------
' Make the compiler resolve every module, and execute nothing.
'
' ## Why LeventSelfCheck was not enough
'
' It returned "levent-vba-ok" from a workbook whose LeventApiClient could not
' compile, and the installer believed it. VBA compiles ON DEMAND: running a
' macro compiles that procedure and what it calls, and nothing else. This
' module calls nothing, so a broken module three files away was never parsed
' and the canary was answering a question nobody had asked.
'
' Every probe the pack had shared that blind spot. LeventVerifyMapping reaches
' the mapper; LeventSyncDryRun builds rows and returns before any HTTP call;
' LeventReferenceDataDryRun returns early on an empty selection. Not one of
' them touched LeventApiClient, which is precisely where the defect was.
'
' ## How this forces it
'
' `If False Then` is not dead code to the compiler. VBA parses and compiles
' the body regardless of the condition, so naming a procedure from every
' module here makes the compiler resolve every one of them — while the
' procedures themselves never run. No sheet is read, no request is sent, no
' dialog appears.
'
' ## What it does NOT catch
'
' A symbol that fails to RESOLVE, it catches. A module whose declarations are in
' the wrong PLACE, it does not: the misplaced constants that caused this
' regression still resolve, so this returns "levent-compile-ok" for a module the
' VBE refuses to open. Driving the VBE's own "Compile VBAProject" against a
' deliberately broken workbook did not discriminate either - importing a module
' over COM is more tolerant than the editor is.
'
' That defect class is caught in the repository, before any import, by
' LeventVbaDeclarationLayoutTest. This canary is the second net, not the first.
'
' A module added to the pack belongs in the list below. `LeventVbaPackContractTest`
' asserts that every shipped module is named here, so forgetting is a failing
' test rather than a silent hole.
' ---------------------------------------------------------------------------
Public Function LeventCompileCheck() As String
    Dim Ignored As Variant
    Dim IgnoredBool As Boolean
    Dim IgnoredText As String

    If False Then
        ' LeventJson
        Ignored = LeventJsonParse("{}")
        IgnoredText = LeventJsonStringify("")
        ' LeventFinancial
        LeventParseFinancialCell "", "", Ignored, Ignored
        ' LeventCredentialStore
        IgnoredText = LeventReadCredential()
        ' LeventApiClient - the module the shipped defect was in
        Set Ignored = LeventApiSyncRows("", New Collection)
        Set Ignored = LeventApiReferenceDataPreview("", New Collection)
        Set Ignored = LeventApiReferenceDataApply("", New Collection)
        IgnoredBool = LeventResponseSucceeded(Nothing)
        IgnoredText = LeventApiErrorMessage(Nothing)
        ' LeventAccountMapper
        IgnoredText = LeventMapperSheetName()
        IgnoredText = LeventMapperBaseUrl()
        IgnoredText = LeventVerifyMapping()
        IgnoredText = LeventEnsureAmeenColumn()
        IgnoredText = LeventEnsureAmeenTextFormat()
        ' LeventSync
        LeventSyncSelection
        IgnoredText = LeventSyncDryRun()
        ' LeventReport
        LeventReportShow
        ShowUserForm
        LeventReportApply ""
        IgnoredText = LeventReportDestinationFor("")
        ' LeventReferenceData
        LeventCreateMissingReferenceData
        IgnoredText = LeventReferenceDataDryRun()
    End If

    LeventCompileCheck = "levent-compile-ok"
End Function

Public Function LeventU(ByVal CodePoints As String) As String
    Dim Parts() As String
    Dim Index As Long
    Dim Builder As String

    Parts = Split(CodePoints, " ")
    For Index = LBound(Parts) To UBound(Parts)
        Builder = Builder & ChrW$(CLng("&H" & Parts(Index)))
    Next Index
    LeventU = Builder
End Function

' The one dialog this pack shows. A drop-in for MsgBox: the VBA button
' constants (vbYesNo, vbQuestion, vbDefaultButton2...) are numerically the
' WinAPI MB_* values, and the return values (vbYes = IDYES = 6...) match too,
' so callers keep their MsgBox vocabulary. RTL reading order and right
' alignment are added because every message here is Arabic; the two flags do
' not affect which buttons appear.
Public Function LeventMsg( _
    ByVal Text As String, _
    Optional ByVal Buttons As Long = 0, _
    Optional ByVal Title As String = "LEVENT" _
) As VbMsgBoxResult
    Const MB_RTLREADING As Long = &H100000
    Const MB_RIGHT As Long = &H80000

    LeventMsg = MessageBoxW( _
        Application.hWnd, StrPtr(Text), StrPtr(Title), _
        Buttons Or MB_RTLREADING Or MB_RIGHT)
End Function
