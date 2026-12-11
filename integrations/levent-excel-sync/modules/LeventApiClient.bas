Attribute VB_Name = "LeventApiClient"
Option Explicit

' The only origin this workbook will ever attach a bearer token to.
' Established from the repository, not from a user setting: the production
' origin recorded in docs/project/OPERATIONS.md section 1, which the nginx
' server_name also names.
Private Const LEVENT_TRUSTED_ORIGIN As String = "https://sl-helper.levant-link.com"


' Accounts is a Collection of Dictionaries, each {account_number, fields}.

' The one endpoint the workbook calls.
'
' V5 posted to /api/accounts/excel-account-sync/{,batch/}{preview,apply}. Those
' were removed with the Smart Import consolidation, which is why the button
' stopped working: every sync failed at the HTTP layer regardless of the
' workbook. They are not restored -- they carried an allocation-queue intent and
' a two-phase preview token for a FIFO workflow Activation V2 retired.
'
' This is one synchronous call. The server validates, authorises and audits
' every row and answers with a result for each one.
Private Const SYNC_PATH As String = "/api/accounts/excel-sync/rows"

' The reference-data pair: what is missing, then create it.
'
' Two calls and not one, deliberately. A sync that created every unknown name
' on sight would turn a typo into permanent master data - and master data is
' what every account, export and report is filed under. So the server says what
' is missing, a person reads the names, and only then does anything exist.
'
' Preview writes nothing. The server guarantees that; this module never calls
' Apply without a confirmed dialog in between.
'
' These two live HERE, in the declarations section, and that is not a style
' preference. VBA allows module-level declarations only before the first
' procedure; below one, the compiler stops the whole PROJECT with "Only
' comments may appear after End Sub, End Function, or End Property" - and a
' project that will not compile answers "macro not found" to every macro in
' it, including the sync button that has nothing to do with this feature.
' That is exactly what shipped, and what this placement prevents.
Private Const REFERENCE_PREVIEW_PATH As String = "/api/accounts/reference-data/preview"
Private Const REFERENCE_APPLY_PATH As String = "/api/accounts/reference-data/apply"

' Rows is a Collection of Dictionaries, each {row, account_number, <fields>}.
Public Function LeventApiSyncRows( _
    ByVal BaseUrl As String, _
    ByVal Rows As Collection _
) As Object
    Dim Payload As Object
    Set Payload = CreateObject("Scripting.Dictionary")
    Payload.CompareMode = vbBinaryCompare
    Payload.Add "rows", Rows
    Set LeventApiSyncRows = LeventPostJson(CleanBaseUrl(BaseUrl) & SYNC_PATH, Payload)
End Function

' Rows is a Collection of Dictionaries, each {row, classification_name,
' entity_name, distribution_place_name}.
Public Function LeventApiReferenceDataPreview( _
    ByVal BaseUrl As String, _
    ByVal Rows As Collection _
) As Object
    Set LeventApiReferenceDataPreview = PostRows(CleanBaseUrl(BaseUrl) & REFERENCE_PREVIEW_PATH, Rows)
End Function

Public Function LeventApiReferenceDataApply( _
    ByVal BaseUrl As String, _
    ByVal Rows As Collection _
) As Object
    Set LeventApiReferenceDataApply = PostRows(CleanBaseUrl(BaseUrl) & REFERENCE_APPLY_PATH, Rows)
End Function

Private Function PostRows(ByVal Url As String, ByVal Rows As Collection) As Object
    Dim Payload As Object
    Set Payload = CreateObject("Scripting.Dictionary")
    Payload.CompareMode = vbBinaryCompare
    Payload.Add "rows", Rows
    Set PostRows = LeventPostJson(Url, Payload)
End Function

Public Function LeventResponseSucceeded(ByVal Response As Object) As Boolean
    If Not Response.Exists("http_status") Then Exit Function
    If CLng(Response("http_status")) < 200 Or CLng(Response("http_status")) >= 300 Then Exit Function
    If Not Response.Exists("json") Then Exit Function
    If Not IsObject(Response("json")) Then Exit Function
    LeventResponseSucceeded = True
End Function

