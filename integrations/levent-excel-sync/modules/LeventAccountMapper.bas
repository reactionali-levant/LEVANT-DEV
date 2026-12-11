Attribute VB_Name = "LeventAccountMapper"
Option Explicit

' ---------------------------------------------------------------------------
' WORKBOOK-SPECIFIC MAPPING - taken from the real workbook, not guessed.
'
' Sheet "3am" (Arabic), ListObject "Table2" (Arabic), header row 2, data A..S. Three
' headers carry a TRAILING SPACE and one carries a typo in the source file.
' They are reproduced here exactly, because matching is exact by design: a
' header that silently "nearly" matches is how a value lands in the wrong
' column. This is the same nineteen-column contract the server states in
' WorkbookContract.php; the two must agree.
' ---------------------------------------------------------------------------
Private Const LEVENT_BASE_URL As String = "https://sl-helper.levant-link.com"
Private Const LEVENT_HEADER_ROW As Long = 2            ' Fallback only, if the Table is missing.

' VBA requires every module-level declaration to appear before the first
' procedure; these used to sit lower and the project failed to compile,
' which Excel reports as "macro not found".
Private Type LEVENT_GUID
    Data1 As Long
    Data2 As Integer
    Data3 As Integer
    Data4(0 To 7) As Byte
End Type

#If VBA7 Then
    Private Declare PtrSafe Function CoCreateGuid Lib "ole32.dll" (ByRef Guid As LEVENT_GUID) As Long
    Private Declare PtrSafe Function StringFromGUID2 Lib "ole32.dll" ( _
        ByRef Guid As LEVENT_GUID, ByVal Buffer As LongPtr, ByVal BufferChars As Long) As Long
#Else
    Private Declare Function CoCreateGuid Lib "ole32.dll" (ByRef Guid As LEVENT_GUID) As Long
    Private Declare Function StringFromGUID2 Lib "ole32.dll" ( _
        ByRef Guid As LEVENT_GUID, ByVal Buffer As Long, ByVal BufferChars As Long) As Long
#End If
' --- end of module-level declarations; procedures only from here down --------

' The one payload field both sub-entity headers resolve to, and the
' bookkeeping key holding the legacy column when a sheet carries both.
Private Const LEVENT_PLACE_FIELD As String = "distribution_place_name"
' The one field read as TEXT whatever Excel thinks the cell is. See
' ReadTextValue for why an Ameen code must never take the numeric path.
Private Const LEVENT_AMEEN_FIELD As String = "ameen_code"
Private Const LEVENT_PLACE_LEGACY_KEY As String = "__distribution_place_legacy"

' ---------------------------------------------------------------------------
' The accounts worksheet, under either of its two names.
'
' The sheet was renamed. Workbooks in use head it "al-safha al-ra'isiyya"; the one this
' pack was built against headed it "aam". Both are the same sheet and
' the same nineteen-column table.
'
' Resolving only the old name is what produced "Run-time error 9: Subscript out
' of range" on a renamed workbook: `Worksheets("name")` raises rather than
' returning Nothing, and the raw VBA error reached the operator naming neither
' the sheet nor the accepted alternatives. Nobody sees that error for this
' condition again - see ResolveAccountsSheet.
' ---------------------------------------------------------------------------
Private Function LeventSheetNameCurrent() As String
    LeventSheetNameCurrent = LeventU("0627 0644 0635 0641 062D 0629 0020 0627 0644 0631 0626 064A 0633 064A 0629")
End Function

Private Function LeventSheetNameLegacy() As String
    LeventSheetNameLegacy = LeventU("0639 0627 0645")
End Function

' ListObject; the header row is resolved from it.
Private Function LeventTableName() As String
    LeventTableName = LeventU("0627 0644 062C 062F 0648 0644 0032")
End Function

Private Function HeaderAccountNumber() As String
    HeaderAccountNumber = LeventU("0627 0644 0631 0642 0645")
End Function

' ---------------------------------------------------------------------------
' The FULL authoritative map: every mapped workbook column.
'
' This used to omit S/N, the service status, the type, the payment day and the
' three hierarchy names, on the assumption that the workbook was a restricted
' patch client. That assumption was wrong about the product: for the Data
' Entry workflow the selected row IS the authoritative record, so every mapped
' column is read and sent. The ONLY unmapped column is the account number -
' the selector, not a field. The server still decides: allocation machinery,
' row colour and the device type have no key here and no writable server
' field, and rows the domain refuses come back as named per-row failures.
' ---------------------------------------------------------------------------
' ---------------------------------------------------------------------------
' The sub-entity column, under either of its two names.
'
' The business renamed this field: the workbook now heads it "al-jiha al-far`iyya",
' where it used to read "makan al-tawzi`". They are the SAME field and both
' resolve to the one payload key `source_distribution_place` - the server's
' name for it is unchanged.
'
' Both are accepted so nobody has to rename a header in a live workbook. The
' current spelling is preferred; the legacy one is a compatibility alias and
' stays supported.
' ---------------------------------------------------------------------------
Private Function LeventPlaceHeaderCurrent() As String
    LeventPlaceHeaderCurrent = LeventU("0627 0644 062C 0647 0629 0020 0627 0644 0641 0631 0639 064A 0629")
End Function

