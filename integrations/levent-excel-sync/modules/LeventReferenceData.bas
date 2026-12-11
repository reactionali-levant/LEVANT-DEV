Attribute VB_Name = "LeventReferenceData"
Option Explicit

' ===========================================================================
' إنشاء البيانات المرجعية الناقصة — the branches the selected rows name.
'
' ## The daily problem
'
' Data Entry receives rows naming a تصنيف / جهة / جهة فرعية that does not exist
' yet. Those are ordinary business additions and they arrive constantly, but the
' sync refuses such a row until somebody opens the website and types the same
' three names in by hand. That is real repeated work for something the operator
' has already told us.
'
' ## Why this is two steps and not one
'
' `شركة الشمأل` is a typo for `شركة الشمال`. A sync that quietly created every
' unknown name would turn every typo into permanent master data — and master
' data is what every account, export and report is filed under. So there is a
' person in the middle: the server says what is missing, the operator READS THE
' NAMES, and only a confirmed plan creates anything.
'
' The dialog is therefore not a formality and must never become one. It is the
' whole safety of the design.
'
' ## The server decides everything
'
' This module reads three cells per selected row and posts them. It does not
' know which objects exist, how names are normalised, what counts as a match,
' which parent a place belongs to, or who may create what — every one of those
' is a domain question answered by `ReferenceDataPlanner`, the same way Smart
' Import answers them. A second matching engine living in VBA is how the
' workbook and the website would come to disagree about whether two spellings
' are one branch.
'
' Deduplication here is for the DIALOG only: showing one line for a name fifty
' rows share. The server deduplicates again, because a client that forgot to
' must not produce fifty creates.
' ===========================================================================

' The three mapper fields this workflow reads, and nothing else. The account
' number is not among them: this creates branches, never accounts.
Private Const FIELD_CLASSIFICATION As String = "classification_name"
Private Const FIELD_ENTITY As String = "entity_name"
Private Const FIELD_PLACE As String = "distribution_place_name"

' The server's own ceiling, refused here too so the operator is told before a
' request is spent rather than after.
Private Const MAX_ROWS As Long = 200

Private mInProgress As Boolean

