<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/telegram_api.php';

$pageTitle = 'لوحة التذكيرات الذكية';
$activePage = 'ai_reminder';

include __DIR__ . '/../../includes/header.php';

$config = require __DIR__ . '/config.php';
$messenger = new TelegramAPI($config['messaging']['telegram']['token'] ?? '');
$provider = $config['messaging']['provider'] ?? 'telegram';

// إحصائيات
$stats = ['total' => 0, 'sent' => 0, 'failed' => 0, 'pending' => 0];
try {
    $stmt = $pdo->query("
        SELECT status, COUNT(*) as cnt FROM reminder_logs GROUP BY status
    ");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $stats[strtolower($row['status'])] = (int)$row['cnt'];
        $stats['total'] += (int)$row['cnt'];
    }
} catch (Exception $e) {}

// مواعيد الغد
$tomorrow = date('Y-m-d', strtotime('+1 day'));
$stmt = $pdo->prepare("
    SELECT a.*, p.first_name as patient_first_name, p.last_name as patient_last_name,
           p.phone as patient_phone, p.mobile as patient_mobile,
           e.first_name as doctor_first_name, e.last_name as doctor_last_name
    FROM appointments a
    JOIN patients p ON a.patient_id = p.id
    JOIN employees e ON a.doctor_id = e.id
    WHERE a.appointment_date = ? AND a.status IN ('SCHEDULED','CONFIRMED') AND a.deleted_at IS NULL
    ORDER BY a.appointment_time
");
$stmt->execute([$tomorrow]);
$tomorrowAppts = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<div class="container-fluid py-4">
    <div class="page-header">
        <div class="d-flex justify-content-between align-items-center">
            <h1 class="mb-0"><i class="fas fa-chart-bar me-2"></i>لوحة التحكم</h1>
            <a href="index.php" class="btn btn-light"><i class="fas fa-arrow-right me-2"></i>العودة</a>
        </div>
    </div>

    <?php if (!$messenger->isConfigured()): ?>
    <div class="alert alert-warning d-flex align-items-center">
        <i class="fas fa-exclamation-triangle fa-2x me-3"></i>
        <div>
            <strong>⚠️ بوت التليجرام غير مهيأ!</strong><br>
            يرجى الذهاب إلى <a href="settings.php" class="alert-link">الإعدادات</a> لإضافة توكن البوت.
        </div>
    </div>
    <?php endif; ?>

    <div class="row g-4 mb-4">
        <div class="col-md-3">
            <div class="card bg-primary text-white shadow">
                <div class="card-body text-center py-4">
                    <div class="display-5 fw-bold"><?php echo $stats['total']; ?></div>
                    <div>إجمالي التذكيرات</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-success text-white shadow">
                <div class="card-body text-center py-4">
                    <div class="display-5 fw-bold"><?php echo $stats['sent']; ?></div>
                    <div>تم الإرسال ✅</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-danger text-white shadow">
                <div class="card-body text-center py-4">
                    <div class="display-5 fw-bold"><?php echo $stats['failed']; ?></div>
                    <div>فشل ❌</div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-info text-white shadow">
                <div class="card-body text-center py-4">
                    <div class="display-5 fw-bold"><?php echo count($tomorrowAppts); ?></div>
                    <div>مواعيد الغد 📅</div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-md-6">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0"><i class="fas fa-calendar-day me-2 text-warning"></i>مواعيد الغد</h6>
                </div>
                <div class="card-body">
                    <?php if (empty($tomorrowAppts)): ?>
                        <div class="text-center py-4 text-muted">لا توجد مواعيد ليوم غد</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm">
                                <thead><tr><th>الوقت</th><th>المريض</th><th>الطبيب</th><th>رقم الهاتف</th><th>الحالة</th></tr></thead>
                                <tbody>
                                    <?php foreach ($tomorrowAppts as $a): ?>
                                    <tr>
                                        <td><?php echo date('g:i A', strtotime($a['appointment_time'])); ?></td>
                                        <td><?php echo htmlspecialchars($a['patient_first_name'] . ' ' . $a['patient_last_name']); ?></td>
                                        <td>د. <?php echo htmlspecialchars($a['doctor_first_name'] . ' ' . $a['doctor_last_name']); ?></td>
                                        <td dir="ltr"><?php echo htmlspecialchars($a['patient_phone'] ?: $a['patient_mobile'] ?: '---'); ?></td>
                                        <td>
                                            <span class="badge bg-<?php echo $a['reminder_sent'] ? 'success' : 'secondary'; ?>">
                                                <?php echo $a['reminder_sent'] ? 'تم التذكير' : 'بانتظار التذكير'; ?>
                                            </span>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-md-6">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0"><i class="fas fa-terminal me-2 text-success"></i>تشغيل يدوي</h6>
                </div>
                <div class="card-body text-center py-4">
                    <p class="text-muted">يمكنك تشغيل التذكيرات يدوياً الآن لإرسال رسائل للمواعيد عبر تليجرام</p>
                    <button class="btn btn-success btn-lg" onclick="runReminders()">
                        <i class="fas fa-play me-2"></i>تشغيل التذكيرات الآن
                    </button>
                    <hr>
                    <h6 class="mt-3"><i class="fab fa-telegram me-2 text-primary"></i>اختبار البوت</h6>
                    <p class="text-muted small">أرسل <code>/start</code> للبوت <a href="https://t.me/<?= htmlspecialchars(getSystemSetting('bot_telegram_bot_username', null, 'ClinicFbot')) ?>" target="_blank">@<?= htmlspecialchars(getSystemSetting('bot_telegram_bot_username', null, 'ClinicFbot')) ?></a> على تليجرام أولاً، ثم اضغط لجلب Chat ID</p>
                    <button class="btn btn-outline-primary btn-sm" onclick="fetchChatId()">
                        <i class="fas fa-sync me-1"></i>جلب Chat ID
                    </button>
                    <button class="btn btn-outline-success btn-sm" onclick="sendTestMessage()">
                        <i class="fas fa-paper-plane me-1"></i>إرسال رسالة اختبار
                    </button>
                    <div id="testResult" class="mt-2 small"></div>
                    <div id="runResult" class="mt-3"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="row mt-4">
        <div class="col-12">
            <div class="card shadow-sm border-0">
                <div class="card-header bg-white py-3">
                    <h6 class="mb-0"><i class="fas fa-info-circle me-2 text-primary"></i>كيفية الإعداد للتشغيل التلقائي</h6>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="border rounded p-3 bg-light">
                                <h6><i class="fab fa-telegram me-2 text-primary"></i>ربط الأطباء والمرضى</h6>
                                <ol class="small mb-0">
                                    <li>اطلب من كل طبيب إرسال <code>/start</code> للبوت <strong>@ClinicFbot</strong></li>
                                    <li>سيستلم البوت معرف المحادثة (Chat ID) تلقائياً</li>
                                    <li>اذهب إلى <strong>إدارة الأطباء</strong> وأضف Chat ID في حقل التليجرام</li>
                                    <li>كرر نفس الشيء للمرضى</li>
                                    <li>🔗 رابط البوت: <a href="https://t.me/ClinicFbot" target="_blank">t.me/ClinicFbot</a></li>
                                </ol>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="border rounded p-3 bg-light">
                                <h6><i class="fab fa-windows me-2 text-success"></i>التشغيل التلقائي</h6>
                                <ul class="small mb-0">
                                    <li>🕐 <strong>الساعة 7:00 مساءً</strong> - إرسال تذكيرات للأطباء بمواعيد الغد</li>
                                    <li>🕐 <strong>الساعة 10:00 صباحاً</strong> - إرسال تذكيرات للمرضى بمواعيد الغد</li>
                                    <li>💬 جميع الرسائل عبر <strong>تليجرام</strong> - مجاني بالكامل</li>
                                    <li>📝 <strong>Task Scheduler:</strong> <code>php "C:\wamp64\www\MMC\pages\ai_reminder\send_reminders.php"</code></li>
                                </ul>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function runReminders() {
    const btn = event.target;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>جارٍ التشغيل...';
    document.getElementById('runResult').innerHTML = '';

    fetch('run_now.php')
        .then(r => r.json())
        .then(data => {
            const div = document.getElementById('runResult');
            if (data.success) {
                div.innerHTML = '<div class="alert alert-success">✅ تم بنجاح! أُرسلت ' + data.sent + ' رسالة.</div>';
            } else {
                div.innerHTML = '<div class="alert alert-danger">❌ ' + data.message + '</div>';
            }
            setTimeout(() => location.reload(), 2000);
        })
        .catch(e => {
            document.getElementById('runResult').innerHTML = '<div class="alert alert-danger">❌ خطأ: ' + e.message + '</div>';
        })
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-play me-2"></i>تشغيل التذكيرات الآن';
        });
}

function fetchChatId() {
    const div = document.getElementById('testResult');
    div.innerHTML = 'جارٍ الجلب...';
    fetch('get_chat_id.php')
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                div.innerHTML = '<div class="alert alert-success">✅ Chat ID: <strong dir="ltr">' + data.chat_id + '</strong></div>';
            } else {
                div.innerHTML = '<div class="alert alert-warning">⚠️ ' + data.message + '</div>';
            }
        })
        .catch(e => div.innerHTML = '<div class="alert alert-danger">❌ ' + e.message + '</div>');
}

function sendTestMessage() {
    const div = document.getElementById('testResult');
    div.innerHTML = 'جارٍ الإرسال...';
    fetch('test_send.php')
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                div.innerHTML = '<div class="alert alert-success">✅ تم الإرسال! تحقق من تليجرام.<br>Chat ID: <strong dir="ltr">' + (data.chat_id || '') + '</strong></div>';
            } else {
                div.innerHTML = '<div class="alert alert-warning">⚠️ ' + data.message + '</div>';
            }
        })
        .catch(e => div.innerHTML = '<div class="alert alert-danger">❌ ' + e.message + '</div>');
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
