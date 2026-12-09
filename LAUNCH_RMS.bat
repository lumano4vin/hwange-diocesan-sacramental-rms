@echo off
setlocal
TITLE Hwange Diocese RMS Launcher
echo -----------------------------------------
echo   Hwange Diocese Records Management System
echo -----------------------------------------
echo.

set "SCRIPT_DIR=%~dp0"

REM Detect running directly from inside WinRAR / 7-Zip / Windows ZIP temporary folder
echo %SCRIPT_DIR% | findstr /I /C:"\Temp\Rar$" /C:"\Temp\Temp" /C:"\Temp\7z" >nul
if not errorlevel 1 (
    color 0E
    echo [ACTION REQUIRED] You opened LAUNCH_RMS.bat directly inside WinRAR / ZIP!
    echo.
    echo Running from inside a compressed archive will NOT work and cannot save records.
    echo.
    echo Please follow these 3 steps:
    echo   1. Close this window and close WinRAR / the ZIP window.
    echo   2. Right-click the downloaded ZIP/RAR file and click "Extract All..."
    echo      ^(or "Extract to folder" in WinRAR^) into Documents or Desktop.
    echo   3. Open the newly extracted folder and double-click LAUNCH_RMS.bat there.
    echo.
    pause
    exit /b 1
)

if not exist "%SCRIPT_DIR%RUN_PORTABLE.ps1" (
    color 0C
    echo [ERROR] Required file "RUN_PORTABLE.ps1" was not found in this folder!
    echo.
    echo Current folder: %SCRIPT_DIR%
    echo.
    echo This usually happens when LAUNCH_RMS.bat is run from inside a ZIP/RAR file
    echo or was moved out of the main Hwange RMS folder by itself.
    echo Please extract the entire archive to a permanent folder ^(e.g. Documents^)
    echo and run LAUNCH_RMS.bat from inside that folder.
    echo.
    pause
    exit /b 1
)

echo Attempting to start the portable server...
echo.

powershell -ExecutionPolicy Bypass -File "%SCRIPT_DIR%RUN_PORTABLE.ps1"

echo.
echo Server stopped.
pause
