@echo off
setlocal EnableExtensions
rem Run as Computer Startup script (Local SYSTEM).
rem The official 2.11.0.1 release assets are ZIP archives. Extract each ZIP
rem administratively and place its OCS-NG-Windows-Agent-Setup.exe here:
rem   x86\OCS-NG-Windows-Agent-Setup.exe
rem   x64\OCS-NG-Windows-Agent-Setup.exe
rem Never place per-device secrets in SYSVOL.
set "BASE=%~dp0"
set "AGENT32=%ProgramFiles%\OCS Inventory Agent\OCSInventory.exe"
set "AGENT64=%ProgramFiles%\OCS Inventory Agent\OCSInventory.exe"
set "SETUP32=%BASE%x86\OCS-NG-Windows-Agent-Setup.exe"
set "SETUP64=%BASE%x64\OCS-NG-Windows-Agent-Setup.exe"
if exist "%AGENT32%" goto :done
if /i "%PROCESSOR_ARCHITECTURE%"=="AMD64" (
  set "AGENT64=%ProgramFiles%\OCS Inventory Agent\OCSInventory.exe"
  if exist "%AGENT64%" goto :done
  if not exist "%SETUP64%" exit /b 21
  "%SETUP64%" /S /NOSPLASH /NO_SERVICE /NO_SYSTRAY /NOTAG
  if errorlevel 1 exit /b 22
  if exist "%AGENT64%" goto :done
  exit /b 23
)
if not exist "%SETUP32%" exit /b 24
"%SETUP32%" /S /NOSPLASH /NO_SERVICE /NO_SYSTRAY /NOTAG
if errorlevel 1 exit /b 25
if exist "%AGENT32%" goto :done
exit /b 26
:done
exit /b 0
