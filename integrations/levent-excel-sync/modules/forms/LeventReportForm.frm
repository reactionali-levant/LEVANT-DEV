VERSION 5.00
Begin {C62A69F0-16DC-11CE-9E98-00AA00574A4F} LeventReportForm 
   Caption         =   "Quick Merging Form"
   ClientHeight    =   3012
   ClientLeft      =   120
   ClientTop       =   465
   ClientWidth     =   4560
   OleObjectBlob   =   "LeventReportForm.frx":0000
   StartUpPosition =   1  'CenterOwner
End
Attribute VB_Name = "LeventReportForm"
Attribute VB_GlobalNameSpace = False
Attribute VB_Creatable = False
Attribute VB_PredeclaredId = True
Attribute VB_Exposed = False
' The paste form for the Levant OPS report.
'
' The designer - the caption, the text box, the button - is the owner's, kept
' verbatim in the .frx beside this file. This code-behind is the whole of the
' form's logic: take what was pasted, hand it to the module that knows what a
' report is. The control names Add and TextBox1 are the designer's and are why
' the .frx and this file must ship together.
Private Sub Add_Click()
    LeventReportApply Me.TextBox1.Text
End Sub
