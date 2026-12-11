Attribute VB_Name = "LeventFinancial"
Option Explicit

' ---------------------------------------------------------------------------
' One workbook column, one API field.
'
'   Workbook column : ?????? ???????
'   API field       : financial_amount
'   currency        : still parsed here, but ONLY to locate the amount inside a
'                     legacy cell. It is discarded, never sent and never stored.
'
' There is deliberately NO visible currency column. Employees write the amount
' the way they already say it ? 130, 130$, $130, 130 USD ? and this reads the
' number out of whichever shape they used.
'
' ## Why the currency is still read at all
'
' Not to send it. To tell a price from a capacity. A cell may describe the
' package as well as price it, and in "?????? - 100 ??????? - 45 EUR" the only
' thing separating 100 from 45 is that one of them has a currency standing
' beside it. Remove the detection and the cell becomes two candidate numbers
' with nothing to choose between them.
'
' This module used to send financial_amount AND currency, because the server
' refused an amount without one. The owner removed currency from the account
' financial value, so that field is gone from the server; sending it would now
' be discarded there rather than accepted as meaning.
'
' Both fields are therefore always emitted together, including when the cell is
' empty ? the documented model is that an empty mapped cell sends JSON null, and
' the server accepts both-null as a deliberate clear. Sending one null and one
' value is the one shape it rejects.
'
' ## Why parsing is strict
'
' The tempting version of this ? strip everything that is not a digit ? turns
' "approximately $130" into 130 and files it as a fact. Money that is wrong is
' worse than money that is missing, because nobody goes back to a cell that
' looks filled. Anything not recognised stops here, before Preview, with a
' message naming what to type.
'
' Accepted, in either order, with or without a space:
'   130$   $130   130 USD   USD 130   130.50$   130,50 EUR   130 ?.?
' Refused:
'   abc130xyz   "approximately $130"   130 blah   $xyz   130 ???   1,234.50
' ---------------------------------------------------------------------------

Public Const LEVENT_FINANCIAL_AMOUNT_FIELD As String = "financial_amount"

' Reads one financial cell into the one API field it now produces.
'
' CurrencyOut is resolved but NOT transmitted. The account financial value is
' a plain number since the owner removed currency from it, and the server has
' no field left to receive a code. It survives as an out-parameter because a
' legacy cell reading "130 USD" still has to be understood well enough to get
' 130 out of it - the currency is a LOCATOR for the amount, not a value the
' caller keeps. LeventAccountMapper discards it; LeventFinancialProbe prints it
' because diagnosing such a cell is the whole reason that probe exists.
'
' AmountOut is a canonical "N.NN" STRING, never a Double: VBA's number-to-text
' conversion follows the machine's locale, and on an Arabic or European locale
' CStr(130.5) is "130,5". The server accepts a comma decimal, so this would have
' worked by luck rather than by design.
Public Sub LeventParseFinancialCell( _
    ByVal RawValue As Variant, _
    ByVal CellFormat As String, _
    ByRef AmountOut As Variant, _
    ByRef CurrencyOut As Variant _
)
    Dim Text As String
    Dim Code As String

    AmountOut = Null
    CurrencyOut = Null

    If IsError(RawValue) Then
        Err.Raise vbObjectError + 7260, , LeventU("062E 0644 064A 0629 0020 0627 0644 0642 064A 0645 0629 0020 0627 0644 0645 0627 0644 064A 0629 0020 062A 062D 062A 0648 064A 0020 0639 0644 0649 0020 062E 0637 0623 0020 0635 064A 063A 0629 002E")
    End If
    If IsEmpty(RawValue) Or IsNull(RawValue) Then Exit Sub

    If VarType(RawValue) = vbString Then
        Text = NormalizeFinancialText(CStr(RawValue))
        If Len(Text) = 0 Then Exit Sub
        SplitAmountAndCurrency Text, AmountOut, CurrencyOut
        Exit Sub
    End If

    Select Case VarType(RawValue)
        Case vbDouble, vbSingle, vbLong, vbInteger, vbCurrency, vbDecimal, vbByte
            ' A number formatted as currency keeps the symbol in the cell's
            ' NumberFormat, not in its value, so the value alone cannot say what
            ' the money is.
            Code = CurrencyFromNumberFormat(CellFormat)
            If Len(Code) = 0 Then
                Err.Raise vbObjectError + 7261, , _
                    LeventU("0627 0644 0642 064A 0645 0629 0020 0627 0644 0645 0627 0644 064A 0629 0020 0631 0642 0645 0020 0628 062F 0648 0646 0020 0639 0645 0644 0629 002E 0020 0627 0643 062A 0628 0647 0627 0020 0645 0639 0020 0627 0644 0639 0645 0644 0629 0020 0645 062B 0644 003A 0020 0031 0033 0030 0024 0020 0623 0648 0020 0031 0033 0030 0020 0055 0053 0044 060C") & vbCrLf & _
                    LeventU("0623 0648 0020 0646 0633 0651 0642 0020 0627 0644 062E 0644 064A 0629 0020 0628 062A 0646 0633 064A 0642 0020 0639 0645 0644 0629 002E")
            End If
            ' Str$ is locale-invariant: it always writes "." and never inserts a
            ' thousands separator, which Format$ and CStr both would.
            AmountOut = CanonicalAmount(Trim$(Str$(RawValue)))
            CurrencyOut = Code
        Case Else
            Err.Raise vbObjectError + 7262, , LeventU("0642 064A 0645 0629 0020 0627 0644 062D 0642 0644 0020 0627 0644 0645 0627 0644 064A 0020 063A 064A 0631 0020 0645 0641 0647 0648 0645 0629 002E")
    End Select
