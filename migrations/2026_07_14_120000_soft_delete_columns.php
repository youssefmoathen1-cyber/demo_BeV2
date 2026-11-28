<?php
/**
 * هجرة توحيد الحذف الناعم — ClinicFlow
 * ------------------------------------------------------------
 * تضيف عمودي deleted_at و deleted_by لكل جدول يفتقر إليهما،
 * لاعتماد سياسة حذف ناعم موحّدة عبر النظام (بدل الحذف الفعلي
 * في بعض المعالجات والحذف الناعم في أخرى).
 *
 * هذه الهجرة idempotent: تتحقق من وجود العمود قبل الإضافة.
 *
 * متغيّرات متاحة: $pdo (اتصال PDO), $batch (رقم الدفعة)
 */

$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

$added = 0;
$skipped = 0;
foreach ($tables as $table) {
    $cols = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);

    $needDeletedAt = !in_array('deleted_at', $cols, true);
    $needDeletedBy = !in_array('deleted_by', $cols, true);

    if (!$needDeletedAt && !$needDeletedBy) {
        $skipped++;
        continue;
    }

    $alter = [];
    if ($needDeletedAt) {
        $alter[] = "ADD COLUMN deleted_at DATETIME NULL";
    }
    if ($needDeletedBy) {
        $alter[] = "ADD COLUMN deleted_by INT NULL";
    }

    $pdo->exec("ALTER TABLE `$table` " . implode(', ', $alter));
    $added++;
}

echo "soft_delete_columns: tables updated=$added, already-ok=$skipped\n";
