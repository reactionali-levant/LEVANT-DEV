Attribute VB_Name = "LeventSync"
Option Explicit

' ---------------------------------------------------------------------------
' What the worksheet button calls. The whole feature.
'
'   select one or more rows  ->  click  ->  sync  ->  one summary
'
' ## One command, one path
'
' A single selected row is a batch of one. There is no separate single-row
' flow, because two flows drift: the one nobody exercises is the one that
' breaks, and the operator cannot tell which they just used.
'
' ## The row is authoritative
'
' Every mapped workbook column is sent, exactly as the mapper reads it: a
' filled cell is the value, an emptied cell is Null and the server clears the
' column. The server owns every decision - hierarchy resolution, service
' status pool rules, identifier uniqueness, scope, permissions - and answers
' with a result per row. The V5 Preview screen is not missed: the validation
' never lived in the workbook, only the extra round trip did.
'
' ## Selection, not ActiveCell
'
' With several rows selected, ActiveCell would sync one of them and silently
' ignore the rest with nothing on screen saying so. Every row the selection
' touches is collected and de-duplicated by row number, because five selected
' cells on one row are one account.
' ---------------------------------------------------------------------------

' The server refuses a larger batch; refusing it here too means the operator is
' told before a request is spent rather than after.
Private Const MAX_ROWS As Long = 200

Private mSyncInProgress As Boolean

' ---------------------------------------------------------------------------
' Workbook field -> API field. The FULL authoritative contract.
'
' Every mapped column is here - S/N, the service status, the type, the payment
' day and the three hierarchy names included. The restricted list this
' replaces treated the workbook as a patch client for a few descriptive
' columns; that was the wrong product assumption. The server still refuses
' what must be refused - a pool rule, a foreign identifier, a hierarchy that
' does not resolve - and each refusal comes back named, per row.
' ---------------------------------------------------------------------------
Private Function FieldMap() As Object
    Dim Map As Object
    Set Map = CreateObject("Scripting.Dictionary")
    Map.CompareMode = vbBinaryCompare

    ' رمز الأمين - Finance's identifier for the account in their external
    ' accounting program. Same name on both sides; the mapper reads it as
    ' text so a leading zero survives the wire.
    Map.Add "ameen_code", "ameen_code"
    Map.Add "device_type_text", "type"
    Map.Add "account_name", "account_name"
    Map.Add "device_serial_number", "serial_number"
    Map.Add "device_kit", "kit_number"
    Map.Add "device_ut_identifier", "ut_number"
    Map.Add "acc_identifier", "acc_number"
    Map.Add "notes", "notes"
    Map.Add "classification_name", "source_classification"
    Map.Add "entity_name", "source_entity"
    Map.Add "distribution_place_name", "source_distribution_place"
    Map.Add "due_date", "payment_due_date"
    Map.Add "financial_status", "financial_status"
    Map.Add "payment_date", "payment_date"
    Map.Add "ownership_type", "ownership_type"
    Map.Add "billing_account", "billing_account"
    ' One workbook column, one API field. The account financial value is a
    ' plain number; the "currency" -> "financial_value_currency" entry was
    ' removed with the column, and sending it now would be rejected.
    Map.Add "financial_amount", "financial_value_amount"
    Map.Add "service_status", "service_status"

    Set FieldMap = Map
End Function

