<?php
/**
 * pages/dashboard/dashboard.php
 * لوحة تحكم شاملة وموجهة بالأدوار — كل ويدجة تظهر للمستخدم المصرح له بها فقط.
 */
require_once '../../config/config.php';
require_once '../../includes/dashboard_widgets.php';

checkPermission('dashboard', 'allow_view');

$pdo = $pdo;
$user_id = (int)($_SESSION['user_id'] ?? 0);
$ctx = dashboard_context();
$pageTitle = 'لوحة التحكم';

$kpis = dash_kpis($pdo, $ctx);
$appointments = dash_appointments_today($pdo, $ctx);
$visits = dash_visits_to_complete($pdo, $ctx);
$waiting = dash_waiting_list($pdo, $ctx);
$waitingCount = dash_waiting_count($pdo, $ctx);
$visitCounts = dash_visits_daily_counts($pdo, $ctx);
$finance = dash_financial_summary($pdo, $ctx);
$trendCommission = dash_commission_trend($pdo, $ctx, 30);
$trendPatients = dash_patients_trend($pdo, $ctx, 30);
$trendSales = dash_sales_trend($pdo, $ctx, 30);
$inventory = dash_inventory_alerts($pdo, $ctx);
$doctorStats = dash_doctor_stats($pdo, $ctx);
$recent = dash_recent_activity($pdo, $ctx);
$telegram = dash_telegram_status($pdo);

// Data for charts
$chartLabels = [];
$chartRevenue = [];
$chartPatients = [];
$chartSales = [];

// All three trends use same date range, so we can build labels from any non-empty trend
$allKeys = array_unique(array_merge(
    array_keys($trendCommission ?? []),
    array_keys($trendPatients ?? []),
    array_keys($trendSales ?? [])
));
sort($allKeys);

$chartLabels = $allKeys;
foreach ($allKeys as $dateKey) {
    $chartRevenue[] = (float)($trendCommission[$dateKey] ?? 0);
    $chartPatients[] = (int)($trendPatients[$dateKey] ?? 0);
    $chartSales[] = (int)($trendSales[$dateKey] ?? 0);
}

$chartLabelsJson = json_encode($chartLabels, JSON_UNESCAPED_UNICODE);
$chartSalesJson = json_encode($chartSales);
$chartPatientsJson = json_encode($chartPatients);
$chartRevenueJson = json_encode($chartRevenue);