Public Function LeventApiErrorMessage(ByVal Response As Object) As String
    Dim Result As String
    Dim Body As Object
    Dim Errors As Object
    Dim Key As Variant
    Dim Entries As Object
    Dim Entry As Object

    If Response.Exists("network_error") Then
        LeventApiErrorMessage = LeventU("062A 0639 0630 0631 0020 0627 0644 0627 062A 0635 0627 0644 0020 0628 0627 0644 062E 0627 062F 0645 003A 0020") & CStr(Response("network_error"))
        Exit Function
    End If

    ' The status is KEPT, whatever else the body carries.
    '
    ' It used to be overwritten by the server's message, which read better and
    ' cost the one fact that separates two very different failures: a refusal
    ' our own API produced, which always carries a `code`, and a refusal from
    ' something in front of it - a proxy or a filter - which carries no JSON at
    ' all. Both reach the operator as "forbidden"; only the pair
    ' (status, code-or-no-code) tells them apart, and the operator is the only
    ' person who can see this dialog.
    Result = LeventU("0641 0634 0644 0020 0627 0644 0637 0644 0628 0020 0028 0048 0054 0054 0050 0020") & CStr(Response("http_status")) & ")."
    If Response.Exists("json") Then
        If IsObject(Response("json")) Then
            Set Body = Response("json")
            If Body.Exists("message") Then Result = Result & vbCrLf & CStr(Body("message"))
            If Body.Exists("code") Then Result = Result & vbCrLf & "Code: " & CStr(Body("code"))
            If Body.Exists("errors") Then
                If IsObject(Body("errors")) Then
                    Set Errors = Body("errors")
                    For Each Key In Errors.Keys
                        If IsObject(Errors(Key)) Then
                            Set Entries = Errors(Key)
                            If TypeName(Entries) = "Collection" And Entries.Count > 0 Then
                                If IsObject(Entries(1)) Then
                                    Set Entry = Entries(1)
                                    Result = Result & vbCrLf & CStr(Key) & ": " & CStr(Entry("message"))
                                End If
                            End If
                        End If
                    Next Key
                End If
            End If
        End If
    End If
    If Response.Exists("retry_after") Then
        If Len(CStr(Response("retry_after"))) > 0 Then
            Result = Result & vbCrLf & "Retry-After: " & CStr(Response("retry_after"))
        End If
    End If

    ' No `code` in the reply means our API did not write it: this request was
    ' refused before it reached LEVENT. Name the layer that answered instead,
    ' and never print its page - a WAF block page is HTML nobody can read in a
    ' message box and may echo the request back.
    If Not HasCode(Response) Then
        Result = Result & vbCrLf & LeventU("0644 0645 0020 064A 0623 062A 0650 0020 0647 0630 0627 0020 0627 0644 0631 0641 0636 0020 0645 0646 0020 004C 0045 0056 0045 004E 0054 002E")
        Result = Result & HeaderLine(Response, "content_type", "Content-Type")
        Result = Result & HeaderLine(Response, "server", "Server")
        Result = Result & HeaderLine(Response, "cf_ray", "CF-Ray")
    End If

    LeventApiErrorMessage = Result
End Function

' True when the reply carries our own error envelope. `code` is the tell: every
' refusal this API writes has one, and nothing in front of it does.
Private Function HasCode(ByVal Response As Object) As Boolean
    Dim Body As Object

    HasCode = False
    If Not Response.Exists("json") Then Exit Function
    If Not IsObject(Response("json")) Then Exit Function
    Set Body = Response("json")
    HasCode = Body.Exists("code")
End Function

' One response header, printed only when it is actually there.
Private Function HeaderLine(ByVal Response As Object, ByVal Key As String, ByVal Label As String) As String
    HeaderLine = vbNullString
    If Not Response.Exists(Key) Then Exit Function
    If Len(CStr(Response(Key))) = 0 Then Exit Function
    HeaderLine = vbCrLf & Label & ": " & CStr(Response(Key))
End Function