Public Sub LeventSyncSelection()
    Dim Sheet As Worksheet
    Dim Columns As Object
    Dim DataRange As Range
    Dim RowNumbers As Collection
    Dim Rows As Collection
    Dim Response As Object
    Dim SkippedNoNumber As Long
    Dim SkippedEmpty As Long

    If mSyncInProgress Then
        LeventMsg LeventU("062A 0648 062C 062F 0020 0639 0645 0644 064A 0629 0020 0645 0632 0627 0645 0646 0629 0020 0642 064A 062F 0020 0627 0644 062A 0646 0641 064A 0630 002E 0020 0627 0646 062A 0638 0631 0020 0627 0646 062A 0647 0627 0621 0647 0627 0020 0642 0628 0644 0020 0627 0644 0645 062D 0627 0648 0644 0629 0020 0645 062C 062F 062F 0627 064B 002E"), vbInformation, "LEVENT"
        Exit Sub
    End If
    mSyncInProgress = True
    On Error GoTo Failed

    Set Sheet = LeventMapperSheet()
    Set Columns = LeventMapperColumns(Sheet, DataRange)
    Set RowNumbers = CollectSelectedRows(Sheet, DataRange)

    If RowNumbers.Count = 0 Then
        LeventMsg LeventU("0644 0645 0020 064A 062A 0645 0020 062A 062D 062F 064A 062F 0020 0623 064A 0020 0635 0641 0020 062D 0633 0627 0628 002E 0020 062D 062F 0651 062F 0020 0635 0641 0627 064B 0020 0623 0648 0020 0623 0643 062B 0631 0020 062F 0627 062E 0644 0020 062C 062F 0648 0644 0020 0627 0644 062D 0633 0627 0628 0627 062A 0020 062B 0645 0020 0623 0639 062F 0020 0627 0644 0645 062D 0627 0648 0644 0629 002E"), vbInformation, "LEVENT"
        GoTo Finished
    End If

    If RowNumbers.Count > MAX_ROWS Then
        LeventMsg LeventU("0639 062F 062F 0020 0627 0644 0635 0641 0648 0641 0020 0627 0644 0645 062D 062F 062F 0629 0020") & CStr(RowNumbers.Count) & _
            LeventU("0020 0648 0647 0648 0020 0623 0643 0628 0631 0020 0645 0646 0020 0627 0644 062D 062F 0020 0627 0644 0645 0633 0645 0648 062D 0020 0628 0647 0020 0641 064A 0020 0639 0645 0644 064A 0629 0020 0648 0627 062D 062F 0629 0020 0028") & CStr(MAX_ROWS) & LeventU("0029 002E 0020 062D 062F 0651 062F 0020 0639 062F 062F 0627 064B 0020 0623 0642 0644 002E"), _
            vbExclamation, "LEVENT"
        GoTo Finished
    End If

    Set Rows = BuildRows(Sheet, RowNumbers, Columns, SkippedNoNumber, SkippedEmpty)
    If Rows.Count = 0 Then
        LeventMsg NothingToSendText(RowNumbers.Count, SkippedNoNumber, SkippedEmpty), _
            vbInformation, "LEVENT"
        GoTo Finished
    End If

    Set Response = LeventApiSyncRows(LeventMapperBaseUrl(), Rows)

    ' A transport or whole-batch refusal: nothing was written, and the message
    ' is the server's own so an expired token reads as an expired token.
    If Not LeventResponseSucceeded(Response) Then
        LeventMsg LeventApiErrorMessage(Response), vbExclamation, "LEVENT"
        GoTo Finished
    End If

    LeventMsg SummaryText(Rows.Count, SkippedNoNumber, SkippedEmpty, Response("json")), _
        vbInformation, "LEVENT"

Finished:
    mSyncInProgress = False
    Exit Sub

Failed:
    ' Err.Description carries the message the mapper raised - a missing sheet, a
    ' renamed column, an unreadable cell. It never carries the token.
    LeventMsg Err.Description, vbExclamation, "LEVENT"
    Resume Finished
End Sub

' Kept so an existing button, macro or shortcut still works. One selected row
' is simply a batch of one.
Public Sub LeventSyncActiveRow()
    LeventSyncSelection
End Sub

