<?php
$pageTitle = 'تشغيل البوت المباشر';
$activePage = 'ai_reminder';
require_once __DIR__ . '/../../config/config.php';
include __DIR__ . '/../../includes/header.php';

$config = require __DIR__ . '/config.php';
$token = $config['messaging']['telegram']['token'] ?? '';
?>
<style>
.runner-header { background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%); border-radius: 16px; padding: 2rem; color: #fff; }
.runner-header h1 { font-weight: 700; font-size: 1.5rem; }
.runner-header p { color: rgba(255,255,255,0.6); font-size: 0.9rem; }
.status-dot { width: 14px; height: 14px; border-radius: 50%; display: inline-block; transition: all 0.3s; }
.status-dot.active { background: #22c55e; box-shadow: 0 0 12px rgba(34,197,94,0.5); }
.status-dot.inactive { background: #ef4444; box-shadow: 0 0 12px rgba(239,68,68,0.5); }
@keyframes pulse-dot { 0%,100%{opacity:1} 50%{opacity:0.3} }
.status-dot.pulsing { animation: pulse-dot 1.5s infinite; }
.log-box { background: #0f172a; color: #e2e8f0; padding: 1rem; border-radius: 12px; height: 450px; overflow-y: auto; font-family: 'Cascadia Code','Fira Code','Consolas',monospace; font-size: 13px; direction: ltr; text-align: left; line-height: 1.7; }
.log-box::-webkit-scrollbar { width: 6px; }
.log-box::-webkit-scrollbar-track { background: #1e293b; border-radius: 3px; }
.log-box::-webkit-scrollbar-thumb { background: #475569; border-radius: 3px; }
.log-box .log-ok { color: #22c55e; }
.log-box .log-err { color: #ef4444; }
.log-box .log-info { color: #60a5fa; }
.log-box .log-warn { color: #fbbf24; }
.log-box .log-mute { color: #64748b; }
.stat-card { border-radius: 12px; border: none; transition: all 0.3s; }
.stat-card:hover { transform: translateY(-2px); box-shadow: 0 4px 16px rgba(0,0,0,0.08); }
.stat-card .stat-icon { width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.2rem; }
.btn-runner { border-radius: 10px; padding: 0.5rem 1.25rem; font-weight: 600; border: none; transition: all 0.3s; }
.btn-runner:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }
</style>

<div class="container-fluid py-4">

    <!-- Header -->
    <div class="runner-header d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div class="d-flex align-items-center gap-3">
            <div style="width:48px;height:48px;background:rgba(255,255,255,0.1);border-radius:14px;display:flex;align-items:center;justify-content:center;font-size:1.5rem;">
                <i class="fab fa-telegram-plane" style="color:#0088cc;"></i>
            </div>
            <div>
                <h1 class="mb-0"><i class="fas fa-play ms-2" style="font-size:1rem;color:#22c55e;"></i>تشغيل البوت المباشر</h1>
                <p class="mb-0">استقبال ومعالجة رسائل التليجرام بشكل فوري — دورة كل ١٠ ثوانٍ</p>
            </div>
        </div>
        <a href="index.php" class="btn btn-light btn-runner" style="background:rgba(255,255,255,0.1);color:#fff;"><i class="fas fa-arrow-right ms-2"></i>العودة</a>
    </div>

    <?php if (empty($token)): ?>
    <div class="alert alert-warning d-flex align-items-center">
        <i class="fas fa-exclamation-triangle fa-2x me-3"></i>
        <div><strong>⚠️ البوت غير مهيأ!</strong> يرجى الذهاب إلى <a href="settings.php" class="alert-link">الإعدادات</a> لإضافة توكن البوت أولاً.</div>
    </div>
    <?php endif; ?>

    <!-- Stats Row -->
    <div class="row g-3 mb-4">
        <div class="col-md-3 col-6">
            <div class="stat-card card shadow-sm p-3">
                <div class="d-flex align-items-center gap-3">
                    <div class="stat-icon" style="background:rgba(34,197,94,0.12);color:#22c55e;"><i class="fas fa-check-circle"></i></div>
                    <div><div class="text-muted small">تمت المعالجة</div><div class="fs-4 fw-bold" id="totalProcessed">0</div></div>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="stat-card card shadow-sm p-3">
                <div class="d-flex align-items-center gap-3">
                    <div class="stat-icon" style="background:rgba(96,165,250,0.12);color:#60a5fa;"><i class="fas fa-sync-alt"></i></div>
                    <div><div class="text-muted small">عدد الدورات</div><div class="fs-4 fw-bold" id="cycleCount">0</div></div>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="stat-card card shadow-sm p-3">
                <div class="d-flex align-items-center gap-3">
                    <div class="stat-icon" style="background:rgba(251,191,36,0.12);color:#fbbf24;"><i class="fas fa-database"></i></div>
                    <div><div class="text-muted small">آخر أوفست</div><div class="fs-4 fw-bold" id="lastOffset">0</div></div>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="stat-card card shadow-sm p-3">
                <div class="d-flex align-items-center gap-3">
                    <div class="stat-icon" style="background:rgba(239,68,68,0.12);color:#ef4444;"><i class="fas fa-exclamation-circle"></i></div>
                    <div><div class="text-muted small">الأخطاء</div><div class="fs-4 fw-bold" id="errorCount">0</div></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Controls -->
    <div class="card shadow-sm border-0 mb-4">
        <div class="card-body d-flex align-items-center gap-3 flex-wrap">
            <div class="d-flex align-items-center gap-2">
                <span id="statusDot" class="status-dot inactive"></span>
                <span id="statusText" class="fw-bold text-muted">متوقف</span>
            </div>
            <span class="text-muted mx-2">|</span>
            <span class="badge bg-light text-dark px-3 py-2" id="lastRunTime">--:--:--</span>
            <span class="text-muted small">آخر تشغيل</span>
            <div class="ms-auto d-flex gap-2">
                <button id="startBtn" class="btn btn-success btn-runner" onclick="startRunner()"><i class="fas fa-play ms-1"></i>تشغيل</button>
                <button id="stopBtn" class="btn btn-danger btn-runner" onclick="stopRunner()" disabled><i class="fas fa-stop ms-1"></i>إيقاف</button>
                <button class="btn btn-outline-secondary btn-runner" onclick="clearLogBox()"><i class="fas fa-trash-alt ms-1"></i>مسح السجل</button>
            </div>
        </div>
    </div>

    <!-- Log Box -->
    <div class="card shadow-sm border-0">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h6 class="mb-0 fw-bold"><i class="fas fa-terminal ms-2 text-success"></i>سجل البوت المباشر</h6>
            <span class="text-muted small" id="clockDisplay"></span>
        </div>
        <div class="card-body p-0">
            <div id="logBox" class="log-box border-0 rounded-0">
                <div class="log-mute">// اضغط "تشغيل" لبدء استقبال الرسائل...</div>
            </div>
        </div>
    </div>
</div>

<script>
let running = false;
let timer = null;
let totalProcessed = 0;
let cycleCount = 0;
let errorCount = 0;

function log(msg, type) {
    const box = document.getElementById('logBox');
    const time = new Date().toLocaleTimeString('en-US', { hour12: false });
    const cls = type === 'ok' ? 'log-ok' : type === 'err' ? 'log-err' : type === 'warn' ? 'log-warn' : type === 'info' ? 'log-info' : 'log-mute';
    box.innerHTML += `<div class="${cls}"><span class="log-mute">[${time}]</span> ${msg}</div>`;
    box.scrollTop = box.scrollHeight;
}

function setStatus(active, text) {
    const dot = document.getElementById('statusDot');
    const txt = document.getElementById('statusText');
    dot.className = 'status-dot' + (active ? ' active pulsing' : ' inactive');
    txt.textContent = text;
    txt.className = 'fw-bold ' + (active ? 'text-success' : 'text-muted');
}

function updateClock() {
    document.getElementById('clockDisplay').textContent = new Date().toLocaleTimeString('en-US', { hour12: false });
}

function clearLogBox() {
    document.getElementById('logBox').innerHTML = '<div class="log-mute">// تم مسح السجل</div>';
}

function updateStats() {
    document.getElementById('totalProcessed').textContent = totalProcessed;
    document.getElementById('cycleCount').textContent = cycleCount;
    document.getElementById('errorCount').textContent = errorCount;
}

function stopRunner() {
    running = false;
    if (timer) { clearTimeout(timer); timer = null; }
    setStatus(false, 'متوقف');
    document.getElementById('startBtn').disabled = false;
    document.getElementById('stopBtn').disabled = true;
    log('⏹ تم إيقاف البوت', 'err');
}

function runOnce() {
    if (!running) return;

    const url = 'telegram_polling.php?_=' + Date.now();
    const startTime = Date.now();

    fetch(url)
        .then(r => {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        })
        .then(data => {
            const elapsed = ((Date.now() - startTime) / 1000).toFixed(1);
            document.getElementById('lastRunTime').textContent = new Date().toLocaleTimeString('en-US', { hour12: false });

            if (data.status === 'webhook_active' || data.status === 'daemon_active') {
                log(`ℹ️ ${data.message}`, 'warn');
                stopRunner();
                return;
            }

            if (data.status === 'success') {
                cycleCount++;
                totalProcessed += data.processed || 0;
                if (data.offset) {
                    document.getElementById('lastOffset').textContent = data.offset;
                }
                if (data.processed > 0) {
                    log(`✅ تمت معالجة ${data.processed} رسالة (الإجمالي: ${totalProcessed}) [${elapsed}s]`, 'ok');
                } else {
                    log(`🔄 لا توجد رسائل جديدة [${elapsed}s]`, 'info');
                }
            } else {
                errorCount++;
                log(`❌ ${data.message || 'خطأ غير معروف'}`, 'err');
            }
            updateStats();
        })
        .catch(err => {
            errorCount++;
            log(`❌ ${err.message}`, 'err');
            updateStats();
        })
        .finally(() => {
            if (running) {
                // Long-polling: نبدأ الدورة التالية فوراً بعد انتهاء الحالية
                timer = setTimeout(runOnce, 500);
            }
        });
}

function startRunner() {
    if (!document.querySelector('.alert-warning')) {
        if (running) return;
        running = true;
        cycleCount = 0;
        errorCount = 0;
        updateStats();
        setStatus(true, 'البوت يعمل...');
        document.getElementById('startBtn').disabled = true;
        document.getElementById('stopBtn').disabled = false;
        log('▶ بدء تشغيل البوت (long-polling — استجابة فورية)', 'ok');
        runOnce();
    }
}

setInterval(updateClock, 1000);
updateClock();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