Private Function LeventPostJson(ByVal Url As String, ByVal Payload As Object) As Object
    Dim Result As Object
    Dim Http As Object
    Dim Credential As String
    Dim ResponseText As String
    Dim Parsed As Object

    Set Result = CreateObject("Scripting.Dictionary")
    Result.CompareMode = vbBinaryCompare
    On Error GoTo NetworkFailure

    Credential = LeventReadCredential()
    Set Http = CreateObject("WinHttp.WinHttpRequest.5.1")
    Http.SetTimeouts 5000, 5000, 15000, 30000
    Http.Open "POST", Url, False
    Http.SetRequestHeader "Accept", "application/json"
    Http.SetRequestHeader "Content-Type", "application/json; charset=utf-8"
    Http.SetRequestHeader "Authorization", "Bearer " & Credential
    Credential = vbNullString
    Http.Send Utf8Bytes(LeventJsonStringify(Payload))

    Result.Add "http_status", CLng(Http.Status)
    ' `GetResponseHeader` RAISES when the header is absent, so each of these is
    ' read under Resume Next and left empty when it is not there.
    '
    ' These three exist to answer one question the operator cannot otherwise
    ' answer: did this refusal come from LEVENT, or from something in front of
    ' it? Our API always replies `application/json` with a `code`. A proxy or a
    ' filter replies `text/html` and names itself in `Server`, or leaves a
    ' `CF-Ray` an administrator can look up. None of the three is a secret and
    ' none is row data.
    On Error Resume Next
    Result.Add "retry_after", CStr(Http.GetResponseHeader("Retry-After"))
    Result.Add "content_type", CStr(Http.GetResponseHeader("Content-Type"))
    Result.Add "server", CStr(Http.GetResponseHeader("Server"))
    Result.Add "cf_ray", CStr(Http.GetResponseHeader("CF-Ray"))
    On Error GoTo NetworkFailure

    ResponseText = Utf8Text(Http.ResponseBody)
    Result.Add "body", ResponseText
    If Len(ResponseText) > 0 Then
        On Error GoTo JsonFailure
        Set Parsed = LeventJsonParse(ResponseText)
        Result.Add "json", Parsed
    End If
    Set LeventPostJson = Result
    Exit Function

JsonFailure:
    Result.Add "parse_error", "The server returned invalid JSON."
    Set LeventPostJson = Result
    Exit Function

NetworkFailure:
    Credential = vbNullString
    Result.RemoveAll
    Result.Add "network_error", SafeNetworkMessage(Err.Number, Err.Description)
    Set LeventPostJson = Result
End Function

Private Function Utf8Bytes(ByVal Text As String) As Variant
    Dim Stream As Object
    Set Stream = CreateObject("ADODB.Stream")
    Stream.Type = 2
    Stream.Charset = "utf-8"
    Stream.Open
    Stream.WriteText Text
    Stream.Position = 0
    Stream.Type = 1
    ' ADODB emits a UTF-8 BOM. JSON over HTTP does not need it.
    Stream.Position = 3
    Utf8Bytes = Stream.Read
    Stream.Close
End Function

Private Function Utf8Text(ByVal Bytes As Variant) As String
    Dim Stream As Object
    Set Stream = CreateObject("ADODB.Stream")
    Stream.Type = 1
    Stream.Open
    Stream.Write Bytes
    Stream.Position = 0
    Stream.Type = 2
    Stream.Charset = "utf-8"
    Utf8Text = Stream.ReadText
    Stream.Close
End Function

Private Function CleanBaseUrl(ByVal Value As String) As String
    Dim Result As String
    Result = Trim$(Value)
    Do While Right$(Result, 1) = "/"
        Result = Left$(Result, Len(Result) - 1)
    Loop
    If LCase$(Left$(Result, 8)) <> "https://" Then
        Err.Raise vbObjectError + 7220, , "LEVENT_BASE_URL must use HTTPS."
    End If
    If StrComp(LCase$(Result), LCase$(LEVENT_TRUSTED_ORIGIN), vbBinaryCompare) <> 0 Then
        ' The bearer token is read from Windows Credential Manager and attached
        ' to whatever host this function was handed. HTTPS alone does not make a
        ' host trustworthy ? https://attacker.example is valid HTTPS ? so the
        ' origin is pinned rather than merely validated. Anyone editing the
        ' workbook to point somewhere else gets a refusal instead of a silent
        ' credential handover.
        Err.Raise vbObjectError + 7221, , _
            LeventU("0648 062C 0647 0629 0020 004C 0045 0056 0045 004E 0054 0020 063A 064A 0631 0020 0645 0639 062A 0645 062F 0629 002E 0020 0644 0627 0020 064A 064F 0631 0633 0644 0020 0627 0644 0631 0645 0632 0020 0625 0644 0627 0020 0625 0644 0649 0020") & LEVENT_TRUSTED_ORIGIN & "."
    End If
    CleanBaseUrl = Result
End Function

Private Function SafeNetworkMessage(ByVal Number As Long, ByVal Description As String) As String
    ' WinHTTP error descriptions contain no request headers. Never append the
    ' request body or credential here.
    SafeNetworkMessage = CStr(Number) & " - " & Description
End Function