' ---------------------------------------------------------------------------
' What would this selection send? Reads the sheet, sends nothing.
'
' Answers "which rows did I actually select" before a request is spent, and is
' the hook a harness drives the selection rules through. It shows no dialog,
' so it is safe to call from automation, where a modal dialog would block the
' caller forever.
' ---------------------------------------------------------------------------
Public Function LeventSyncSelectionSummary() As String
    Dim Sheet As Worksheet
    Dim Columns As Object
    Dim DataRange As Range
    Dim RowNumbers As Collection
    Dim Rows As Collection
    Dim Numbers As String
    Dim Fields As String
    Dim SkippedNoNumber As Long
    Dim SkippedEmpty As Long
    Dim Index As Long
    Dim Key As Variant

    On Error GoTo Failed

    Set Sheet = LeventMapperSheet()
    Set Columns = LeventMapperColumns(Sheet, DataRange)
    Set RowNumbers = CollectSelectedRows(Sheet, DataRange)
    Set Rows = BuildRows(Sheet, RowNumbers, Columns, SkippedNoNumber, SkippedEmpty)

    For Index = 1 To Rows.Count
        If Index > 1 Then Numbers = Numbers & ","
        Numbers = Numbers & CStr(Rows(Index)("row")) & ":" & CStr(Rows(Index)("account_number"))
    Next Index

    If Rows.Count > 0 Then
        For Each Key In Rows(1).Keys
            If Len(Fields) > 0 Then Fields = Fields & ","
            Fields = Fields & CStr(Key)
        Next Key
    End If

    LeventSyncSelectionSummary = "selected=" & CStr(RowNumbers.Count) & _
        "; rows=" & CStr(Rows.Count) & _
        "; skipped_no_number=" & CStr(SkippedNoNumber) & _
        "; skipped_empty=" & CStr(SkippedEmpty) & _
        "; pairs=" & Numbers & _
        "; fields=" & Fields

    Exit Function

Failed:
    LeventSyncSelectionSummary = "error=" & Err.Description
End Function

' ---------------------------------------------------------------------------
' Exactly what the sync would POST for the current selection. Sends nothing.
'
' It answers a support question no amount of description can - "what does the
' workbook actually send?" - without spending a request or writing anything.
' ---------------------------------------------------------------------------
Public Function LeventSyncDryRun() As String
    Dim Sheet As Worksheet
    Dim Columns As Object
    Dim DataRange As Range
    Dim RowNumbers As Collection
    Dim Rows As Collection
    Dim Body As Object
    Dim SkippedNoNumber As Long
    Dim SkippedEmpty As Long

    On Error GoTo Failed

    Set Sheet = LeventMapperSheet()
    Set Columns = LeventMapperColumns(Sheet, DataRange)
    Set RowNumbers = CollectSelectedRows(Sheet, DataRange)
    Set Rows = BuildRows(Sheet, RowNumbers, Columns, SkippedNoNumber, SkippedEmpty)

    Set Body = CreateObject("Scripting.Dictionary")
    Body.CompareMode = vbBinaryCompare
    Body.Add "rows", Rows

    LeventSyncDryRun = LeventJsonStringify(Body)
    Exit Function

Failed:
    LeventSyncDryRun = "error=" & Err.Description
End Function

' ---------------------------------------------------------------------------
' Which rows the selection actually touches.
'
' Rows hidden by a filter are NOT selected, however the rectangle looks.
'
' Header, blank and out-of-table rows are skipped in silence rather than
' reported: a user dragging over a table normally includes the header, and
' complaining about it every time would train them to ignore the message that
' matters. A row inside the table with no account number IS reported, by the
' server, as a row that could not be identified.
' ---------------------------------------------------------------------------
' The selected account rows, for another module to use.
'
' Exposed rather than copied. The rule inside CollectSelectedRows that a HIDDEN
' row is not a selected row is a production fix - with a filter applied, a
' selection that LOOKS like five rows is a rectangle spanning every hidden row
' between the first and the last - and a second implementation of that would
' eventually disagree with this one.
Public Function LeventSelectedAccountRows(ByVal Sheet As Worksheet, ByVal DataRange As Range) As Collection
    Set LeventSelectedAccountRows = CollectSelectedRows(Sheet, DataRange)
End Function

