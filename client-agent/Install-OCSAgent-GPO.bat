@echo off
setlocal EnableExtensions
rem Run as a Computer Startup script (Local SYSTEM).
rem Standalone OCS mode is intentional: the scheduled collector launches OCSInventory.exe.
rem Secrets are read from a computer-account-only secure share, then protected locally.
set "BASE=%~dp0"
set "ARCH=%PROCESSOR_ARCHITECTURE%"
if defined PROCESSOR_ARCHITEW6432 set "ARCH=AMD64"

set "AGENT32=%ProgramFiles%\OCS Inventory Agent\OCSInventory.exe"
if defined ProgramFiles(x86) set "AGENT32=%ProgramFiles(x86)%\OCS Inventory Agent\OCSInventory.exe"
set "AGENT64=%ProgramFiles%\OCS Inventory Agent\OCSInventory.exe"
set "SETUP32=%BASE%x86\OCS-NG-Windows-Agent-Setup.exe"
set "SETUP64=%BASE%x64\OCS-NG-Windows-Agent-Setup.exe"

if /i "%ARCH%"=="AMD64" (
  if not exist "%AGENT64%" (
    if not exist "%SETUP64%" exit /b 21
    "%SETUP64%" /S /NOSPLASH /NO_SYSTRAY /NOTAG /NO_SERVICE
    if errorlevel 1 exit /b 22
  )
  if not exist "%AGENT64%" exit /b 23
  set "OCS_EXE=%AGENT64%"
) else (
  if not exist "%AGENT32%" (
    if not exist "%SETUP32%" exit /b 24
    "%SETUP32%" /S /NOSPLASH /NO_SYSTRAY /NOTAG /NO_SERVICE
    if errorlevel 1 exit /b 25
  )
  if not exist "%AGENT32%" exit /b 26
  set "OCS_EXE=%AGENT32%"
)

if not exist "%BASE%Collect-OCSInventory.ps1" exit /b 27
if not exist "%BASE%Configure-OCSInventory-Task.ps1" exit /b 28
if not exist "%BASE%Provision-OCSCredentials.ps1" exit /b 29
if not defined ITSM_OCS_ADAPTER_ENDPOINT exit /b 30
if not defined ITSM_INVENTORY_ENDPOINT exit /b 31
if not defined ITSM_OCS_CREDENTIAL_ROOT exit /b 32
set "CREDENTIAL_SOURCE=%ITSM_OCS_CREDENTIAL_ROOT%\%COMPUTERNAME%.ini"
if not exist "%CREDENTIAL_SOURCE%" exit /b 33

"%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "%BASE%Provision-OCSCredentials.ps1" -SourcePath "%CREDENTIAL_SOURCE%"
if errorlevel 1 exit /b 34
"%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -ExecutionPolicy Bypass -File "%BASE%Configure-OCSInventory-Task.ps1" -CollectorSource "%BASE%Collect-OCSInventory.ps1" -OcsExecutable "%OCS_EXE%" -AdapterEndpoint "%ITSM_OCS_ADAPTER_ENDPOINT%" -InventoryEndpoint "%ITSM_INVENTORY_ENDPOINT%"
if errorlevel 1 exit /b 35
exit /b 0