include '../../includes/header.php';
?>
<script>
const DASH_PRIMARY = (getComputedStyle(document.documentElement).getPropertyValue('--primary') || '#6E4B2A').trim();
const DASH_PRIMARY_LIGHT = (getComputedStyle(document.documentElement).getPropertyValue('--primary-light') || '#F2E4CE').trim();
const DASH_CHART_COLOR = (getComputedStyle(document.documentElement).getPropertyValue('--chart-color') || DASH_PRIMARY).trim();
const DASH_CHART_FILL = (getComputedStyle(document.documentElement).getPropertyValue('--chart-fill') || DASH_PRIMARY_LIGHT).trim();
const DASH_CHART_TEXT = (getComputedStyle(document.documentElement).getPropertyValue('--chart-text') || DASH_PRIMARY).trim();
</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<style>
:root{
  --db-primary:var(--primary,#6E4B2A); --db-primary-dark:var(--primary-dark,#4A331C);
  --db-success:var(--success,#6E4B2A); --db-info:var(--info,#B8864B);
  --db-warning:var(--warning,#B8864B); --db-danger:var(--danger,#6E4B2A);
  --db-secondary:var(--secondary,#D4AF37);
  --db-card:var(--primary-light,#F2E4CE); --db-border:var(--border-color,rgba(110,75,42,0.14));
  --db-shadow:0 1px 2px rgba(0,0,0,.06);
  --db-font:var(--font-family-primary,'Tajawal','Segoe UI',sans-serif);
}
.db-wrap{max-width:calc(75vw + 350px);margin:0 auto;padding:20px 16px;font-family:var(--db-font)}
.db-header{background:linear-gradient(135deg,var(--db-primary),var(--db-primary-dark));color:#fff;border-radius:.6rem;padding:20px 24px;margin-bottom:20px;box-shadow:0 4px 16px rgba(0,0,0,.15);display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;font-family:var(--db-font)}
.db-header .db-badges{display:flex;align-items:center;gap:.75rem;flex-wrap:wrap}
.db-header h2{margin:0;font-size:1.35rem}
.db-header .role-badge{background:rgba(255,255,255,.15);padding:4px 12px;border-radius:20px;font-size:.78rem}
.db-header .date-badge{background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.25);padding:6px 16px;border-radius:30px;font-size:.8rem;direction:rtl}

.db-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:20px}
.kpi-card{background:var(--db-card);border-radius:.6rem;box-shadow:var(--db-shadow);border:1px solid var(--db-border);overflow:hidden;transition:.2s}
.kpi-card:hover{box-shadow:0 6px 18px rgba(0,0,0,.1);transform:translateY(-2px);animation:delay-.05s}
.kpi-icon{width:42px;height:42px;border-radius:12px;display:inline-flex;align-items:center;justify-content:center;font-size:1.4rem}
.kpi-label{color:#6c757d;font-size:.76rem}
.kpi-value{color:#000;font-size:1.1rem}

.db-grid{display:grid;grid-template-columns:1fr 330px;gap:16px;align-items:start}
@media(max-width:991px){.db-grid{grid-template-columns:1fr}}

.db-panel{background:var(--db-card);border-radius:.6rem;box-shadow:var(--db-shadow);border:1px solid var(--db-border);overflow:hidden}
.db-panel .db-panel-header{background:var(--primary-light, #f8f9fa);border-bottom:1px solid var(--db-border);padding:12px 16px}
.db-panel .db-panel-header h5{margin:0;font-size:.9rem;font-weight:700}
.db-panel .db-panel-header .link-all{font-size:.72rem}
.db-panel .db-panel-body{padding:12px}
.db-panel table{table-layout:fixed}
.db-list-group .db-list-item,.db-list-item{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 4px;border-bottom:1px solid var(--db-border)}
.db-list-group .db-list-item:last-child,.db-list-item:last-child{border-bottom:none}

/* صفوف اللوحة الموحدة (مواعيد/زيارات/انتظار/أنشطة) */
.dash-row{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:.55rem;border-bottom:1px solid var(--db-border);transition:background .15s}
.dash-row:last-child{border-bottom:none}
.dash-row:hover{background:var(--primary-light, #f6f9ff)}
.dash-time-chip{flex:0 0 auto;min-width:64px;text-align:center;background:var(--primary-light, #eef4ff);color:var(--primary-dark,var(--primary,#0b57d0));font-weight:700;font-size:.78rem;line-height:1.2;padding:5px 8px;border-radius:8px;direction:ltr;font-variant-numeric:tabular-nums}
.dash-time-chip.t-green{background:var(--primary-light,#F2E4CE);color:var(--primary-dark,var(--primary,#6E4B2A))}
.dash-row-body{flex:1 1 auto;min-width:0}
.dash-name{font-weight:600;font-size:.87rem;color:#212529;line-height:1.35;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.dash-sub{color:#6c757d;font-size:.74rem;display:flex;align-items:center;gap:5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.dash-sub .fa-solid,.dash-sub i{flex-shrink:0}
.dash-badge-zone{flex:0 0 auto;display:flex;align-items:center;gap:6px}
.dash-badge-zone .badge{font-size:.68rem;padding:.38em .7em;border-radius:20px}
@media(max-width:575.98px){
  .dash-row{padding:9px 6px;gap:8px}
  .dash-time-chip{min-width:56px;font-size:.72rem;padding:4px 6px}
  .dash-name{white-space:normal;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}
  .dash-badge-zone .badge{padding:.32em .55em}
  .dash-badge-zone .btn{padding:.18rem .45rem;font-size:.72rem}
}
.db-apex .bar{height:12px;border-radius:3px;background:var(--db-primary)}
.empty{color:#9aa5b1;text-align:center;padding:16px;font-style:italic}
@keyframes kpiIn{from{opacity:0;transform:translateY(8px)}to{opacity:1;transform:none}}
.kpi-card{animation:kpiIn .35s ease both}

/* Be identity overrides: remove non-identity colors */
.btn-success, .btn-primary { background-color: var(--primary,#6E4B2A) !important; border-color: var(--primary,#6E4B2A) !important; color: #fff !important; }
.btn-outline-primary { background-color: transparent !important; border-color: var(--primary,#6E4B2A) !important; color: var(--primary,#6E4B2A) !important; }
.btn-outline-primary:hover { background-color: var(--primary,#6E4B2A) !important; color: #fff !important; }
.text-success, .text-info, .text-primary { color: var(--primary,#6E4B2A) !important; }
.text-warning { color: var(--secondary,#B8864B) !important; }
.bg-success-subtle, .bg-info-subtle, .bg-primary-subtle { background-color: var(--primary-light,#F2E4CE) !important; }
.badge.bg-success, .badge.bg-info, .badge.bg-primary { background-color: var(--primary,#6E4B2A) !important; color:#fff !important; }
/* Icons: theme icon color */
i, .fas, .far, .fab, .fa, svg { color: var(--icon-color, var(--secondary, #D4AF37)) !important; }
</style>

<div class="db-wrap">
  <div class="db-header mb-4">
    <h2 class="mb-0">لوحة التحكم</h2>
    <div class="db-badges">
      <span class="role-badge">
        <?php
        $roleLabels = [
          'super_admin'=>'مدير النظام','admin'=>'مدير','doctor'=>'طبيب','nurse'=>'ممرض',
          'receptionist'=>'موظف استقبال','accountant'=>'محاسب','lab_manager'=>'مدير مخبر',
          'lab_tech'=>'فني مخبر','inventory_manager'=>'مدير مخزون','patient_coordinator'=>'منسق مرضى',
          'helper'=>'مساعد طبيب','technician'=>'تقني',''
        ];
        echo $roleLabels[$ctx['role_key']] ?? ($ctx['role_key'] ?: 'مُستخدم');
        ?>
      </span>
      <span class="date-badge">
        <?php
        $dashArDays = ['Sunday'=>'الأحد','Monday'=>'الاثنين','Tuesday'=>'الثلاثاء','Wednesday'=>'الأربعاء','Thursday'=>'الخميس','Friday'=>'الجمعة','Saturday'=>'السبت'];
        echo ($dashArDays[date('l')] ?? date('l')) . ' ' . date('Y-m-d');
        ?>
      </span>
    </div>
  </div>

  <!-- KPIs -->
  <div class="db-kpis">
    <?php foreach ($kpis as $card): ?>
      <?php echo dash_kpi_card($card); ?>
    <?php endforeach; ?>
  </div>

  <!-- Charts Section -->
  <?php if (canView('financial') || canView('invoices') || $ctx['is_super_admin']): ?>
  <div class="row g-3 mb-4">
    <div class="col-xl-4 col-lg-6 col-md-12">
      <div class="db-panel h-100">
        <div class="db-panel-header"><h5><i class="fas fa-chart-line me-2"></i>مبيعات 30 يوم</h5></div>
        <div class="db-panel-body"><canvas id="salesChart" height="120"></canvas></div>
      </div>
    </div>
    <div class="col-xl-4 col-lg-6 col-md-12">
      <div class="db-panel h-100">
        <div class="db-panel-header"><h5><i class="fas fa-users me-2"></i>مرضى جدد 30 يوم</h5></div>
        <div class="db-panel-body"><canvas id="patientsChart" height="120"></canvas></div>
      </div>
    </div>
    <div class="col-xl-4 col-lg-6 col-md-12">
      <div class="db-panel h-100">
        <div class="db-panel-header"><h5><i class="fas fa-money-bill-wave me-2"></i>إيرادات 30 يوم</h5></div>
        <div class="db-panel-body"><canvas id="revenueChart" height="120"></canvas></div>
      </div>
    </div>
  </div>
  <?php endif; ?>

  <div class="db-grid">
    <!-- العمود الرئيسي -->
    <div class="db-main">

      <?php if (canView('appointments') && !empty($appointments) && dash_panel_open('مواعيد اليوم','📅','','../appointments/appointments.php')): ?>
        <ul class="list-unstyled mb-0">
          <?php foreach ($appointments as $a): ?>
            <li class="dash-row">
              <span class="dash-time-chip"><?php echo dash_e2(dash_time12($a['appointment_time'])); ?></span>
              <div class="dash-row-body">
                <div class="dash-name"><?php echo dash_e2(trim($a['first_name'].' '.$a['father_name'].' '.$a['last_name'])); ?></div>
                <?php if (!empty($a['dname'])): ?>
                  <div class="dash-sub"><i class="fas fa-user-doctor"></i><span>الطبيب: <?php echo dash_e2($a['dname']); ?></span></div>
                <?php endif; ?>
                <div class="dash-sub"><i class="fas fa-calendar-check"></i><span>نوع الموعد: <?php echo dash_e2(dash_translate_appointment_type($a['appointment_type'] ?? '')); ?></span></div>
              </div>
              <div class="dash-badge-zone">
                <span class="badge bg-<?php echo dash_status_badge_class($a['status']); ?> text-dark"><?php echo dash_e2(dash_translate_status($a['status'])); ?></span>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php if (canView('visits') && !empty($visits) && dash_panel_open('زيارات بانتظار الإكمال','🏥','','../visits/visits.php')): ?>
        <ul class="list-unstyled mb-0">
          <?php foreach ($visits as $v): ?>
            <li class="dash-row">
              <span class="dash-time-chip t-green"><?php echo dash_e2(dash_time12($v['checkin_time'])); ?></span>
              <div class="dash-row-body">
                <div class="dash-name"><?php echo dash_e2($v['first_name'].' '.$v['last_name']); ?></div>
                <div class="dash-sub">
                  <i class="fas fa-tag"></i><span><?php echo dash_e2(dash_translate_visit_type($v['visit_type'])); ?></span>
                  <?php if (!empty($v['dname'])): ?><span>·</span><i class="fas fa-user-doctor"></i><span><?php echo dash_e2($v['dname']); ?></span><?php endif; ?>
                </div>
              </div>
              <div class="dash-badge-zone">
                <a href="../visits/visits.php?action=complete&id=<?php echo (int)$v['id']; ?>" class="btn btn-sm btn-success">إكمال</a>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php if (canView('appointments') && !empty($waiting) && dash_panel_open('قائمة انتظار المواعيد','⏳','','../appointments/appointments.php?tab=waiting')): ?>
        <ul class="list-unstyled mb-0">
          <?php foreach ($waiting as $w): ?>
            <li class="dash-row">
              <div class="dash-row-body">
                <div class="dash-name"><?php echo dash_e2($w['first_name'].' '.$w['last_name']); ?></div>
                <div class="dash-sub">
                  <?php if (!empty($w['mobile'])): ?><i class="fas fa-phone"></i><span dir="ltr"><?php echo dash_e2($w['mobile']); ?></span><?php endif; ?>
                  <?php if (!empty($w['dname'])): ?><span>·</span><i class="fas fa-user-doctor"></i><span><?php echo dash_e2($w['dname']); ?></span><?php endif; ?>
                </div>
              </div>
              <div class="dash-badge-zone">
                <a href="../appointments/appointments.php?book_waiting=<?php echo (int)$w['id']; ?>" class="btn btn-sm btn-outline-primary">حجز</a>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php if ((canView('audit_log') || $ctx['is_super_admin']) && !empty($recent) && dash_panel_open('أحدث الأنشطة','📜','','')): ?>
        <ul class="list-unstyled mb-0">
          <?php foreach ($recent as $a): ?>
            <li class="dash-row">
              <div class="dash-row-body">
                <div class="dash-name"><span class="badge bg-dark bg-opacity-10"><?php echo dash_e2($a['action']); ?></span> <?php echo dash_e2($a['table_name'] ?? ''); ?></div>
                <div class="dash-sub"><i class="far fa-clock"></i><span dir="ltr"><?php echo dash_e2($a['created_at']); ?></span></div>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php
      $mainEmpty = empty($appointments) && empty($visits) && empty($waiting) && empty($recent);
      if ($mainEmpty): ?>
        <p class="empty">لا توجد بيانات مخصصة لدورك في الوقت الحالي.</p>
      <?php endif; ?>

    </div>

    <!-- العمود الجانبي -->
    <div class="db-sidebar">

      <?php if (($ctx['is_super_admin'] || in_array($ctx['role_key'] ?? '', ['admin','accountant'])) && dash_panel_open('الملخص المالي','💰','','../financial/financial.php')): ?>
        <div class="row g-2 text-center">
          <div class="col-6"><div class="fs-5 fw-bold"><?php echo dash_money($finance['today_sales']); ?></div><div class="text-muted small">مبيعات اليوم</div></div>
          <div class="col-6"><div class="fs-5 fw-bold"><?php echo dash_money($finance['today_collected']); ?></div><div class="text-muted small">محصل اليوم</div></div>
          <div class="col-12 mt-2 pt-2" style="border-top:1px dashed var(--db-border)">
            <div class="fw-bold"><?php echo dash_money($finance['month_sales']); ?></div>
            <small class="text-muted">مبيعات الشهر</small>
            <div class="fw-bold"><?php echo dash_money($finance['outstanding']); ?></div>
            <small class="text-muted">متبقي غير مدفوع</small>
          </div>
        </div>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php if ($ctx['employee_id']): ?>
        <?php if (dash_panel_open('عمولتي','🤝','','')): ?>
          <div class="text-center">
            <div class="fs-4 fw-bold"><?php echo dash_money($doctorStats['commission']); ?></div>
            <small class="text-muted">عمولة هذا الشهر</small>
            <div class="mt-2"><span class="badge bg-primary bg-opacity-10"><?php echo dash_money($doctorStats['commission_week']); ?></span> <small class="text-muted">هذا الأسبوع</small></div>
          </div>
          <?php dash_panel_close(); ?>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($ctx['employee_id'] && canView('appointments') && dash_panel_open('قائمة الانتظار','⏳','')): ?>
        <div class="text-center">
          <div class="fs-4 fw-bold text-info"><?php echo dash_format_num($waitingCount); ?></div>
          <small class="text-muted">مريض في قائمة الانتظار</small>
          <?php if (!empty($waiting)): ?>
            <div class="mt-2">
              <a href="../appointments/appointments.php?action=waiting" class="btn btn-sm btn-outline-info">عرض القائمة</a>
            </div>
          <?php endif; ?>
        </div>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php if ($ctx['employee_id'] && canView('visits') && dash_panel_open('زيارات اليوم','📅','')): ?>
        <div class="row g-2 text-center">
          <div class="col-6">
            <div class="fs-5 fw-bold text-success"><?php echo dash_format_num($visitCounts['completed']); ?></div>
            <small class="text-muted">مكتملة</small>
          </div>
          <div class="col-6">
            <div class="fs-5 fw-bold text-warning"><?php echo dash_format_num($visitCounts['incomplete']); ?></div>
            <small class="text-muted">غير مكتملة</small>
          </div>
        </div>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php if (canView('inventory') && dash_panel_open('تنبيهات المخزون','⚠️','inventory','../inventory/inventory.php?filter=low_stock')): ?>
        <?php if (!empty($inventory)): ?>
          <ul class="list-unstyled mb-0">
            <?php foreach (array_slice($inventory,0,6) as $it): ?>
              <li class="dash-row">
                <div class="dash-row-body">
                  <div class="dash-name"><?php echo dash_e2(($it['item_name_ar'] ?: $it['item_name'])); ?></div>
                  <div class="dash-sub"><i class="fas fa-layer-group"></i><span>المخزون / إعادة الطلب</span></div>
                </div>
                <div class="dash-badge-zone">
                  <span class="badge bg-<?php echo (($it['current_stock']<=0)?'danger':($it['current_stock']<=$it['reorder_level']?'warning':'success')); ?>-subtle text-dark"><?php echo (int)$it['current_stock']; ?>/<?php echo (int)$it['reorder_level']; ?></span>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p class="empty">مخزونك في حدوده.</p>
        <?php endif; ?>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php if ((canView('financial') || canView('invoices')) && !empty($trendRevenue) && dash_panel_open('مبيعات 30 يوم','📈','','')): ?>
        <div class="db-apex"><?php dash_bar_chart($trendRevenue, 100); ?></div>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php if ((canView('prosthetics') || canView('lab')) && !empty($kpis['active_prosthetics']['value']) && dash_panel_open('طلبات تعويضات نشطة','🦷','','../prosthetics/prosthetics.php')): ?>
        <div class="text-center">
          <div class="fs-4 fw-bold text-info"><?php echo (int)$kpis['active_prosthetics']['value']; ?></div>
          <small class="text-muted">طلب نشط</small>
        </div>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

      <?php if ((canView('Telegrams') || canView('ai_reminder') || canView('bot_status') || $ctx['is_super_admin']) && dash_panel_open('بوت التيليجرام','🤖','bot_status','')): ?>
        <div class="d-flex justify-content-between"><span>الحالة:</span><span class="badge bg-<?php echo $telegram['enabled']?'success':'danger'; ?>-subtle text-dark"><?php echo $telegram['enabled']?'مفعّل':'موقوف'; ?></span></div>
        <div class="d-flex justify-content-between mt-1"><span>مهيأ؟:</span><span class="badge bg-<?php echo $telegram['configured']?'success':'secondary'; ?>-subtle text-dark"><?php echo $telegram['configured']?'نعم':'لا'; ?></span></div>
        <a href="../settings/settings.php" class="btn btn-sm btn-outline-primary mt-2 w-100">إعدادات البوت</a>
        <?php dash_panel_close(); ?>
      <?php endif; ?>

    </div>
  </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function(){
  document.querySelectorAll('.kpi-card').forEach(function(c,i){ c.style.animationDelay=(i*60)+'ms'; });

  // Chart data from PHP
  const labels = <?php echo $chartLabelsJson; ?>;
  const salesData = <?php echo $chartSalesJson; ?>;
  const patientsData = <?php echo $chartPatientsJson; ?>;
  const revenueData = <?php echo $chartRevenueJson; ?>;

  const commonOptions = {
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
      legend: { display: false },
      tooltip: {
        backgroundColor: 'rgba(0,0,0,0.8)',
        padding: 10,
        titleFont: { size: 12 },
        bodyFont: { size: 11 },
        titleColor: DASH_CHART_TEXT,
        bodyColor: DASH_CHART_TEXT
      }
    },
    scales: {
      x: { grid: { display: false }, ticks: { maxTicksLimit: 10, font: { size: 10 }, color: DASH_CHART_TEXT } },
      y: { beginAtZero: true, grid: { color: 'rgba(0,0,0,0.05)' }, ticks: { font: { size: 10 }, color: DASH_CHART_TEXT } }
    }
  };

  // Sales Chart (Line)
  if (document.getElementById('salesChart')) {
    new Chart(document.getElementById('salesChart'), {
      type: 'line',
      data: {
        labels: labels,
        datasets: [{
          label: 'مبيعات',
          data: salesData,
          borderColor: DASH_CHART_COLOR,
          backgroundColor: DASH_CHART_FILL,
          fill: true,
          tension: 0.3,
          pointRadius: 3,
          pointHoverRadius: 5
        }]
      },
      options: commonOptions
    });
  }

  // Patients Chart (Line)
  if (document.getElementById('patientsChart')) {
    new Chart(document.getElementById('patientsChart'), {
      type: 'line',
      data: {
        labels: labels,
        datasets: [{
          label: 'مرضى جدد',
          data: patientsData,
          borderColor: DASH_CHART_COLOR,
          backgroundColor: DASH_CHART_FILL,
          fill: true,
          tension: 0.3,
          pointRadius: 3,
          pointHoverRadius: 5
        }]
      },
      options: commonOptions
    });
  }

  // Revenue Chart (Bar)
  if (document.getElementById('revenueChart')) {
    new Chart(document.getElementById('revenueChart'), {
      type: 'bar',
      data: {
        labels: labels,
        datasets: [{
          label: 'إيرادات',
          data: revenueData,
          backgroundColor: DASH_CHART_COLOR + 'cc',
          borderColor: DASH_CHART_COLOR,
          borderWidth: 1,
          borderRadius: 4
        }]
      },
      options: commonOptions
    });
  }
});
</script>
<?php include '../../includes/footer.php'; ?>