Private Function CollectSelectedRows(ByVal Sheet As Worksheet, ByVal DataRange As Range) As Collection
    Dim Seen As Object
    Dim Result As Collection
    Dim Scope As Range
    Dim Area As Range
    Dim RowRange As Range
    Dim RowNumber As Long

    Set Seen = CreateObject("Scripting.Dictionary")
    Set Result = New Collection

    If TypeName(Selection) <> "Range" Then
        Set CollectSelectedRows = Result
        Exit Function
    End If
    If Not Selection.Worksheet Is Sheet Then
        Set CollectSelectedRows = Result
        Exit Function
    End If

    ' Narrow to the account rows BEFORE walking anything.
    '
    ' This drops the header and everything outside the table in one step, and
    ' it is also what makes a whole-column or whole-sheet selection cheap: the
    ' loop below would otherwise walk a million empty rows.
    Set Scope = Application.Intersect(Selection, DataRange)
    If Scope Is Nothing Then
        Set CollectSelectedRows = Result
        Exit Function
    End If

    ' Areas, so a Ctrl-click selection of non-contiguous rows is one batch.
    For Each Area In Scope.Areas
        ' By row, not by cell: several selected cells on one row are one
        ' account, and walking cells made the cost of a wide selection the
        ' number of columns times the number of rows.
        For Each RowRange In Area.Rows
            RowNumber = RowRange.Row

            ' The rows the operator can actually SEE.
            '
            ' This is the defect that made the rule explicit. With a filter
            ' applied, a selection that LOOKS like five rows is a rectangle
            ' spanning every hidden row between the first and the last, and
            ' syncing those overwrites accounts the operator never looked at,
            ' from a workbook they filtered precisely so they would not.
            '
            ' Hidden rather than SpecialCells(xlCellTypeVisible): it means the
            ' same thing for rows, it covers a manually hidden row as well as a
            ' filtered one, and it does not raise when nothing is visible.
            '
            ' Read only. The filter belongs to the operator and is left exactly
            ' as it was found.
            If Not Sheet.Rows(RowNumber).Hidden Then
                If Not Seen.Exists(RowNumber) Then
                    Seen.Add RowNumber, True
                    Result.Add RowNumber
                End If
            End If
        Next RowRange
    Next Area

    Set CollectSelectedRows = Result
End Function

' ---------------------------------------------------------------------------
' The rows, as the server wants them.
'
' Each row carries its Excel row number so a failure can name the line the
' operator is looking at, not an account they would have to go and find.
' ---------------------------------------------------------------------------
Private Function BuildRows( _
    ByVal Sheet As Worksheet, _
    ByVal RowNumbers As Collection, _
    ByVal Columns As Object, _
    ByRef SkippedNoNumber As Long, _
    ByRef SkippedEmpty As Long _
) As Collection
    Dim Result As Collection
    Dim Index As Long
    Dim RowNumber As Long
    Dim AccountNumber As String
    Dim Fields As Object
    Dim Payload As Object
    Dim Map As Object
    Dim Key As Variant
    Dim Carries As Boolean

    Set Result = New Collection
    Set Map = FieldMap()
    SkippedNoNumber = 0
    SkippedEmpty = 0

    For Index = 1 To RowNumbers.Count
        RowNumber = RowNumbers(Index)
        AccountNumber = Trim$(CStr(Sheet.Cells(RowNumber, CLng(Columns("__account_number"))).Text))

        If Len(AccountNumber) = 0 Then
            ' Inside the table, but naming no account. Counted and reported -
            ' never dropped in silence.
            SkippedNoNumber = SkippedNoNumber + 1

        Else
            Set Fields = LeventMapperReadFields(Sheet, RowNumber, Columns)

            Set Payload = CreateObject("Scripting.Dictionary")
            Payload.CompareMode = vbBinaryCompare
            Payload.Add "row", RowNumber
            Payload.Add "account_number", AccountNumber

            Carries = False
            For Each Key In Map.Keys
                If Fields.Exists(CStr(Key)) Then
                    Payload.Add CStr(Map(Key)), Fields(CStr(Key))
                    If Not IsNull(Fields(CStr(Key))) Then Carries = True
                End If
            Next Key

            If Carries Then
                Result.Add Payload
            Else
                ' Every field this row would SEND is empty.
                '
                ' The server reads an emptied cell as "clear this column", so
                ' sending such a row would wipe the account's every mapped
                ' field - and a stray Ctrl-A would wipe a thousand of them.
                ' Held back and said in the summary, which needs no extra
                ' screen and cannot be dismissed by reflex.
                '
                ' A row that is PARTLY filled still syncs, and its blank cells
                ' still clear: that is an edit, not an accident.
                SkippedEmpty = SkippedEmpty + 1
            End If
        End If
    Next Index

    Set BuildRows = Result
