@echo off
setlocal
set "ERAPOR_DIR=%~1"
if not defined ERAPOR_DIR set "ERAPOR_DIR=C:\newappraporsmp2025"
if not exist "%ERAPOR_DIR%\php\php.exe" (
    echo PHP e-Rapor tidak ditemukan di "%ERAPOR_DIR%".
    pause
    exit /b 1
)
"%ERAPOR_DIR%\php\php.exe" -l "%~dp0progres-mapel-agama.php"
if errorlevel 1 (
    pause
    exit /b 1
)
"%ERAPOR_DIR%\php\php.exe" "%~dp0install.php" "%ERAPOR_DIR%" "%~2"
set "ERAPOR_PATCH_RESULT=%ERRORLEVEL%"
pause
exit /b %ERAPOR_PATCH_RESULT%
