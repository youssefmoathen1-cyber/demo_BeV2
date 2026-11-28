<?php
require_once "../../config/database.php";
session_start();

if (!isset($_SESSION["user_id"])) {
    exit("غير مصرح");
}

$id = isset($_GET["id"]) ? (int)$_GET["id"] : 0;

if (!$id) {
    echo "<div class=\"alert alert-danger\">معرف غير صالح</div>";
    exit;
}

$stmt = $pdo->prepare("
    SELECT l.*, u.username as created_by_name,
           (SELECT COUNT(*) FROM lab_requests WHERE lab_id = l.id) as total_requests
    FROM laboratories l
    LEFT JOIN users u ON l.created_by = u.id
    WHERE l.id = ?
");
$stmt->execute([$id]);
$lab = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$lab) {
    echo "<div class=\"alert alert-danger\">المخبر غير موجود</div>";
    exit;
}

function formatCurrency($amount, $currency = "USD") {
    $symbols = ["USD" => "$", "TRY" => "₺", "SYP" => "£S", "EUR" => "€"];
    $symbol = $symbols[$currency] ?? "$";
    return number_format((float)$amount, 2) . " " . $symbol;
}

function formatDate($date) {
    if (empty($date) || $date === "0000-00-00") return "---";
    return date("Y-m-d", strtotime($date));
}
?>

<div class="container-fluid">
    <div class="row">
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">اسم المخبر (إنجليزي):</label>
                <div><?php echo htmlspecialchars($lab["lab_name"]); ?></div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">اسم المخبر (عربي):</label>
                <div><?php echo htmlspecialchars($lab["lab_name_ar"]); ?></div>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">الشخص المسؤول:</label>
                <div><?php echo htmlspecialchars($lab["contact_person"] ?: "---"); ?></div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">التخصص:</label>
                <div><?php echo htmlspecialchars($lab["specialization"] ?: "---"); ?></div>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-4">
            <div class="mb-3">
                <label class="fw-bold">رقم الهاتف:</label>
                <div><?php echo htmlspecialchars($lab["phone"] ?: "---"); ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="mb-3">
                <label class="fw-bold">رقم الجوال:</label>
                <div><?php echo htmlspecialchars($lab["mobile"] ?: "---"); ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="mb-3">
                <label class="fw-bold">البريد الإلكتروني:</label>
                <div><?php echo htmlspecialchars($lab["email"] ?: "---"); ?></div>
            </div>
        </div>
    </div>
    
    <div class="mb-3">
        <label class="fw-bold">العنوان:</label>
        <div><?php echo nl2br(htmlspecialchars($lab["address"] ?: "---")); ?></div>
    </div>
    
    <hr>
    
    <h6 class="text-primary">المعلومات التجارية والمالية</h6>
    
    <div class="row">
        <div class="col-md-4">
            <div class="mb-3">
                <label class="fw-bold">رقم الحساب:</label>
                <div><?php echo htmlspecialchars($lab["account_number"] ?: "---"); ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="mb-3">
                <label class="fw-bold">الرقم الضريبي:</label>
                <div><?php echo htmlspecialchars($lab["tax_number"] ?: "---"); ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="mb-3">
                <label class="fw-bold">السجل التجاري:</label>
                <div><?php echo htmlspecialchars($lab["commercial_register"] ?: "---"); ?></div>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">الحد الائتماني:</label>
                <div><?php echo formatCurrency($lab["credit_limit"], $lab["currency"]); ?></div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">الرصيد الحالي:</label>
                <div class="<?php echo ($lab["current_balance"] ?? 0) > 0 ? "text-danger" : "text-success"; ?>">
                    <?php echo formatCurrency($lab["current_balance"] ?? 0, $lab["currency"]); ?>
                </div>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">طريقة الدفع:</label>
                <div>
                    <?php
                    $methods = ["CASH" => "نقدي", "BANK_TRANSFER" => "تحويل بنكي", "CHECK" => "شيك", "CREDIT" => "ائتمان"];
                    echo $methods[$lab["payment_method"]] ?? $lab["payment_method"];
                    ?>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">مدة التسليم:</label>
                <div><?php echo $lab["turnaround_time"] ? $lab["turnaround_time"] . " أيام" : "---"; ?></div>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">الحالة:</label>
                <div>
                    <?php if ($lab["is_active"]): ?>
                        <span class="badge bg-success">نشط</span>
                    <?php else: ?>
                        <span class="badge bg-danger">غير نشط</span>
                    <?php endif; ?>
                    
                    <?php if ($lab["is_approved"]): ?>
                        <span class="badge bg-info">معتمد</span>
                    <?php else: ?>
                        <span class="badge bg-warning">قيد الاعتماد</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">عدد الطلبات:</label>
                <div><?php echo $lab["total_requests"] ?? 0; ?></div>
            </div>
        </div>
    </div>
    
    <hr>
    
    <div class="row">
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">تاريخ الإضافة:</label>
                <div><?php echo formatDate($lab["created_at"]); ?></div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">أضيف بواسطة:</label>
                <div><?php echo htmlspecialchars($lab["created_by_name"] ?: "---"); ?></div>
            </div>
        </div>
    </div>
    
    <?php if ($lab["approved_at"]): ?>
    <div class="row">
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">تاريخ الاعتماد:</label>
                <div><?php echo formatDate($lab["approved_at"]); ?></div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="mb-3">
                <label class="fw-bold">تم الاعتماد بواسطة:</label>
                <div><?php echo htmlspecialchars($lab["approved_by"] ? "مدير" : "---"); ?></div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