End Function

' ---------------------------------------------------------------------------
' The one message the operator reads.
'
' Counts first - including how many rows had fields withheld by a running or
' finished activation, and how many carried hierarchy warnings - then the rows
' that failed and why. Failures are listed with their Excel row and the
' server's reason translated; an unrecognised code is shown as itself rather
' than hidden behind a generic sentence.
' ---------------------------------------------------------------------------
Private Function SummaryText( _
    ByVal SentCount As Long, _
    ByVal SkippedNoNumber As Long, _
    ByVal SkippedEmpty As Long, _
    ByVal Body As Object _
) As String
    Dim Text As String
    Dim Results As Object
    Dim Entry As Object
    Dim Index As Long
    Dim Listed As Long
    Dim Synced As Long
    Dim Failed As Long
    Dim Warned As Long

    If Body.Exists("synced") Then Synced = CLng(Body("synced"))
    If Body.Exists("failed") Then Failed = CLng(Body("failed"))

    Text = LeventU("0627 0644 0635 0641 0648 0641 0020 0627 0644 0645 064F 0631 0633 064E 0644 0629 003A 0020") & CStr(SentCount) & vbCrLf & _
           LeventU("062A 0645 062A 0020 0645 0632 0627 0645 0646 062A 0647 0627 003A 0020") & CStr(Synced) & vbCrLf & _
           LeventU("0641 0634 0644 062A 003A 0020") & CStr(Failed)

    If SkippedEmpty > 0 Then
        Text = Text & vbCrLf & LeventU("0635 0641 0648 0641 0020 0641 0627 0631 063A 0629 0020 0644 0645 0020 062A 064F 0631 0633 0644 0020 0028 0644 062A 0641 0627 062F 064A 0020 0645 0633 062D 0020 0628 064A 0627 0646 0627 062A 0647 0627 0029 003A 0020") & CStr(SkippedEmpty)
    End If
    If SkippedNoNumber > 0 Then
        Text = Text & vbCrLf & LeventU("0635 0641 0648 0641 0020 0628 0644 0627 0020 0631 0642 0645 0020 062D 0633 0627 0628 003A 0020") & CStr(SkippedNoNumber)
    End If

    If Body.Exists("results") Then
        If IsObject(Body("results")) Then
            Set Results = Body("results")
            For Index = 1 To Results.Count
                Set Entry = Results(Index)
                If Entry.Exists("warnings") Then Warned = Warned + 1
            Next Index
        End If
    End If
    If Warned > 0 Then
        Text = Text & vbCrLf & LeventU("0635 0641 0648 0641 0020 062D 0645 0644 062A 0020 062A 0646 0628 064A 0647 0627 062A 0020 062A 0633 0644 0633 0644 0020 0647 0631 0645 064A 003A 0020") & CStr(Warned)
    End If

    If Failed = 0 Then
        SummaryText = Text
        Exit Function
    End If

    Text = Text & vbCrLf & vbCrLf & LeventU("0627 0644 0635 0641 0648 0641 0020 0627 0644 062A 064A 0020 0644 0645 0020 062A 062A 0645 0020 0645 0632 0627 0645 0646 062A 0647 0627 003A")

    If Body.Exists("results") Then
        If IsObject(Body("results")) Then
            Set Results = Body("results")
            For Index = 1 To Results.Count
                If Listed >= 15 Then
                    ' A dialog longer than the screen is a dialog nobody reads.
                    Text = Text & vbCrLf & LeventU("002E 002E 002E 0020 0648 063A 064A 0631 0647 0627 002E")
                    Exit For
                End If
                Set Entry = Results(Index)
                If Entry.Exists("status") Then
                    If CStr(Entry("status")) = "failed" Then
                        Text = Text & vbCrLf & _
                            LeventU("0635 0641 0020") & DisplayRow(Entry) & " (" & DisplayAccount(Entry) & "): " & _
                            ReasonText(Entry)
                        Listed = Listed + 1
                    End If
                End If
            Next Index
        End If
    End If

    SummaryText = Text
