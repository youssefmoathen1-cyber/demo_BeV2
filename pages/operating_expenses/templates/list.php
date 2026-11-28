<?php
/**
 * قالب قائمة المصاريف — يستقبل من showExpensesList():
 * $stats $expenses $totals_by_method $categoryStats $monthlyData $allCategories
 * $methods $methodIcons $methodColors $startDate $endDate $categoryFilter
 * $approval_filter $totalRecords $page $limit $totalPages $attCounts $apprMap $grandTotalUsd
 */
$ccyName = function($code) use ($currencies) {
    foreach ($currencies as $c) if ($c['currency_code'] === $code) return $c['currency_name_ar'] ?? $code;
    return $code;
};
$statusCounts = ['DRAFT'=>0,'PENDING_APPROVAL'=>0,'APPROVED'=>0,'REJECTED'=>0];
foreach ($expenses as $e2) {
    $k = $e2['approval_status'] ?? 'APPROVED';
    if (isset($statusCounts[$k])) $statusCounts[$k]++;
}
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/oe.css">
<style>
.oe-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,215px),1fr));gap:1rem;margin-bottom:1.25rem}
.oe-exp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,345px),1fr));gap:1rem}
@media(max-width:640px){.oe-exp-grid{grid-template-columns:1fr}}
details.oe-analytics{background:var(--card-bg);border:1px solid var(--border);border-radius:16px;margin-bottom:1.25rem;box-shadow:var(--shadow-sm,var(--shadow))}
details.oe-analytics>summary{cursor:pointer;padding:.9rem 1.2rem;font-weight:700;font-size:.88rem;list-style:none;display:flex;align-items:center;gap:.5rem;color:var(--danger)}
details.oe-analytics[open]>summary{border-bottom:1px solid var(--border)}
details.oe-analytics>summary::-webkit-details-marker{display:none}
.oe-insights{display:grid;grid-template-columns:1fr 1fr;gap:1rem;padding:1.1rem}
@media(max-width:768px){.oe-insights{grid-template-columns:1fr}}
.oe-catline{display:flex;align-items:center;gap:.5rem;margin-bottom:.55rem}
.oe-catline .nm{width:110px;font-size:.75rem;font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.oe-catline .pr{flex:1;height:8px;background:var(--light,#f1f3f5);border-radius:20px;overflow:hidden}
.oe-catline .pv{width:120px;text-align:left;font-size:.72rem;font-weight:600}
</style>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
    <div>
        <h4 class="fw-bold mb-1"><i class="bi bi-receipt-cutoff text-danger me-2"></i> المصاريف التشغيلية</h4>
        <p class="mb-0 text-muted small">
            <i class="bi bi-calendar-range me-1"></i>
            <?= htmlspecialchars($startDate) ?> ← <?= htmlspecialchars($endDate) ?>
            · <strong><?= number_format($totalRecords) ?></strong> مصروف
        </p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if (hasPermission('operating_expenses', 'allow_add')): ?>
        <a href="?action=add" class="toolbar-btn-modern tb-danger"><i class="bi bi-plus-lg"></i> إضافة مصروف</a>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/pages/expense_types/index.php" class="toolbar-btn-modern tb-ghost"><i class="bi bi-gear"></i> الفئات</a>
        <button onclick="window.print()" class="toolbar-btn-modern tb-ghost" title="طباعة"><i class="bi bi-printer"></i></button>
    </div>
</div>

<!-- KPIs -->
<div class="oe-kpis">
    <div class="oe-kpi oe-g-red">
        <i class="bi bi-cash-stack k-ico"></i>
        <div class="k-label">إجمالي مصاريف الفترة</div>
        <div class="k-value"><?= number_format((float)($stats['total_amount'] ?? 0), 2) ?> USD</div>
        <div class="k-sub"><?= number_format((float)($stats['total_expenses'] ?? 0)) ?> عملية</div>
    </div>
    <div class="oe-kpi oe-g-amber">
        <i class="bi bi-hourglass-split k-ico"></i>
        <div class="k-label">بانتظار الاعتماد</div>
        <div class="k-value"><?= number_format($statusCounts['PENDING_APPROVAL']) ?></div>
        <div class="k-sub"><a style="color:#fff" href="?approval_status=PENDING_APPROVAL">عرض واعتماد ←</a></div>
    </div>
    <div class="oe-kpi oe-g-blue">
        <i class="bi bi-tags k-ico"></i>
        <div class="k-label">عدد الفئات المستخدمة</div>
        <div class="k-value"><?= count(array_filter($categoryStats['categories'] ?? [], fn($x) => ($x['total_amount'] ?? 0) > 0)) ?></div>
        <div class="k-sub">تصنيفات نشطة في الفترة</div>
    </div>
    <div class="oe-kpi oe-g-green">
        <i class="bi bi-graph-up-arrow k-ico"></i>
        <div class="k-label">أعلى فئة استهلاكاً</div>
        <?php $topCat = null; foreach (($categoryStats['categories'] ?? []) as $cx) if ($cx['total_amount'] > 0 && (!$topCat || $cx['total_amount'] > $topCat['total_amount'])) $topCat = $cx; ?>
        <div class="k-value" style="font-size:1rem;padding-top:.35rem"><?= htmlspecialchars($topCat['category_name'] ?? '—') ?></div>
        <div class="k-sub"><?= $topCat ? number_format((float)$topCat['total_amount'], 2) . ' USD' : '—' ?></div>
    </div>
</div>

<!-- خط الاعتماد -->
<div class="oe-pipe no-print">
    <a class="oe-chip <?= $approval_filter === '' ? 'on' : '' ?>" href="?<?= http_build_query(array_merge($_GET, ['approval_status' => '', 'page' => 1])) ?>">
        <i class="bi bi-list-ul"></i> الكل <span class="n"><?= array_sum($statusCounts) ?></span>
    </a>
    <a class="oe-chip c-pending <?= $approval_filter === 'PENDING_APPROVAL' ? 'on' : '' ?>" href="?<?= http_build_query(array_merge($_GET, ['approval_status' => 'PENDING_APPROVAL', 'page' => 1])) ?>">
        <i class="bi bi-hourglass-split"></i> بانتظار الاعتماد <span class="n"><?= $statusCounts['PENDING_APPROVAL'] ?></span>
    </a>
    <a class="oe-chip c-approved <?= $approval_filter === 'APPROVED' ? 'on' : '' ?>" href="?<?= http_build_query(array_merge($_GET, ['approval_status' => 'APPROVED', 'page' => 1])) ?>">
        <i class="bi bi-check2-circle"></i> معتمد <span class="n"><?= $statusCounts['APPROVED'] ?></span>
    </a>
    <a class="oe-chip c-rejected <?= $approval_filter === 'REJECTED' ? 'on' : '' ?>" href="?<?= http_build_query(array_merge($_GET, ['approval_status' => 'REJECTED', 'page' => 1])) ?>">
        <i class="bi bi-x-octagon"></i> مرفوض <span class="n"><?= $statusCounts['REJECTED'] ?></span>
    </a>
</div>

<!-- فلاتر -->
<div class="filter-card-modern no-print">
    <form method="GET">
        <input type="hidden" name="approval_status" value="<?= htmlspecialchars($approval_filter) ?>">
        <div class="oe-filters">
            <div><label class="form-label small fw-semibold text-muted mb-1"><i class="bi bi-calendar"></i> من</label>
                <input type="date" class="form-control" name="start_date" value="<?= htmlspecialchars($startDate) ?>"></div>
            <div><label class="form-label small fw-semibold text-muted mb-1"><i class="bi bi-calendar"></i> إلى</label>
                <input type="date" class="form-control" name="end_date" value="<?= htmlspecialchars($endDate) ?>"></div>
            <div><label class="form-label small fw-semibold text-muted mb-1"><i class="bi bi-search"></i> بحث</label>
                <input type="text" class="form-control" name="search" value="<?= htmlspecialchars($_GET['search'] ?? '') ?>" placeholder="رقم/مستفيد/بيان"></div>
            <div><label class="form-label small fw-semibold text-muted mb-1"><i class="bi bi-tags"></i> الفئة</label>
                <select class="form-select" name="category_id">
                    <option value="">الكل</option>
                    <?php foreach ($allCategories as $cat): ?>
                    <option value="<?= $cat['id'] ?>" <?= $categoryFilter == $cat['id'] ? 'selected' : '' ?>><?= htmlspecialchars($cat['category_name_ar']) ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div style="align-self:end">
                <button type="submit" class="toolbar-btn-modern tb-danger w-100"><i class="bi bi-search"></i> تطبيق</button>
            </div>
        </div>
        <div class="d-flex gap-2 flex-wrap mt-3">
            <?php foreach ([['today','اليوم'],['yesterday','الأمس'],['week','آخر 7 أيام'],['month','هذا الشهر']] as [$rg,$lbl]): ?>
            <button type="button" class="quick-filter-btn-modern" onclick="setDateRange('<?= $rg ?>')"><i class="bi bi-dot"></i> <?= $lbl ?></button>
            <?php endforeach; ?>
            <a class="quick-filter-btn-modern" href="operating_expenses.php?approval_status=<?= urlencode($approval_filter) ?>"><i class="bi bi-arrow-counterclockwise"></i> إعادة ضبط</a>
        </div>
    </form>
</div>

<!-- شجرة الطرق×العملات -->
<?php if (!empty($totals_by_method)): ?>
<details class="oe-analytics" open>
    <summary><i class="bi bi-diagram-3-fill"></i> توزيع الصرف حسب طريقة الدفع والعملات</summary>
    <div style="padding:1.1rem">
        <div class="oe-methods">
        <?php foreach ($totals_by_method as $m): ?>
            <div class="oe-mcard">
                <div class="oe-mhead">
                    <span class="d-flex align-items-center gap-2">
                        <i class="<?= htmlspecialchars($m['method_icon']) ?>" style="color:<?= htmlspecialchars($m['method_color']) ?>;font-size:1.15rem"></i>
                        <strong class="small"><?= htmlspecialchars($m['method_name_ar']) ?></strong>
                    </span>
                    <span class="system-badge info"><?= number_format((float)$m['total_count']) ?> سند</span>
                </div>
                <table class="oe-tree">
                    <thead><tr><th>العملة</th><th class="num">المجموع</th><th class="num">المعادل $</th></tr></thead>
                    <tbody>
                    <?php foreach ($m['currencies'] as $curr):
                        $cc = receivables_ccy_color((string)$curr['paid_currency']); ?>
                        <tr>
                            <td style="color:<?= $cc ?>;font-weight:600"><?= htmlspecialchars($curr['paid_currency']) ?></td>
                            <td class="num" style="color:<?= $cc ?>"><?= number_format((float)$curr['payments_amount'], 2) ?></td>
                            <td class="num text-muted"><?= number_format((float)$curr['payments_usd'], 2) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr>
                        <td>إجمالي الطريقة</td>
                        <td class="num" colspan="2" style="color:<?= htmlspecialchars($m['method_color']) ?>"><?= number_format((float)$m['total_payments_usd'], 2) ?> USD</td>
                    </tr></tfoot>
                </table>
            </div>
        <?php endforeach; ?>
        <?php if ($grandTotalUsd > 0): ?>
            <div class="oe-mcard oe-grand">
                <div class="small" style="opacity:.85"><i class="bi bi-sum me-1"></i> المجموع الكلي</div>
                <div class="fs-4 fw-bold"><?= number_format($grandTotalUsd, 2) ?> USD</div>
            </div>
        <?php endif; ?>
        </div>
    </div>
</details>
<?php endif; ?>

<!-- تحليلات -->
<?php if (!empty($monthlyData)): ?>
<details class="oe-analytics">
    <summary><i class="bi bi-graph-up"></i> التحليلات الشهرية والفئات</summary>
    <div class="oe-insights">
        <div><h6 class="section-title"><i class="bi bi-bar-chart-line me-1"></i> المصروفات شهرياً <?= date('Y') ?></h6>
            <div class="chart-container"><canvas id="monthlyChart"></canvas></div></div>
        <div><h6 class="section-title"><i class="bi bi-pie-chart me-1"></i> حسب الفئة</h6>
            <div class="chart-container-sm"><canvas id="categoryChart"></canvas></div>
            <?php foreach (($categoryStats['categories'] ?? []) as $cat): if (($cat['total_amount'] ?? 0) <= 0) continue;
                $maxAmt = max(1, (float)($categoryStats['categories'][0]['total_amount'] ?? 1)); $pctv = min(100, $cat['total_amount'] / $maxAmt * 100); ?>
            <div class="oe-catline">
                <span class="nm"><?= htmlspecialchars($cat['category_name'] ?? '—') ?></span>
                <span class="pr"><span class="progress-bar bg-danger" style="display:block;height:8px;width:<?= round($pctv) ?>%"></span></span>
                <span class="pv"><?= number_format((float)$cat['total_amount'], 2) ?> USD · <?= round($pctv) ?>%</span>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</details>
<?php endif; ?>

<!-- شبكة البطاقات -->
<div class="oe-exp-grid" id="expensesGrid">
    <?php if (empty($expenses)): ?>
        <div class="empty-state" style="grid-column:1/-1">
            <i class="bi bi-inbox"></i>
            <h5>لا توجد مصروفات مطابقة</h5>
            <p class="text-muted small">عدّل الفلاتر أو أضف مصروفاً جديداً.</p>
            <?php if (hasPermission('operating_expenses', 'allow_add')): ?>
            <a href="?action=add" class="toolbar-btn-modern tb-danger mt-2"><i class="bi bi-plus-lg"></i> إضافة مصروف</a>
            <?php endif; ?>
        </div>
    <?php else: foreach ($expenses as $i => $expense):
        [$stLabel, $stClass] = expense_status_label($expense['approval_status'] ?? 'APPROVED');
        $isDel   = !empty($expense['deleted_at']);
        $isRej   = ($expense['approval_status'] ?? '') === 'REJECTED';
        $isPend  = ($expense['approval_status'] ?? '') === 'PENDING_APPROVAL';
        $stKey   = $isDel ? 'deleted' : strtolower($expense['approval_status'] ?? '');
        $comp    = expense_completeness($expense, (int)($attCounts[(int)$expense['id']] ?? 0), $apprMap[(int)$expense['id']] ?? []);
        $ringCls = $comp['percent'] >= 100 ? 'r-green' : ($comp['percent'] >= 70 ? 'r-amber' : 'r-red');
        $attN    = (int)($attCounts[(int)$expense['id']] ?? 0);
    ?>
    <div class="oe-exp st-<?= $stKey ?>">
        <div class="oe-ribbon"></div>
        <div class="oe-ehead">
            <div>
                <div class="oe-num"><?= htmlspecialchars($expense['expense_number']) ?></div>
                <div class="oe-date"><i class="bi bi-calendar3 me-1"></i><?= date('Y/m/d', strtotime($expense['expense_date'])) ?>
                     <?php if (!empty($expense['due_date'])): ?>· استحقاق <?= date('Y/m/d', strtotime($expense['due_date'])) ?><?php endif; ?></div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <div class="oe-ring <?= $ringCls ?>" style="--p:<?= (int)$comp['percent'] ?>" title="اكتمال البيانات: <?= htmlspecialchars(implode('، ', $comp['missing']) ?: 'كامل') ?>">
                    <span><?= (int)$comp['percent'] ?>%</span>
                </div>
                <span class="oe-st <?= $stKey ?>"><?= $stLabel ?></span>
            </div>
        </div>
        <div class="oe-ebody">
            <div class="oe-benef"><i class="bi bi-person-lines-fill"></i><?= htmlspecialchars($expense['beneficiary'] ?: '— بلا مستفيد') ?></div>
            <div class="oe-row"><span class="lb"><i class="bi bi-tag me-1"></i>الفئة</span>
                 <span class="vl"><?= htmlspecialchars($expense['category_name'] ?? '—') ?></span></div>
            <div class="oe-row"><span class="lb"><i class="bi bi-text-left me-1"></i>البيان</span>
                 <span class="vl"><?= htmlspecialchars(mb_strimwidth(trim($expense['description_ar'] ?: $expense['description'] ?: '—'), 0, 42, '…')) ?></span></div>
            <div class="oe-row"><span class="lb"><i class="bi bi-wallet2 me-1"></i>السداد</span>
                 <span class="vl"><?= htmlspecialchars($methods[$expense['payment_method']] ?? $expense['payment_method']) ?></span></div>
        </div>
        <div style="padding:0 1rem .6rem;display:flex;justify-content:space-between;align-items:flex-end">
            <div>
                <div class="oe-amt" style="color:var(--danger)"><?= number_format((float)$expense['amount'], 2) ?> <?= htmlspecialchars($expense['currency']) ?></div>
                <div class="oe-usd">ما يعادل: <?= number_format((float)$expense['amount_in_base_currency'], 2) ?> USD</div>
            </div>
            <div class="text-end">
                <?php if ($attN): ?><span class="badge bg-light text-dark border"><i class="bi bi-paperclip"></i> <?= $attN ?></span><?php endif; ?>
                <?php if (!empty($expense['tax_amount'])): ?><span class="badge bg-light text-dark border ms-1" title="ضريبة VAT">VAT <?= number_format((float)$expense['tax_amount'], 2) ?></span><?php endif; ?>
            </div>
        </div>
        <div class="oe-foot">
            <a href="#" onclick="event.stopPropagation();openExpenseModal(<?= (int)$expense['id'] ?>)" class="oe-a-view"><i class="bi bi-eye"></i><span>عرض</span></a>
            <?php if (!$isDel && hasPermission('operating_expenses', 'allow_edit') && (resourceBypassesAll('operating_expense') || canEditResource('operating_expense', (int)$expense['id']))): ?>
            <a href="?action=edit&id=<?= (int)$expense['id'] ?>" class="oe-a-edit"><i class="bi bi-pencil"></i><span>تعديل</span></a>
            <?php endif; ?>
            <?php if ($isPend && !$isDel && isAdminOrAccountant()):
                $myLv = isAdminUser() ? ['ACCOUNTANT','GENERAL_MANAGER'] : ['ACCOUNTANT'];
                $reqLv = expense_required_levels((float)$expense['amount_in_base_currency']);
                $arow = $apprMap[(int)$expense['id']] ?? [];
                foreach ($reqLv as $lv):
                    if (!in_array($lv, $myLv, true)) continue;
                    if (($arow[$lv]['action'] ?? '') === 'APPROVED') continue;
                    $lblAr = ['ACCOUNTANT'=>'اعتماد','GENERAL_MANAGER'=>'اعتماد GM'][$lv] ?? 'اعتماد'; ?>
            <form method="post" onsubmit="return confirm('اعتماد المستوى: <?= $lblAr ?>؟')" class="oe-a-appr" style="flex:1;display:inline-flex">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="action" value="approve_expense">
                <input type="hidden" name="id" value="<?= (int)$expense['id'] ?>">
                <input type="hidden" name="level" value="<?= $lv ?>">
                <button type="submit" style="all:unset;cursor:pointer;width:100%;text-align:center"><i class="bi bi-stamp"></i><span><?= $lblAr ?></span></button>
            </form>
            <?php endforeach; endif; ?>
            <?php if (!$isDel && hasPermission('operating_expenses', 'allow_delete') && (resourceBypassesAll('operating_expense') || canDeleteResource('operating_expense', (int)$expense['id']))): ?>
            <button onclick="event.stopPropagation();deleteExpense(<?= (int)$expense['id'] ?>, '<?= htmlspecialchars($expense['expense_number'], ENT_QUOTES) ?>')" class="oe-a-del"><i class="bi bi-trash"></i><span>حذف</span></button>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; endif; ?>
</div>

<!-- مودال التفاصيل -->
<div class="modal fade oe-modal" id="expenseDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
        <div class="modal-header"><h5 class="modal-title"><i class="bi bi-receipt text-warning me-2"></i> تفاصيل المصروف</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
        <div class="modal-body" id="modalBody"><div class="text-center py-4"><div class="spinner-border text-danger"></div></div></div>
    </div></div>
</div>
<script>
const OE_CSRF = <?= json_encode($_SESSION['csrf_token'] ?? '') ?>;
function openExpenseModal(id){
    const body = document.getElementById('modalBody');
    body.innerHTML = '<div class="text-center py-4"><div class="spinner-border text-danger"></div></div>';
    const modal = bootstrap.Modal.getOrCreateInstance(document.getElementById('expenseDetailModal'));
    modal.show();
    fetch('get_expense_details.php?id=' + id, { headers: { 'X-CSRF-Token': OE_CSRF } })
        .then(r => r.json())
        .then(d => { body.innerHTML = d.success ? d.html : '<div class="alert alert-danger m-3">' + (d.message||'خطأ') + '</div>'; })
        .catch(() => { body.innerHTML = '<div class="alert alert-danger m-3">تعذر الاتصال</div>'; });
}
</script>

<!-- ترقيم الصفحات -->
<?php if ($totalPages > 1): ?>
<nav class="mt-3 no-print">
    <ul class="pagination pagination-sm pagination-modern justify-content-center">
        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>">‹</a></li>
        <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
        <li class="page-item <?= $p == $page ? 'active' : '' ?>">
            <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $p])) ?>"><?= $p ?></a></li>
        <?php endfor; ?>
        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
            <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>">›</a></li>
    </ul>
