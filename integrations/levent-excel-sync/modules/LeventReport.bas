Attribute VB_Name = "LeventReport"
Option Explicit

' ===========================================================================
' The pasted Levant OPS report, applied to the accounts sheet.
'
' ## What this is, and why it is here now
'
' Data Entry copies the report the Levant OPS extension puts on the clipboard,
' presses Alt+F8, runs LeventReportShow, pastes the whole thing into the form
' and presses the button. This macro finds each account's row and fills the
' cells the report carries.
'
' It was written by the owner long before the LEVENT Excel Sync existed and
' lived only inside one workbook as `Module1` + `UserForm1`. From 2026-09 it is
' first-class maintained LEVENT source: it ships in this pack, it is installed
' by the owner installer alongside the sync modules, and it is exported and
' hashed with them. It was adopted, not rewritten - the parsing below is the
' owner's, and its behaviour is deliberately unchanged.
'
' ## The one thing that DID change: how a destination is found
'
' The original addressed cells by physical position - Cells(row, 3) for the
' account name, 17 for the financial value, 18 for the service status. That is
' exactly the assumption that breaks when a column is inserted, and one was:
' رمز الأمين went in at column B, moving every column to its right one place.
' Left alone, this macro would have written the account name into النوع, the
' serial into اسم الحساب, and so on down the row - silently, into real
' accounts, with no error to notice.
'
' So destinations now come from LeventAccountMapper, which finds every column
' by its exact header text. There is one authority for "which column is the
' serial", the sync and the report share it, and the next inserted column
' costs nobody anything.
'
' Parsing report keys and resolving workbook columns are kept apart on purpose:
' the report format is the extension's contract and the column layout is the
' workbook's, and neither should have to change because the other did.
'
' ## رمز الأمين is NOT written here
'
' The report does not carry an Ameen code - it is Finance data, entered on the
' website or in the workbook, and the extension has no idea it exists. The
' column is therefore left exactly as it was on every row this macro touches.
' That is asserted, not assumed: LeventReportDestinations below lists every
' column this macro may write, and `ameen_code` is not in it.
' ===========================================================================

' The report keys this macro understands. Everything else in a pasted block is
' ignored rather than guessed at, and an unknown key can therefore never push a
' value into the wrong column.
Private Const KEY_ACCOUNT_ID As String = "ACCOUNT_ID"
Private Const KEY_ACCOUNT_NAME As String = "ACCOUNT_NAME"
Private Const KEY_DEVICE_KIT As String = "DEVICE_KIT"
Private Const KEY_DEVICE_SN As String = "DEVICE_SN"
Private Const KEY_DEVICE_UT As String = "DEVICE_UT"
Private Const KEY_FINANCIAL_STATUS As String = "FINANCIAL_STATUS"
Private Const KEY_PLAN_TYPE As String = "PLAN_TYPE"
Private Const KEY_STATUS As String = "STATUS"
Private Const KEY_DUE_DATE As String = "DUE_DATE"
Private Const KEY_BILLING As String = "BILLING"
Private Const KEY_KUNYA As String = "KUNYA"

Private Const BLOCK_START As String = "=== START ==="
Private Const BLOCK_END As String = "=== END ==="