End Function

' Nothing was sent, and the operator is told which of the three reasons it was.
Private Function NothingToSendText( _
    ByVal SelectedCount As Long, _
    ByVal SkippedNoNumber As Long, _
    ByVal SkippedEmpty As Long _
) As String
    Dim Text As String

    Text = LeventU("0644 0645 0020 064A 062A 0645 0020 0625 0631 0633 0627 0644 0020 0623 064A 0020 0635 0641 002E 0020 0627 0644 0635 0641 0648 0641 0020 0627 0644 0645 062D 062F 062F 0629 003A 0020") & CStr(SelectedCount) & "."

    If SkippedEmpty > 0 Then
        Text = Text & vbCrLf & _
            LeventU("0635 0641 0648 0641 0020 0641 0627 0631 063A 0629 0020 0028") & CStr(SkippedEmpty) & LeventU("0029 003A 0020 0643 0644 0020 0627 0644 062E 0627 0646 0627 062A 0020 0627 0644 0642 0627 0628 0644 0629 0020 0644 0644 062A 0639 062F 064A 0644 0020 0641 0627 0631 063A 0629 060C 0020 0648 0625 0631 0633 0627 0644 0647 0627 0020 0633 064A 0645 0633 062D 0020 0628 064A 0627 0646 0627 062A 0020 0627 0644 062D 0633 0627 0628 002E 0020 0627 0645 0644 0623 0020 0645 0627 0020 062A 0631 064A 062F 0020 0645 0632 0627 0645 0646 062A 0647 0020 062B 0645 0020 0623 0639 062F 0020 0627 0644 0645 062D 0627 0648 0644 0629 002E")
    End If
    If SkippedNoNumber > 0 Then
        Text = Text & vbCrLf & LeventU("0635 0641 0648 0641 0020 0628 0644 0627 0020 0631 0642 0645 0020 062D 0633 0627 0628 003A 0020") & CStr(SkippedNoNumber) & "."
    End If

    NothingToSendText = Text
End Function

Private Function DisplayRow(ByVal Entry As Object) As String
    If Entry.Exists("row") Then
        If Not IsNull(Entry("row")) Then
            DisplayRow = CStr(Entry("row"))
            Exit Function
        End If
    End If
    DisplayRow = "?"
End Function

Private Function DisplayAccount(ByVal Entry As Object) As String
    If Entry.Exists("account_number") Then
        If Not IsNull(Entry("account_number")) Then
            DisplayAccount = CStr(Entry("account_number"))
            Exit Function
        End If
    End If
    DisplayAccount = LeventU("0628 062F 0648 0646 0020 0631 0642 0645")
End Function