Private Function LeventPlaceHeaderLegacy() As String
    LeventPlaceHeaderLegacy = LeventU("0645 0643 0627 0646 0020 0627 0644 062A 0648 0632 064A 0639")
End Function

Private Function LeventHeaderMap() As Object
    Dim Map As Object
    Set Map = CreateObject("Scripting.Dictionary")
    Map.CompareMode = vbBinaryCompare

    ' API field                         Exact workbook header.
    ' B - Finance's own identifier for the account, in their external
    ' accounting program (الأمين). Inserted here in 2026-09; every column
    ' to its right moved one place, and NOTHING in this module noticed,
    ' because every column is found by its header rather than by its
    ' position. That is the whole reason FindHeaderColumn exists.
    Map.Add "ameen_code", LeventU("0631 0645 0632 0020 0627 0644 0623 0645 064A 0646")   ' B
    Map.Add "device_type_text", LeventU("0627 0644 0646 0648 0639")                     ' C
    Map.Add "account_name", LeventU("0627 0633 0645 0020 0627 0644 062D 0633 0627 0628 0020")                         ' D - trailing space is in the file
    Map.Add "device_serial_number", "S/N"                    ' E
    Map.Add "device_kit", "KIT"                              ' F
    Map.Add "device_ut_identifier", "UT"                     ' G
    Map.Add "acc_identifier", "ACC"                          ' H
    Map.Add "notes", LeventU("0645 0644 0627 062D 0638 0627 062A")                               ' I
    Map.Add "classification_name", LeventU("0627 0644 062A 0635 0646 064A 0641")        ' J
    Map.Add "entity_name", LeventU("0627 0644 062C 0647 0629")                        ' K
    ' L - two spellings, one field. See LeventPlaceHeaderCurrent below.
    Map.Add "distribution_place_name", LeventU("0627 0644 062C 0647 0629 0020 0627 0644 0641 0631 0639 064A 0629")
    Map.Add "due_date", LeventU("062A 0627 0631 064A 062D 0020 0627 0633 062A 062D 0642 0627 0642 0020 0627 0644 062F 0641 0639")                              ' M - the typo is in the file
    Map.Add "financial_status", LeventU("0627 0644 062D 0627 0644 0629 0020 0627 0644 0645 0627 0644 064A 0629")               ' N
    Map.Add "payment_date", LeventU("062A 0627 0631 064A 062E 0020 0627 0644 062F 0641 0639")                     ' O - a formula; its EVALUATED value is sent
    Map.Add "ownership_type", LeventU("0646 0648 0639 0020 0627 0644 0645 0644 0643 064A 0629")                  ' P
    Map.Add "billing_account", LeventU("062D 0633 0627 0628 0020 0627 0644 0641 0648 062A 0631 0629")                   ' Q
    Map.Add "financial_amount", LeventU("0627 0644 0642 064A 0645 0629 0020 0627 0644 0645 0627 0644 064A 0629")               ' R
    Map.Add "service_status", LeventU("062D 0627 0644 0629 0020 0627 0644 062E 062F 0645 0629 0020")                    ' S - trailing space

    ' DERIVED, not mapped:
    '   (nothing.) currency used to be derived out of the financial column by
    '   LeventFinancial and sent alongside the amount. The server removed
    '   currency from the account financial value, so it is no longer sent.
    '   LeventFinancial still reads it, but only to locate the amount inside a
    '   legacy cell like "130 USD", and the code is then discarded.
    '
    ' Never mapped:
    '   A  account number - the selector, not a field.

    Set LeventHeaderMap = Map
End Function
' ---------------------------------------------------------------------------

' ---------------------------------------------------------------------------
' Accessors for LeventSync. The workbook knowledge - which sheet, which
' columns, which base URL - lives in exactly this one file.
' ---------------------------------------------------------------------------
' The ONE worksheet resolver. LeventSyncSelection, LeventSyncDryRun,
' LeventVerifyMapping and both installers all reach the sheet through this, so
' a workbook that resolves for one of them resolves for all of them.
' The resolved sheet's NAME, or "" when no compatible sheet exists.
'
' Non-raising on purpose, and it is automation that needs it. An unhandled
' VBA error crossing the COM boundary can take the whole Excel instance down -
' measured: probing LeventMapperSheet on a workbook with no accounts sheet
' killed the host, and the next call came back "RPC server is unavailable".
' The macros a person runs still raise, because their own handlers turn that
' into a readable LEVENT message; the installer asks this instead.
Public Function LeventMapperSheetName() As String
    On Error Resume Next
    LeventMapperSheetName = ResolveAccountsSheet().Name
    On Error GoTo 0
End Function

Public Function LeventMapperSheet() As Worksheet
    Set LeventMapperSheet = ResolveAccountsSheet()
End Function

Public Function LeventMapperBaseUrl() As String
    LeventMapperBaseUrl = LEVENT_BASE_URL
End Function

Public Function LeventMapperNewUuid() As String
    LeventMapperNewUuid = NewOperationUuid()
End Function

Public Function LeventMapperColumns(ByVal Sheet As Worksheet, ByRef DataRange As Range) As Object
    Dim HeaderRange As Range

    ResolveRanges Sheet, HeaderRange, DataRange
    Set LeventMapperColumns = ResolveColumns(HeaderRange)