' ---------------------------------------------------------------------------
' The button / Alt+F8 entry point.
' ---------------------------------------------------------------------------
Public Sub LeventCreateMissingReferenceData()
    Dim Sheet As Worksheet
    Dim Columns As Object
    Dim DataRange As Range
    Dim RowNumbers As Collection
    Dim Rows As Collection
    Dim Response As Object
    Dim Summary As String

    If mInProgress Then
        LeventMsg LeventU("062A 0648 062C 062F 0020 0639 0645 0644 064A 0629 0020 0642 064A 062F 0020 0627 0644 062A 0646 0641 064A 0630 002E"), vbInformation, "LEVENT"
        Exit Sub
    End If
    mInProgress = True
    On Error GoTo Failed

    Set Sheet = LeventMapperSheet()
    Set Columns = LeventMapperColumns(Sheet, DataRange)

    ' The same selection rule the sync uses, from the same function: a HIDDEN
    ' row is not a selected row.
    Set RowNumbers = LeventSelectedAccountRows(Sheet, DataRange)
    If RowNumbers.Count = 0 Then
        LeventMsg LeventU("0644 0645 0020 064A 062A 0645 0020 062A 062D 062F 064A 062F 0020 0623 064A 0020 0635 0641 002E 0020 062D 062F 0651 062F 0020 0635 0641 0627 064B 0020 0623 0648 0020 0623 0643 062B 0631 0020 062B 0645 0020 0623 0639 062F 0020 0627 0644 0645 062D 0627 0648 0644 0629 002E"), vbInformation, "LEVENT"
        GoTo Finished
    End If
    If RowNumbers.Count > MAX_ROWS Then
        LeventMsg LeventU("0639 062F 062F 0020 0627 0644 0635 0641 0648 0641 0020 0623 0643 0628 0631 0020 0645 0646 0020 0627 0644 062D 062F 0020 0627 0644 0645 0633 0645 0648 062D 0020 0628 0647 002E"), vbExclamation, "LEVENT"
        GoTo Finished
    End If

    Set Rows = BuildRows(Sheet, RowNumbers, Columns)
    If Rows.Count = 0 Then
        LeventMsg LeventU("0644 0627 0020 062A 0648 062C 062F 0020 0623 0633 0645 0627 0621 0020 0647 064A 0643 0644 064A 0629 0020 0641 064A 0020 0627 0644 0635 0641 0648 0641 0020 0627 0644 0645 062D 062F 062F 0629 002E"), vbInformation, "LEVENT"
        GoTo Finished
    End If

    ' ---- 1. ask, and write nothing --------------------------------------
    Set Response = LeventApiReferenceDataPreview(LeventMapperBaseUrl(), Rows)
    If Not LeventResponseSucceeded(Response) Then
        LeventMsg LeventApiErrorMessage(Response), vbCritical, "LEVENT"
        GoTo Finished
    End If

    Summary = DescribePreview(Response("json"))
    If Not HasWork(Response("json")) Then
        LeventMsg Summary, vbInformation, "LEVENT"
        GoTo Finished
    End If

    ' ---- 2. the operator reads the names --------------------------------
    If LeventMsg(Summary, vbOKCancel + vbQuestion, "LEVENT") <> vbOK Then
        LeventMsg LeventU("062A 0645 0020 0627 0644 0625 0644 063A 0627 0621 002E 0020 0644 0645 0020 064A 064F 0646 0634 0623 0020 0623 064A 0020 0634 064A 0621 002E"), vbInformation, "LEVENT"
        GoTo Finished
    End If

    ' ---- 3. create exactly that -----------------------------------------
    Set Response = LeventApiReferenceDataApply(LeventMapperBaseUrl(), Rows)
    If Not LeventResponseSucceeded(Response) Then
        LeventMsg LeventApiErrorMessage(Response), vbCritical, "LEVENT"
        GoTo Finished
    End If

    ' Deliberately NOT re-running the sync from here.
    '
    ' Chaining a second multi-row operation onto the end of this one means a
    ' partial failure has two different half-states to explain, in one message,
    ' about two different things. The operator presses the sync button they
    ' already know. One extra click, and nothing to misread.
    LeventMsg DescribeApplied(Response("json")), vbInformation, "LEVENT"

Finished:
    mInProgress = False
    Exit Sub

Failed:
    mInProgress = False
    LeventMsg Err.Description, vbCritical, "LEVENT"
End Sub

' ---------------------------------------------------------------------------
' Read-only summary of what the selection would create. For a dry run and for
' the package tests; performs no writes and shows no dialog.
' ---------------------------------------------------------------------------
Public Function LeventReferenceDataDryRun() As String
    Dim Sheet As Worksheet
    Dim Columns As Object
    Dim DataRange As Range
    Dim RowNumbers As Collection
    Dim Rows As Collection
    Dim Response As Object

    On Error GoTo Failed
    Set Sheet = LeventMapperSheet()
    Set Columns = LeventMapperColumns(Sheet, DataRange)
    Set RowNumbers = LeventSelectedAccountRows(Sheet, DataRange)
    Set Rows = BuildRows(Sheet, RowNumbers, Columns)
    If Rows.Count = 0 Then
        LeventReferenceDataDryRun = "ok rows=0"
        Exit Function
    End If

    Set Response = LeventApiReferenceDataPreview(LeventMapperBaseUrl(), Rows)
    If Not LeventResponseSucceeded(Response) Then
        LeventReferenceDataDryRun = "FAIL " & LeventApiErrorMessage(Response)
        Exit Function
    End If

    LeventReferenceDataDryRun = "ok " & DescribePreview(Response("json"))
    Exit Function
Failed:
    LeventReferenceDataDryRun = "FAIL " & Err.Description
End Function

