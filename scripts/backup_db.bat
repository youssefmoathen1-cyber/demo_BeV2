@echo off
REM MMC - Database Backup to Google Drive
REM Runs every 30 minutes via Task Scheduler

set PHP=C:\wamp64\bin\php\php8.3.14\php.exe
set SCRIPT=C:\wamp64\www\MMC\scripts\backup_db.php
set LOG=C:\wamp64\backups\mmc_db\backup.log

%PHP% %SCRIPT% >> %LOG% 2>&1
