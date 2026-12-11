@echo off
rem Starts officer_team.ps1. Double-click this file, or drop the CSV downloaded from the kintone admin site onto it.
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0officer_team.ps1" %*