' ---------------------------------------------------------------------------
' Report key -> the mapper's name for the destination column.
'
' Written down in one place so the semantic mapping can be read, tested and
' argued about without reading the loop that applies it. The mapper's names are
' the API field names, which is what makes this table checkable against the
' server contract.
'
' Two entries deserve their own sentence, because both look wrong and are not:
'
'   ACCOUNT_ID -> acc_identifier
'       The report's ACCOUNT_ID is the provider's ACC-* identifier, and the ACC
'       column is where the workbook has always kept it. It is NOT الرقم: the
'       operational account number is derived from KUNYA below and is the row
'       SELECTOR, never written.
'
'   FINANCIAL_STATUS -> financial_amount  (القيمة المالية)
'       The extension builds this field as "<plan name> - <recurring price>",
'       which is the shape القيمة المالية parses into an amount and a currency.
'       It is deliberately not الحالة المالية, which holds the payment state.
'       The original module carried a comment claiming column M (13, الحالة
'       المالية) while its code wrote 17 (القيمة المالية); the code was right
'       and the comment was stale. Behaviour is preserved exactly.
' ---------------------------------------------------------------------------
Private Function LeventReportDestinations() As Object
    Dim Map As Object
    Set Map = CreateObject("Scripting.Dictionary")
    Map.CompareMode = vbBinaryCompare

    Map.Add KEY_ACCOUNT_NAME, "account_name"
    Map.Add KEY_DEVICE_SN, "device_serial_number"
    Map.Add KEY_DEVICE_KIT, "device_kit"
    Map.Add KEY_DEVICE_UT, "device_ut_identifier"
    Map.Add KEY_ACCOUNT_ID, "acc_identifier"
    Map.Add KEY_FINANCIAL_STATUS, "financial_amount"
    Map.Add KEY_BILLING, "billing_account"
    Map.Add KEY_STATUS, "service_status"
    ' DUE_DATE is here too, but is applied through WriteDateCell rather than
    ' WriteTextCell - the workbook stores it as a real date.
    Map.Add KEY_DUE_DATE, "due_date"

    ' NOT here, and each for its own reason:
    '   KUNYA        - the row selector, never a destination.
    '   ameen_code   - رمز الأمين; the report has no such field.
    '   PLAN_TYPE    - a legacy fallback for FINANCIAL_STATUS, not a column.
    Set LeventReportDestinations = Map
End Function

' Exposed so a test and the installer can read the contract without running it.
Public Function LeventReportDestinationFor(ByVal ReportKey As String) As String
    Dim Map As Object
    Set Map = LeventReportDestinations()
    If Map.Exists(ReportKey) Then
        LeventReportDestinationFor = CStr(Map(ReportKey))
    Else
        LeventReportDestinationFor = ""
    End If
End Function

' ---------------------------------------------------------------------------
' Alt+F8 entry point. Shows the paste form.
' ---------------------------------------------------------------------------
' The name Data Entry already types, kept working.
'
' Before this macro was adopted into the pack it lived in `Module1` and its
' Alt+F8 entry point was `ShowUserForm`. That is muscle memory: people type it
' without reading the list. Renaming it to `LeventReportShow` was right for the
' source and wrong for the operator, so both names work and only one of them
' does anything.
'
' A wrapper, deliberately: one line, no logic, no second parser. Whatever
' LeventReportShow becomes, this follows it - which is the property that makes
' a compatibility alias safe rather than a slowly diverging copy.
' ---------------------------------------------------------------------------
Public Sub ShowUserForm()
    LeventReportShow
End Sub

' ---------------------------------------------------------------------------
Public Sub LeventReportShow()
    LeventReportForm.Show
End Sub

' ---------------------------------------------------------------------------
' Parse a pasted report and apply every block it contains.
'
' Called by the form's button. Public because that is the only caller and the
' form lives in a different component.
' ---------------------------------------------------------------------------
Public Sub LeventReportApply(ByVal InputText As String)
    Dim Sheet As Worksheet
    Dim Columns As Object
    Dim DataRange As Range
    Dim Destinations As Object
    Dim Blocks As Collection
    Dim CleanText As String
    Dim SuccessCount As Long
    Dim FailList As String
    Dim UpdatedList As String
    Dim Block As Variant

    On Error GoTo Failed

    ' Resolved once, by header, before a single cell is touched. A missing or
    ' duplicated header raises here, naming the header - the macro refuses the
    ' whole paste rather than writing into whatever sits next door.
    Set Sheet = LeventMapperSheet()
    Set Columns = LeventMapperColumns(Sheet, DataRange)
    Set Destinations = LeventReportDestinations()
    AssertDestinationsResolved Columns, Destinations

    ' One line-ending convention before anything is split. A report pasted from
    ' Windows arrives CRLF, from a phone or a Mac LF or CR.
    CleanText = Replace(InputText, vbCrLf, vbLf)
    CleanText = Replace(CleanText, vbCr, vbLf)

    Set Blocks = ExtractBlocks(CleanText)
    If Blocks.Count = 0 Then
        LeventMsg LeventU("0644 0645 0020 0646 0639 062B 0631 0020 0639 0644 0649 0020 0623 064A 0020 062D 0633 0627 0628 0020 0641 064A 0020 0627 0644 0646 0635 0020 0627 0644 0645 0644 0635 0648 0642 002E"), vbExclamation, "LEVENT"
        Exit Sub
    End If

    SuccessCount = 0
    FailList = ""
    UpdatedList = ""

    For Each Block In Blocks
        ApplyBlock Sheet, Columns, Destinations, DataRange, CStr(Block), SuccessCount, UpdatedList, FailList
    Next Block

    Dim Message As String
    Message = LeventU("062A 0645 0020 062A 062D 062F 064A 062B 003A 0020") & CStr(SuccessCount) & vbCrLf & vbCrLf
    If Len(UpdatedList) > 0 Then Message = Message & UpdatedList & vbCrLf
    If Len(FailList) > 0 Then Message = Message & "---" & vbCrLf & FailList
    LeventMsg Message, vbInformation, "LEVENT"
    Exit Sub