</nav>
<?php endif; ?>

<script>
function setDateRange(range){
    const f = document.querySelector('.filter-card-modern form') || document.querySelector('form');
    const s = f && f.querySelector('[name=start_date]');
    const e = f && f.querySelector('[name=end_date]');
    if(!s || !e) return;
    const pad = n => String(n).padStart(2,'0');
    const fmt = d => d.getFullYear() + '-' + pad(d.getMonth()+1) + '-' + pad(d.getDate());
    const today = new Date();
    let start = new Date(today);
    if(range==='today'){ /* اليوم */ }
    else if(range==='yesterday'){ start.setDate(today.getDate()-1); }
    else if(range==='week'){ start.setDate(today.getDate()-6); }
    else if(range==='month'){ start = new Date(today.getFullYear(), today.getMonth(), 1); }
    const end = (range==='yesterday') ? new Date(start) : new Date(today);
    s.value = fmt(start); e.value = fmt(end);
    f.submit();
}
document.querySelectorAll('.quick-filter-btn-modern[data-range]').forEach(b=>{
    b.addEventListener('click',()=>setDateRange(b.dataset.range));
});
if (typeof Chart !== 'undefined') {
    const mc = document.getElementById('monthlyChart');
    if (mc) new Chart(mc, {type:'line', data:{labels:['يناير','فبراير','مارس','أبريل','مايو','يونيو','يوليو','أغسطس','سبتمبر','أكتوبر','نوفمبر','ديسمبر'],
        datasets:[{label:'المصروفات', data:[<?= implode(',', $monthlyData) ?>], borderColor:'#dc3545', backgroundColor:'rgba(220,53,69,.12)', fill:true, tension:.35}]},
        options:{plugins:{legend:{display:false}}, scales:{y:{beginAtZero:true}}}});
    const cc = document.getElementById('categoryChart');
    if (cc) new Chart(cc, {type:'doughnut', data:{labels:[<?= implode(',', array_map(fn($x)=>json_encode($x['category_name_ar'] ?? ''), array_filter($categoryStats['categories'] ?? [], fn($x)=>($x['total_amount'] ?? 0)>0))) ?>],
        datasets:[{data:[<?= implode(',', array_map(fn($x)=>(float)$x['total_amount'], array_filter($categoryStats['categories'] ?? [], fn($x)=>($x['total_amount'] ?? 0)>0))) ?>],
        backgroundColor:['#dc3545','#ffc107','#0d6efd','#198754','#6f42c1','#fd7e14','#20c997']}]}, options:{plugins:{legend:{position:'bottom'}}}});
}
</script>
