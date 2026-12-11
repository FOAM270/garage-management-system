@echo off
REM ============================================================
REM  Backup database "group2" + encryption key (storage\secret.key)
REM  Double-click to run. Files are saved in the "backups" folder.
REM  Schedule: Windows Task Scheduler -> run this file daily.
REM  If MySQL has a password, set PASSWORD below.
REM ============================================================
setlocal
set DB=group2
set DBUSER=root
set PASSWORD=
set OUT=%~dp0..\backups

if not exist "%OUT%" mkdir "%OUT%"
for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyyMMdd_HHmm"') do set STAMP=%%i

set DUMP=
for /d %%d in (C:\laragon\bin\mysql\*) do if exist "%%d\bin\mysqldump.exe" set DUMP=%%d\bin\mysqldump.exe
if "%DUMP%"=="" (
  echo mysqldump.exe not found under C:\laragon\bin\mysql\  - edit this file and set DUMP manually.
  pause
  exit /b 1
)

if "%PASSWORD%"=="" (
  "%DUMP%" -u %DBUSER% --default-character-set=utf8mb4 --single-transaction %DB% > "%OUT%\%DB%_%STAMP%.sql"
) else (
  "%DUMP%" -u %DBUSER% -p%PASSWORD% --default-character-set=utf8mb4 --single-transaction %DB% > "%OUT%\%DB%_%STAMP%.sql"
)
if errorlevel 1 (
  echo BACKUP FAILED
  pause
  exit /b 1
)

REM Keep the key together with the data: without it, encrypted ID card numbers cannot be read.
if exist "%~dp0..\storage\secret.key" copy "%~dp0..\storage\secret.key" "%OUT%\secret_%STAMP%.key" >nul

echo Backup OK: %OUT%\%DB%_%STAMP%.sql
echo IMPORTANT: copy the backups folder to another drive / cloud regularly.
pause