Failed:
    LeventMsg Err.Description, vbCritical, "LEVENT"
End Sub

' ---------------------------------------------------------------------------
' One report block: find its row, write the fields it carries.
' ---------------------------------------------------------------------------
Private Sub ApplyBlock(ByVal Sheet As Worksheet, ByVal Columns As Object, ByVal Destinations As Object, _
                       ByVal DataRange As Range, ByVal Block As String, ByRef SuccessCount As Long, _
                       ByRef UpdatedList As String, ByRef FailList As String)
    Dim Kunya As String
    Dim AccountName As String
    Dim AccountNumber As String
    Dim RowNumber As Long
    Dim FinancialStatus As String
    Dim ReportKey As Variant
    Dim Status As String

    Kunya = GetField(Block, KEY_KUNYA)
    AccountName = GetField(Block, KEY_ACCOUNT_NAME)

    ' The operational number is DERIVED, never taken from the report: the
    ' extension does not know it. ahmadsham1515 -> M1515, ahmadsyria1139 -> 1139.
    AccountNumber = AccountNumberFromKunya(Kunya)
    If Len(AccountNumber) = 0 Then AccountNumber = AccountNumberFromName(AccountName)

    RowNumber = FindRowByAccountNumber(Sheet, Columns, DataRange, AccountNumber)
    If RowNumber = 0 Then
        FailList = FailList & LeventU("063A 064A 0631 0020 0645 0648 062C 0648 062F 003A 0020") & AccountNumber & " | " & Kunya & vbCrLf
        Exit Sub
    End If

    ' FINANCIAL_STATUS with the historical PLAN_TYPE fallback, exactly as the
    ' original: an older report shape carried the plan under the other name.
    FinancialStatus = GetField(Block, KEY_FINANCIAL_STATUS)
    If Len(Trim$(FinancialStatus)) = 0 Then FinancialStatus = GetField(Block, KEY_PLAN_TYPE)

    For Each ReportKey In Destinations.Keys
        If CStr(ReportKey) = KEY_DUE_DATE Then
            WriteDateCell Sheet, RowNumber, CLng(Columns(CStr(Destinations(ReportKey)))), GetField(Block, KEY_DUE_DATE)
        ElseIf CStr(ReportKey) = KEY_FINANCIAL_STATUS Then
            WriteTextCell Sheet, RowNumber, CLng(Columns(CStr(Destinations(ReportKey)))), FinancialStatus
        ElseIf CStr(ReportKey) = KEY_STATUS Then
            ' Handled below, together with the row colours it decides.
        Else
            WriteTextCell Sheet, RowNumber, CLng(Columns(CStr(Destinations(ReportKey)))), GetField(Block, CStr(ReportKey))
        End If
    Next ReportKey

    Status = GetField(Block, KEY_STATUS)
    ApplyStatusAndColours Sheet, Columns, Destinations, RowNumber, Status

    SuccessCount = SuccessCount + 1
    UpdatedList = UpdatedList & "OK: " & AccountNumber & " (" & CStr(RowNumber) & ")" & vbCrLf
