Attribute VB_Name = "LeventJson"
Option Explicit

' Small dependency-free JSON codec for this integration. Objects become
' late-bound Scripting.Dictionary instances and arrays become Collections.
Private mJson As String
Private mPos As Long

Public Function LeventJsonParse(ByVal Text As String) As Variant
    mJson = Text
    mPos = 1
    SkipWhitespace
    AssignVariant LeventJsonParse, ParseValue()
    SkipWhitespace
    If mPos <= Len(mJson) Then JsonError "Unexpected data after the JSON value."
End Function

Public Function LeventJsonStringify(ByVal Value As Variant) As String
    LeventJsonStringify = EncodeValue(Value)
End Function

Private Function ParseValue() As Variant
    SkipWhitespace
    If mPos > Len(mJson) Then JsonError "Unexpected end of JSON."

    Select Case Mid$(mJson, mPos, 1)
        Case "{"
            AssignVariant ParseValue, ParseObject()
        Case "["
            AssignVariant ParseValue, ParseArray()
        Case Chr$(34)
            ParseValue = ParseString()
        Case "t"
            ExpectLiteral "true"
            ParseValue = True
        Case "f"
            ExpectLiteral "false"
            ParseValue = False
        Case "n"
            ExpectLiteral "null"
            ParseValue = Null
        Case "-", "0" To "9"
            ParseValue = ParseNumber()
        Case Else
            JsonError "Unexpected JSON token."
    End Select
End Function

Private Function ParseObject() As Object
    Dim Result As Object
    Dim Key As String
    Dim Value As Variant

    Set Result = CreateObject("Scripting.Dictionary")
    Result.CompareMode = vbBinaryCompare
    mPos = mPos + 1
    SkipWhitespace
    If Consume("}") Then
        Set ParseObject = Result
        Exit Function
    End If

    Do
        SkipWhitespace
        If Mid$(mJson, mPos, 1) <> Chr$(34) Then JsonError "Object key must be a string."
        Key = ParseString()
        If Result.Exists(Key) Then JsonError "Duplicate JSON object key."
        SkipWhitespace
        If Not Consume(":") Then JsonError "Expected ':' after object key."
        AssignVariant Value, ParseValue()
        If IsObject(Value) Then
            Result.Add Key, Value
        Else
            Result.Add Key, Value
        End If
        SkipWhitespace
        If Consume("}") Then Exit Do
        If Not Consume(",") Then JsonError "Expected ',' between object members."
    Loop

    Set ParseObject = Result
End Function

Private Function ParseArray() As Collection
    Dim Result As New Collection
    Dim Value As Variant

    mPos = mPos + 1
    SkipWhitespace
    If Consume("]") Then
        Set ParseArray = Result
        Exit Function
    End If

    Do
        AssignVariant Value, ParseValue()
        If IsObject(Value) Then
            Result.Add Value
        Else
            Result.Add Value
        End If
        SkipWhitespace
        If Consume("]") Then Exit Do
        If Not Consume(",") Then JsonError "Expected ',' between array values."
    Loop

    Set ParseArray = Result
End Function

Private Function ParseString() As String
    Dim Result As String
    Dim Ch As String
    Dim HexText As String
    Dim CodeUnit As Long
    Dim LowUnit As Long

    mPos = mPos + 1
    Do While mPos <= Len(mJson)
        Ch = Mid$(mJson, mPos, 1)
        mPos = mPos + 1
        If Ch = Chr$(34) Then
            ParseString = Result
            Exit Function
        End If
        If Ch <> "\" Then
            If AscW(Ch) >= 0 And AscW(Ch) < 32 Then JsonError "Control character in JSON string."
            Result = Result & Ch
        Else
            If mPos > Len(mJson) Then JsonError "Incomplete JSON escape."
            Ch = Mid$(mJson, mPos, 1)
            mPos = mPos + 1
            Select Case Ch
                Case Chr$(34), "\", "/": Result = Result & Ch
                Case "b": Result = Result & ChrW$(8)
                Case "f": Result = Result & ChrW$(12)
                Case "n": Result = Result & vbLf
                Case "r": Result = Result & vbCr
                Case "t": Result = Result & vbTab
                Case "u"
                    HexText = Mid$(mJson, mPos, 4)
                    If Len(HexText) <> 4 Or Not IsHex4(HexText) Then JsonError "Invalid Unicode escape."
                    CodeUnit = CLng("&H" & HexText)
                    mPos = mPos + 4
                    Result = Result & ChrW$(CodeUnit)
                    If CodeUnit >= &HD800 And CodeUnit <= &HDBFF Then
                        If Mid$(mJson, mPos, 2) <> "\u" Then JsonError "Missing low Unicode surrogate."
                        HexText = Mid$(mJson, mPos + 2, 4)
                        If Len(HexText) <> 4 Or Not IsHex4(HexText) Then JsonError "Invalid low Unicode surrogate."
                        LowUnit = CLng("&H" & HexText)
                        If LowUnit < &HDC00 Or LowUnit > &HDFFF Then JsonError "Invalid low Unicode surrogate."
                        Result = Result & ChrW$(LowUnit)
                        mPos = mPos + 6
                    End If
                Case Else
                    JsonError "Unknown JSON escape."
            End Select
        End If
    Loop
    JsonError "Unterminated JSON string."
End Function

