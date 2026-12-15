@echo off
setlocal
cd /d "%~dp0"

where pythonw >nul 2>nul
if %errorlevel%==0 (
    start "" pythonw "%~dp0ServerControl.py"
    exit /b 0
)

where python >nul 2>nul
if %errorlevel%==0 (
    start "" python "%~dp0ServerControl.py"
    exit /b 0
)

echo [LOI] Khong tim thay Python trong PATH. Vui long cai dat Python 3 de chay ServerControl.py.
pause
exit /b 1