End Sub

' ---------------------------------------------------------------------------
' The status column and the two cell colours it drives.
'
' The owner's rule, unchanged: only "فعال" stays فعال; anything else - موقوف,
' غير فعال, an empty status - becomes "إيقاف مؤقت". Green/gold for active,
' orange for everything else.
' ---------------------------------------------------------------------------
Private Sub ApplyStatusAndColours(ByVal Sheet As Worksheet, ByVal Columns As Object, ByVal Destinations As Object, _
                                  ByVal RowNumber As Long, ByVal Status As String)
    Dim Active As String
    Dim Paused As String
    Dim FinalStatus As String
    Dim StatusColour As Long
    Dim NumberColour As Long
    Dim StatusColumn As Long
    Dim NumberColumn As Long

    Active = LeventU("0641 0639 0627 0644")
    Paused = LeventU("0625 064A 0642 0627 0641 0020 0645 0624 0642 062A")

    If StrComp(Trim$(Status), Active, vbTextCompare) = 0 Then
        FinalStatus = Active
        StatusColour = RGB(&H0, &HB0, &H50)
        NumberColour = RGB(&HBF, &H8F, &H0)
    Else
        FinalStatus = Paused
        StatusColour = RGB(&HED, &H7D, &H31)
        NumberColour = RGB(&HED, &H7D, &H31)
    End If

    StatusColumn = CLng(Columns(CStr(Destinations(KEY_STATUS))))
    NumberColumn = CLng(Columns("__account_number"))

    Sheet.Cells(RowNumber, StatusColumn).Value = FinalStatus
    Sheet.Cells(RowNumber, StatusColumn).Interior.Color = StatusColour
    Sheet.Cells(RowNumber, NumberColumn).Interior.Color = NumberColour
End Sub

' ---------------------------------------------------------------------------
' Every destination must have resolved, or nothing is written.
'
' LeventMapperColumns already raises on a header it cannot find, so this is the
' belt to that brace: it states which columns THIS macro depends on, so a future
' change to the mapper that stopped resolving one of them fails here, by name,
' instead of somewhere in the middle of a paste.
' ---------------------------------------------------------------------------
Private Sub AssertDestinationsResolved(ByVal Columns As Object, ByVal Destinations As Object)
    Dim ReportKey As Variant
    Dim Field As String

    If Not Columns.Exists("__account_number") Then
        Err.Raise vbObjectError + 7250, , LeventU("0627 0644 0639 0646 0648 0627 0646 0020 063A 064A 0631 0020 0645 0648 062C 0648 062F 003A 0020") & "__account_number"
    End If

    For Each ReportKey In Destinations.Keys
        Field = CStr(Destinations(ReportKey))
        If Not Columns.Exists(Field) Then
            Err.Raise vbObjectError + 7251, , LeventU("0627 0644 0639 0646 0648 0627 0646 0020 063A 064A 0631 0020 0645 0648 062C 0648 062F 003A 0020") & Field
        End If
    Next ReportKey
End Sub

' ---------------------------------------------------------------------------
' The blocks between === START === and === END ===.
' ---------------------------------------------------------------------------
Private Function ExtractBlocks(ByVal Text As String) As Collection
    Dim Result As New Collection
    Dim Position As Long
    Dim StartAt As Long
    Dim EndAt As Long

    Position = 1
    Do
        StartAt = InStr(Position, Text, BLOCK_START)
        If StartAt = 0 Then Exit Do
        StartAt = StartAt + Len(BLOCK_START)

        EndAt = InStr(StartAt, Text, BLOCK_END)
        If EndAt = 0 Then Exit Do

        Result.Add Mid$(Text, StartAt, EndAt - StartAt)
        Position = EndAt + Len(BLOCK_END)
    Loop

    Set ExtractBlocks = Result
End Function

