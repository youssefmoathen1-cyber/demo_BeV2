<?php
/**
 * وحدة المراجعات المالية — ClinicFlow System
 * تقارير: يومي / أداء / مطالبات
 */

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('financial_auditing', 'allow_view');

$tab = $_GET['tab'] ?? 'daily';
$valid_tabs = ['daily', 'performance', 'claims'];
if (!in_array($tab, $valid_tabs)) {
    $tab = 'daily';
}

$tabs = [
    'daily'       => ['label' => 'التقرير المالي اليومي', 'icon' => 'bi-calendar-date', 'file' => 'daily_report.php'],
    'performance' => ['label' => 'تقرير مستوى الأداء',    'icon' => 'bi-graph-up',      'file' => 'performance_report.php'],
    'claims'      => ['label' => 'تقرير بالمطالبات',     'icon' => 'bi-exclamation-triangle', 'file' => 'claims_report.php'],
];

include '../../includes/header.php';
?>

<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up mb-3">
        <h2><i class="bi bi-shield-check me-2"></i> المراجعات المالية</h2>
        <p class="mb-0 small text-muted">تقارير يومية، مؤشرات أداء، والمبالغ المستحقة على المرضى.</p>
    </div>

    <ul class="nav nav-pills mb-4">
        <?php foreach ($tabs as $key => $t): ?>
        <li class="nav-item">
            <a class="nav-link <?php echo $tab === $key ? 'active' : ''; ?>"
               href="?tab=<?php echo $key; ?>">
                <i class="<?php echo $t['icon']; ?> me-1"></i> <?php echo $t['label']; ?>
            </a>
        </li>
        <?php endforeach; ?>
    </ul>

    <?php include __DIR__ . '/' . $tabs[$tab]['file']; ?>
</div>

<?php include '../../includes/footer.php'; ?>
