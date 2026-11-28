<?php
// help.php — دليل سير العمل (عام، لا يتطلب تسجيل دخول)
define('PUBLIC_LANDING_PAGE', true);
require_once __DIR__ . '/includes/seo.php';

$seo = seo_page_meta();
$page_title = $seo['title'] ?: 'دليل استخدام النظام';
$page_description = $seo['desc'] ?: 'دليل سير العمل الكامل لنظام إدارة العيادات وتطبيقاته خطوة بخطوة.';
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="description" content="<?php echo htmlspecialchars($page_description); ?>">
<meta name="robots" content="index, follow">
<title><?php echo htmlspecialchars($page_title); ?></title>
<link rel="stylesheet" href="assets/css/bootstrap.rtl.min.css">
<link rel="stylesheet" href="assets/css/all.min.css">
<style>
:root {
  --primary: #1a3a6b;
  --primary-light: #2a5298;
  --primary-lighter: #e8edf5;
  --accent: #1e7e34;
  --accent-light: #e8f5ec;
  --gray-bg: #f8f9fb;
  --sidebar-w: 280px;
  --header-h: 0px;
}
* { box-sizing: border-box; }
html { scroll-behavior: smooth; }
body {
  font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
  background: var(--gray-bg);
  color: #2d3436;
  line-height: 1.8;
  overflow-x: hidden;
}

