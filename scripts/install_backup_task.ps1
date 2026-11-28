# MMC - Schedule Database Backup every 30 minutes
$taskName = "MMC_Database_Backup"
$scriptPath = "C:\wamp64\www\MMC\scripts\backup_db.bat"

# Remove old task
Unregister-ScheduledTask -TaskName $taskName -Confirm:$false -ErrorAction SilentlyContinue

# Trigger: daily at midnight, repeat every 30 min for 24 hours
$trigger = New-ScheduledTaskTrigger -Daily -At "00:00" -DaysInterval 1
$trigger.Repetition = New-ScheduledTaskRepetition -Interval (New-TimeSpan -Minutes 30) -Duration (New-TimeSpan -Days 1)

# Action
$action = New-ScheduledTaskAction -Execute "cmd.exe" -Argument "/c `"$scriptPath`""

# Settings
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew

# Register
Register-ScheduledTask -TaskName $taskName -Trigger $trigger -Action $action -Settings $settings -Description "Backup MMC database every 30 minutes" -User "SYSTEM" -RunLevel Highest

Write-Host "✅ Task created - runs every 30 minutes"
Write-Host "Backup folder: C:\wamp64\backups\mmc_db"
Write-Host "Run now: C:\wamp64\www\MMC\scripts\backup_db.bat"