End Sub

' Exposed so the QA harness can drive the parser directly without a worksheet.
Public Function LeventFinancialProbe(ByVal RawValue As Variant, ByVal CellFormat As String) As String
    Dim Amount As Variant
    Dim CurrencyCode As Variant

    On Error GoTo Failed
    LeventParseFinancialCell RawValue, CellFormat, Amount, CurrencyCode
    LeventFinancialProbe = "ok|" & NullSafe(Amount) & "|" & NullSafe(CurrencyCode)
    Exit Function

Failed:
    LeventFinancialProbe = "error|" & Err.Description
End Function

Private Function NullSafe(ByVal Value As Variant) As String
    If IsNull(Value) Then
        NullSafe = "(null)"
    Else
        NullSafe = CStr(Value)
    End If
End Function

Private Sub SplitAmountAndCurrency(ByVal Text As String, ByRef AmountOut As Variant, ByRef CurrencyOut As Variant)
    Dim Symbols As Object
    Dim Order As Variant
    Dim Index As Long
    Dim Symbol As String
    Dim Code As String
    Dim Rest As String
    Dim Found As Boolean

    Set Symbols = CurrencySymbols()
    Order = SymbolsLongestFirst(Symbols)

    For Index = LBound(Order) To UBound(Order)
        Symbol = CStr(Order(Index))
        If StartsWith(Text, Symbol) Then
            Code = CStr(Symbols(Symbol))
            Rest = Mid$(Text, Len(Symbol) + 1)
            Found = True
            Exit For
        ElseIf EndsWith(Text, Symbol) Then
            Code = CStr(Symbols(Symbol))
            Rest = Left$(Text, Len(Text) - Len(Symbol))
            Found = True
            Exit For
        End If
    Next Index

    If Not Found Then
        ' A three-letter code at either end. Three letters rather than a list of
        ' known currencies, matching the server, which accepts any three ASCII
        ' letters on purpose ? refusing SYP because nobody wrote it down would
        ' make a correct value unsendable. The neighbouring character must be a
        ' digit or a space so that the letters are a separate token: without it
        ' "abc130xyz" would read as currency XYZ.
        If Len(Text) >= 4 Then
            If IsAsciiLetters(Left$(Text, 3)) And IsDigitOrSpace(Mid$(Text, 4, 1)) Then
                Code = UCase$(Left$(Text, 3))
                Rest = Mid$(Text, 4)
                Found = True
            ElseIf IsAsciiLetters(Right$(Text, 3)) And IsDigitOrSpace(Mid$(Text, Len(Text) - 3, 1)) Then
                Code = UCase$(Right$(Text, 3))
                Rest = Left$(Text, Len(Text) - 3)
                Found = True
            End If
        End If
    End If

    If Not Found Then
        Err.Raise vbObjectError + 7263, , _
            LeventU("0644 0645 0020 064A 062A 0645 0020 0627 0644 062A 0639 0631 0651 0641 0020 0639 0644 0649 0020 0627 0644 0639 0645 0644 0629 0020 0641 064A 0020 0627 0644 0642 064A 0645 0629 0020 0627 0644 0645 0627 0644 064A 0629 002E") & vbCrLf & _
            LeventU("0627 0643 062A 0628 0020 0645 062B 0644 0627 064B 003A 0020 0031 0033 0030 0024 0020 0623 0648 0020 0024 0031 0033 0030 0020 0623 0648 0020 0031 0033 0030 0020 0055 0053 0044 002E")
    End If

    AmountOut = CanonicalAmount(Trim$(Rest))
    CurrencyOut = Code
End Sub