End Function

Public Function LeventMapperReadFields(ByVal Sheet As Worksheet, ByVal RowNumber As Long, ByVal Columns As Object) As Object
    Set LeventMapperReadFields = ReadAllowedFields(Sheet, RowNumber, Columns)
End Function

' ---------------------------------------------------------------------------
' One-time token setup, so a normal employee never opens the VBA editor.
'
' This used to be `LeventCredentialSetupForm.Show vbModal`, and that one line
' made the ENTIRE project depend at COMPILE TIME on a UserForm. A workbook
' without that form could not compile, and VBA reports a project that will not
' compile as "macro not found" on whatever you tried to run - so a missing
' dialog presented as a missing sync. No component of this pack may depend on
' a component the pack cannot ship.
'
' The prompt now comes from Windows itself (LeventPromptForCredential), which
' is masked, Unicode-capable and always present. The token goes straight to
' Windows Credential Manager and passes through nothing else.
' ---------------------------------------------------------------------------
Public Sub LeventSetupCredential()
    Dim Answer As VbMsgBoxResult
    Dim Token As String

    On Error GoTo Failed

    If LeventCredentialExists() Then
        Answer = LeventMsg( _
            LeventU("064A 0648 062C 062F 0020 0631 0645 0632 0020 004C 0045 0056 0045 004E 0054 0020 0645 062D 0641 0648 0638 0020 0628 0627 0644 0641 0639 0644 0020 0639 0644 0649 0020 0647 0630 0627 0020 0627 0644 062C 0647 0627 0632 002E") & vbCrLf & LeventU("0647 0644 0020 062A 0631 064A 062F 0020 0627 0633 062A 0628 062F 0627 0644 0647 061F"), _
            vbYesNo + vbQuestion + vbDefaultButton2, "LEVENT")
        If Answer <> vbYes Then Exit Sub
    End If

    Token = LeventPromptForCredential()
    ' Cancelled: nothing was asked of Credential Manager, so an existing token
    ' is exactly as it was.
    If Len(Token) = 0 Then Exit Sub

    LeventStoreCredential Token
    Token = vbNullString

    LeventMsg LeventU("062A 0645 0020 062D 0641 0638 0020 0627 0644 0631 0645 0632 0020 0628 0646 062C 0627 062D 002E"), vbInformation, "LEVENT"
    Exit Sub

Failed:
    Token = vbNullString
    LeventMsg Err.Description, vbExclamation, "LEVENT"
End Sub

Public Sub LeventForgetCredential()
    On Error GoTo Failed
    LeventDeleteCredential
    LeventMsg LeventU("062A 0645 0020 062D 0630 0641 0020 0627 0644 0631 0645 0632 0020 0645 0646 0020 0647 0630 0627 0020 0627 0644 062C 0647 0627 0632 002E"), vbInformation, "LEVENT"
    Exit Sub
Failed:
    LeventMsg Err.Description, vbExclamation, "LEVENT"
End Sub

' ---------------------------------------------------------------------------
' Does this workbook still match the mapping?
'
' Resolves every mapped header through the real code path - ResolveRanges and
' ResolveColumns, not a copy of them - so it fails on exactly what a sync
' would fail on. It reads nothing and sends nothing.
' ---------------------------------------------------------------------------
' ---------------------------------------------------------------------------
' Add رمز الأمين to the accounts table if it is not there yet.
'
' The workbook and the server contract are ONE contract: WorkbookContract.php
' validates an uploaded file against exactly these headers in exactly this
' order, so a workbook without this column meets `workbook_structure_invalid`
' on a file that is otherwise correct. Adding it by hand means getting the
' spelling, the position, the table membership and the number format all right;
' this does it once, the same way, every time.
'
' Position 2 - immediately after الرقم - is the business's choice: reconciling
' with الأمين means quoting our number and theirs together.
'
' Inserting a table column shifts every column to its right one place. Excel
' rewrites its own formula and structured references when it does that, and
' nothing in this pack reads a column by position - every one is found by its
' header - so the shift costs nothing.
'
' Idempotent: a workbook that already has the column is left alone, and the
' function says so rather than adding a second one.
' ---------------------------------------------------------------------------
Public Function LeventEnsureAmeenColumn() As String
    Dim Sheet As Worksheet
    Dim Table As ListObject
    Dim HeaderRange As Range
    Dim DataRange As Range
    Dim Header As String
    Dim NewColumn As ListColumn

    On Error GoTo Failed
    Header = CStr(LeventHeaderMap()(LEVENT_AMEEN_FIELD))
    Set Sheet = LeventMapperSheet()
    ResolveRanges Sheet, HeaderRange, DataRange

    If FindHeaderColumnOptional(HeaderRange, Header) > 0 Then
        LeventEnsureAmeenColumn = "ok present"
        Exit Function
    End If

    ' Only a real ListObject is extended. A sheet without one is a workbook
    ' this pack does not recognise, and guessing at a range to insert into is
    ' how a script destroys somebody's data.
    On Error Resume Next
    Set Table = Sheet.ListObjects(LeventTableName())
    On Error GoTo Failed
    If Table Is Nothing Then
        If Sheet.ListObjects.Count = 1 Then Set Table = Sheet.ListObjects(1)
    End If
    If Table Is Nothing Then
        LeventEnsureAmeenColumn = "FAIL no accounts table to extend"
        Exit Function
    End If

    Set NewColumn = Table.ListColumns.Add(2)
    NewColumn.Name = Header
    If Not NewColumn.DataBodyRange Is Nothing Then NewColumn.DataBodyRange.NumberFormat = "@"

    LeventEnsureAmeenColumn = "ok added"
    Exit Function
