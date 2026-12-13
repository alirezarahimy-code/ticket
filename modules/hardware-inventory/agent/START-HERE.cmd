@echo off
chcp 65001 >nul
cd /d "%~dp0"
echo.
echo  ============================================================
echo   Hardware Inventory Agent - installer
echo   نصب Agent موجودی سخت‌افزار
echo  ============================================================
echo.
echo  This window will ask for Administrator rights.
echo  اين پنجره دسترسی Administrator مي‌خواهد.
echo.
pause
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0START-HERE.ps1"
if errorlevel 1 (
  echo.
  echo  Installation did not finish. See START-HERE.log in this folder.
  echo  نصب کامل نشد. فايل START-HERE.log در همين پوشه است.
  echo.
  pause
)
