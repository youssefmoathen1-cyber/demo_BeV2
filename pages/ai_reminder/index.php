<?php
function getBotStatus() {
    if (stripos(PHP_OS, 'WIN') !== 0) {
        return ['running' => false, 'pid' => null, 'title' => null];
    }
    $output = [];
    exec('tasklist /fi "Status eq Running" /v /fo csv 2>nul', $output);
    foreach ($output as $line) {
        if (strpos($line, 'polling_bot') !== false) {
            $parts = str_getcsv($line);
            return ['running' => true, 'pid' => $parts[1] ?? '?', 'title' => $parts[8] ?? '?'];
        }
    }
    $wmi = [];
    exec('wmic process where "name=\'php.exe\' and commandline like \'%polling_bot%\'" get processid /format:csv 2>nul', $wmi);
    foreach ($wmi as $w) {
        if (preg_match('/,(\d+)/', $w, $m)) {
            return ['running' => true, 'pid' => $m[1], 'title' => 'بدون عنوان'];
        }
    }
    return ['running' => false, 'pid' => null, 'title' => null];
}
$botStatus = getBotStatus();

require_once __DIR__ . '/../../config/config.php';

$pageTitle = 'بوت التليجرام - Telegram Bot';
$activePage = 'ai_reminder';

$totalPatients = $pdo->query("SELECT COUNT(*) FROM patients WHERE telegram_chat_id IS NOT NULL AND telegram_chat_id != ''")->fetchColumn();
$totalDoctors = $pdo->query("SELECT COUNT(*) FROM employees WHERE employee_type='DOCTOR' AND telegram_chat_id IS NOT NULL AND telegram_chat_id != ''")->fetchColumn();
$totalEmployees = $pdo->query("SELECT COUNT(*) FROM employees WHERE employee_type!='DOCTOR' AND telegram_chat_id IS NOT NULL AND telegram_chat_id != ''")->fetchColumn();
$remindersToday = $pdo->query("SELECT COUNT(*) FROM reminder_logs WHERE DATE(sent_at) = CURDATE()")->fetchColumn();
$remindersTotal = $pdo->query("SELECT COUNT(*) FROM reminder_logs")->fetchColumn();
$remindersOk = $pdo->query("SELECT COUNT(*) FROM reminder_logs WHERE status='SENT'")->fetchColumn();

include __DIR__ . '/../../includes/header.php';
?>