Failed:
    LeventEnsureAmeenColumn = "FAIL " & Err.Description
End Function

' ---------------------------------------------------------------------------
' Format the Ameen column as Text, so a code keeps its leading zeros.
'
' This is the half of the identifier rule that has to happen BEFORE anybody
' types. Excel decides a cell's type on entry: 001234 into a General cell is
' stored as the number 1234 and the zeros are gone from the file, not merely
' from the display, so no amount of care on the read side can recover them.
' NumberFormat = "@" makes Excel keep what was typed.
'
' Idempotent, and it never touches a value: only the number format of the
' column the header names. Run by the owner installer after an import, and
' safe to run again by hand at any time.
' ---------------------------------------------------------------------------
Public Function LeventEnsureAmeenTextFormat() As String
    Dim Sheet As Worksheet
    Dim HeaderRange As Range
    Dim DataRange As Range
    Dim AmeenColumn As Long

    On Error GoTo Failed
    Set Sheet = LeventMapperSheet()
    ResolveRanges Sheet, HeaderRange, DataRange
    AmeenColumn = FindHeaderColumn(HeaderRange, CStr(LeventHeaderMap()(LEVENT_AMEEN_FIELD)))

    Sheet.Range(Sheet.Cells(DataRange.Row, AmeenColumn), _
                Sheet.Cells(DataRange.Row + DataRange.Rows.Count - 1, AmeenColumn)).NumberFormat = "@"

    LeventEnsureAmeenTextFormat = "ok column=" & CStr(AmeenColumn)
    Exit Function
Failed:
    LeventEnsureAmeenTextFormat = "FAIL " & Err.Description
End Function

Public Function LeventVerifyMapping() As String
    Dim Sheet As Worksheet
    Dim HeaderRange As Range
    Dim DataRange As Range
    Dim Columns As Object

    On Error GoTo Failed
    Set Sheet = LeventMapperSheet()
    ResolveRanges Sheet, HeaderRange, DataRange
    Set Columns = ResolveColumns(HeaderRange)

    ' Counts exactly the workbook headers this mapping resolves, and
    ' ResolveColumns raises if any one of them is missing or duplicated - so
    ' reaching this line at all is the real assertion. Bookkeeping keys are
    ' excluded, or a sheet carrying both sub-entity spellings would report one
    ' mapped header more than it has fields.
    Dim Key As Variant
    Dim Mapped As Long
    For Each Key In Columns.Keys
        If Left$(CStr(Key), 2) <> "__" Then Mapped = Mapped + 1
    Next Key

    LeventVerifyMapping = "ok mapped_headers=" & CStr(Mapped) & _
        " (incl. account selector " & CStr(Columns("__account_number")) & ")" & _
        " sub_entity=" & PlaceHeaderInUse(Columns) & _
        " rows=" & CStr(DataRange.Rows.Count)
    Exit Function

Failed:
    LeventVerifyMapping = "FAIL " & CStr(Err.Number) & " " & Err.Description
End Function

Private Sub ResolveRanges(ByVal Sheet As Worksheet, ByRef HeaderRange As Range, ByRef DataRange As Range)
    Dim Table As ListObject
    Dim LastColumn As Long
    Dim LastRow As Long

    If Len(Trim$(LeventTableName())) > 0 Then
        Set Table = Sheet.ListObjects(LeventTableName())
        Set HeaderRange = Table.HeaderRowRange
        If Table.DataBodyRange Is Nothing Then
            Err.Raise vbObjectError + 7231, , LeventU("0644 0627 0020 064A 062D 062A 0648 064A 0020 062C 062F 0648 0644 0020 0045 0078 0063 0065 006C 0020 0627 0644 0645 062D 062F 062F 0020 0639 0644 0649 0020 0635 0641 0648 0641 0020 0628 064A 0627 0646 0627 062A 002E")
        End If
        Set DataRange = Table.DataBodyRange
        Exit Sub
    End If

    LastColumn = Sheet.Cells(LEVENT_HEADER_ROW, Sheet.Columns.Count).End(xlToLeft).Column
    If LastColumn < 1 Then Err.Raise vbObjectError + 7232, , LeventU("062A 0639 0630 0631 0020 0627 0644 0639 062B 0648 0631 0020 0639 0644 0649 0020 0635 0641 0020 0627 0644 0639 0646 0627 0648 064A 0646 002E")
    Set HeaderRange = Sheet.Range(Sheet.Cells(LEVENT_HEADER_ROW, 1), Sheet.Cells(LEVENT_HEADER_ROW, LastColumn))

    Dim AccountColumn As Long
    AccountColumn = FindHeaderColumn(HeaderRange, HeaderAccountNumber())
    LastRow = Sheet.Cells(Sheet.Rows.Count, AccountColumn).End(xlUp).Row
    If LastRow <= LEVENT_HEADER_ROW Then Err.Raise vbObjectError + 7233, , LeventU("0644 0627 0020 062A 0648 062C 062F 0020 0635 0641 0648 0641 0020 062D 0633 0627 0628 0627 062A 002E")
    Set DataRange = Sheet.Range(Sheet.Cells(LEVENT_HEADER_ROW + 1, 1), Sheet.Cells(LastRow, LastColumn))