/* ===== SIDEBAR ===== */
.sidebar {
  position: fixed;
  top: 0; right: 0; bottom: 0;
  width: var(--sidebar-w);
  background: linear-gradient(180deg, #0d2137 0%, #1a3a6b 50%, #0d2137 100%);
  color: #fff;
  z-index: 1040;
  overflow-y: auto;
  padding: 0;
  box-shadow: 2px 0 20px rgba(0,0,0,.15);
}
.sidebar::-webkit-scrollbar { width: 5px; }
.sidebar::-webkit-scrollbar-track { background: rgba(255,255,255,.05); }
.sidebar::-webkit-scrollbar-thumb { background: rgba(255,255,255,.2); border-radius: 10px; }

.sidebar-brand {
  padding: 25px 20px 20px;
  text-align: center;
  border-bottom: 1px solid rgba(255,255,255,.08);
}
.sidebar-brand h2 { font-size: 22px; margin: 0; font-weight: 800; letter-spacing: 1px; }
.sidebar-brand .sub { font-size: 11px; opacity: .65; margin: 2px 0 0; letter-spacing: .5px; }
.sidebar-brand .ar-sub { font-size: 12px; opacity: .7; margin: 4px 0 0; }

.sidebar-toc { padding: 10px 0 30px; }
.sidebar-toc a {
  display: flex;
  align-items: center;
  padding: 8px 20px 8px 18px;
  color: rgba(255,255,255,.6);
  text-decoration: none;
  font-size: 13px;
  transition: all .25s;
  border-right: 3px solid transparent;
  gap: 10px;
}
.sidebar-toc a i { width: 16px; font-size: 12px; opacity: .5; }
.sidebar-toc a .num {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 22px; height: 22px;
  border-radius: 6px;
  background: rgba(255,255,255,.08);
  font-size: 10px; font-weight: 700;
  flex-shrink: 0;
}
.sidebar-toc a:hover {
  color: #fff;
  background: rgba(255,255,255,.06);
  border-right-color: rgba(255,255,255,.3);
}
.sidebar-toc a.active {
  color: #fff;
  background: rgba(255,255,255,.1);
  border-right-color: #ffc107;
}
.sidebar-toc a.active .num { background: #ffc107; color: #1a3a6b; }
.sidebar-toc a.active i { opacity: 1; }
.sidebar-toc .divider {
  height: 1px;
  background: rgba(255,255,255,.06);
  margin: 6px 20px;
}

/* ===== MAIN CONTENT ===== */
.main {
  margin-right: var(--sidebar-w);
  padding: 0;
  min-height: 100vh;
}

/* Hero */
.hero {
  background: linear-gradient(135deg, #0d2137 0%, #1a3a6b 40%, #2a5298 100%);
  color: #fff;
  padding: 80px 50px 70px;
  text-align: center;
  position: relative;
  overflow: hidden;
}
.hero::before {
  content: '';
  position: absolute;
  top: -50%; left: -50%;
  width: 200%; height: 200%;
  background: radial-gradient(circle at 30% 50%, rgba(255,255,255,.03) 0%, transparent 60%);
  pointer-events: none;
}
.hero h1 {
  font-size: 42px; font-weight: 900;
  letter-spacing: 2px; margin: 0;
}
.hero .subtitle {
  font-size: 18px; opacity: .85;
  margin: 8px 0 0;
}
.hero .ar-title {
  font-size: 22px; font-weight: 700;
  margin: 15px 0 5px;
  opacity: .92;
}
.hero .ar-desc {
  font-size: 15px;
  opacity: .65;
  max-width: 550px;
  margin: 8px auto 0;
  line-height: 1.7;
}
.hero .meta {
  margin-top: 25px;
  font-size: 12px; opacity: .4;
}

/* Section */
.section {
  padding: 50px 50px 30px;
  max-width: 900px;
}
.section-header {
  display: flex;
  align-items: center;
  gap: 14px;
  margin-bottom: 20px;
  padding-bottom: 12px;
  border-bottom: 2px solid var(--primary-lighter);
}
.section-header .num-circle {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 38px; height: 38px;
  border-radius: 50%;
  background: var(--primary);
  color: #fff;
  font-weight: 800;
  font-size: 15px;
  flex-shrink: 0;
}
.section-header h2 {
  margin: 0;
  font-size: 22px;
  font-weight: 700;
  color: var(--primary);
}

.section-body p {
  font-size: 14.5px;
  color: #444;
  margin: 0 0 14px;
  line-height: 1.9;
}

/* Subtitle */
.sub-title {
  font-size: 16px;
  font-weight: 700;
  color: #2d3436;
  margin: 22px 0 12px;
  padding-right: 12px;
  border-right: 3px solid var(--primary-light);
}

/* List */
.work-list { list-style: none; padding: 0; margin: 0 0 16px; }
.work-list li {
  position: relative;
  padding: 5px 28px 5px 0;
  font-size: 14px;
  color: #444;
  line-height: 1.7;
}
.work-list li::before {
  content: '\f0a4';
  font-family: 'Font Awesome 6 Free';
  font-weight: 900;
  position: absolute;
  right: 0; top: 6px;
  font-size: 11px;
  color: var(--primary-light);
  opacity: .6;
}

/* Status badges */
.badge-status {
  display: inline-block;
  padding: 2px 10px;
  border-radius: 20px;
  font-size: 11px;
  font-weight: 600;
  background: var(--primary-lighter);
  color: var(--primary);
  margin: 1px 2px;
}
.badge-green { background: var(--accent-light); color: var(--accent); }
.badge-amber { background: #fff3cd; color: #856404; }
.badge-red { background: #f8d7da; color: #721c24; }

/* Arrow divider */
.arrow-divider {
  text-align: center;
  padding: 20px 0;
  color: var(--primary-light);
  font-size: 22px;
  opacity: .35;
  letter-spacing: 8px;
}

/* Workflow table */
.workflow-table { margin: 20px 0; }
.wf-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 16px;
  border-radius: 10px;
  margin-bottom: 4px;
  transition: background .2s;
}
.wf-row:hover { background: var(--primary-lighter); }
.wf-row .wf-num {
  width: 32px; height: 32px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-weight: 800;
  font-size: 13px;
  color: #fff;
  flex-shrink: 0;
}
.wf-row .wf-name { flex: 0 0 140px; font-weight: 600; font-size: 14px; color: #2d3436; }
.wf-row .wf-desc { font-size: 13px; color: #666; }
.wf-arrow-down {
  text-align: center;
  font-size: 13px;
  color: var(--primary-light);
  opacity: .35;
  padding: 1px 0;
}

/* Relationship cards */
.rel-grid { display: flex; flex-direction: column; gap: 5px; margin: 16px 0; }
.rel-item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 14px;
  border-radius: 8px;
  background: #fff;
  border: 1px solid #eef1f5;
  font-size: 13.5px;
  color: #444;
  transition: all .2s;
}
.rel-item:hover { background: var(--primary-lighter); border-color: #c5d5e8; }
.rel-item i { color: var(--primary-light); font-size: 12px; opacity: .5; width: 16px; text-align: center; }

/* Conclusion */
.conclusion-box {
  background: linear-gradient(135deg, #e8edf5, #f0f4fa);
  border-radius: 14px;
  padding: 30px 35px;
  margin: 20px 0;
  border: 1px solid #d5e0ee;
}

/* Back to top */
.back-top {
  position: fixed;
  bottom: 30px; left: 30px;
  width: 44px; height: 44px;
  border-radius: 50%;
  background: var(--primary);
  color: #fff;
  border: none;
  font-size: 18px;
  cursor: pointer;
  box-shadow: 0 4px 15px rgba(26,58,107,.3);
  opacity: 0;
  visibility: hidden;
  transition: all .3s;
  z-index: 1050;
  display: flex;
  align-items: center;
  justify-content: center;
}
.back-top.show { opacity: 1; visibility: visible; }
.back-top:hover { transform: translateY(-3px); box-shadow: 0 6px 20px rgba(26,58,107,.4); }

/* Mobile toggle */
.sidebar-toggle {
  display: none;
  position: fixed;
  top: 15px; right: 15px;
  z-index: 1050;
  width: 42px; height: 42px;
  border-radius: 10px;
  background: var(--primary);
  color: #fff;
  border: none;
  font-size: 18px;
  cursor: pointer;
  box-shadow: 0 3px 12px rgba(0,0,0,.2);
  align-items: center;
  justify-content: center;
}

@media (max-width: 820px) {
  .sidebar {
    right: -300px;
    transition: right .35s ease;
    box-shadow: none;
  }
  .sidebar.open { right: 0; box-shadow: 0 0 40px rgba(0,0,0,.3); }
  .sidebar-toggle { display: flex; }
  .main { margin-right: 0; }
  .hero { padding: 70px 25px 50px; }
  .hero h1 { font-size: 28px; }
  .hero .ar-title { font-size: 17px; }
  .section { padding: 30px 20px; }
  .wf-row .wf-name { flex: 0 0 100px; }
  .sidebar-overlay {
    display: none;
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,.4);
    z-index: 1035;
  }
  .sidebar-overlay.show { display: block; }
}
</style>
</head>
<body>

<!-- Sidebar Overlay (mobile) -->
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- Mobile Toggle -->
<button class="sidebar-toggle" id="sidebarToggle" onclick="toggleSidebar()">
  <i class="fas fa-bars"></i>
</button>

<!-- ===== SIDEBAR ===== -->
<aside class="sidebar" id="sidebar">
  <div class="sidebar-brand">
    <h2>Structure</h2>
    <p class="sub">Medical Management Center</p>
    <p class="ar-sub">نظام إدارة المراكز الطبية والعيادات</p>
  </div>
  <nav class="sidebar-toc" id="toc"></nav>
</aside>

<!-- ===== MAIN ===== -->
<div class="main">

  <!-- Hero -->
  <header class="hero">
    <h1>Structure</h1>
    <p class="subtitle">Medical Management Center</p>
    <div class="ar-title">نظام إدارة المراكز الطبية والعيادات</div>
    <div class="ar-desc">دليل سير العمل &mdash; شرح خطوات العمل على البرنامج<br>مع ترتيب الوحدات حسب آلية العمل</div>
    <div class="meta">تاريخ الإصدار: 2026-05-31</div>
  </header>

  <!-- ===== CONTENT ===== -->
  <div class="section" id="section-0">
    <div class="section-header">
      <span class="num-circle">م</span>
      <h2>مقدمة عن النظام</h2>
    </div>
    <div class="section-body">
      <p>نظام <strong>Structure (Medical Management Center)</strong> هو نظام متكامل لإدارة المراكز الطبية والعيادات، تم تطويره لتوفير حل شامل يغطي جميع جوانب إدارة المنشآت الطبية. النظام يدعم اللغة العربية بشكل كامل ويتميز بواجهة مستخدم سهلة الاستخدام.</p>
      <p>يهدف هذا الدليل إلى شرح آلية العمل على البرنامج خطوة بخطوة، مع ترتيب الوحدات حسب سير العمل الطبيعي في أي منشأة طبية، بدءاً من تسجيل الدخول وصولاً إلى إعدادات النظام.</p>

      <div class="sub-title">المكونات الرئيسية للنظام:</div>
      <ul class="work-list">
        <li>لوحة تحكم رئيسية تعرض مؤشرات الأداء والإحصائيات</li>
        <li>إدارة المرضى (سجل شامل لكل مريض)</li>
        <li>نظام المواعيد والزيارات</li>
        <li>نظام مالي متكامل (فواتير، مدفوعات، مقبوضات)</li>
        <li>إدارة المخزون والمستلزمات الطبية</li>
        <li>إدارة الموظفين والحضور والرواتب</li>
        <li>نظام مختبر الأسنان والتعويضات</li>
        <li>بوابة المريض الإلكترونية والحجز عبر الإنترنت</li>
        <li>مساعد ذكي يعمل بالذكاء الاصطناعي</li>
        <li>نظام إشعارات وتنبيهات متكامل</li>
      </ul>

      <div class="sub-title">ملاحظة هامة:</div>
      <p>يمكن عرض الوحدات التي تظهر في القائمة الجانبية وتعديل صلاحياتها من خلال صلاحيات المستخدمين والوحدات في النظام.</p>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 1 ===== -->
  <div class="section" id="section-1">
    <div class="section-header">
      <span class="num-circle">1</span>
      <h2>وحدة تسجيل الدخول والمصادقة <small style="font-size:13px;opacity:.5;font-weight:400;">(Authentication)</small></h2>
    </div>
    <div class="section-body">
      <p>تبدأ رحلة المستخدم من شاشة تسجيل الدخول، حيث يتم إدخال اسم المستخدم وكلمة المرور. النظام يستخدم نظام مصادقة متطور لحماية البيانات.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>يدخل المستخدم اسم المستخدم وكلمة المرور</li>
        <li>النظام يتحقق من صحة البيانات عبر قاعدة البيانات</li>
        <li>يتم إنشاء جلسة آمنة (Session) مع رمز <span class="badge-status">CSRF</span> للحماية</li>
        <li>بعد 5 محاولات فاشلة، يتم قفل الحساب مؤقتاً</li>
        <li>يتم تجديد الجلسة كل 60 ثانية</li>
        <li>في حالة عدم النشاط لمدة 30 دقيقة، يتم تسجيل الخروج تلقائياً</li>
      </ul>

      <div class="sub-title">المسارات:</div>
      <p style="direction:ltr;text-align:right;font-family:monospace;background:#f0f4fa;padding:8px 14px;border-radius:8px;">auth/login.php → auth/logout.php → auth/change_password.php</p>
      <ul class="work-list">
        <li>تم دمج نظام صلاحيات مرن (<span class="badge-status">RBAC</span>) يتحكم في الوصول لكل وحدة</li>
        <li>المستخدم العادي يرى فقط الوحدات المصرح له بالوصول إليها</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 2 ===== -->
  <div class="section" id="section-2">
    <div class="section-header">
      <span class="num-circle">2</span>
      <h2>لوحة التحكم الرئيسية <small style="font-size:13px;opacity:.5;font-weight:400;">(Dashboard)</small></h2>
    </div>
    <div class="section-body">
      <p>بعد تسجيل الدخول، تظهر لوحة التحكم الرئيسية والتي تعطي نظرة شاملة على أداء المنشأة الطبية من خلال مؤشرات الأداء الرئيسية.</p>

      <div class="sub-title">ما يتم عرضه في لوحة التحكم:</div>
      <ul class="work-list">
        <li>عدد المرضى المسجلين</li>
        <li>إحصائيات المواعيد (اليوم، الأسبوع، الشهر)</li>
        <li>إجمالي الإيرادات والمصروفات</li>
        <li>آخر الزيارات المسجلة</li>
        <li>حالة مختبر الأسنان</li>
        <li>أزرار اختصارية للوصول السريع للوحدات الأساسية</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 3 ===== -->
  <div class="section" id="section-3">
    <div class="section-header">
      <span class="num-circle">3</span>
      <h2>إدارة المرضى <small style="font-size:13px;opacity:.5;font-weight:400;">(Patients)</small></h2>
    </div>
    <div class="section-body">
      <p>قلب النظام &mdash; يتم تسجيل جميع بيانات المرضى هنا. تعتبر هذه الوحدة الأساس الذي ترتبط به جميع الوحدات الأخرى.</p>

      <div class="sub-title">البيانات المسجلة:</div>
      <ul class="work-list">
        <li>الاسم الثلاثي، رقم المريض (تلقائي)، الجنس، تاريخ الميلاد</li>
        <li>رقم الهاتف، البريد الإلكتروني، العنوان</li>
        <li>صور المريض، المستندات الطبية</li>
        <li>تاريخ المرض، التاريخ الطبي، الحساسية</li>
      </ul>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>إضافة مريض جديد → إدخال البيانات الأساسية → حفظ</li>
        <li>البحث عن مريض باستخدام الاسم أو رقم المريض أو الهاتف</li>
        <li>النظام يدعم البحث الغامض <span class="badge-status">Fuzzy Search</span> للأسماء العربية</li>
        <li>عرض سجل المريض الكامل (المواعيد، الزيارات، الفواتير، التقارير)</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 4 ===== -->
  <div class="section" id="section-4">
    <div class="section-header">
      <span class="num-circle">4</span>
      <h2>إدارة الأقسام والخدمات <small style="font-size:13px;opacity:.5;font-weight:400;">(Departments &amp; Services)</small></h2>
    </div>
    <div class="section-body">
      <p>يتم هنا تحديد الأقسام الطبية (مثل: الباطنة، العظام، الأسنان) والخدمات التي تقدمها المنشأة.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>إضافة الأقسام الطبية المختلفة</li>
        <li>تحديد الخدمات التي يقدمها كل قسم مع أسعارها</li>
        <li>ربط الخدمات بالأطباء المختصين</li>
        <li>هذه البيانات تستخدم عند حجز المواعيد وإنشاء الفواتير</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 5 ===== -->
  <div class="section" id="section-5">
    <div class="section-header">
      <span class="num-circle">5</span>
      <h2>إدارة الأطباء <small style="font-size:13px;opacity:.5;font-weight:400;">(Doctors)</small></h2>
    </div>
    <div class="section-body">
      <p>إدارة بيانات الأطباء العاملين في المنشأة، وتحديد أوقات عملهم.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>إضافة طبيب → الاسم، التخصص، القسم، المؤهلات</li>
        <li>تحديد مواعيد عمل الطبيب <span class="badge-status">Doctor Working Hours</span></li>
        <li>ربط الطبيب بالخدمات التي يقدمها</li>
        <li>عرض جدول الطبيب والكشف عن المواعيد المتاحة</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 6 ===== -->
  <div class="section" id="section-6">
    <div class="section-header">
      <span class="num-circle">6</span>
      <h2>إدارة المواعيد <small style="font-size:13px;opacity:.5;font-weight:400;">(Appointments)</small></h2>
    </div>
    <div class="section-body">
      <p>حجز وإدارة المواعيد للمرضى مع الأطباء. هذه الوحدة تربط بين المرضى والأطباء والخدمات.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>اختيار المريض (من قائمة المرضى المسجلين)</li>
        <li>اختيار الطبيب والقسم والخدمة المطلوبة</li>
        <li>تحديد التاريخ والوقت المناسبين</li>
        <li>النظام يتحقق من توفر الطبيب في الوقت المختار</li>
        <li>حفظ الموعد → إرسال إشعار للمريض والطبيب</li>
      </ul>

      <div class="sub-title">حالات الموعد:</div>
      <p>
        <span class="badge-status badge-amber">مجدول (SCHEDULED)</span>
        <span style="color:#aaa;margin:0 4px;">→</span>
        <span class="badge-status">مؤكد (CONFIRMED)</span>
        <span style="color:#aaa;margin:0 4px;">→</span>
        <span class="badge-status badge-green">قيد التنفيذ (IN_PROGRESS)</span>
      </p>
      <p>
        <span class="badge-status badge-green">مكتمل (COMPLETED)</span>
        <span style="color:#aaa;margin:0 4px;">/</span>
        <span class="badge-status badge-red">ملغي (CANCELLED)</span>
        <span style="color:#aaa;margin:0 4px;">/</span>
        <span class="badge-status badge-amber">لم يحضر (NO_SHOW)</span>
      </p>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 7 ===== -->
  <div class="section" id="section-7">
    <div class="section-header">
      <span class="num-circle">7</span>
      <h2>إدارة الزيارات <small style="font-size:13px;opacity:.5;font-weight:400;">(Visits)</small></h2>
    </div>
    <div class="section-body">
      <p>تسجيل تفاصيل الزيارة الطبية للمريض، بما في ذلك التشخيص والعلاج.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>بدء زيارة جديدة بناءً على موعد محجوز</li>
        <li>تسجيل الشكوى الرئيسية والتاريخ المرضي</li>
        <li>قياس العلامات الحيوية (الضغط، النبض، درجة الحرارة...)</li>
        <li>توجيه المريض للمختبر أو الأشعة إذا لزم الأمر</li>
        <li>وصف العلاج والأدوية</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 8 ===== -->
  <div class="section" id="section-8">
    <div class="section-header">
      <span class="num-circle">8</span>
      <h2>التشخيصات والسجلات الطبية <small style="font-size:13px;opacity:.5;font-weight:400;">(Diagnoses &amp; Medical Records)</small></h2>
    </div>
    <div class="section-body">
      <p>تسجيل التشخيصات الطبية للمرضى والحفاظ على سجل طبي شامل لكل مريض.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>تسجيل التشخيص لكل زيارة</li>
        <li>ربط التشخيص برموز التصنيف الطبي</li>
        <li>السجل الطبي يضم كل الزيارات والتشخيصات والأدوية</li>
        <li>يمكن عرض السجل الطبي الكامل للمريض في أي وقت</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 9 ===== -->
  <div class="section" id="section-9">
    <div class="section-header">
      <span class="num-circle">9</span>
      <h2>المختبر والتحاليل <small style="font-size:13px;opacity:.5;font-weight:400;">(Laboratory)</small></h2>
    </div>
    <div class="section-body">
      <p>إدارة طلبات التحاليل الطبية وتتبع نتائجها.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>إضافة طلب تحليل من زيارة المريض</li>
        <li>تحديد نوع التحليل المطلوب</li>
        <li>تسجيل نتائج التحليل بعد اكتماله</li>
        <li>إتاحة النتائج للطبيب لمراجعتها</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 10 ===== -->
  <div class="section" id="section-10">
    <div class="section-header">
      <span class="num-circle">10</span>
      <h2>الوصفات الطبية والأدوية <small style="font-size:13px;opacity:.5;font-weight:400;">(Prescriptions &amp; Medications)</small></h2>
    </div>
    <div class="section-body">
      <p>كتابة الوصفات الطبية وإدارة قائمة الأدوية.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>تصنيف الأدوية وإضافتها إلى قاعدة البيانات</li>
        <li>كتابة وصفة طبية للمريض أثناء الزيارة</li>
        <li>تحديد الجرعة والمدة والتعليمات</li>
        <li>طباعة الوصفة الطبية</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- FINANCIAL SEPARATOR -->
  <div style="text-align:center;padding:10px 20px;">
    <span style="display:inline-block;padding:8px 30px;border-radius:30px;background:linear-gradient(135deg,#1a3a6b,#2a5298);color:#fff;font-weight:700;font-size:15px;letter-spacing:2px;"><i class="fas fa-arrow-left" style="margin-left:8px;"></i> الانتقال للجانب المالي <i class="fas fa-arrow-left" style="margin-right:8px;"></i></span>
  </div>
  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 11 ===== -->
  <div class="section" id="section-11">
    <div class="section-header">
      <span class="num-circle">11</span>
      <h2>الفواتير والنظام المالي <small style="font-size:13px;opacity:.5;font-weight:400;">(Invoices &amp; Financial)</small></h2>
    </div>
    <div class="section-body">
      <p>إصدار الفواتير للمرضى ومتابعة الحسابات المالية. هذه الوحدة مركزية لإدارة الإيرادات.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>إنشاء فاتورة جديدة للمريض (يدوياً أو من الزيارة/الموعد)</li>
        <li>إضافة الخدمات والأصناف تلقائياً من الزيارة</li>
        <li>تطبيق الخصومات والضرائب إن وجدت</li>
        <li>طباعة الفاتورة بصيغتين: <span class="badge-status">A4</span> (عادي) و <span class="badge-status badge-green">POS</span> (حراري)</li>
        <li>إلغاء الفاتورة مع الاحتفاظ بسجل التدقيق</li>
        <li>تقارير مالية شاملة (الإيرادات، المصروفات، الأرباح)</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 12 ===== -->
  <div class="section" id="section-12">
    <div class="section-header">
      <span class="num-circle">12</span>
      <h2>المدفوعات والمقبوضات <small style="font-size:13px;opacity:.5;font-weight:400;">(Payments &amp; Receivables)</small></h2>
    </div>
    <div class="section-body">
      <p>تسجيل المدفوعات ومتابعة الحسابات المستحقة.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>تسجيل دفعة على فاتورة (كلي أو جزئي)</li>
        <li>إصدار سند قبض للمريض</li>
        <li>متابعة الذمم المدينة (المبالغ المستحقة)</li>
        <li>تقرير أعمار الذمم <span class="badge-status">Aging Report</span></li>
        <li>إدارة أسعار صرف العملات المختلفة</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 13 ===== -->
  <div class="section" id="section-13">
    <div class="section-header">
      <span class="num-circle">13</span>
      <h2>المخزون والمستلزمات الطبية <small style="font-size:13px;opacity:.5;font-weight:400;">(Inventory)</small></h2>
    </div>
    <div class="section-body">
      <p>إدارة المخزون من الأدوية والمستلزمات الطبية.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>إضافة الأصناف وتصنيفها</li>
        <li>تسجيل حركة المخزون (إضافة/صرف)</li>
        <li>متابعة الكميات والتنبيه عند انخفاض المخزون</li>
        <li>تقارير المخزون والتسويات</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 14 ===== -->
  <div class="section" id="section-14">
    <div class="section-header">
      <span class="num-circle">14</span>
      <h2>الموردين وفواتير المشتريات <small style="font-size:13px;opacity:.5;font-weight:400;">(Suppliers &amp; Purchasing)</small></h2>
    </div>
    <div class="section-body">
      <p>إدارة الموردين وفواتير شراء المستلزمات.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>إضافة الموردين وبياناتهم</li>
        <li>تسجيل فواتير المشتريات من الموردين</li>
        <li>إضافة الأصناف المشتراة إلى المخزون</li>
        <li>متابعة حسابات الموردين</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 15 ===== -->
  <div class="section" id="section-15">
    <div class="section-header">
      <span class="num-circle">15</span>
      <h2>مختبر الأسنان والتعويضات السنية <small style="font-size:13px;opacity:.5;font-weight:400;">(Dental Lab &amp; Prosthetics)</small></h2>
    </div>
    <div class="section-body">
      <p>إدارة أعمال مختبر الأسنان والتعويضات السنية من البداية حتى التسليم.</p>

      <div class="sub-title">حالات التعويض:</div>
      <p>
        <span class="badge-status badge-amber">مطلوب (REQUESTED)</span>
        <span style="color:#aaa;margin:0 4px;">→</span>
        <span class="badge-status">أرسل للمختبر (SENT_TO_LAB)</span>
      </p>
      <p>
        <span class="badge-status">قيد التصنيع (IN_PROGRESS)</span>
        <span style="color:#aaa;margin:0 4px;">→</span>
        <span class="badge-status badge-green">جاهز (READY)</span>
        <span style="color:#aaa;margin:0 4px;">→</span>
        <span class="badge-status badge-green">تم التسليم (DELIVERED)</span>
      </p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>تسجيل طلب تعويض سني لمريض</li>
        <li>إرسال الطلب إلى مختبر الأسنان</li>
        <li>متابعة حالة التصنيع</li>
        <li>تسليم التعويض للمريض</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 16 ===== -->
  <div class="section" id="section-16">
    <div class="section-header">
      <span class="num-circle">16</span>
      <h2>إدارة الموظفين <small style="font-size:13px;opacity:.5;font-weight:400;">(Employees)</small></h2>
    </div>
    <div class="section-body">
      <p>إدارة بيانات الموظفين والإداريين في المنشأة.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>إضافة موظف جديد (البيانات الشخصية، الوظيفية، المالية)</li>
        <li>تحديد القسم والمسمى الوظيفي والراتب</li>
        <li>رفع المرفقات (العقود، الشهادات)</li>
        <li>ربط الموظف بأجهزة الحضور <span class="badge-status">ZK Attendance Devices</span></li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 17 ===== -->
  <div class="section" id="section-17">
    <div class="section-header">
      <span class="num-circle">17</span>
      <h2>الحضور والانصراف <small style="font-size:13px;opacity:.5;font-weight:400;">(Attendance)</small></h2>
    </div>
    <div class="section-body">
      <p>تسجيل ومتابعة حضور وانصراف الموظفين.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>تسجيل الحضور عبر أجهزة البصمة <span class="badge-status">ZKTeco</span></li>
        <li>مزامنة بيانات الحضور تلقائياً</li>
        <li>إدخال الحضور يدوياً للحالات الاستثنائية</li>
        <li>حساب ساعات العمل والتأخير والغياب</li>
        <li>تقارير الحضور الشهرية</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 18 ===== -->
  <div class="section" id="section-18">
    <div class="section-header">
      <span class="num-circle">18</span>
      <h2>الرواتب والأجور <small style="font-size:13px;opacity:.5;font-weight:400;">(Payroll)</small></h2>
    </div>
    <div class="section-body">
      <p>حساب وإدارة رواتب الموظفين.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>تحديد إعدادات الرواتب (البدلات، الخصومات، التأمين)</li>
        <li>حساب الراتب الشهري بناءً على الراتب الأساسي + البدلات - الخصومات</li>
        <li>ربط الحضور لحساب أيام العمل الفعلية</li>
        <li>اعتماد الراتب من المدير</li>
        <li>تسجيل صرف الرواتب</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 19 ===== -->
  <div class="section" id="section-19">
    <div class="section-header">
      <span class="num-circle">19</span>
      <h2>الحجز الإلكتروني وبوابة المريض <small style="font-size:13px;opacity:.5;font-weight:400;">(Online Booking &amp; Patient Portal)</small></h2>
    </div>
    <div class="section-body">
      <p>تمكين المرضى من حجز المواعيد عبر الإنترنت ومتابعة بياناتهم.</p>

      <div class="sub-title">آلية العمل - الحجز الإلكتروني:</div>
      <ul class="work-list">
        <li>المريض يزور صفحة الحجز العامة</li>
        <li>يختار القسم والطبيب والموعد المتاح</li>
        <li>يدخل بياناته الأساسية</li>
        <li>يتم تأكيد الحجز وإرسال إشعار</li>
      </ul>

      <div class="sub-title">آلية العمل - بوابة المريض:</div>
      <ul class="work-list">
        <li>تسجيل دخول المريض ببياناته الخاصة</li>
        <li>عرض المواعيد القادمة والسابقة</li>
        <li>عرض السجل الطبي والوصفات</li>
        <li>عرض الفواتير والمدفوعات</li>
        <li>تحديث البيانات الشخصية</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 20 ===== -->
  <div class="section" id="section-20">
    <div class="section-header">
      <span class="num-circle">20</span>
      <h2>الإشعارات والتنبيهات <small style="font-size:13px;opacity:.5;font-weight:400;">(Notifications)</small></h2>
    </div>
    <div class="section-body">
      <p>نظام إشعارات داخلي وخارجي (عبر تطبيق Telegram) لإعلام المستخدمين والمرضى.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>إشعارات داخلية تظهر في التطبيق مع صوت تنبيه</li>
        <li>إشعارات Telegram للمرضى (تذكير المواعيد، الفواتير)</li>
        <li>تحديث الإشعارات كل دقيقتين</li>
        <li>إشعارات للمستخدمين عند حدوث أحداث مهمة</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 21 ===== -->
  <div class="section" id="section-21">
    <div class="section-header">
      <span class="num-circle">21</span>
      <h2>الذكاء الاصطناعي <small style="font-size:13px;opacity:.5;font-weight:400;">(المساعد الذكي)</small></h2>
    </div>
    <div class="section-body">
      <p>نظام مساعد ذكي يعمل بالذكاء الاصطناعي يمكن المستخدمين من التفاعل مع النظام باستخدام اللغة الطبيعية (عربي). يُستدعى نموذج اللغة (LLM) مباشرة عبر PHP — دون الحاجة لخدمة منفصلة.</p>

      <div class="sub-title">المكونات:</div>
      <ul class="work-list">
        <li><strong>زر عائم (FAB):</strong> أيقونة روبوت في أعلى يسار كل صفحة</li>
        <li><strong>pages/api/chat.php:</strong> نقطة نهاية المحادثة</li>
        <li><strong>pages/ai_reminder/ai_api.php:</strong> استدعاء مباشر لـ LLM (DeepSeek/OpenAI/Gemini)</li>
      </ul>

      <div class="sub-title">النيات المدعومة:</div>
      <ul class="work-list">
        <li>حجز موعد / إلغاء موعد</li>
        <li>البحث عن مريض</li>
        <li>إنشاء فاتورة / تسجيل دفعة</li>
        <li>طلب تحليل مختبر</li>
        <li>إنشاء تقرير</li>
        <li>إرسال تذكير</li>
      </ul>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>المستخدم ينقر الزر العائم ويكتب طلباً بالعربية</li>
        <li>النظام يمرر الطلب إلى LLM عبر ai_api.php</li>
        <li>يُعاد الرد داخل نافذة المحادثة</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 22 ===== -->
  <div class="section" id="section-22">
    <div class="section-header">
      <span class="num-circle">22</span>
      <h2>التقارير والإحصائيات <small style="font-size:13px;opacity:.5;font-weight:400;">(Reports)</small></h2>
    </div>
    <div class="section-body">
      <p>تقارير شاملة تغطي جميع جوانب العمل في المنشأة الطبية.</p>

      <div class="sub-title">أنواع التقارير:</div>
      <ul class="work-list">
        <li>التقارير المالية (الإيرادات، المصروفات، الأرباح)</li>
        <li>تقارير المرضى (إحصائيات، زيارات)</li>
        <li>تقارير المواعيد</li>
        <li>تقارير الموظفين والحضور</li>
        <li>تقارير المخزون</li>
        <li>تقارير مختبر الأسنان</li>
        <li>سجل التدقيق <span class="badge-status">Audit Log</span></li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 23 ===== -->
  <div class="section" id="section-23">
    <div class="section-header">
      <span class="num-circle">23</span>
      <h2>النسخ الاحتياطي والصيانة <small style="font-size:13px;opacity:.5;font-weight:400;">(Backup &amp; Maintenance)</small></h2>
    </div>
    <div class="section-body">
      <p>أداة لعمل نسخ احتياطية تلقائية لقاعدة البيانات.</p>

      <div class="sub-title">آلية العمل:</div>
      <ul class="work-list">
        <li>النظام يقوم تلقائياً بعمل نسخ احتياطي لقاعدة البيانات</li>
        <li>يتم حفظ النسخ في مجلد <span class="badge-status">backups/</span> بصيغة ZIP</li>
        <li>يمكن تصدير قاعدة البيانات يدوياً من الوحدة</li>
        <li>يمكن مسح ذاكرة التخزين المؤقت <span class="badge-status">Cache</span></li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== SECTION 24 ===== -->
  <div class="section" id="section-24">
    <div class="section-header">
      <span class="num-circle">24</span>
      <h2>الإعدادات وإدارة النظام <small style="font-size:13px;opacity:.5;font-weight:400;">(Settings &amp; System)</small></h2>
    </div>
    <div class="section-body">
      <p>إعدادات النظام العامة وإدارة المستخدمين والصلاحيات.</p>

      <div class="sub-title">الوحدات الفرعية:</div>
      <ul class="work-list">
        <li><strong>إدارة المستخدمين (Users):</strong> إنشاء وتعديل المستخدمين</li>
        <li><strong>إدارة الصلاحيات (Permissions):</strong> تحديد صلاحيات كل مستخدم</li>
        <li><strong>إدارة الأدوار (Roles):</strong> تجميع الصلاحيات في أدوار</li>
        <li><strong>إدارة الوحدات (Modules):</strong> تفعيل/تعطيل الوحدات</li>
        <li><strong>إعدادات النظام (Settings):</strong> إعدادات عامة (الاسم، الشعار، العملة...)</li>
        <li><strong>السمات (Themes):</strong> اختيار شكل واجهة المستخدم</li>
        <li><strong>معلومات النظام (System):</strong> إصدار PHP، قاعدة البيانات...</li>
      </ul>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== WORKFLOW DIAGRAM ===== -->
  <div class="section" id="section-workflow">
    <div class="section-header">
      <span class="num-circle" style="background:#1e7e34;"><i class="fas fa-diagram-project"></i></span>
      <h2 style="color:#1e7e34;">مخطط سير العمل الكامل</h2>
    </div>
    <div class="section-body">
      <p>يوضح المخطط التالي تسلسل العمل في النظام من البداية إلى النهاية، وكيف تترابط الوحدات مع بعضها البعض.</p>
      <div class="workflow-table">
        <div class="wf-row">
          <div class="wf-num" style="background:#1a3a6b;">1</div>
          <div class="wf-name">تسجيل الدخول</div>
          <div class="wf-desc">المصادقة والصلاحيات</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#2a5298;">2</div>
          <div class="wf-name">لوحة التحكم</div>
          <div class="wf-desc">نظرة عامة على الأداء</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#1a3a6b;">3</div>
          <div class="wf-name">إدارة المرضى</div>
          <div class="wf-desc">تسجيل بيانات المرضى</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#2a5298;">4</div>
          <div class="wf-name">الأقسام والخدمات</div>
          <div class="wf-desc">تحديد الخدمات والأسعار</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#1a3a6b;">5</div>
          <div class="wf-name">الأطباء وأوقات العمل</div>
          <div class="wf-desc">جدولة الأطباء</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#2a5298;">6</div>
          <div class="wf-name">المواعيد</div>
          <div class="wf-desc">حجز وإدارة المواعيد</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#1a3a6b;">7</div>
          <div class="wf-name">الزيارات</div>
          <div class="wf-desc">تسجيل الزيارات الطبية</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#2a5298;">8</div>
          <div class="wf-name">التشخيصات والمختبر</div>
          <div class="wf-desc">التشخيص والتحاليل</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#1a3a6b;">9</div>
          <div class="wf-name">الوصفات الطبية</div>
          <div class="wf-desc">وصف الأدوية</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#2a5298;">10</div>
          <div class="wf-name">الفواتير والمالية</div>
          <div class="wf-desc">إصدار الفواتير والتحصيل</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#1a3a6b;">11</div>
          <div class="wf-name">المخزون والمشتريات</div>
          <div class="wf-desc">إدارة المخزون والموردين</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#2a5298;">12</div>
          <div class="wf-name">الموظفين والرواتب</div>
          <div class="wf-desc">إدارة الموارد البشرية</div>
        </div>
        <div class="wf-arrow-down"><i class="fas fa-chevron-down"></i></div>
        <div class="wf-row">
          <div class="wf-num" style="background:#1e7e34;">13</div>
          <div class="wf-name">التقارير والإحصائيات</div>
          <div class="wf-desc">تحليل الأداء</div>
        </div>
      </div>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== RELATIONSHIPS ===== -->
  <div class="section" id="section-relations">
    <div class="section-header">
      <span class="num-circle" style="background:#1e7e34;"><i class="fas fa-link"></i></span>
      <h2 style="color:#1e7e34;">علاقات الترابط بين الوحدات</h2>
    </div>
    <div class="section-body">
      <p>يوضح الجدول التالي العلاقات المباشرة بين الوحدات وكيفية تدفق البيانات بينها:</p>
      <div class="rel-grid">
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>المرضى</strong> ← <strong>المواعيد</strong>: كل موعد يرتبط بمريض</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>المرضى</strong> ← <strong>الزيارات</strong>: كل زيارة ترتبط بمريض</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>المرضى</strong> ← <strong>الفواتير</strong>: كل فاتورة ترتبط بمريض</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>المواعيد</strong> ← <strong>الزيارات</strong>: الموعد المؤكد يتحول إلى زيارة</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الأطباء</strong> ← <strong>المواعيد</strong>: كل موعد يرتبط بطبيب</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الأقسام</strong> ← <strong>الخدمات</strong>: كل خدمة تنتمي لقسم</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الأطباء</strong> ← <strong>الخدمات</strong>: الطبيب يقدم خدمات محددة</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الزيارات</strong> ← <strong>التشخيصات</strong>: التشخيص يتم أثناء الزيارة</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الزيارات</strong> ← <strong>المختبر</strong>: التحاليل تطلب أثناء الزيارة</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الزيارات</strong> ← <strong>الوصفات</strong>: الوصفات تكتب أثناء الزيارة</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الزيارات</strong> ← <strong>الفواتير</strong>: الفاتورة تنشأ من الزيارة</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الفواتير</strong> ← <strong>المدفوعات</strong>: دفعات على الفاتورة</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>المخزون</strong> ← <strong>فواتير المشتريات</strong>: مشتريات تضاف للمخزون</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الموردين</strong> ← <strong>فواتير المشتريات</strong>: فواتير شراء من موردين</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الموظفين</strong> ← <strong>الحضور</strong>: تسجيل حضور الموظفين</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الموظفين</strong> ← <strong>الرواتب</strong>: حساب رواتب الموظفين</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>الحضور</strong> ← <strong>الرواتب</strong>: الحضور يؤثر على الراتب</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>مختبر الأسنان</strong> ← <strong>المرضى</strong>: التعويضات السنية للمرضى</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>جميع الوحدات</strong> ← <strong>التقارير</strong>: بيانات للتحليل</div>
        <div class="rel-item"><i class="fas fa-arrow-left"></i> <strong>جميع الوحدات</strong> ← <strong>الإشعارات</strong>: تنبيهات للأحداث</div>
      </div>
    </div>
  </div>

  <div class="arrow-divider"><i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i> <i class="fas fa-chevron-down"></i></div>

  <!-- ===== CONCLUSION ===== -->
  <div class="section" id="section-conclusion">
    <div class="section-header">
      <span class="num-circle" style="background:#1e7e34;"><i class="fas fa-check"></i></span>
      <h2 style="color:#1e7e34;">خاتمة</h2>
    </div>
    <div class="section-body">
      <div class="conclusion-box">
        <p>نظام <strong>Structure</strong> هو نظام متكامل يغطي جميع جوانب إدارة المراكز الطبية والعيادات. تم تصميم سير العمل في النظام ليكون منطقياً ومتسلسلاً، حيث تبدأ العملية بتسجيل الدخول وتمر عبر تسجيل المرضى وحجز المواعيد والزيارات الطبية وانتهاءً بالفواتير والتحصيل وإعدادات النظام.</p>
        <p>النظام يتميز بالمرونة العالية حيث يمكن إخفاء أو إظهار الوحدات حسب احتياجات المنشأة، كما يمكن التحكم بصلاحيات الوصول لكل وحدة لمختلف المستخدمين.</p>
        <p>مع إضافة الذكاء الاصطناعي <strong>(AI Agents)</strong>، أصبح بإمكان المستخدمين التفاعل مع النظام باستخدام اللغة الطبيعية، مما يسهل إنجاز المهام اليومية بشكل أسرع وأكثر فعالية.</p>
        <hr style="border-color:#d5e0ee;margin:16px 0;">
        <p style="margin:0;font-size:13px;opacity:.6;text-align:center;">Structure &mdash; Medical Management Center &mdash; All Rights Reserved</p>
      </div>
    </div>
  </div>

  <!-- Footer spacing -->
  <div style="height:60px;"></div>

</div>

<!-- Back to Top -->
<button class="back-top" id="backTop" onclick="window.scrollTo({top:0,behavior:'smooth'})">
  <i class="fas fa-chevron-up"></i>
</button>

<script>
// ===== TOGGLE SIDEBAR (mobile) =====
function toggleSidebar() {
  document.getElementById('sidebar').classList.toggle('open');
  document.getElementById('sidebarOverlay').classList.toggle('show');
}
document.getElementById('sidebarOverlay').onclick = toggleSidebar;

// ===== BUILD TOC =====
const sections = [
  { id: 'section-0', title: 'مقدمة عن النظام', icon: 'fa-info-circle' },
  { id: 'section-1', title: 'تسجيل الدخول والمصادقة', icon: 'fa-sign-in-alt' },
  { id: 'section-2', title: 'لوحة التحكم الرئيسية', icon: 'fa-tachometer-alt' },
  { id: 'section-3', title: 'إدارة المرضى', icon: 'fa-users' },
  { id: 'section-4', title: 'الأقسام والخدمات', icon: 'fa-building' },
  { id: 'section-5', title: 'إدارة الأطباء', icon: 'fa-user-md' },
  { id: 'section-6', title: 'إدارة المواعيد', icon: 'fa-calendar-check' },
  { id: 'section-7', title: 'إدارة الزيارات', icon: 'fa-procedures' },
  { id: 'section-8', title: 'التشخيصات والسجلات', icon: 'fa-notes-medical' },
  { id: 'section-9', title: 'المختبر والتحاليل', icon: 'fa-flask' },
  { id: 'section-10', title: 'الوصفات الطبية', icon: 'fa-prescription' },
  { id: 'section-11', title: 'الفواتير والمالية', icon: 'fa-file-invoice-dollar' },
  { id: 'section-12', title: 'المدفوعات والمقبوضات', icon: 'fa-money-bill-wave' },
  { id: 'section-13', title: 'المخزون والمستلزمات', icon: 'fa-boxes' },
  { id: 'section-14', title: 'الموردين والمشتريات', icon: 'fa-truck' },
  { id: 'section-15', title: 'مختبر الأسنان', icon: 'fa-tooth' },
  { id: 'section-16', title: 'إدارة الموظفين', icon: 'fa-id-badge' },
  { id: 'section-17', title: 'الحضور والانصراف', icon: 'fa-fingerprint' },
  { id: 'section-18', title: 'الرواتب والأجور', icon: 'fa-coins' },
  { id: 'section-19', title: 'الحجز الإلكتروني', icon: 'fa-globe' },
  { id: 'section-20', title: 'الإشعارات', icon: 'fa-bell' },
  { id: 'section-21', title: 'الذكاء الاصطناعي', icon: 'fa-robot' },
  { id: 'section-22', title: 'التقارير', icon: 'fa-chart-bar' },
  { id: 'section-23', title: 'النسخ الاحتياطي', icon: 'fa-database' },
  { id: 'section-24', title: 'الإعدادات', icon: 'fa-cogs' },
  { id: 'section-workflow', title: 'مخطط سير العمل', icon: 'fa-diagram-project', cls: 'divider' },
  { id: 'section-relations', title: 'علاقات الترابط', icon: 'fa-link' },
  { id: 'section-conclusion', title: 'خاتمة', icon: 'fa-check' },
];

const toc = document.getElementById('toc');
sections.forEach((s, i) => {
  const num = s.id === 'section-0' ? 'م' : s.id === 'section-workflow' ? '' : s.id === 'section-relations' ? '' : s.id === 'section-conclusion' ? '' : s.id.replace('section-', '');
  const a = document.createElement('a');
  a.href = '#' + s.id;
  a.className = s.cls || '';
  if (num) { a.innerHTML = `<span class="num">${num}</span> ${s.title}`; }
  else if (s.cls === 'divider') { a.innerHTML = `<i class="fas ${s.icon}" style="margin-right:4px;"></i> ${s.title}`; }
  else { a.innerHTML = `<i class="fas ${s.icon}"></i> ${s.title}`; }
  a.onclick = function(e) {
    if (window.innerWidth <= 820) { toggleSidebar(); }
  };
  toc.appendChild(a);

  // Insert divider before workflow
  if (i === sections.length - 4) {
    const d = document.createElement('div');
    d.className = 'divider';
    toc.appendChild(d);
  }
});

// ===== ACTIVE SECTION HIGHLIGHTING =====
const tocLinks = document.querySelectorAll('.sidebar-toc a');

function updateActive() {
  let current = '';
  const scrollY = window.scrollY + 120;

  for (const s of sections) {
    const el = document.getElementById(s.id);
    if (el && el.offsetTop <= scrollY) {
      current = s.id;
    }
  }

  tocLinks.forEach(a => {
    a.classList.toggle('active', a.getAttribute('href') === '#' + current);
  });

  // Back to top
  document.getElementById('backTop').classList.toggle('show', window.scrollY > 400);
}

window.addEventListener('scroll', updateActive);
window.addEventListener('load', updateActive);
</script>

</body>
</html>
