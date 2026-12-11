Attribute VB_Name = "LeventCredentialStore"
Option Explicit

' Windows-user-local secret storage. The token never enters a worksheet,
' workbook property, VBA constant, sidecar file, or Nextcloud directory.
Private Const CREDENTIAL_TARGET As String = "LEVENT/ExcelAccountSync"
Private Const CRED_TYPE_GENERIC As Long = 1
Private Const CRED_PERSIST_LOCAL_MACHINE As Long = 2
Private Const ERROR_NOT_FOUND As Long = 1168

Private Type FILETIME
    dwLowDateTime As Long
    dwHighDateTime As Long
End Type

Private Type CREDENTIALW
    Flags As Long
    CredType As Long          ' not `Type`: reserved word, will not compile
#If VBA7 Then
    TargetName As LongPtr
    Comment As LongPtr
#Else
    TargetName As Long
    Comment As Long
#End If
    LastWritten As FILETIME
    CredentialBlobSize As Long
#If VBA7 Then
    CredentialBlob As LongPtr
#Else
    CredentialBlob As Long
#End If
    Persist As Long
    AttributeCount As Long
#If VBA7 Then
    Attributes As LongPtr
    TargetAlias As LongPtr
    UserName As LongPtr
#Else
    Attributes As Long
    TargetAlias As Long
    UserName As Long
#End If
End Type

#If VBA7 Then
    Private Declare PtrSafe Function CredReadW Lib "Advapi32.dll" ( _
        ByVal TargetName As LongPtr, ByVal CredType As Long, ByVal Flags As Long, _
        ByRef CredentialPtr As LongPtr) As Long
    Private Declare PtrSafe Function CredWriteW Lib "Advapi32.dll" ( _
        ByRef Credential As CREDENTIALW, ByVal Flags As Long) As Long
    Private Declare PtrSafe Function CredDeleteW Lib "Advapi32.dll" ( _
        ByVal TargetName As LongPtr, ByVal CredType As Long, ByVal Flags As Long) As Long
    Private Declare PtrSafe Sub CredFree Lib "Advapi32.dll" (ByVal Buffer As LongPtr)
    Private Declare PtrSafe Sub CopyMemory Lib "kernel32" Alias "RtlMoveMemory" ( _
        Destination As Any, Source As Any, ByVal Length As LongPtr)
#Else
    Private Declare Function CredReadW Lib "Advapi32.dll" ( _
        ByVal TargetName As Long, ByVal CredType As Long, ByVal Flags As Long, _
        ByRef CredentialPtr As Long) As Long
    Private Declare Function CredWriteW Lib "Advapi32.dll" ( _
        ByRef Credential As CREDENTIALW, ByVal Flags As Long) As Long
    Private Declare Function CredDeleteW Lib "Advapi32.dll" ( _
        ByVal TargetName As Long, ByVal CredType As Long, ByVal Flags As Long) As Long
    Private Declare Sub CredFree Lib "Advapi32.dll" (ByVal Buffer As Long)
    Private Declare Sub CopyMemory Lib "kernel32" Alias "RtlMoveMemory" ( _
        Destination As Any, Source As Any, ByVal Length As Long)
#End If

Private Const CREDUI_MAX_USERNAME_LENGTH As Long = 513
Private Const CREDUI_MAX_PASSWORD_LENGTH As Long = 256
Private Const CREDUI_FLAGS_DO_NOT_PERSIST As Long = &H2
Private Const CREDUI_FLAGS_ALWAYS_SHOW_UI As Long = &H80
Private Const CREDUI_FLAGS_GENERIC_CREDENTIALS As Long = &H40000
Private Const CREDUI_FLAGS_KEEP_USERNAME As Long = &H100000
Private Const ERROR_CANCELLED As Long = 1223

Private Type CREDUI_INFOW
    cbSize As Long
#If VBA7 Then
    hwndParent As LongPtr
    pszMessageText As LongPtr
    pszCaptionText As LongPtr
    hbmBanner As LongPtr
#Else
    hwndParent As Long
    pszMessageText As Long
    pszCaptionText As Long
    hbmBanner As Long
#End If
End Type

#If VBA7 Then
    Private Declare PtrSafe Function CredUIPromptForCredentialsW Lib "credui.dll" ( _
        ByRef pUiInfo As CREDUI_INFOW, ByVal pszTargetName As LongPtr, ByVal pContext As LongPtr, _
        ByVal dwAuthError As Long, ByVal pszUserName As LongPtr, ByVal ulUserNameBufferSize As Long, _
        ByVal pszPassword As LongPtr, ByVal ulPasswordBufferSize As Long, ByRef pfSave As Long, _
        ByVal dwFlags As Long) As Long