' ---------------------------------------------------------------------------
' One payload row per selected sheet row that names anything at all.
'
' A row with all three cells empty is skipped: it says nothing about the
' hierarchy and the server would ignore it anyway.
' ---------------------------------------------------------------------------
Private Function BuildRows(ByVal Sheet As Worksheet, ByVal RowNumbers As Collection, ByVal Columns As Object) As Collection
    Dim Result As Collection
    Dim RowNumber As Variant
    Dim Entry As Object
    Dim Classification As String
    Dim EntityName As String
    Dim PlaceName As String

    Set Result = New Collection

    For Each RowNumber In RowNumbers
        Classification = CellText(Sheet, CLng(RowNumber), Columns, FIELD_CLASSIFICATION)
        EntityName = CellText(Sheet, CLng(RowNumber), Columns, FIELD_ENTITY)
        PlaceName = CellText(Sheet, CLng(RowNumber), Columns, FIELD_PLACE)

        If Len(Classification) > 0 Or Len(EntityName) > 0 Or Len(PlaceName) > 0 Then
            Set Entry = CreateObject("Scripting.Dictionary")
            Entry.CompareMode = vbBinaryCompare
            ' The sheet row travels for the operator's benefit only - a refusal
            ' names the line they can go and look at. The server never treats it
            ' as authority for anything.
            Entry.Add "row", CLng(RowNumber)
            Entry.Add FIELD_CLASSIFICATION, Classification
            Entry.Add FIELD_ENTITY, EntityName
            Entry.Add FIELD_PLACE, PlaceName
            Result.Add Entry
        End If
    Next RowNumber

    Set BuildRows = Result
End Function

' ---------------------------------------------------------------------------
' One cell, as text.
'
' `.Value` and never `.Text`: `.Text` is the DISPLAYED string, so a narrow
' column would send "####" as somebody's branch name.
' ---------------------------------------------------------------------------
Private Function CellText(ByVal Sheet As Worksheet, ByVal RowNumber As Long, ByVal Columns As Object, ByVal Field As String) As String
    Dim Value As Variant

    If Not Columns.Exists(Field) Then Exit Function
    Value = Sheet.Cells(RowNumber, CLng(Columns(Field))).Value
    If IsError(Value) Then Exit Function
    If IsEmpty(Value) Then Exit Function

    CellText = Trim$(CStr(Value))
End Function

Private Function HasWork(ByVal Body As Object) As Boolean
    Dim Summary As Object

    If Not Body.Exists("summary") Then Exit Function
    Set Summary = Body("summary")
    HasWork = (Num(Summary, "classifications") + Num(Summary, "entities") _
             + Num(Summary, "distribution_places") + Num(Summary, "assignments")) > 0
End Function

' ---------------------------------------------------------------------------
' The confirmation text: counts first, then the actual names.
'
' Counts alone are not enough to confirm against — "2 classifications" gives the
' operator nothing to notice a typo in — and names alone are unreadable at fifty
' rows. Both, deduplicated, and the names are what the decision rests on.
' ---------------------------------------------------------------------------
Private Function DescribePreview(ByVal Body As Object) As String
    Dim Summary As Object
    Dim Text As String
    Dim Blocked As Object

    Set Summary = Body("summary")

    If Not HasWork(Body) Then
        Text = LeventU("0644 0627 0020 062A 0648 062C 062F 0020 0628 064A 0627 0646 0627 062A 0020 0645 0631 062C 0639 064A 0629 0020 0646 0627 0642 0635 0629 002E")
    Else
        Text = LeventU("0633 064A 062A 0645 0020 0625 0646 0634 0627 0621 003A") & vbCrLf & vbCrLf
        Text = Text & LeventU("0627 0644 062A 0635 0646 064A 0641 0627 062A 003A 0020") & CStr(Num(Summary, "classifications")) & vbCrLf
        Text = Text & LeventU("0627 0644 062C 0647 0627 062A 003A 0020") & CStr(Num(Summary, "entities")) & vbCrLf
        Text = Text & LeventU("0627 0644 062C 0647 0627 062A 0020 0627 0644 0641 0631 0639 064A 0629 003A 0020") & CStr(Num(Summary, "distribution_places")) & vbCrLf
        Text = Text & LeventU("0631 0628 0637 0020 062C 0647 0627 062A 0020 0641 0631 0639 064A 0629 0020 0645 0648 062C 0648 062F 0629 003A 0020") & CStr(Num(Summary, "assignments")) & vbCrLf & vbCrLf
        Text = Text & NameList(Body)
    End If

    If Body.Exists("blocked") Then
        Set Blocked = Body("blocked")
        If Blocked.Count > 0 Then
            Text = Text & vbCrLf & LeventU("0645 0631 0641 0648 0636 0629 003A") & vbCrLf & BlockedList(Blocked)
        End If
    End If

    DescribePreview = Text
