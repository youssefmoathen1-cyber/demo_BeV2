@echo off
REM Install MMC Backup Task - runs every 30 minutes

set TASK_NAME="MMC_Database_Backup"
set PHP=C:\wamp64\bin\php\php8.3.14\php.exe
set SCRIPT=C:\wamp64\www\MMC\scripts\backup_db.php

REM Remove old task
schtasks /delete /tn %TASK_NAME% /f >nul 2>&1

REM Create new task: runs every 30 minutes starting now
schtasks /create /tn %TASK_NAME% /tr "\"%PHP%\" \"%SCRIPT%\"" /sc minute /mo 30 /rl highest /f

echo.
echo ✅ Task installed. Runs every 30 minutes.
echo To test now: "%PHP%" "%SCRIPT%"
echo.
pause
