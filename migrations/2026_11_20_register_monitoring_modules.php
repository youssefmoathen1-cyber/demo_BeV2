<?php
/**
 * تسجيل الوحدات المالية الجديدة في جدول modules (قابل لإعادة التشغيل):
 * «الصرفيات»، «المراقبة المالية»، «إقفال الصندوق اليومي».
 * الوحدة الأب: الإدارة المالية (financial_mgmt) للتصرفات، والتقارير والتحليلات (reports_mgmt) للمراقبة.
 * تُنقل صلاحيات الوحدة القديمة المقابلة إلى الوحدة الجديدة حتى لا يفقد المستخدمون وصولهم.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

putenv('APP_ENV=production');
$_ENV['APP_ENV'] = 'production';
define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/env.php';

$pdo = new PDO(
    "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET,
    DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$definitions = [
    [
        'key'         => 'disbursements',
        'name'        => 'Disbursements',
        'name_ar'     => 'الصرفيات',
        'parent_key'  => 'financial_mgmt',
        'route'       => 'disbursements/disbursements.php',
        'icon'        => 'bi-cash-stack',
        'sort_order'  => 6,
        'description' => 'سندات الصرف الموحّدة: اعتماد، تنفيذ، قيود آلية، وعكس رسمي',
        'copy_from'   => 'operating_expenses',
        'grant_roles' => [],
    ],
    [
        'key'         => 'financial_monitoring',
        'name'        => 'Financial Monitoring',
        'name_ar'     => 'المراقبة المالية',
        'parent_key'  => 'reports_mgmt',
        'route'       => 'financial_reports/financial_monitoring.php',
        'icon'        => 'bi-shield-check',
        'sort_order'  => 3,
        'description' => 'فحوص آلية للتسوية والأرصدة والقيود والصرفيات مع تنبيهات وموجز تليجرام',
        'copy_from'   => 'financial_report',
        'grant_roles' => ['admin', 'accountant'],
    ],
    [
        'key'         => 'cash_closing',
        'name'        => 'Daily Cash Closing',
        'name_ar'     => 'إقفال الصندوق اليومي',
        'parent_key'  => 'financial_mgmt',
        'route'       => 'financial_reports/cash_closing.php',
        'icon'        => 'bi-cash-coin',
        'sort_order'  => 7,
        'description' => 'حساب المتوقع مقابل العدّ الفعلي وإقفال حركة الصندوق لكل يوم',
        'copy_from'   => 'cash_fund_report',
        'grant_roles' => ['admin', 'accountant'],
    ],
];

$permCols = ['allow_view', 'allow_add', 'allow_edit', 'allow_delete', 'allow_export',
             'allow_print', 'statistics', 'manage', 'cancel', 'allow_approve', 'allow_verify'];

$parentStmt = $pdo->prepare("SELECT id FROM modules WHERE module_key=? AND is_active=1");
$findStmt   = $pdo->prepare("SELECT id FROM modules WHERE module_key=?");
$insertMod  = $pdo->prepare("INSERT INTO modules
    (id, parent_id, sort_order, module_name, module_name_ar, module_key, description, description_ar,
     icon, route, is_active, created_at, updated_at, updated_by)
    VALUES (?,?,?,?,?,?,?,?,?,?,1,NOW(),NOW(),0)");

$pdo->beginTransaction();
try {
    $maxModuleId   = (int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM modules")->fetchColumn();
    $maxRolePermId = (int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM role_permissions")->fetchColumn();
    $maxUserPermId = (int)$pdo->query("SELECT COALESCE(MAX(id),0) FROM user_permissions")->fetchColumn();

    foreach ($definitions as $def) {
        $findStmt->execute([$def['key']]);
        $existingId = (int)$findStmt->fetchColumn();
        if ($existingId) {
            echo "MODULE_EXISTS {$def['key']} id=$existingId\n";
            $newId = $existingId;
        } else {
            $parentStmt->execute([$def['parent_key']]);
            $parentId = (int)$parentStmt->fetchColumn();
            if (!$parentId) throw new RuntimeException("الأب غير موجود: {$def['parent_key']}");
            $newId = ++$maxModuleId;
            $insertMod->execute([
                $newId, $parentId, $def['sort_order'], $def['name'], $def['name_ar'], $def['key'],
                $def['description'], $def['description'], $def['icon'], $def['route'],
            ]);
            echo "MODULE_CREATED {$def['key']} id=$newId parent=$parentId\n";
        }

        // نقل صلاحيات الأدوار والمستخدمين من الوحدة القديمة
        $findStmt->execute([$def['copy_from']]);
        $sourceId = (int)$findStmt->fetchColumn();
        if ($sourceId) {
            $cols = implode(',', $permCols);
            $srcRole = $pdo->prepare("SELECT role_id, $cols FROM role_permissions WHERE module_id=? AND is_active=1");
            $srcRole->execute([$sourceId]);
            $hasRole = $pdo->prepare("SELECT COUNT(*) FROM role_permissions WHERE role_id=? AND module_id=?");
            $insRole = $pdo->prepare("INSERT INTO role_permissions
                (id, role_id, module_id, $cols, sort_order, is_active, created_at, updated_at, created_by, updated_by)
                VALUES (?,?,?," . implode(',', array_fill(0, count($permCols), '?')) . ",0,1,NOW(),NOW(),0,0)");
            foreach ($srcRole->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $hasRole->execute([$row['role_id'], $newId]);
                if ($hasRole->fetchColumn()) continue;
                $vals = [];
                foreach ($permCols as $c) $vals[] = (int)$row[$c];
                $insRole->execute(array_merge([++$maxRolePermId, (int)$row['role_id'], $newId], $vals));
                echo "  ROLE_PERM role={$row['role_id']} copied\n";
            }

            $srcUser = $pdo->prepare("SELECT user_id, $cols FROM user_permissions WHERE module_id=? AND is_active=1");
            $srcUser->execute([$sourceId]);
            $hasUser = $pdo->prepare("SELECT COUNT(*) FROM user_permissions WHERE user_id=? AND module_id=?");
            $insUser = $pdo->prepare("INSERT INTO user_permissions
                (id, user_id, module_id, $cols, sort_order, is_active, created_at, updated_at, created_by, updated_by)
                VALUES (?,?,?," . implode(',', array_fill(0, count($permCols), '?')) . ",0,1,NOW(),NOW(),0,0)");
            foreach ($srcUser->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $hasUser->execute([$row['user_id'], $newId]);
                if ($hasUser->fetchColumn()) continue;
                $vals = [];
                foreach ($permCols as $c) $vals[] = (int)$row[$c];
                $insUser->execute(array_merge([++$maxUserPermId, (int)$row['user_id'], $newId], $vals));
                echo "  USER_PERM user={$row['user_id']} copied\n";
            }
        }

        // منح الأدوار المالية صلاحية العرض صراحةً (المدير والمحاسب يتجاوزان أصلاً عبر hasPermission)
        foreach ($def['grant_roles'] as $roleKey) {
            $r = $pdo->prepare("SELECT id FROM roles WHERE role_key=? AND is_active=1");
            $r->execute([$roleKey]);
            $rid = (int)$r->fetchColumn();
            if (!$rid) continue;
            $hasRole->execute([$rid, $newId]);
            if ($hasRole->fetchColumn()) continue;
            $canAdd = in_array($def['key'], ['disbursements', 'cash_closing'], true) ? 1 : 0;
            $vals = [1, $canAdd, 0, 0, 1, 1, 0, 0, 0, 0, 0];
            $insRole->execute(array_merge([++$maxRolePermId, $rid, $newId], $vals));
            echo "  ROLE_PERM role=$rid ($roleKey) granted\n";
        }
    }
    $pdo->commit();
    echo "DONE\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
