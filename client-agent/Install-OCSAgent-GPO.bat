@echo off
setlocal EnableExtensions
rem OCS 2.x is installed as a standalone executable; no OCS service is registered.
rem Deploy the signed, internally approved x86/x64 installers from SYSVOL.
set "BASE=%~dp0"
set "AGENT32=%ProgramFiles(x86)%\OCS Inventory Agent\OCSInventory.exe"
set "AGENT64=%ProgramFiles%\OCS Inventory Agent\OCSInventory.exe"
set "SETUP32=%BASE%OCS-Windows-Agent-2.11.0.1_x86.exe"
set "SETUP64=%BASE%OCS-Windows-Agent-2.11.0.1_x64.exe"
if exist "%AGENT64%" goto :ready64
if exist "%AGENT32%" goto :ready32
if /i "%PROCESSOR_ARCHITECTURE%"=="AMD64" (
  if not exist "%SETUP64%" exit /b 21
  "%SETUP64%" /S /NOSPLASH /NO_SERVICE /NO_SYSTRAY /NOTAG
  if errorlevel 1 exit /b %errorlevel%
  if exist "%AGENT64%" goto :ready64
) else (
  if not exist "%SETUP32%" exit /b 22
  "%SETUP32%" /S /NOSPLASH /NO_SERVICE /NO_SYSTRAY /NOTAG
  if errorlevel 1 exit /b %errorlevel%
  if exist "%AGENT32%" goto :ready32
)
exit /b 23
:ready64
set "AGENT=%AGENT64%"
goto :run
:ready32
set "AGENT=%AGENT32%"
:run
rem Actual collection/upload is scheduled separately after per-device credentials
rem and the endpoint have been provisioned. Do not put a shared secret in SYSVOL.
exit /b 0