Private Function ParseNumber() As Variant
    Dim StartAt As Long
    Dim Token As String
    Dim Ch As String

    StartAt = mPos
    If Mid$(mJson, mPos, 1) = "-" Then mPos = mPos + 1
    If Mid$(mJson, mPos, 1) = "0" Then
        mPos = mPos + 1
    Else
        ReadDigits
    End If
    If Mid$(mJson, mPos, 1) = "." Then
        mPos = mPos + 1
        ReadDigits
    End If
    Ch = LCase$(Mid$(mJson, mPos, 1))
    If Ch = "e" Then
        mPos = mPos + 1
        Ch = Mid$(mJson, mPos, 1)
        If Ch = "+" Or Ch = "-" Then mPos = mPos + 1
        ReadDigits
    End If

    Token = Mid$(mJson, StartAt, mPos - StartAt)
    If InStr(1, Token, ".", vbBinaryCompare) = 0 And InStr(1, LCase$(Token), "e", vbBinaryCompare) = 0 Then
        On Error Resume Next
        ParseNumber = CLng(Token)
        If Err.Number = 0 Then Exit Function
        Err.Clear
        On Error GoTo 0
    End If
    ParseNumber = CDbl(Replace$(Token, ".", Application.International(xlDecimalSeparator)))
End Function

Private Sub ReadDigits()
    Dim StartAt As Long
    StartAt = mPos
    Do While mPos <= Len(mJson) And Mid$(mJson, mPos, 1) Like "[0-9]"
        mPos = mPos + 1
    Loop
    If mPos = StartAt Then JsonError "Expected a digit."
End Sub

Private Function EncodeValue(ByVal Value As Variant) As String
    Dim Kind As VbVarType
    Dim Item As Variant
    Dim Parts() As String
    Dim Index As Long
    Dim Keys As Variant

    If IsObject(Value) Then
        Select Case TypeName(Value)
            Case "Dictionary", "Scripting.Dictionary"
                Keys = Value.Keys
                If Value.Count = 0 Then
                    EncodeValue = "{}"
                    Exit Function
                End If
                ReDim Parts(0 To Value.Count - 1)
                For Index = 0 To Value.Count - 1
                    Parts(Index) = EncodeString(CStr(Keys(Index))) & ":" & EncodeValue(Value(Keys(Index)))
                Next Index
                EncodeValue = "{" & Join(Parts, ",") & "}"
            Case "Collection"
                If Value.Count = 0 Then
                    EncodeValue = "[]"
                    Exit Function
                End If
                ReDim Parts(0 To Value.Count - 1)
                For Index = 1 To Value.Count
                    Parts(Index - 1) = EncodeValue(Value(Index))
                Next Index
                EncodeValue = "[" & Join(Parts, ",") & "]"
            Case Else
                Err.Raise vbObjectError + 7210, , "Unsupported object in JSON: " & TypeName(Value)
        End Select
        Exit Function
    End If

    If IsNull(Value) Or IsEmpty(Value) Then
        EncodeValue = "null"
        Exit Function
    End If
    Kind = VarType(Value)
    Select Case Kind
        Case vbString, vbDate
            EncodeValue = EncodeString(CStr(Value))
        Case vbBoolean
            EncodeValue = IIf(CBool(Value), "true", "false")
        Case vbByte, vbInteger, vbLong, vbSingle, vbDouble, vbCurrency, vbDecimal
            EncodeValue = InvariantNumber(Value)
        Case Else
            If IsArray(Value) Then
                Err.Raise vbObjectError + 7211, , "Use a Collection for JSON arrays."
            End If
            EncodeValue = EncodeString(CStr(Value))
    End Select
End Function

Private Function EncodeString(ByVal Value As String) As String
    Dim Index As Long
    Dim Ch As String
    Dim Code As Long
    Dim Result As String

    For Index = 1 To Len(Value)
        Ch = Mid$(Value, Index, 1)
        Code = AscW(Ch)
        If Code < 0 Then Code = Code + 65536
        Select Case Code
            Case 34: Result = Result & "\"""
            Case 92: Result = Result & "\\"
            Case 8: Result = Result & "\b"
            Case 9: Result = Result & "\t"
            Case 10: Result = Result & "\n"
            Case 12: Result = Result & "\f"
            Case 13: Result = Result & "\r"
            Case 0 To 31: Result = Result & "\u" & Right$("0000" & Hex$(Code), 4)
            Case Else: Result = Result & Ch
        End Select
    Next Index
    EncodeString = Chr$(34) & Result & Chr$(34)
End Function

Private Function InvariantNumber(ByVal Value As Variant) As String
    Dim Text As String
    Text = CStr(Value)
    InvariantNumber = Replace$(Text, Application.International(xlDecimalSeparator), ".")
End Function

Private Sub SkipWhitespace()
    Do While mPos <= Len(mJson) And InStr(1, " " & vbTab & vbCr & vbLf, Mid$(mJson, mPos, 1), vbBinaryCompare) > 0
        mPos = mPos + 1
    Loop
End Sub

Private Function Consume(ByVal Expected As String) As Boolean
    SkipWhitespace
    If Mid$(mJson, mPos, Len(Expected)) = Expected Then
        mPos = mPos + Len(Expected)
        Consume = True
    End If
End Function

Private Sub ExpectLiteral(ByVal Expected As String)
    If Not Consume(Expected) Then JsonError "Invalid JSON literal."
End Sub

Private Function IsHex4(ByVal Value As String) As Boolean
    Dim Index As Long
    Dim Ch As String
    If Len(Value) <> 4 Then Exit Function
    For Index = 1 To 4
        Ch = UCase$(Mid$(Value, Index, 1))
        If InStr(1, "0123456789ABCDEF", Ch, vbBinaryCompare) = 0 Then Exit Function
    Next Index
    IsHex4 = True
End Function

Private Sub AssignVariant(ByRef Target As Variant, ByVal Source As Variant)
    If IsObject(Source) Then
        Set Target = Source
    Else
        Target = Source
    End If
End Sub

Private Sub JsonError(ByVal Message As String)
    Err.Raise vbObjectError + 7212, "LeventJson", Message & " Position " & CStr(mPos) & "."
End Sub

