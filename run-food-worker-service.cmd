@echo off
rem -----------------------------------------------------------------------------
rem  Food Ticket Worker wrapper (loop) - self-locating version.
rem  Why: after moving the application to a new server (folder copied from
rem  server 1), the old hard-coded absolute paths no longer exist, so the
rem  scheduled task started and exited silently.
rem  The paths are now taken from the location of this file (%~dp0) and php.exe
rem  is looked up in several common places; the resolved values are written to
rem  storage\food_ticket_logs\worker-YYYYMMDD.log.
rem  install-food-worker-SERVICE.bat regenerates this file with absolute paths;
rem  this version covers the case where files are moved without re-running the
rem  installer.
rem -----------------------------------------------------------------------------
setlocal EnableExtensions
chcp 65001 >nul

set "ROOT=%~dp0"
if "%ROOT:~-1%"=="\" set "ROOT=%ROOT:~0,-1%"
cd /d "%ROOT%"

if not defined ITSM_CONFIG_PATH set "ITSM_CONFIG_PATH=%ROOT%\config.php"
set "LOGDIR=%ROOT%\storage\food_ticket_logs"
if not exist "%LOGDIR%" mkdir "%LOGDIR%" >nul 2>&1

for /f %%I in ('powershell.exe -NoProfile -Command "Get-Date -Format yyyyMMdd"') do set "DAY=%%I"
if not defined DAY set "DAY=unknown"
set "LOG=%LOGDIR%\worker-%DAY%.log"

rem --- locate php.exe: FOOD_PHP -> bundled php -> common install paths -> PATH
set "PHPEXE="
if defined FOOD_PHP if exist "%FOOD_PHP%" set "PHPEXE=%FOOD_PHP%"
if not defined PHPEXE if exist "%ROOT%\php\php.exe" set "PHPEXE=%ROOT%\php\php.exe"
for %%D in ("C:\xampp\php\php.exe" "D:\xampp\php\php.exe" "C:\php\php.exe" "C:\laragon\bin\php\php.exe" "C:\wamp64\bin\php\php.exe") do (
  if not defined PHPEXE if exist %%~D set "PHPEXE=%%~D"
)
if not defined PHPEXE (
  for /f "delims=" %%P in ('where php.exe 2^>nul') do if not defined PHPEXE set "PHPEXE=%%P"
)

if not defined PHPEXE (
  echo [%date% %time%] FATAL php.exe not found. ROOT=%ROOT% >> "%LOG%"
  echo.
  echo ERROR: php.exe not found.
  echo   Set the FOOD_PHP environment variable, or run install-food-worker-SERVICE.bat again.
  echo   Details: %LOG%
  exit /b 2
)
if not exist "%ITSM_CONFIG_PATH%" (
  echo [%date% %time%] FATAL config not found: %ITSM_CONFIG_PATH% >> "%LOG%"
  echo.
  echo ERROR: config.php not found: %ITSM_CONFIG_PATH%
  echo   Details: %LOG%
  exit /b 2
)

echo [%date% %time%] BOOT root=%ROOT% php=%PHPEXE% config=%ITSM_CONFIG_PATH% >> "%LOG%"

:loop
echo [%date% %time%] START worker >> "%LOG%"
"%PHPEXE%" -d display_errors=0 -d log_errors=1 "%ROOT%\cron\food_ticket_worker.php" --loop --max-minutes=360 >> "%LOG%" 2>&1
set "RC=%ERRORLEVEL%"
echo [%date% %time%] EXIT %RC% >> "%LOG%"
rem RC=3: another worker instance is already running -> stop this wrapper (the 5-minute trigger retries later)
if "%RC%"=="3" exit /b 0
rem RC=255: PHP fatal error (syntax/config) -> do not spin; the task trigger retries later
if "%RC%"=="255" exit /b 1
rem wait 10 seconds, then restart (ping is used because "timeout" fails without a console)
ping -n 11 127.0.0.1 >nul
goto loop
