@echo off
setlocal EnableExtensions
rem Run as Computer Startup script (Local SYSTEM).
rem Official 2.11.0.1 assets are ZIP archives. Extract each ZIP administratively
rem and place its OCS-NG-Windows-Agent-Setup.exe in the matching folder below.
rem Never place per-device secrets in SYSVOL.
set "BASE=%~dp0"
set "ARCH=%PROCESSOR_ARCHITECTURE%"
if defined PROCESSOR_ARCHITEW6432 set "ARCH=AMD64"
set "AGENT32=%ProgramFiles%\OCS Inventory Agent\OCSInventory.exe"
if defined ProgramFiles(x86) set "AGENT32=%ProgramFiles(x86)%\OCS Inventory Agent\OCSInventory.exe"
set "AGENT64=%ProgramFiles%\OCS Inventory Agent\OCSInventory.exe"
set "SETUP32=%BASE%x86\OCS-NG-Windows-Agent-Setup.exe"
set "SETUP64=%BASE%x64\OCS-NG-Windows-Agent-Setup.exe"
if exist "%AGENT64%" goto :done
if exist "%AGENT32%" goto :done
if /i "%ARCH%"=="AMD64" (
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