' Digits only, at most two decimals, no thousands separator ? the server's own
' rule. Padded to two decimals so 130 and 130.00 are one value everywhere.
Private Function CanonicalAmount(ByVal Value As String) As String
    Dim Text As String
    Dim DotAt As Long
    Dim IntegerPart As String
    Dim DecimalPart As String

    Text = Trim$(Value)
    If Len(Text) = 0 Then
        Err.Raise vbObjectError + 7264, , LeventU("0627 0644 0642 064A 0645 0629 0020 0627 0644 0645 0627 0644 064A 0629 0020 062A 062D 062A 0648 064A 0020 0639 0644 0649 0020 0639 0645 0644 0629 0020 0628 062F 0648 0646 0020 0645 0628 0644 063A 002E")
    End If

    DotAt = InStr(1, Text, ".", vbBinaryCompare)
    If DotAt > 0 Then
        If InStr(DotAt + 1, Text, ".", vbBinaryCompare) > 0 Then FailAmount Text
        IntegerPart = Left$(Text, DotAt - 1)
        DecimalPart = Mid$(Text, DotAt + 1)
    Else
        IntegerPart = Text
        DecimalPart = vbNullString
    End If

    If Not IsDigits(IntegerPart) Then FailAmount Text
    If Len(IntegerPart) < 1 Or Len(IntegerPart) > 10 Then FailAmount Text
    If Len(DecimalPart) > 0 Then
        If Not IsDigits(DecimalPart) Then FailAmount Text
        ' Refused rather than rounded. Silently turning 130.567 into 130.57 is a
        ' change to a money value that nobody asked for and nobody would see.
        If Len(DecimalPart) > 2 Then FailAmount Text
    End If

    CanonicalAmount = IntegerPart & "." & Left$(DecimalPart & "00", 2)
End Function

Private Sub FailAmount(ByVal Text As String)
    Err.Raise vbObjectError + 7265, , _
        LeventU("0627 0644 0645 0628 0644 063A 0020 063A 064A 0631 0020 0635 0627 0644 062D 003A 0020") & Text & vbCrLf & _
        LeventU("0627 0633 062A 062E 062F 0645 0020 0631 0642 0645 0627 064B 0020 0628 062D 062F 0020 0623 0642 0635 0649 0020 0645 0646 0632 0644 062A 064A 0646 0020 0639 0634 0631 064A 062A 064A 0646 0020 0648 0628 062F 0648 0646 0020 0641 0627 0635 0644 0020 0644 0644 0622 0644 0627 0641 002E")
End Sub

Private Function NormalizeFinancialText(ByVal Value As String) As String
    Dim Index As Long
    Dim Character As String
    Dim Point As Long
    Dim Builder As String

    For Index = 1 To Len(Value)
        Character = Mid$(Value, Index, 1)
        Point = AscW(Character)
        If Point < 0 Then Point = Point + 65536

        Select Case Point
            Case &H200E, &H200F, &H61C, &H202A To &H202E, &H2066 To &H2069
                ' Bidi control characters. Invisible, and Excel inserts them by
                ' itself when Arabic and Latin share one cell, so a value that
                ' looks exactly like "130 USD" can contain characters between
                ' the tokens.
            Case 9, &HA0, &H2007, &H202F
                Builder = Builder & " "
            Case &H660 To &H669
                ' Arabic-Indic digits. An exact one-to-one mapping, so this
                ' cannot change a value ? only stop a correctly typed one from
                ' being refused in an Arabic-first workbook.
                Builder = Builder & Chr$(48 + (Point - &H660))
            Case &H6F0 To &H6F9
                Builder = Builder & Chr$(48 + (Point - &H6F0))
            Case &H66B
                Builder = Builder & "."          ' Arabic decimal separator
            Case Else
                Builder = Builder & Character
        End Select
    Next Index

    ' A decimal comma is how the amount arrives from several locales and 130,50
    ' is one value. A thousands separator becomes a second dot and is refused by
    ' CanonicalAmount, which is what the server does too.
    Builder = Replace$(Builder, ",", ".")

    Do While InStr(1, Builder, "  ", vbBinaryCompare) > 0
        Builder = Replace$(Builder, "  ", " ")
    Loop

    NormalizeFinancialText = Trim$(Builder)
End Function