End Sub

Private Function ResolveColumns(ByVal HeaderRange As Range) As Object
    Dim Result As Object
    Dim Map As Object
    Dim ApiField As Variant
    Dim Header As String

    Set Result = CreateObject("Scripting.Dictionary")
    Result.CompareMode = vbBinaryCompare
    Result.Add "__account_number", FindHeaderColumn(HeaderRange, HeaderAccountNumber())

    Set Map = LeventHeaderMap()
    For Each ApiField In Map.Keys
        If CStr(ApiField) = LEVENT_PLACE_FIELD Then
            ResolvePlaceColumns HeaderRange, Result
        Else
            Header = Trim$(CStr(Map(ApiField)))
            If Len(Header) > 0 Then Result.Add CStr(ApiField), FindHeaderColumn(HeaderRange, Header)
        End If
    Next ApiField
    If Result.Count = 1 Then Err.Raise vbObjectError + 7234, , LeventU("0644 0645 0020 064A 062A 0645 0020 062A 0643 0648 064A 0646 0020 0623 064A 0020 062D 0642 0644 0020 0645 0633 0645 0648 062D 0020 0644 0644 0645 0632 0627 0645 0646 0629 002E")
    Set ResolveColumns = Result
End Function

Private Function FindHeaderColumn(ByVal HeaderRange As Range, ByVal ExactHeader As String) As Long
    Dim Cell As Range
    Dim Matches As Long
    Dim FoundColumn As Long

    If Len(Trim$(ExactHeader)) = 0 Then Err.Raise vbObjectError + 7235, , LeventU("064A 0648 062C 062F 0020 0639 0646 0648 0627 0646 0020 0645 0637 0644 0648 0628 0020 063A 064A 0631 0020 0645 0643 0648 0651 0646 002E")
    For Each Cell In HeaderRange.Cells
        If StrComp(Trim$(CStr(Cell.Value2)), ExactHeader, vbBinaryCompare) = 0 Then
            Matches = Matches + 1
            FoundColumn = Cell.Column
        End If
    Next Cell
    If Matches = 0 Then Err.Raise vbObjectError + 7236, , LeventU("0627 0644 0639 0646 0648 0627 0646 0020 063A 064A 0631 0020 0645 0648 062C 0648 062F 003A 0020") & ExactHeader
    If Matches > 1 Then Err.Raise vbObjectError + 7237, , LeventU("0627 0644 0639 0646 0648 0627 0646 0020 0645 0643 0631 0631 003A 0020") & ExactHeader
    FindHeaderColumn = FoundColumn
End Function

' ---------------------------------------------------------------------------
' One row, as the payload carries it: every mapped column, always.
'
' Full-row replacement semantics. A filled cell is the value; an emptied cell
' is Null, which the server reads as "clear this column". The hierarchy
' columns are read like any other mapped column now - the V5 all-three-or-
' nothing tuple rule is gone, because the server's resolver owns those
' decisions (blank clears, contradiction refuses, partial resolves) and a
' client-side rule could only disagree with it.
'
' Values are read through ReadPayloadValue: the EVALUATED result of the cell,
' never .Formula and never the displayed .Text. Two production defects live
' behind that sentence - see the comment there.
' ---------------------------------------------------------------------------
Private Function ReadAllowedFields(ByVal Sheet As Worksheet, ByVal RowNumber As Long, ByVal Columns As Object) As Object
    Dim Result As Object
    Dim Key As Variant
    Dim Cell As Range
    Dim Amount As Variant
    Dim CurrencyCode As Variant

    Set Result = CreateObject("Scripting.Dictionary")
    Result.CompareMode = vbBinaryCompare

    For Each Key In Columns.Keys
        If Left$(CStr(Key), 2) = "__" Then
            ' Bookkeeping, not a field: the account selector, and the legacy
            ' sub-entity column when the sheet carries both spellings.
        ElseIf CStr(Key) = LEVENT_PLACE_FIELD Then
            Result.Add LEVENT_PLACE_FIELD, ReadPlaceValue(Sheet, RowNumber, Columns)
        ElseIf CStr(Key) = LEVENT_FINANCIAL_AMOUNT_FIELD Then
            ' One workbook column, one API field. The account financial value
            ' is a plain number now - the owner removed currency from it - so
            ' only the amount is sent. It is sent on every path including the
            ' empty one, where it is null and the server reads that as a
            ' deliberate clear.
            '
            ' This used to send the amount AND a currency, because the server
            ' refused an amount without one. That field no longer exists there,
            ' and sending it would be rejected rather than ignored.
            '
            ' The cell is still parsed with LeventParseFinancialCell, which
            ' still reads a currency out of legacy cells like "130 USD" - the
            ' code is simply discarded here rather than transmitted. That is
            ' what keeps a workbook written before this change importable.
            ' NumberFormat is still passed because the parser uses it.
            Set Cell = Sheet.Cells(RowNumber, CLng(Columns(Key)))
            LeventParseFinancialCell Cell.Value2, Cell.NumberFormat, Amount, CurrencyCode
            Result.Add LEVENT_FINANCIAL_AMOUNT_FIELD, Amount
        ElseIf CStr(Key) = LEVENT_AMEEN_FIELD Then
            ' An identifier, never a quantity. ReadTextValue explains why
            ' the ordinary numeric path would change the value.
            Result.Add LEVENT_AMEEN_FIELD, ReadTextValue(Sheet.Cells(RowNumber, CLng(Columns(Key))))
        Else
            Result.Add CStr(Key), ReadPayloadValue(Sheet.Cells(RowNumber, CLng(Columns(Key))), CStr(Key))
        End If
    Next Key
    Set ReadAllowedFields = Result