' ---------------------------------------------------------------------------
' One field out of a block: `KEY: value`.
'
' Key-driven, so the order of the lines does not matter, a missing key yields
' an empty string rather than shifting anything, and an unknown key is simply
' never asked for. Only the FIRST colon separates - a value may contain more,
' which is how "Standard - 12:00" or a URL survives intact.
' ---------------------------------------------------------------------------
Private Function GetField(ByVal Block As String, ByVal FieldName As String) As String
    Dim Lines() As String
    Dim Prefix As String
    Dim Line As String
    Dim i As Long

    Lines = Split(Block, vbLf)
    Prefix = FieldName & ":"

    For i = LBound(Lines) To UBound(Lines)
        Line = Trim$(Lines(i))
        If Left$(Line, Len(Prefix)) = Prefix Then
            GetField = Trim$(Mid$(Line, Len(Prefix) + 1))
            Exit Function
        End If
    Next i

    GetField = ""
End Function

' ---------------------------------------------------------------------------
' The row whose account number matches, exactly.
'
' M137 is not M1371 and 356 is not 3560, so the comparison is whole-value and
' never a prefix.
' ---------------------------------------------------------------------------
Private Function FindRowByAccountNumber(ByVal Sheet As Worksheet, ByVal Columns As Object, _
                                        ByVal DataRange As Range, ByVal SearchValue As String) As Long
    Dim Column As Long
    Dim FirstRow As Long
    Dim LastRow As Long
    Dim Wanted As String
    Dim r As Long

    FindRowByAccountNumber = 0
    If Len(Trim$(SearchValue)) = 0 Then Exit Function
    If DataRange Is Nothing Then Exit Function

    Column = CLng(Columns("__account_number"))
    FirstRow = DataRange.Row
    LastRow = DataRange.Row + DataRange.Rows.Count - 1
    Wanted = UCase$(Trim$(SearchValue))

    For r = FirstRow To LastRow
        If UCase$(Trim$(CStr(Sheet.Cells(r, Column).Value))) = Wanted Then
            FindRowByAccountNumber = r
            Exit Function
        End If
    Next r
End Function

' ---------------------------------------------------------------------------
' Write a text value. An empty value leaves the cell alone.
'
' The report is a PATCH, not a replacement: a field the extension could not read
' arrives as an absent line, and clearing the operator's cell because of that
' would destroy data the report never had an opinion about. Unchanged from the
' original, deliberately.
'
' A value beginning with "=" is written behind an apostrophe. Assigning it
' directly would make Excel store a FORMULA - a report value is data, and data
' that computes is a value nobody typed. The apostrophe is Excel's text prefix,
' not part of the value: the cell reads back exactly what the report said.
' ---------------------------------------------------------------------------
Private Sub WriteTextCell(ByVal Sheet As Worksheet, ByVal RowNumber As Long, ByVal Column As Long, ByVal Value As String)
    If Len(Trim$(Value)) = 0 Then Exit Sub

    If Left$(Value, 1) = "=" Then
        Sheet.Cells(RowNumber, Column).Value = "'" & Value
    Else
        Sheet.Cells(RowNumber, Column).Value = Value
    End If
End Sub

' ---------------------------------------------------------------------------
' Write a date. Expected shape is day/month/year, e.g. 19/7/2026.
'
' Anything that does not parse is written through as the text it was, rather
' than being dropped or guessed at - the operator can see what arrived.
' ---------------------------------------------------------------------------
Private Sub WriteDateCell(ByVal Sheet As Worksheet, ByVal RowNumber As Long, ByVal Column As Long, ByVal Value As String)
    Dim Text As String
    Dim Parts() As String
    Dim d As Long, m As Long, y As Long
    Dim Parsed As Date

    Text = Trim$(Value)
    If Len(Text) = 0 Then Exit Sub

    Parts = Split(Text, "/")
    If UBound(Parts) < 2 Then
        WriteTextCell Sheet, RowNumber, Column, Text
        Exit Sub
    End If

    On Error GoTo NotADate
    d = CLng(Trim$(Parts(0)))
    m = CLng(Trim$(Parts(1)))
    y = CLng(Trim$(Parts(2)))
    Parsed = DateSerial(y, m, d)
    On Error GoTo 0

    Sheet.Cells(RowNumber, Column).Value = Parsed
    Exit Sub