Private Function CurrencyFromNumberFormat(ByVal FormatText As String) As String
    Dim OpenAt As Long
    Dim CloseAt As Long
    Dim Token As String
    Dim DashAt As Long
    Dim Symbols As Object
    Dim Key As Variant

    OpenAt = InStr(1, FormatText, "[$", vbBinaryCompare)
    If OpenAt > 0 Then
        CloseAt = InStr(OpenAt, FormatText, "]", vbBinaryCompare)
        If CloseAt = 0 Then Exit Function
        Token = Mid$(FormatText, OpenAt + 2, CloseAt - OpenAt - 2)
        DashAt = InStr(1, Token, "-", vbBinaryCompare)
        If DashAt > 0 Then Token = Left$(Token, DashAt - 1)
        Token = Trim$(Token)

        ' `[$-409]` is a locale tag carrying no currency at all. The decision is
        ' made from this token ALONE and never falls through to scanning the
        ' format text, because that scan would find the "$" belonging to the tag
        ' itself and label every locale-tagged number as USD.
        If Len(Token) = 0 Then Exit Function
        If Len(Token) = 3 And IsAsciiLetters(Token) Then
            CurrencyFromNumberFormat = UCase$(Token)
            Exit Function
        End If
        Set Symbols = CurrencySymbols()
        If Symbols.Exists(Token) Then CurrencyFromNumberFormat = CStr(Symbols(Token))
        Exit Function
    End If

    Set Symbols = CurrencySymbols()
    For Each Key In Symbols.Keys
        If InStr(1, FormatText, CStr(Key), vbBinaryCompare) > 0 Then
            CurrencyFromNumberFormat = CStr(Symbols(Key))
            Exit Function
        End If
    Next Key
End Function

' ---------------------------------------------------------------------------
' Symbol to code. Only mappings this business has actually settled.
'
'   $     USD   The convention for THIS workbook, stated by the owner. "$" names
'               several currencies worldwide; here it means US dollars.
'   ?     EUR
'   ?     TRY
'   ?     GBP   Also ambiguous in the region; GBP is the owner's convention.
'   ?.?   SAR   Not invented here: ExcelLab's InventoryUpdateV1\Labels.php
'               already recognises "?.?" alongside SAR as this business's Saudi
'               Riyal marker.
'
' Any other currency is written as its three-letter code ? 450 AED, 200 KWD,
' 300 QAR ? which the server accepts without needing a symbol here. No symbol is
' added to this table on a guess: a wrong symbol mapping silently files money
' under the wrong currency, and nothing downstream can detect it.
' ---------------------------------------------------------------------------
Private Function CurrencySymbols() As Object
    Dim Map As Object
    Set Map = CreateObject("Scripting.Dictionary")
    Map.CompareMode = vbBinaryCompare
    Map.Add "$", "USD"
    Map.Add LeventU("20AC"), "EUR"
    Map.Add LeventU("20BA"), "TRY"
    Map.Add LeventU("00A3"), "GBP"
    Map.Add LeventU("0631 002E 0633"), "SAR"
    Set CurrencySymbols = Map
End Function

' Longest symbol first, derived from the table rather than written out beside
' it, so the two cannot drift apart. A multi-character marker has to be tested
' before any single character that could be its prefix or suffix.
Private Function SymbolsLongestFirst(ByVal Symbols As Object) As Variant
    Dim Keys As Variant
    Dim Outer As Long
    Dim Inner As Long
    Dim Swap As Variant

    Keys = Symbols.Keys
    For Outer = LBound(Keys) To UBound(Keys) - 1
        For Inner = Outer + 1 To UBound(Keys)
            If Len(CStr(Keys(Inner))) > Len(CStr(Keys(Outer))) Then
                Swap = Keys(Outer)
                Keys(Outer) = Keys(Inner)
                Keys(Inner) = Swap
            End If
        Next Inner
    Next Outer

    SymbolsLongestFirst = Keys
End Function

Private Function StartsWith(ByVal Text As String, ByVal Prefix As String) As Boolean
    If Len(Prefix) = 0 Or Len(Text) < Len(Prefix) Then Exit Function
    StartsWith = (StrComp(Left$(Text, Len(Prefix)), Prefix, vbBinaryCompare) = 0)
End Function

Private Function EndsWith(ByVal Text As String, ByVal Suffix As String) As Boolean
    If Len(Suffix) = 0 Or Len(Text) < Len(Suffix) Then Exit Function
    EndsWith = (StrComp(Right$(Text, Len(Suffix)), Suffix, vbBinaryCompare) = 0)
End Function

Private Function IsAsciiLetters(ByVal Text As String) As Boolean
    Dim Index As Long
    Dim Point As Long

    If Len(Text) = 0 Then Exit Function
    For Index = 1 To Len(Text)
        Point = AscW(Mid$(Text, Index, 1))
        If Not ((Point >= 65 And Point <= 90) Or (Point >= 97 And Point <= 122)) Then Exit Function
    Next Index
    IsAsciiLetters = True
End Function

Private Function IsDigits(ByVal Text As String) As Boolean
    Dim Index As Long
    Dim Point As Long

    If Len(Text) = 0 Then Exit Function
    For Index = 1 To Len(Text)
        Point = AscW(Mid$(Text, Index, 1))
        If Point < 48 Or Point > 57 Then Exit Function
    Next Index
    IsDigits = True
End Function

Private Function IsDigitOrSpace(ByVal Character As String) As Boolean
    If Character = " " Then
        IsDigitOrSpace = True
    Else
        IsDigitOrSpace = IsDigits(Character)
    End If
End Function