#Else
    Private Declare Function CredUIPromptForCredentialsW Lib "credui.dll" ( _
        ByRef pUiInfo As CREDUI_INFOW, ByVal pszTargetName As Long, ByVal pContext As Long, _
        ByVal dwAuthError As Long, ByVal pszUserName As Long, ByVal ulUserNameBufferSize As Long, _
        ByVal pszPassword As Long, ByVal ulPasswordBufferSize As Long, ByRef pfSave As Long, _
        ByVal dwFlags As Long) As Long
#End If

Public Sub LeventStoreCredential(ByVal PlainToken As String, Optional ByVal UserLabel As String = "")
    Dim Credential As CREDENTIALW
    Dim Target As String
    Dim Label As String
    Dim Token As String

    Token = Trim$(PlainToken)
    If Len(Token) = 0 Then Err.Raise vbObjectError + 7200, , "The credential cannot be blank."
    If Len(Token) > 4096 Then Err.Raise vbObjectError + 7201, , "The credential is unexpectedly long."

    Target = CREDENTIAL_TARGET
    Label = Trim$(UserLabel)
    If Len(Label) = 0 Then Label = Environ$("USERNAME")

    With Credential
        .CredType = CRED_TYPE_GENERIC
        .TargetName = StrPtr(Target)
        .CredentialBlobSize = LenB(Token)
        .CredentialBlob = StrPtr(Token)
        .Persist = CRED_PERSIST_LOCAL_MACHINE
        .UserName = StrPtr(Label)
    End With

    If CredWriteW(Credential, 0) = 0 Then
        Err.Raise vbObjectError + 7202, , "Windows Credential Manager refused the credential (" & CStr(Err.LastDllError) & ")."
    End If
End Sub

Public Function LeventReadCredential() As String
#If VBA7 Then
    Dim CredentialPtr As LongPtr
#Else
    Dim CredentialPtr As Long
#End If
    Dim Credential As CREDENTIALW
    Dim Result As String
    Dim Target As String

    Target = CREDENTIAL_TARGET
    If CredReadW(StrPtr(Target), CRED_TYPE_GENERIC, 0, CredentialPtr) = 0 Then
        If Err.LastDllError = ERROR_NOT_FOUND Then
            Err.Raise vbObjectError + 7203, , "No LEVENT Excel credential is stored for this Windows user."
        End If
        Err.Raise vbObjectError + 7204, , "Windows Credential Manager could not read the credential (" & CStr(Err.LastDllError) & ")."
    End If

    On Error GoTo CleanFail
    CopyMemory Credential, ByVal CredentialPtr, LenB(Credential)
    If Credential.CredentialBlobSize <= 0 Or Credential.CredentialBlob = 0 Then
        Err.Raise vbObjectError + 7205, , "The stored LEVENT credential is empty."
    End If
    If (Credential.CredentialBlobSize Mod 2) <> 0 Then
        Err.Raise vbObjectError + 7206, , "The stored LEVENT credential has an invalid Unicode length."
    End If

    Result = String$(Credential.CredentialBlobSize \ 2, vbNullChar)
    CopyMemory ByVal StrPtr(Result), ByVal Credential.CredentialBlob, Credential.CredentialBlobSize
    CredFree CredentialPtr
    LeventReadCredential = Result
    Exit Function

CleanFail:
    CredFree CredentialPtr
    Err.Raise Err.Number, Err.Source, Err.Description
End Function

Public Function LeventCredentialExists() As Boolean
#If VBA7 Then
    Dim CredentialPtr As LongPtr
#Else
    Dim CredentialPtr As Long
#End If
    Dim Target As String

    Target = CREDENTIAL_TARGET
    If CredReadW(StrPtr(Target), CRED_TYPE_GENERIC, 0, CredentialPtr) <> 0 Then
        LeventCredentialExists = True
        CredFree CredentialPtr
    End If
End Function

Public Sub LeventDeleteCredential()
    Dim Target As String
    Target = CREDENTIAL_TARGET

    If CredDeleteW(StrPtr(Target), CRED_TYPE_GENERIC, 0) = 0 Then
        If Err.LastDllError <> ERROR_NOT_FOUND Then
            Err.Raise vbObjectError + 7207, , "Windows Credential Manager could not delete the credential (" & CStr(Err.LastDllError) & ")."
        End If
    End If
End Sub