NotADate:
    On Error GoTo 0
    WriteTextCell Sheet, RowNumber, Column, Text
End Sub

' ---------------------------------------------------------------------------
' The operational number, out of the KUNYA.
'
'   ahmadsham381  -> M381
'   ahmadsyria346 -> 346
' ---------------------------------------------------------------------------
Private Function AccountNumberFromKunya(ByVal Kunya As String) As String
    Dim s As String
    Dim AtPosition As Long
    Dim Prefix As String
    Dim StartPosition As Long
    Dim Digits As String
    Dim k As Long
    Dim Ch As String

    s = Trim$(LCase$(Kunya))
    If Len(s) = 0 Then
        AccountNumberFromKunya = ""
        Exit Function
    End If

    ' Defensive: an address rather than a bare kunya.
    AtPosition = InStr(s, "@")
    If AtPosition > 0 Then s = Left$(s, AtPosition - 1)

    If InStr(s, "sham") > 0 Then
        Prefix = "M"
        StartPosition = InStr(s, "sham") + 4
    ElseIf InStr(s, "syria") > 0 Then
        Prefix = ""
        StartPosition = InStr(s, "syria") + 5
    Else
        AccountNumberFromKunya = ""
        Exit Function
    End If

    Digits = ""
    For k = StartPosition To Len(s)
        Ch = Mid$(s, k, 1)
        If IsNumeric(Ch) Then
            Digits = Digits & Ch
        Else
            If Len(Digits) > 0 Then Exit For
        End If
    Next k

    If Len(Digits) = 0 Then
        AccountNumberFromKunya = ""
    Else
        AccountNumberFromKunya = Prefix & Digits
    End If
End Function

' ---------------------------------------------------------------------------
' Fallback: the number out of the account name.
'
'   Abdulhadi Alaeshm1800 -> M1800
' ---------------------------------------------------------------------------
Private Function AccountNumberFromName(ByVal AccountName As String) As String
    Dim s As String
    Dim Cleaned As String
    Dim k As Long
    Dim c As String
    Dim Code As Long
    Dim Parts() As String
    Dim LastPart As String
    Dim p As Long
    Dim m As Long
    Dim HasNumber As Boolean
    Dim j As Long
    Dim Result As String
    Dim FoundDigit As Boolean
    Dim Ch As String

    s = Trim$(AccountName)
    If Len(s) = 0 Then
        AccountNumberFromName = ""
        Exit Function
    End If

    Cleaned = ""
    For k = 1 To Len(s)
        c = Mid$(s, k, 1)
        Code = AscW(c)
        If (Code >= 48 And Code <= 57) Or (Code >= 65 And Code <= 90) Or _
           (Code >= 97 And Code <= 122) Or c = " " Or c = "-" Or c = "_" Then
            Cleaned = Cleaned & c
        Else
            Cleaned = Cleaned & " "
        End If
    Next k

    Parts = Split(Trim$(Cleaned), " ")
    LastPart = ""
    For p = UBound(Parts) To LBound(Parts) Step -1
        If Len(Parts(p)) > 0 Then
            HasNumber = False
            For m = 1 To Len(Parts(p))
                If IsNumeric(Mid$(Parts(p), m, 1)) Then
                    HasNumber = True
                    Exit For
                End If
            Next m
            If HasNumber Then
                LastPart = Parts(p)
                Exit For
            End If
        End If
    Next p

    If Len(LastPart) = 0 Then
        AccountNumberFromName = ""
        Exit Function
    End If

    Result = ""
    FoundDigit = False
    For j = Len(LastPart) To 1 Step -1
        Ch = Mid$(LastPart, j, 1)
        If IsNumeric(Ch) Then
            Result = Ch & Result
            FoundDigit = True
        ElseIf UCase$(Ch) = "M" And FoundDigit Then
            Result = "M" & Result
            Exit For
        ElseIf FoundDigit Then
            Exit For
        End If
    Next j

    AccountNumberFromName = UCase$(Result)
End Function
