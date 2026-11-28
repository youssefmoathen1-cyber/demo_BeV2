# ============================================
# تثبيت المهام المجدولة لتذكيرات ClinicFlow
# 1. تذكيرات المرضى: يومياً الساعة 10:00 صباحاً
# 2. تذكيرات الأطباء: يومياً الساعة 09:00 مساءً
# ============================================

$batPath = "C:\wamp64\www\MMC\pages\ai_reminder"
$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
$principal = New-ScheduledTaskPrincipal -UserId "SYSTEM" -LogonType ServiceAccount -RunLevel Highest

# ========== مهمة تذكيرات المرضى (10:00 صباحاً) ==========
$taskPatients = "ClinicFlow Patient Reminders"
$actionPatients = New-ScheduledTaskAction -Execute "$batPath\run_patients.bat"
$triggerPatients = New-ScheduledTaskTrigger -Daily -At "10:00AM"

Register-ScheduledTask -TaskName $taskPatients `
    -Action $actionPatients `
    -Trigger $triggerPatients `
    -Settings $settings `
    -Principal $principal `
    -Description "إرسال تذكيرات المواعيد للمرضى - ClinicFlow" `
    -Force

Write-Host "✅ تم تثبيت المهمة '$taskPatients'"
Write-Host "   ستعمل يومياً الساعة 10:00 صباحاً"

# ========== مهمة تذكيرات الأطباء (09:00 مساءً) ==========
$taskDoctors = "ClinicFlow Doctor Reminders"
$actionDoctors = New-ScheduledTaskAction -Execute "$batPath\run_doctors.bat"
$triggerDoctors = New-ScheduledTaskTrigger -Daily -At "09:00PM"

Register-ScheduledTask -TaskName $taskDoctors `
    -Action $actionDoctors `
    -Trigger $triggerDoctors `
    -Settings $settings `
    -Principal $principal `
    -Description "إرسال تقارير المواعيد اليومية للأطباء - ClinicFlow" `
    -Force

Write-Host "✅ تم تثبيت المهمة '$taskDoctors'"
Write-Host "   ستعمل يومياً الساعة 09:00 مساءً"
