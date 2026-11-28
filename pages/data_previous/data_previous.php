<?php
ob_start();
require_once '../../config/config.php';

if (!hasPermission('data_previous', 'allow_view')) {
    header('Location: ../../unauthorized.php');
    exit;
}
?>
<?php include '../../includes/header.php'; ?>

<style>
    .module-card { cursor:pointer; transition:var(--transition); border:1px solid var(--card-border); border-radius:var(--radius-lg); background:var(--card-bg); backdrop-filter:blur(var(--card-blur)); box-shadow:var(--card-shadow); padding:2rem; text-align:center; height:100%; }
    .module-card:hover { transform:translateY(-6px); box-shadow:0 16px 48px rgba(0,0,0,0.25); border-color:var(--primary); }
    .module-card .module-icon { width:80px; height:80px; border-radius:50%; display:flex; align-items:center; justify-content:center; margin:0 auto 1rem; font-size:2rem; background:rgba(var(--primary-rgb),0.12); color:var(--primary); transition:var(--transition); }
    .module-card:hover .module-icon { background:var(--primary); color:#fff; transform:scale(1.05); }
    .module-card h5 { font-weight:700; margin-bottom:.5rem; }
    .module-card p { color:var(--text-muted); font-size:.85rem; margin-bottom:1.25rem; }
</style>

<div class="container-fluid py-3 px-3 px-md-4">

    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-history me-2"></i>البيانات السابقة</h2>
                <p class="mb-0 small">إضافة مواعيد، زيارات، مقبوضات، ومصاريف بتواريخ سابقة لتعبئة السجلات</p>
            </div>
        </div>
    </div>

    <div class="row g-4 mt-3">
        <div class="col-md-6 col-lg-3">
            <a href="prev_appointment.php" class="text-decoration-none">
                <div class="module-card fade-in-up">
                    <div class="module-icon"><i class="fas fa-calendar-plus"></i></div>
                    <h5>موعد سابق</h5>
                    <p>إضافة موعد طبي سابق لتعبئة السجل الطبي للمريض</p>
                    <span class="btn btn-primary-custom btn-sm"><i class="fas fa-plus me-1"></i>إضافة موعد سابق</span>
                </div>
            </a>
        </div>
        <div class="col-md-6 col-lg-3">
            <a href="prev_visit.php" class="text-decoration-none">
                <div class="module-card fade-in-up">
                    <div class="module-icon"><i class="fas fa-clipboard-list"></i></div>
                    <h5>زيارة سابقة</h5>
                    <p>إضافة زيارة طبية سابقة مع الخدمات المقدمة والفواتير</p>
                    <span class="btn btn-primary-custom btn-sm"><i class="fas fa-plus me-1"></i>إضافة زيارة سابقة</span>
                </div>
            </a>
        </div>
        <div class="col-md-6 col-lg-3">
            <a href="prev_payment.php" class="text-decoration-none">
                <div class="module-card fade-in-up">
                    <div class="module-icon"><i class="fas fa-hand-holding-usd"></i></div>
                    <h5>مقبوض سابق</h5>
                    <p>إضافة مقبوض مالي سابق مرتبط بفواتير المرضى</p>
                    <span class="btn btn-primary-custom btn-sm"><i class="fas fa-plus me-1"></i>إضافة مقبوض سابق</span>
                </div>
            </a>
        </div>
        <div class="col-md-6 col-lg-3">
            <a href="prev_expense.php" class="text-decoration-none">
                <div class="module-card fade-in-up">
                    <div class="module-icon"><i class="fas fa-receipt"></i></div>
                    <h5>مصروف سابق</h5>
                    <p>إضافة مصروف تشغيلي سابق لتعبئة السجل المالي</p>
                    <span class="btn btn-primary-custom btn-sm"><i class="fas fa-plus me-1"></i>إضافة مصروف سابق</span>
                </div>
            </a>
        </div>
    </div>

    <div class="filter-card mt-5">
        <div class="text-center py-4">
            <i class="fas fa-info-circle text-info" style="font-size:2rem;"></i>
            <h5 class="mt-2">حول البيانات السابقة</h5>
            <p class="text-muted mb-0">هذه الوحدة تتيح إضافة بيانات سابقة (مواعيد، زيارات، مقبوضات، مصاريف) لتعبئة السجلات الطبية والمالية.<br>تم تصميم كل نوع كوحدة فرعية مستقلة مع إلغاء شرط التاريخ الحديث وحقول الساعة والدقائق.</p>
        </div>
    </div>

</div>

<?php include '../../includes/footer.php'; ob_end_flush(); ?>