<style>
:root {
    --tg-gradient: linear-gradient(135deg, #1e3c72 0%, #2a5298 50%, #00b4d8 100%);
    --tg-card-bg: rgba(255,255,255,0.95);
    --tg-shadow: 0 8px 32px rgba(0,0,0,0.1);
    --tg-radius: 20px;
}
.tg-header {
    background: var(--tg-gradient);
    border-radius: var(--tg-radius);
    padding: 2rem 2.5rem;
    position: relative;
    overflow: hidden;
    box-shadow: 0 10px 40px rgba(30,60,114,0.3);
}
.tg-header::before {
    content: '';
    position: absolute;
    top: -50%;
    right: -20%;
    width: 400px;
    height: 400px;
    background: rgba(255,255,255,0.05);
    border-radius: 50%;
}
.tg-header::after {
    content: '';
    position: absolute;
    bottom: -30%;
    left: -10%;
    width: 300px;
    height: 300px;
    background: rgba(255,255,255,0.03);
    border-radius: 50%;
}
.tg-header * { position: relative; z-index: 1; }
.tg-header h1 { color: #fff; font-weight: 700; font-size: 1.75rem; }
.tg-header p { color: rgba(255,255,255,0.8); font-size: 0.95rem; }
.tg-header .btn-light { background: rgba(255,255,255,0.2); border: none; color: #fff; border-radius: 12px; padding: 0.5rem 1.25rem; font-weight: 500; transition: all 0.3s; }
.tg-header .btn-light:hover { background: rgba(255,255,255,0.35); color: #fff; transform: translateY(-2px); }

.tg-card {
    background: var(--tg-card-bg);
    backdrop-filter: blur(20px);
    border-radius: var(--tg-radius);
    box-shadow: var(--tg-shadow);
    border: none;
    transition: all 0.3s cubic-bezier(0.4,0,0.2,1);
    overflow: hidden;
}
.tg-card:hover { transform: translateY(-4px); box-shadow: 0 12px 40px rgba(0,0,0,0.15); }
.tg-card .card-icon {
    width: 56px; height: 56px; border-radius: 16px;
    display: flex; align-items: center; justify-content: center;
    font-size: 24px; flex-shrink: 0;
}
.tg-stat { text-align: center; padding: 1rem 0.5rem; border-radius: 12px; transition: all 0.3s; }
.tg-stat:hover { background: rgba(0,0,0,0.03); }
.tg-stat .num { font-size: 1.5rem; font-weight: 800; line-height: 1.2; }
.tg-stat .label { font-size: 0.8rem; color: var(--text-muted); font-weight: 500; margin-top: 2px; }
.tg-action-btn {
    border-radius: 14px; padding: 0.75rem 1.25rem; font-weight: 600;
    display: flex; align-items: center; gap: 10px; border: none;
    transition: all 0.3s;
}
.tg-action-btn:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(0,0,0,0.15); }
.tg-table { border-radius: var(--tg-radius); overflow: hidden; }
.tg-table thead th { background: var(--light); color: var(--secondary); font-weight: 600; font-size: 0.85rem; border-bottom: 2px solid var(--border-color); padding: 0.85rem 1rem; }
.tg-table tbody td { padding: 0.75rem 1rem; vertical-align: middle; font-size: 0.9rem; }
.tg-table tbody tr { transition: all 0.2s; }
.tg-table tbody tr:hover { background: #f0f4ff; }
.status-badge { padding: 0.35rem 0.75rem; border-radius: 50px; font-size: 0.8rem; font-weight: 600; display: inline-flex; align-items: center; gap: 4px; }
</style>

<div class="container-fluid py-4" style="max-width:1400px">

    <!-- Header -->
    <div class="tg-header d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h1><i class="fab fa-telegram-plane ms-2"></i>بوت التليجرام</h1>
            <p class="mb-0"><i class="fas fa-robot ms-1"></i> @<?= htmlspecialchars(getSystemSetting('bot_telegram_bot_username', null, 'ClinicFbot')) ?> — نظام التذكير الآلي والتواصل الذكي</p>
        </div>
        <div class="d-flex gap-2">
            <a href="../dashboard/dashboard.php" class="btn btn-light"><i class="fas fa-chart-bar ms-1"></i> لوحة التحكم</a>
            <a href="settings.php" class="btn btn-light"><i class="fas fa-sliders-h ms-1"></i> الإعدادات</a>
        </div>
    </div>

    <!-- Cards Row -->
    <div class="row g-4 mt-2">

        <!-- Bot Status -->
        <div class="col-lg-3 col-md-6">
            <div class="tg-card p-3 h-100">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <div class="card-icon" style="background:<?= $botStatus['running'] ? 'rgba(40,167,69,0.15)' : 'rgba(220,53,69,0.15)'; ?>;color:<?= $botStatus['running'] ? 'var(--success)' : 'var(--danger)'; ?>">
                        <i class="fab fa-telegram-plane"></i>
                    </div>
                    <div>
                        <div class="fw-bold">حالة البوت</div>
                        <span class="system-badge <?= $botStatus['running'] ? 'active' : 'inactive' ?> rounded-pill"><?= $botStatus['running'] ? '🟢 شغال' : '🔴 متوقف' ?></span>
                    </div>
                </div>
                <?php if ($botStatus['running']): ?>
                <div class="d-flex justify-content-between small text-muted px-1">
                    <span>PID: <b class="text-dark"><?= $botStatus['pid'] ?></b></span>
                    <span><i class="fas fa-circle text-success" style="font-size:8px"></i> متصل</span>
                </div>
                <?php else: ?>
                <div class="small text-muted mt-2 px-1">شغّل البوت عبر <code>run.bat</code> أو من الأمر التالي:</div>
                <code class="small d-block mt-1 px-1" style="direction:ltr;text-align:left">php pages\ai_reminder\polling_bot.php</code>
                <?php endif; ?>
            </div>
        </div>

        <!-- Connected Users -->
        <div class="col-lg-3 col-md-6">
            <div class="tg-card p-3 h-100">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <div class="card-icon" style="background:rgba(23,162,184,0.15);color:var(--info)">
                        <i class="fas fa-users"></i>
                    </div>
                    <div>
                        <div class="fw-bold">المستخدمين المرتبطين</div>
                        <div class="fs-4 fw-bold"><?= $totalPatients + $totalDoctors + $totalEmployees ?></div>
                    </div>
                </div>
                <div class="row g-2 text-center small">
                    <div class="col-4"><div class="tg-stat"><div class="num text-info"><?= $totalPatients ?></div><div class="label">مرضى</div></div></div>
                    <div class="col-4"><div class="tg-stat"><div class="num text-warning"><?= $totalDoctors ?></div><div class="label">أطباء</div></div></div>
                    <div class="col-4"><div class="tg-stat"><div class="num text-secondary"><?= $totalEmployees ?></div><div class="label">موظفين</div></div></div>
                </div>
            </div>
        </div>

        <!-- Reminders Stats -->
        <div class="col-lg-3 col-md-6">
            <div class="tg-card p-3 h-100">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <div class="card-icon" style="background:rgba(40,167,69,0.15);color:var(--success)">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <div>
                        <div class="fw-bold">التذكيرات المرسلة</div>
                        <div class="fs-4 fw-bold"><?= $remindersTotal ?></div>
                    </div>
                </div>
                <div class="row g-2 text-center small">
                    <div class="col-4"><div class="tg-stat"><div class="num text-success"><?= $remindersOk ?></div><div class="label">تم</div></div></div>
                    <div class="col-4"><div class="tg-stat"><div class="num text-primary"><?= $remindersToday ?></div><div class="label">اليوم</div></div></div>
                    <div class="col-4"><div class="tg-stat"><div class="num text-danger"><?= $remindersTotal - $remindersOk ?></div><div class="label">فشل</div></div></div>
                </div>
            </div>
        </div>

        <!-- Quick Actions -->
        <div class="col-lg-3 col-md-6">
            <div class="tg-card p-3 h-100">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <div class="card-icon" style="background:rgba(255,193,7,0.15);color:var(--warning)">
                        <i class="fas fa-bolt"></i>
                    </div>
                    <div>
                        <div class="fw-bold">إجراءات سريعة</div>
                        <div class="small text-muted">تحكم في البوت والتذكيرات</div>
                    </div>
                </div>
                <div class="d-flex flex-column gap-2">
                    <a href="bot_runner.php" class="btn btn-outline-success tg-action-btn" style="border:2px solid var(--border-color)">
                        <i class="fas fa-play-circle"></i> تشغيل البوت المباشر
                    </a>
                    <a href="send_reminders.php?manual=1" class="btn btn-success tg-action-btn" onclick="return confirm('إرسال تذكيرات اليوم؟')">
                        <i class="fas fa-paper-plane"></i> إرسال التذكيرات الآن
                    </a>
                    <a href="polling_log.txt" class="btn btn-outline-primary tg-action-btn" target="_blank" style="border:2px solid var(--border-color)">
                        <i class="fas fa-file-alt"></i> عرض سجل البوت
                    </a>
                    <a href="pending_chat_ids.php" class="btn btn-outline-info tg-action-btn" style="border:2px solid var(--border-color)">
                        <i class="fas fa-list"></i> Chat IDs المعلقة
                    </a>
                </div>
            </div>
        </div>
    </div>

    <!-- Reminder Log -->
    <div class="tg-card mt-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 p-3" style="border-bottom:1px solid var(--border-color)">
            <h5 class="mb-0 fw-bold"><i class="fas fa-history ms-2 text-primary"></i>سجل التذكيرات</h5>
            <div class="d-flex align-items-center gap-2">
                <span class="system-badge disabled rounded-pill px-3 py-2"><i class="fas fa-clock ms-1"></i> آخر 50</span>
                <button class="btn btn-sm btn-light rounded-pill px-3" onclick="location.reload()"><i class="fas fa-sync-alt"></i></button>
                <?php if (!empty($logs)): ?>
                <button class="btn btn-sm btn-outline-danger rounded-pill px-3" onclick="clearLogs()"><i class="fas fa-trash-alt ms-1"></i> تفريغ</button>
                <?php endif; ?>
            </div>
        </div>
        <?php
        try {
            $stmt = $pdo->query("
                SELECT rl.*, a.appointment_number, a.appointment_date, a.appointment_time,
                       p.first_name as patient_first, p.last_name as patient_last
                FROM reminder_logs rl
                LEFT JOIN appointments a ON rl.appointment_id = a.id
                LEFT JOIN patients p ON a.patient_id = p.id
                ORDER BY rl.sent_at DESC
                LIMIT 50
            ");
            $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $logs = [];
        }

        if (empty($logs)): ?>
            <div class="text-center py-5">
                <div style="font-size:4rem;opacity:0.15;margin-bottom:1rem"><i class="fas fa-inbox"></i></div>
                <p class="text-muted mb-0 fw-bold fs-5">لا توجد تذكيرات بعد</p>
                <p class="text-muted small">عند إرسال أول تذكير، سيظهر هنا</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table tg-table mb-0">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>الموعد</th>
                            <th>النوع</th>
                            <th>المستلم</th>
                            <th>رقم الهاتف</th>
                            <th>الحالة</th>
                            <th>تاريخ الإرسال</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                        <tr>
                            <td class="fw-bold text-muted"><?= $log['id'] ?></td>
                            <td>
                                <div class="fw-bold small"><?= $log['appointment_number'] ?? '---' ?></div>
                                <small class="text-muted"><?= $log['appointment_date'] ?? '' ?></small>
                            </td>
                            <td>
                                <span class="system-badge <?= $log['recipient_type'] === 'DOCTOR' ? 'pending' : 'info' ?>">
                                    <?= $log['recipient_type'] === 'DOCTOR' ? '👨‍⚕️ طبيب' : ($log['recipient_type'] === 'TECHNICIAN' ? '🔧 فني' : '👤 مريض') ?>
                                </span>
                            </td>
                            <td class="fw-medium"><?= htmlspecialchars($log['recipient_name']) ?></td>
                            <td dir="ltr"><small><?= htmlspecialchars($log['recipient_phone']) ?></small></td>
                            <td>
                                <?php if ($log['status'] === 'SENT'): ?>
                                    <span class="system-badge active"><i class="fas fa-check-circle"></i> تم</span>
                                <?php elseif ($log['status'] === 'FAILED'): ?>
                                    <span class="system-badge inactive"><i class="fas fa-times-circle"></i> فشل</span>
                                <?php else: ?>
                                    <span class="system-badge disabled"><i class="fas fa-clock"></i> انتظار</span>
                                <?php endif; ?>
                            </td>
                            <td><small class="text-muted"><?= date('Y-m-d H:i', strtotime($log['sent_at'])) ?></small></td>
                            <td>
                                <button class="btn btn-sm btn-outline-primary rounded-circle" style="width:34px;height:34px" onclick="showMsg(<?= htmlspecialchars(json_encode(mb_substr($log['message'] ?? '', 0, 5000)), ENT_QUOTES, 'UTF-8') ?>)">
                                    <i class="fas fa-eye"></i>
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
function clearLogs() {
    Swal.fire({
        title: 'تفريغ سجل التذكيرات؟',
        text: 'سيتم حذف جميع سجلات التذكيرات بشكل نهائي',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'نعم، تفريغ',
        cancelButtonText: 'إلغاء',
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
    }).then(result => {
        if (result.isConfirmed) {
            fetch('clear_logs.php', { method: 'POST' })
                .then(r => r.json())
                .then(d => {
                    Swal.fire({ title: d.success ? 'تم' : 'خطأ', text: d.message, icon: d.success ? 'success' : 'error', confirmButtonText: 'حسناً' })
                        .then(() => { if (d.success) location.reload(); });
                });
        }
    });
}
function showMsg(msg) {
    var escaped = document.createElement('div');
    escaped.textContent = msg;
    Swal.fire({
        title: '<i class="fas fa-envelope ms-2"></i>نص الرسالة',
        html: '<div style="text-align:right;direction:rtl;background:#f8f9fc;padding:1rem;border-radius:12px;font-size:0.95rem;line-height:1.7;white-space:pre-wrap">' + escaped.innerHTML.replace(/\n/g, '<br>') + '</div>',
        icon: null,
        confirmButtonText: 'حسناً',
        confirmButtonColor: '#1e3c72',
        width: '600px',
        backdrop: 'rgba(0,0,0,0.2)',
        customClass: { popup: 'rounded-4' }
    });
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