End Function

' ---------------------------------------------------------------------------
' One cell read as an IDENTIFIER, whatever type Excel decided to store.
'
' The Ameen code is a string of characters Finance hands over. Excel has no
' idea of that: type 001234 into a General cell and it stores the number 1234,
' and type twenty digits and it stores a Double that has already lost the last
' five of them and renders as 1.2345E+19. Three different values for one
' identifier, none of which the operator typed.
'
' Two halves keep that from happening:
'
'   1. the column is formatted as Text ("@") - see LeventEnsureAmeenTextFormat,
'      which is what actually preserves a leading zero at ENTRY time. Nothing
'      read here can put back a zero Excel discarded before this ran;
'   2. this function, which never converts. No CLng, no CDbl, no Val. A cell
'      that did arrive as a number is printed as plain digits rather than in
'      scientific notation, so what the server stores is what the cell shows.
'
' .Text is deliberately NOT used: it is the DISPLAYED string and a narrow
' column displays "####", which would send four hashes as somebody's
' accounting code.
' ---------------------------------------------------------------------------
Private Function ReadTextValue(ByVal Cell As Range) As Variant
    Dim Value As Variant

    Value = Cell.Value
    If IsError(Value) Then Err.Raise vbObjectError + 7243, , LeventU("062E 0644 064A 0629 0020 0645 0631 062A 0628 0637 0629 0020 062A 062D 062A 0648 064A 0020 0639 0644 0649 0020 062E 0637 0623 0020 0635 064A 063A 0629 003A 0020") & "ameen_code"

    If IsEmpty(Value) Then
        ReadTextValue = Null
    ElseIf VarType(Value) = vbString Then
        If Len(Trim$(CStr(Value))) = 0 Then
            ReadTextValue = Null
        Else
            ReadTextValue = Trim$(CStr(Value))
        End If
    ElseIf VarType(Value) = vbDate Then
        ' A date typed into an identifier column is not a date to anybody but
        ' Excel. Send the canonical spelling rather than a serial number.
        ReadTextValue = Format$(Value, "yyyy-mm-dd")
    Else
        ' Format$ with "0" prints the integer in full - no exponent, no
        ' thousands separator, no locale decimal comma.
        ReadTextValue = Trim$(Format$(Value, "0"))
    End If
End Function

' ---------------------------------------------------------------------------
' The value one cell contributes to the payload.
'
' .Value, deliberately, and the choice carries two fixes:
'
'  - Never .Formula: a formula cell must send what it EVALUATES to. The
'    payment-day column is =DAY($L) and displays 18; the payload carries 18.
'    (.Value and .Value2 both return the evaluated result - formula source
'    reached the server through a different reader, fixed there - but the
'    rule is stated and tested on this side too.)
'
'  - .Value rather than .Value2 for exactly one reason: DATES. .Value2 hands
'    a date cell back as Excel's internal serial number - 2026-08-18 is
'    46252.0 - and serialising that into JSON is how the server once stored
'    1970-01-01: a bare number falls into a Unix-timestamp reading. .Value
'    returns a typed VBA Date, which is formatted below as the one canonical
'    wire spelling, yyyy-mm-dd, for ANY cell whose value is a date - the due
'    date, a formula that computes a date, or a date typed where text was
'    expected.
' ---------------------------------------------------------------------------
Private Function ReadPayloadValue(ByVal Cell As Range, ByVal ApiField As String) As Variant
    Dim Value As Variant

    Value = Cell.Value
    If IsError(Value) Then Err.Raise vbObjectError + 7242, , LeventU("062E 0644 064A 0629 0020 0645 0631 062A 0628 0637 0629 0020 062A 062D 062A 0648 064A 0020 0639 0644 0649 0020 062E 0637 0623 0020 0635 064A 063A 0629 003A 0020") & ApiField

    If IsEmpty(Value) Or (VarType(Value) = vbString And Len(Trim$(CStr(Value))) = 0) Then
        ReadPayloadValue = Null
    ElseIf VarType(Value) = vbDate Then
        ReadPayloadValue = Format$(Value, "yyyy-mm-dd")
    ElseIf VarType(Value) = vbString Then
        ReadPayloadValue = Trim$(CStr(Value))
    Else
        ReadPayloadValue = Value
    End If
End Function

