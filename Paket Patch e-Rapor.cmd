@echo off
setlocal
set "ERAPOR=C:\newappraporsmp2025"
if not "%~1"=="" set "ERAPOR=%~1"
if not exist "%ERAPOR%\php\php.exe" (
  echo PHP e-Rapor tidak ditemukan di "%ERAPOR%".
  pause
  exit /b 1
)
"%ERAPOR%\php\php.exe" -d display_errors=0 -d log_errors=0 "%~dp0patch-semester\menu.php" "%ERAPOR%"
set "HASIL=%ERRORLEVEL%"
pause
exit /b %HASIL%