' ---------------------------------------------------------------------------
' Ask for the token with a masked, Unicode-capable prompt. Windows draws it.
'
' The workbook used to own this dialog: a UserForm with PasswordChar set. That
' made the whole project depend, AT COMPILE TIME, on a component that a
' workbook may simply not have - and when it did not, nothing in the project
' ran at all, because VBA reports a project that will not compile as "macro
' not found" on whatever you tried. This has no such dependency: credui.dll is
' part of Windows.
'
' CredUIPromptForCredentialsW is the WIDE entry point, so the Arabic message
' below renders as Arabic on any locale - the same reason LeventMsg calls
' MessageBoxW rather than MsgBox. The password field is masked by Windows.
'
' DO_NOT_PERSIST is deliberate: Windows must not file the value under its own
' idea of a target. The token is written by LeventStoreCredential, to
' LEVENT/ExcelAccountSync, and nowhere else. Nothing is returned to a cell, a
' name, a property or a file, and the buffer is wiped before returning.
'
' Returns "" when the operator cancels, which callers treat as "changed
' nothing".
' ---------------------------------------------------------------------------
Public Function LeventPromptForCredential() As String
    Dim Info As CREDUI_INFOW
    Dim UserBuffer As String
    Dim PassBuffer As String
    Dim Caption As String
    Dim Message As String
    Dim Target As String
    Dim SavePreference As Long
    Dim Outcome As Long
    Dim Terminator As Long

    Caption = "LEVENT"
    Message = LeventU("0627 0644 0635 0642 0020 0631 0645 0632 0020 004C 0045 0056 0045 004E 0054 0020 0627 0644 062E 0627 0635 0020 0628 0643 002E 0020 0644 0646 0020 064A 0638 0647 0631 0020 0623 062B 0646 0627 0621 0020 0627 0644 0643 062A 0627 0628 0629 060C 0020 0648 064A 064F 062D 0641 0638 0020 0641 064A 0020 0645 062F 064A 0631 0020 0628 064A 0627 0646 0627 062A 0020 0627 0644 0627 0639 062A 0645 0627 062F 0020 0641 064A 0020 0057 0069 006E 0064 006F 0077 0073 0020 0639 0644 0649 0020 0647 0630 0627 0020 0627 0644 062C 0647 0627 0632 0020 0648 062D 062F 0647 002E")
    Target = CREDENTIAL_TARGET

    ' Sized, null-filled buffers the API writes into.
    UserBuffer = String$(CREDUI_MAX_USERNAME_LENGTH, vbNullChar)
    PassBuffer = String$(CREDUI_MAX_PASSWORD_LENGTH, vbNullChar)

    ' cbSize is stated rather than measured: LenB() of a Type does not account
    ' for the padding the 64-bit layout inserts after cbSize, and a wrong size
    ' makes the call fail with an unhelpful parameter error.
#If Win64 Then
    Info.cbSize = 40
#Else
    Info.cbSize = 20
#End If
    Info.hwndParent = 0
    Info.pszCaptionText = StrPtr(Caption)
    Info.pszMessageText = StrPtr(Message)
    Info.hbmBanner = 0

    Outcome = CredUIPromptForCredentialsW( _
        Info, StrPtr(Target), 0, 0, _
        StrPtr(UserBuffer), CREDUI_MAX_USERNAME_LENGTH, _
        StrPtr(PassBuffer), CREDUI_MAX_PASSWORD_LENGTH, _
        SavePreference, _
        CREDUI_FLAGS_GENERIC_CREDENTIALS Or CREDUI_FLAGS_DO_NOT_PERSIST Or _
        CREDUI_FLAGS_ALWAYS_SHOW_UI Or CREDUI_FLAGS_KEEP_USERNAME)

    If Outcome = ERROR_CANCELLED Then Exit Function
    If Outcome <> 0 Then
        Err.Raise vbObjectError + 7208, , LeventU("062A 0639 0630 0631 0020 0639 0631 0636 0020 0646 0627 0641 0630 0629 0020 0625 062F 062E 0627 0644 0020 0627 0644 0631 0645 0632 002E 0020 0631 0645 0632 0020 0627 0644 062E 0637 0623 003A 0020") & CStr(Outcome)
    End If

    Terminator = InStr(PassBuffer, vbNullChar)
    If Terminator > 1 Then LeventPromptForCredential = Left$(PassBuffer, Terminator - 1)

    ' Wipe both buffers. The token lives on only in the caller's variable, on
    ' its way to Windows Credential Manager.
    PassBuffer = String$(CREDUI_MAX_PASSWORD_LENGTH, vbNullChar)
    UserBuffer = vbNullString
End Function