Private Function NewOperationUuid() As String
    Dim Guid As LEVENT_GUID
    Dim Buffer As String
    Dim Written As Long
    Dim Text As String

    If CoCreateGuid(Guid) <> 0 Then Err.Raise vbObjectError + 7243, , LeventU("062A 0639 0630 0631 0020 0625 0646 0634 0627 0621 0020 0645 0639 0631 0651 0641 0020 0639 0645 0644 064A 0629 0020 0055 0055 0049 0044 002E")
    Buffer = String$(39, vbNullChar)
    Written = StringFromGUID2(Guid, StrPtr(Buffer), Len(Buffer))
    If Written <= 2 Then Err.Raise vbObjectError + 7244, , LeventU("062A 0639 0630 0631 0020 062A 062D 0648 064A 0644 0020 0645 0639 0631 0651 0641 0020 0627 0644 0639 0645 0644 064A 0629 002E")
    Text = Left$(Buffer, Written - 1)
    NewOperationUuid = Mid$(Text, 2, Len(Text) - 2)
End Function

' ---------------------------------------------------------------------------
' Resolve the sub-entity column from whichever header the sheet carries.
'
' Either name satisfies the mapping; neither one being present is the only
' failure, and the message names both so the operator knows what is accepted.
'
' A sheet carrying BOTH is not refused. That happens mid-rename, and refusing
' it would make the rename itself the outage. The current spelling becomes the
' field and the legacy column is remembered under a bookkeeping key, so
' ReadPlaceValue can compare the two and refuse only a row where they actually
' disagree.
' ---------------------------------------------------------------------------
Private Sub ResolvePlaceColumns(ByVal HeaderRange As Range, ByVal Result As Object)
    Dim CurrentColumn As Long
    Dim LegacyColumn As Long

    CurrentColumn = FindHeaderColumnOptional(HeaderRange, LeventPlaceHeaderCurrent())
    LegacyColumn = FindHeaderColumnOptional(HeaderRange, LeventPlaceHeaderLegacy())

    If CurrentColumn = 0 And LegacyColumn = 0 Then
        Err.Raise vbObjectError + 7236, , LeventU("0627 0644 0639 0646 0648 0627 0646 0020 063A 064A 0631 0020 0645 0648 062C 0648 062F 060C 0020 0648 0627 0644 0645 0642 0628 0648 0644 0020 0623 062D 062F 0647 0645 0627 003A 0020") & _
            LeventPlaceHeaderCurrent() & LeventU("0020 0623 0648 0020") & LeventPlaceHeaderLegacy()
    End If

    If CurrentColumn > 0 Then
        Result.Add LEVENT_PLACE_FIELD, CurrentColumn
        If LegacyColumn > 0 Then Result.Add LEVENT_PLACE_LEGACY_KEY, LegacyColumn
    Else
        Result.Add LEVENT_PLACE_FIELD, LegacyColumn
    End If
End Sub

' FindHeaderColumn's tolerant twin: 0 when absent, and still a hard error when
' the same header appears twice, because that is a broken sheet either way.
Private Function FindHeaderColumnOptional(ByVal HeaderRange As Range, ByVal ExactHeader As String) As Long
    Dim Cell As Range
    Dim Matches As Long
    Dim FoundColumn As Long

    For Each Cell In HeaderRange.Cells
        If StrComp(Trim$(CStr(Cell.Value2)), ExactHeader, vbBinaryCompare) = 0 Then
            Matches = Matches + 1
            FoundColumn = Cell.Column
        End If
    Next Cell
    If Matches > 1 Then Err.Raise vbObjectError + 7237, , LeventU("0627 0644 0639 0646 0648 0627 0646 0020 0645 0643 0631 0631 003A 0020") & ExactHeader
    FindHeaderColumnOptional = FoundColumn
End Function

' ---------------------------------------------------------------------------
' One row's sub-entity, from whichever column carries it.
'
' Only ever ONE payload field, whatever the sheet looks like. With both columns
' present the rule is: the current spelling wins, a blank one falls through to
' the legacy value rather than clearing it, and two DIFFERENT non-blank values
' stop the row - that is the operator saying two contradictory things about one
' branch, and guessing between them would file the account under a branch
' nobody chose.
' ---------------------------------------------------------------------------
Private Function ReadPlaceValue(ByVal Sheet As Worksheet, ByVal RowNumber As Long, ByVal Columns As Object) As Variant
    Dim Preferred As Variant
    Dim Legacy As Variant

    Preferred = ReadPayloadValue(Sheet.Cells(RowNumber, CLng(Columns(LEVENT_PLACE_FIELD))), LEVENT_PLACE_FIELD)

    If Not Columns.Exists(LEVENT_PLACE_LEGACY_KEY) Then
        ReadPlaceValue = Preferred
        Exit Function
    End If

    Legacy = ReadPayloadValue(Sheet.Cells(RowNumber, CLng(Columns(LEVENT_PLACE_LEGACY_KEY))), LEVENT_PLACE_FIELD)

    If IsNull(Preferred) Then
        ReadPlaceValue = Legacy
    ElseIf IsNull(Legacy) Then
        ReadPlaceValue = Preferred
    ElseIf StrComp(Trim$(CStr(Preferred)), Trim$(CStr(Legacy)), vbBinaryCompare) = 0 Then
        ReadPlaceValue = Preferred
    Else
        Err.Raise vbObjectError + 7245, , LeventU("0639 0645 0648 062F 0627 0020 0627 0644 062C 0647 0629 0020 0627 0644 0641 0631 0639 064A 0629 0020 0648 0645 0643 0627 0646 0020 0627 0644 062A 0648 0632 064A 0639 0020 064A 062D 0645 0644 0627 0646 0020 0642 064A 0645 062A 064A 0646 0020 0645 062E 062A 0644 0641 062A 064A 0646 0020 0641 064A 0020 0627 0644 0635 0641 0020") & CStr(RowNumber)
    End If