' The server's per-row reasons, in the operator's words. An unrecognised code
' is shown as itself rather than hidden behind a generic sentence: a code we
' forgot to translate is still more useful than a shrug.
Private Function ReasonText(ByVal Entry As Object) As String
    Dim Code As String

    If Not Entry.Exists("reason") Then
        ReasonText = LeventU("0633 0628 0628 0020 063A 064A 0631 0020 0645 062D 062F 062F")
        Exit Function
    End If

    Code = CStr(Entry("reason"))

    Select Case Code
        Case "account_not_found"
            ReasonText = LeventU("0644 0627 0020 064A 0648 062C 062F 0020 062D 0633 0627 0628 0020 0628 0647 0630 0627 0020 0627 0644 0631 0642 0645 0020 0641 064A 0020 0627 0644 0645 0646 0635 0629")
        Case "invalid_account_number"
            ReasonText = LeventU("0631 0642 0645 0020 0627 0644 062D 0633 0627 0628 0020 063A 064A 0631 0020 0635 0627 0644 062D")
        Case "missing_account_number"
            ReasonText = LeventU("0644 0627 0020 064A 0648 062C 062F 0020 0631 0642 0645 0020 062D 0633 0627 0628 0020 0641 064A 0020 0647 0630 0627 0020 0627 0644 0635 0641")
        Case "account_outside_scope"
            ReasonText = LeventU("0647 0630 0627 0020 0627 0644 062D 0633 0627 0628 0020 062E 0627 0631 062C 0020 0646 0637 0627 0642 0020 0635 0644 0627 062D 064A 0627 062A 0643")
        Case "permission_denied"
            ReasonText = LeventU("0644 0627 0020 062A 0645 0644 0643 0020 0635 0644 0627 062D 064A 0629 0020 062A 0639 062F 064A 0644 0020 0623 062D 062F 0020 0627 0644 062D 0642 0648 0644 0020 0641 064A 0020 0647 0630 0627 0020 0627 0644 0635 0641")
        Case "no_writable_fields"
            ReasonText = LeventU("0644 0627 0020 064A 062D 062A 0648 064A 0020 0647 0630 0627 0020 0627 0644 0635 0641 0020 0639 0644 0649 0020 0623 064A 0020 062D 0642 0644 0020 0642 0627 0628 0644 0020 0644 0644 0645 0632 0627 0645 0646 0629")
        Case "account_identifier_conflict"
            ReasonText = LeventU("0623 062D 062F 0020 0627 0644 0645 0639 0631 0641 0627 062A 0020 0028 0053 002F 004E 0020 0623 0648 0020 004B 0049 0054 0020 0623 0648 0020 0055 0054 0020 0623 0648 0020 0041 0043 0043 0029 0020 0645 0633 062A 062E 062F 0645 0020 0641 064A 0020 062D 0633 0627 0628 0020 0622 062E 0631")
        Case "invalid_payment_due_date"
            ReasonText = LeventU("062A 0627 0631 064A 062E 0020 0627 0633 062A 062D 0642 0627 0642 0020 0627 0644 062F 0641 0639 0020 063A 064A 0631 0020 0635 0627 0644 062D 0020 2014 0020 0627 0643 062A 0628 0020 062A 0627 0631 064A 062E 0627 064B 0020 0645 062B 0644 0020 0032 0030 0032 0036 002D 0030 0038 002D 0031 0038")
        Case "hierarchy_not_found"
            ReasonText = LeventU("0627 0644 062A 0635 0646 064A 0641 0020 0623 0648 0020 0627 0644 062C 0647 0629 0020 0623 0648 0020 0645 0643 0627 0646 0020 0627 0644 062A 0648 0632 064A 0639 0020 0627 0644 0645 0630 0643 0648 0631 0020 063A 064A 0631 0020 0645 0648 062C 0648 062F 0020 0641 064A 0020 0627 0644 0645 0646 0635 0629 0020 2014 0020 0623 0646 0634 0626 0647 0020 0623 0648 0644 0627 064B 0020 062B 0645 0020 0623 0639 062F 0020 0627 0644 0645 0632 0627 0645 0646 0629")
        Case "requires_admin_hierarchy_creation"
            ReasonText = LeventU("0631 0628 0637 0020 0623 0648 0020 0625 0646 0634 0627 0621 0020 0639 0646 0635 0631 0020 0641 064A 0020 0627 0644 062A 0633 0644 0633 0644 0020 0627 0644 0647 0631 0645 064A 0020 064A 062A 0637 0644 0628 0020 0635 0644 0627 062D 064A 0629 0020 0625 062F 0627 0631 064A 0629")
        Case "ambiguous_exact_match"
            ReasonText = LeventU("0627 0633 0645 0020 0641 064A 0020 0627 0644 062A 0633 0644 0633 0644 0020 0627 0644 0647 0631 0645 064A 0020 064A 0637 0627 0628 0642 0020 0623 0643 062B 0631 0020 0645 0646 0020 0633 062C 0644")
        Case "inactive_hierarchy"
            ReasonText = LeventU("0623 062D 062F 0020 0639 0646 0627 0635 0631 0020 0627 0644 062A 0633 0644 0633 0644 0020 0627 0644 0647 0631 0645 064A 0020 063A 064A 0631 0020 0645 0641 0639 0651 0644")
        Case "contradictory_hierarchy"
            ReasonText = LeventU("062A 0635 0646 064A 0641 0020 0641 0627 0631 063A 0020 0645 0639 0020 062C 0647 0629 0020 0623 0648 0020 0645 0643 0627 0646 0020 0645 0630 0643 0648 0631 0020 2014 0020 062A 0646 0627 0642 0636 0020 0641 064A 0020 0627 0644 062A 0633 0644 0633 0644 0020 0627 0644 0647 0631 0645 064A")
        Case "classification_scope_violation", "distribution_place_scope_violation"
            ReasonText = LeventU("0647 0630 0627 0020 0627 0644 062D 0633 0627 0628 0020 062E 0627 0631 062C 0020 0646 0637 0627 0642 0020 0635 0644 0627 062D 064A 0627 062A 0643")
        Case "distribution_place_not_found"
            ReasonText = LeventU("0645 0643 0627 0646 0020 0627 0644 062A 0648 0632 064A 0639 0020 063A 064A 0631 0020 0645 0648 062C 0648 062F")
        Case "malformed_row"
            ReasonText = LeventU("062A 0639 0630 0631 0020 0642 0631 0627 0621 0629 0020 0647 0630 0627 0020 0627 0644 0635 0641")
        Case "service_status_not_approved"
            ReasonText = LeventU("062D 0627 0644 0629 0020 0627 0644 062E 062F 0645 0629 0020 0627 0644 0645 0643 062A 0648 0628 0629 0020 063A 064A 0631 0020 0645 0639 062A 0645 062F 0629")
        Case "activation_in_progress"
            ' The whole row was refused, not part of it: an open
            ' activation writes some of these columns itself.
            ReasonText = LeventU("062A 0641 0639 064A 0644 0020 062C 0627 0631 064D 0020 0644 0647 0630 0627 0020 0627 0644 062D 0633 0627 0628 0020 2014 0020 0644 0645 0020 062A 062A 0645 0020 0645 0632 0627 0645 0646 0629 0020 0627 0644 0635 0641 061B 0020 0623 0639 062F 0020 0627 0644 0645 062D 0627 0648 0644 0629 0020 0628 0639 062F 0020 0627 0646 062A 0647 0627 0621 0020 0627 0644 062A 0641 0639 064A 0644")
        Case "service_status_blocked_active_job"
            ReasonText = LeventU("0644 0627 0020 062A 062A 063A 064A 0631 0020 062D 0627 0644 0629 0020 0627 0644 062E 062F 0645 0629 0020 0623 062B 0646 0627 0621 0020 062A 0641 0639 064A 0644 0020 062C 0627 0631 064D")
        Case "service_status_blocked_serial_present"
            ReasonText = LeventU("00AB 062C 0627 0647 0632 0020 0644 0644 062A 0641 0639 064A 0644 00BB 0020 0645 0631 0641 0648 0636 0629 0020 0644 062D 0633 0627 0628 0020 064A 062D 0645 0644 0020 0631 0642 0645 0020 062C 0647 0627 0632")
        Case "service_status_blocked_activated"
            ReasonText = LeventU("00AB 062C 0627 0647 0632 0020 0644 0644 062A 0641 0639 064A 0644 00BB 0020 0645 0631 0641 0648 0636 0629 0020 0644 062D 0633 0627 0628 0020 0633 0628 0642 0020 062A 0641 0639 064A 0644 0647")
        Case Else
            ReasonText = Code
    End Select
End Function