End Function

' The names, one line each, in the order the server planned them.
Private Function NameList(ByVal Body As Object) As String
    Dim Actions As Object
    Dim Action As Object
    Dim i As Long
    Dim Text As String

    If Not Body.Exists("actions") Then Exit Function
    Set Actions = Body("actions")

    ' 1-based: a VBA Collection is not a JavaScript array, and LeventJson
    ' hands JSON arrays back as Collections.
    For i = 1 To Actions.Count
        Set Action = Actions(i)
        Select Case CStr(Action("action"))
            Case "create_classification"
                Text = Text & "  + " & CStr(Action(FIELD_CLASSIFICATION)) & vbCrLf
            Case "create_entity"
                Text = Text & "  + " & CStr(Action(FIELD_CLASSIFICATION)) & " / " & CStr(Action(FIELD_ENTITY)) & vbCrLf
            Case "create_place"
                Text = Text & "  + " & CStr(Action(FIELD_ENTITY)) & " / " & CStr(Action(FIELD_PLACE)) & vbCrLf
            Case "assign_place"
                Text = Text & "  ~ " & CStr(Action(FIELD_ENTITY)) & " / " & CStr(Action(FIELD_PLACE)) & vbCrLf
        End Select
    Next i

    NameList = Text
End Function

Private Function BlockedList(ByVal Blocked As Object) As String
    Dim i As Long
    Dim Entry As Object
    Dim Line As String
    Dim Text As String

    For i = 1 To Blocked.Count
        Set Entry = Blocked(i)
        Line = "  ! "
        If Entry.Exists("row") Then Line = Line & CStr(Entry("row")) & ": "
        Line = Line & CStr(Entry("reason"))
        Text = Text & Line & vbCrLf
    Next i

    BlockedList = Text
End Function

Private Function DescribeApplied(ByVal Body As Object) As String
    Dim Created As Object

    Set Created = Body("created")

    DescribeApplied = LeventU("062A 0645 0020 0625 0646 0634 0627 0621 0020 0627 0644 0628 064A 0627 0646 0627 062A 0020 0627 0644 0646 0627 0642 0635 0629 002E") & vbCrLf & vbCrLf & _
        LeventU("0627 0644 062A 0635 0646 064A 0641 0627 062A 003A 0020") & CStr(Num(Created, "classifications")) & vbCrLf & _
        LeventU("0627 0644 062C 0647 0627 062A 003A 0020") & CStr(Num(Created, "entities")) & vbCrLf & _
        LeventU("0627 0644 062C 0647 0627 062A 0020 0627 0644 0641 0631 0639 064A 0629 003A 0020") & CStr(Num(Created, "distribution_places")) & vbCrLf & _
        LeventU("0631 0628 0637 0020 062C 0647 0627 062A 0020 0641 0631 0639 064A 0629 0020 0645 0648 062C 0648 062F 0629 003A 0020") & CStr(Num(Created, "assignments")) & vbCrLf & vbCrLf & _
        LeventU("064A 0645 0643 0646 0643 0020 0627 0644 0622 0646 0020 062A 0634 063A 064A 0644 0020 0627 0644 0645 0632 0627 0645 0646 0629 002E")
End Function

Private Function Num(ByVal Bag As Object, ByVal Key As String) As Long
    If Bag Is Nothing Then Exit Function
    If Not Bag.Exists(Key) Then Exit Function
    If Not IsNumeric(Bag(Key)) Then Exit Function
    Num = CLng(Bag(Key))
End Function