End Function

' Which of the two sub-entity spellings this sheet is actually being read
' through - stated in the mapping report so a rename is visible rather than
' silent.
Private Function PlaceHeaderInUse(ByVal Columns As Object) As String
    If Columns.Exists(LEVENT_PLACE_LEGACY_KEY) Then
        PlaceHeaderInUse = "both"
    ElseIf Columns.Exists(LEVENT_PLACE_FIELD) Then
        PlaceHeaderInUse = "one"
    Else
        PlaceHeaderInUse = "none"
    End If
End Function

' ---------------------------------------------------------------------------
' Which worksheet holds the accounts.
'
' Never by index. `Worksheets(1)` would depend on tab order, and a workbook
' grows helper sheets on either side of the data over its life; the sheet is
' identified by name or not at all.
'
' One name present decides it. Both present is the interesting case, and it is
' decided by the CONTRACT rather than by preference alone: whichever sheet
' actually carries the eighteen-column account table is the accounts sheet. If
' both carry it there is no fact left to choose on - two valid account sheets
' in one workbook is a question for a person, not a guess for a macro - so it
' refuses and says so.
'
' Neither present raises a LEVENT diagnostic naming both accepted names, which
' is the whole point: the operator learns what to look for instead of reading
' "Subscript out of range".
' ---------------------------------------------------------------------------
Private Function ResolveAccountsSheet() As Worksheet
    Dim Current As Worksheet
    Dim Legacy As Worksheet

    Set Current = SheetByNameOrNothing(LeventSheetNameCurrent())
    Set Legacy = SheetByNameOrNothing(LeventSheetNameLegacy())

    If Current Is Nothing And Legacy Is Nothing Then
        Err.Raise vbObjectError + 7246, , LeventU("0644 0645 0020 064A 062A 0645 0020 0627 0644 0639 062B 0648 0631 0020 0639 0644 0649 0020 0635 0641 062D 0629 0020 0627 0644 062D 0633 0627 0628 0627 062A 002E 0020 0627 0644 0623 0633 0645 0627 0621 0020 0627 0644 0645 0642 0628 0648 0644 0629 003A") & vbCrLf & _
            LeventSheetNameCurrent() & vbCrLf & LeventSheetNameLegacy()
    End If

    If Current Is Nothing Then
        Set ResolveAccountsSheet = Legacy
        Exit Function
    End If

    If Legacy Is Nothing Then
        Set ResolveAccountsSheet = Current
        Exit Function
    End If

    ' Both exist. Let the account table decide.
    Dim CurrentFits As Boolean
    Dim LegacyFits As Boolean
    CurrentFits = SheetSatisfiesContract(Current)
    LegacyFits = SheetSatisfiesContract(Legacy)

    If CurrentFits And LegacyFits Then
        Err.Raise vbObjectError + 7247, , LeventU("064A 0648 062C 062F 0020 0623 0643 062B 0631 0020 0645 0646 0020 0635 0641 062D 0629 0020 062D 0633 0627 0628 0627 062A 0020 0635 0627 0644 062D 0629 0020 0641 064A 0020 0647 0630 0627 0020 0627 0644 0645 0644 0641 002E 0020 0623 0628 0642 0650 0020 0648 0627 062D 062F 0629 0020 0641 0642 0637 003A") & vbCrLf & _
            LeventSheetNameCurrent() & vbCrLf & LeventSheetNameLegacy()
    End If

    If LegacyFits And Not CurrentFits Then
        Set ResolveAccountsSheet = Legacy
        Exit Function
    End If

    ' Current fits, or neither does. Either way the current name is the one to
    ' return: when neither fits, its own header error is the useful message.
    Set ResolveAccountsSheet = Current
End Function

' Worksheets(name) RAISES when the name is absent rather than returning
' Nothing, so the absence has to be caught to be asked about.
Private Function SheetByNameOrNothing(ByVal Name As String) As Worksheet
    On Error Resume Next
    Set SheetByNameOrNothing = ThisWorkbook.Worksheets(Name)
    On Error GoTo 0
End Function

' Does this sheet actually carry the account table?
'
' Answered by running the real resolution - ResolveRanges and ResolveColumns,
' the same two the sync uses - so a sheet that "fits" here is one a sync would
' actually read. It reads nothing else and writes nothing.
Private Function SheetSatisfiesContract(ByVal Sheet As Worksheet) As Boolean
    Dim HeaderRange As Range
    Dim DataRange As Range
    Dim Columns As Object

    On Error GoTo DoesNotFit
    ResolveRanges Sheet, HeaderRange, DataRange
    Set Columns = ResolveColumns(HeaderRange)
    SheetSatisfiesContract = True
    Exit Function

DoesNotFit:
    SheetSatisfiesContract = False
End Function
