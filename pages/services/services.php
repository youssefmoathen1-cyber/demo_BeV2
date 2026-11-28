<?php
// pages/services/services.php - إدارة الخدمات الطبية (مع دعم الأقسام المتعددة وأيقونات الخدمات)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once '../../config/config.php';

// التحقق من تسجيل الدخول والصلاحيات
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}
checkPermission('services', 'allow_view');

// ============================================
// إعدادات الصفحة والمتغيرات
// ============================================
$action = $_GET['action'] ?? 'list';
$serviceId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$departmentId = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
$search = trim($_GET['search'] ?? '');
$statusFilter = $_GET['status'] ?? '';
$message = '';
$messageType = '';

// ============================================
// دوال المساعدة (Helper Functions)
// ============================================

/**
 * تحويل الأرقام العربية إلى أرقام إنجليزية
 */
function convertArabicNumbers($string) {
    $arabicNumbers = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
    $englishNumbers = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
    return str_replace($arabicNumbers, $englishNumbers, $string);
}

/**
 * تنظيف السعر من الرموز والأحرف غير الرقمية
 */
function cleanPrice($price) {
    // إزالة أي رموز عملة أو أحرف غير رقمية
    $price = preg_replace('/[^0-9٠-١-٢-٣-٤-٥-٦-٧-٨-٩\.\-]/u', '', $price);
    // تحويل الأرقام العربية إلى إنجليزية
    $price = convertArabicNumbers($price);
    // تحويل إلى float
    return floatval($price);
}

/**
 * تصيير صف مادة واحد في نموذج الخدمة (للإضافة/التعديل)
 * $m: بيانات المادة (فارغ للصف الفارغ)، $inventoryItems: قائمة المواد من المستودع
 */
function renderMaterialRow($m, $inventoryItems) {
    $mode = $m['mode'] ?? (!empty($m['inventory_item_id']) ? 'existing' : 'new');
    $invId = $m['inventory_item_id'] ?? '';
    $nameAr = $m['material_name_ar'] ?? '';
    $name = $m['material_name'] ?? '';
    $qty = $m['quantity'] ?? 1;
    $price = $m['unit_price'] ?? 0;
    $sel = '<option value="">اختر مادة من المستودع...</option>';
    foreach ($inventoryItems as $it) {
        $sel .= '<option value="' . htmlspecialchars($it['id']) . '" data-price="' . htmlspecialchars($it['selling_price']) . '"'
            . ($it['id'] == $invId ? ' selected' : '') . '>'
            . htmlspecialchars($it['item_name_ar'] . ' (' . $it['item_code'] . ') - مخزون: ' . $it['current_stock']) . '</option>';
    }
    $newCls = $mode === 'new' ? '' : 'd-none';
    $existCls = $mode === 'existing' ? '' : 'd-none';
    return '<tr class="material-row">
        <td>
            <select class="form-select form-select-sm mat-mode" name="material_mode[]" onchange="toggleMaterialFields(this)">
                <option value="existing"' . ($mode === 'existing' ? ' selected' : '') . '>من المستودع</option>
                <option value="new"' . ($mode === 'new' ? ' selected' : '') . '>مادة جديدة</option>
            </select>
        </td>
        <td>
            <select class="form-select form-select-sm mat-inv ' . $existCls . '" name="material_inv_item[]" onchange="onInvItemChange(this)">' . $sel . '</select>
            <input type="text" class="form-control form-control-sm mat-name-ar ' . $newCls . ' mt-1" name="material_name_ar[]" placeholder="اسم المادة بالعربية" value="' . htmlspecialchars($nameAr) . '">
            <input type="text" class="form-control form-control-sm mat-name ' . $newCls . '" name="material_name[]" dir="ltr" placeholder="Name (EN)" value="' . htmlspecialchars($name) . '">
        </td>
        <td><input type="number" class="form-control form-control-sm" name="material_quantity[]" value="' . htmlspecialchars($qty) . '" min="0.01" step="0.01"></td>
        <td><input type="number" class="form-control form-control-sm" name="material_unit_price[]" value="' . htmlspecialchars($price) . '" min="0" step="0.01"></td>
        <td><button type="button" class="btn btn-sm btn-danger" onclick="removeMaterialRow(this)"><i class="fas fa-trash"></i></button></td>
    </tr>';
}

/**
 * تصيير بطاقة المواد المستخدمة في الإجراء
 */
function renderMaterialsCard($rowsHtml) {
    return '<div class="col-12">
        <div class="card border-0 bg-light rounded-4">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h6 class="mb-0"><i class="fas fa-boxes text-primary me-2"></i>المواد المستخدمة في هذا الإجراء</h6>
                    <button type="button" class="btn btn-sm btn-outline-primary" onclick="addMaterialRow()"><i class="fas fa-plus"></i> إضافة مادة</button>
                </div>
                <p class="text-muted small">سجّل المواد المستهلكة عند تنفيذ الإجراء (مثل إبرة البنج). تُخصم تلقائيًا من المستودع وتُربط بالفاتورة. اختر مادة من المستودع أو سجّل مادة جديدة.</p>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" id="materialsTable">
                        <thead><tr><th style="width:18%">النوع</th><th>المادة</th><th style="width:12%">الكمية</th><th style="width:14%">سعر الوحدة</th><th style="width:5%"></th></tr></thead>
                        <tbody id="materialsBody">' . $rowsHtml . '</tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>';
}

/**
 * شارة إعدادات المتابعة المحسنة
 */
function renderFollowupBadges($requiresFollowup, $followupDays, $reminderDays) {
    if (!$requiresFollowup) {
        return '<span class="badge followup-badge no-followup"><i class="fas fa-clock me-1"></i>بدون متابعة</span>';
    }
    $html = '<span class="badge followup-badge with-followup">';
    $html .= '<i class="fas fa-calendar-check me-1"></i>متابعة: ' . (int)$followupDays . ' يوم';
    if ($reminderDays) {
        $html .= '<span class="reminder-chip"><i class="fas fa-bell me-1"></i>' . (int)$reminderDays . '</span>';
    }
    $html .= '</span>';
    return $html;
}

/**
 * جلب جميع الأقسام النشطة
 */
function getAllDepartments($pdo) {
    $stmt = $pdo->prepare("
        SELECT id, department_name, department_type, 
               department_icon, color_code, description, is_active 
        FROM departments 
        WHERE is_active = 1 
        ORDER BY department_name
    ");
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * جلب الأقسام النشطة مع الأيقونات والألوان
 */
function getDepartmentsServices($pdo, $departmentId = 0) {
    $sql = "
        SELECT id, department_name, department_type, department_icon, color_code 
        FROM departments 
        WHERE is_active = 1 
    ";
    $params = [];
    
    if ($departmentId > 0) {
        $sql .= " AND id = ?";
        $params[] = $departmentId;
    }
    
    $sql .= " ORDER BY department_name";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * جلب خدمة معينة بالمعرف
 */
function getServiceById($pdo, $serviceId) {
    $stmt = $pdo->prepare("
        SELECT s.*, 
               d.department_name, d.department_type, d.color_code, d.department_icon,
               u.full_name as created_by_username
        FROM services s
        LEFT JOIN departments d ON s.department_id = d.id
        LEFT JOIN users u ON s.created_by = u.id
        WHERE s.id = ?
    ");
    $stmt->execute([$serviceId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * جلب الخدمات مع الفلاتر والبحث (مع دعم القسم والأيقونات)
 */
function getAllServices($pdo, $filters = []) {
    $where = [];
    $params = [];
    
    // فلتر القسم
    if (!empty($filters['department_id'])) {
        $where[] = "s.department_id = ?";
        $params[] = $filters['department_id'];
    }
    
    // فلاتر البحث
    if (!empty($filters['search'])) {
        $where[] = "(s.service_name_ar LIKE ? OR s.service_code LIKE ? OR s.service_name LIKE ? OR s.description_ar LIKE ?)";
        $term = "%{$filters['search']}%";
        $params = array_merge($params, [$term, $term, $term, $term]);
    }
    
    // فلتر الحالة
    if (isset($filters['status']) && $filters['status'] !== '') {
        $where[] = "s.is_active = ?";
        $params[] = (int)($filters['status'] === 'active');
    }
    
    // فلتر التصنيف
    if (!empty($filters['category'])) {
        $where[] = "s.service_category = ?";
        $params[] = $filters['category'];
    }
    
    $whereSQL = $where ? "WHERE " . implode(" AND ", $where) : "";
    
    $stmt = $pdo->prepare("
        SELECT s.*, 
               d.department_name, d.department_type, d.color_code, d.department_icon
        FROM services s
        LEFT JOIN departments d ON s.department_id = d.id
        {$whereSQL}
        ORDER BY s.service_name_ar ASC
    ");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * جلب إحصائيات الخدمات لكل قسم
 */
function getServicesStatsByDepartment($pdo, $departmentId = 0) {
    $sql = "
        SELECT 
            COUNT(s.id) as total,
            SUM(CASE WHEN s.is_active = 1 THEN 1 ELSE 0 END) as active,
            SUM(CASE WHEN s.requires_followup = 1 THEN 1 ELSE 0 END) as with_followup
        FROM services s
        WHERE 1=1
    ";
    $params = [];
    
    if ($departmentId > 0) {
        $sql .= " AND s.department_id = ?";
        $params[] = $departmentId;
    }
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * توليد رمز الخدمة تلقائياً حسب نوع القسم
 */
function generateServiceCode($pdo, $departmentType) {
    $prefixes = [
        'DENTAL' => 'DENT',
        'DERMATOLOGY' => 'DERM', 
        'NUTRITION' => 'NUTR',
        'LAB' => 'LAB',
        'PHYSIOTHERAPY' => 'PHYS',
        'COSMETIC' => 'COSM',
        'ADMIN' => 'ADMN'
    ];
    $prefix = $prefixes[$departmentType] ?? 'SVC';
    
    $year = date('y');
    $stmt = $pdo->prepare("
        SELECT service_code FROM services 
        WHERE service_code LIKE ? 
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute(["{$prefix}-{$year}-%"]);
    $last = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($last) {
        $parts = explode('-', $last['service_code']);
        $num = intval(end($parts)) + 1;
    } else {
        $num = 1;
    }
    
    return sprintf("%s-%s-%04d", $prefix, $year, $num);
}

/**
 * شارة التصنيف المحسنة
 */
function renderCategoryBadge($category) {
    $config = [
        'CONSULTATION' => ['#3498db', 'fa-stethoscope', 'استشارة', 'bg-primary'],
        'PROCEDURE' => ['#e74c3c', 'fa-syringe', 'إجراء', 'bg-danger'],
        'TEST' => ['#f39c12', 'fa-flask', 'فحص', 'bg-warning'],
        'TREATMENT' => ['#27ae60', 'fa-heart-pulse', 'علاج', 'bg-success'],
        'LAB' => ['#9b59b6', 'fa-microscope', 'مخبري', 'bg-purple']
    ];
    $c = $config[$category] ?? ['#95a5a6', 'fa-circle', $category, 'bg-secondary'];
    return "<span class='category-badge' style='background: {$c[0]}15; color: {$c[0]}; border-color: {$c[0]}30;'>
                <i class='fas {$c[1]} me-1'></i>{$c[2]}
            </span>";
}

/**
 * الحصول على أيقونة الخدمة (مع دعم الأيقونة المخصصة)
 */
function getServiceIcon($serviceIconCode, $serviceIconColor, $departmentType, $departmentIcon = null) {
    // إذا كانت الخدمة لها أيقونة مخصصة، نستخدمها
    if (!empty($serviceIconCode)) {
        return ['icon' => $serviceIconCode, 'color' => $serviceIconColor ?? '#667eea'];
    }
    
    // وإلا نستخدم أيقونة القسم
    $defaultColor = '#667eea';
    $icons = [
        'DENTAL' => ['icon' => 'fa-tooth', 'color' => '#4CAF50'],
        'DERMATOLOGY' => ['icon' => 'fa-user-doctor', 'color' => '#2196F3'],
        'NUTRITION' => ['icon' => 'fa-apple-whole', 'color' => '#FF9800'],
        'LAB' => ['icon' => 'fa-flask', 'color' => '#9C27B0'],
        'PHYSIOTHERAPY' => ['icon' => 'fa-heart-pulse', 'color' => '#F44336'],
        'COSMETIC' => ['icon' => 'fa-syringe', 'color' => '#E91E63'],
        'ADMIN' => ['icon' => 'fa-users-gear', 'color' => '#607D8B'],
        'GYNECOLOGY' => ['icon' => 'fa-person-pregnant', 'color' => '#E91E63']
    ];
    
    $iconData = $icons[$departmentType] ?? ['icon' => 'fa-procedures', 'color' => $defaultColor];
    
    // إذا كان القسم له أيقونة مخصصة
    if (!empty($departmentIcon) && strpos($departmentIcon, 'fa-') === 0) {
        $iconData['icon'] = $departmentIcon;
    }
    
    return $iconData;
}

/**
 * دالة جلب جميع الأيقونات المتاحة
 */
function getAvailableIcons() {
    return [
        // أيقونات الأسنان
        ['code' => 'fa-tooth', 'name_ar' => 'سن', 'color' => '#4CAF50', 'category' => 'dental'],
        ['code' => 'fa-syringe', 'name_ar' => 'حقنة', 'color' => '#2196F3', 'category' => 'dental'],
        ['code' => 'fa-crown', 'name_ar' => 'تاج', 'color' => '#FFC107', 'category' => 'dental'],
        ['code' => 'fa-teeth', 'name_ar' => 'أسنان', 'color' => '#00BCD4', 'category' => 'dental'],
        ['code' => 'fa-teeth-open', 'name_ar' => 'أسنان مفتوحة', 'color' => '#8BC34A', 'category' => 'dental'],
        
        // أيقونات الجلدية والليزر
        ['code' => 'fa-eye', 'name_ar' => 'عين', 'color' => '#9C27B0', 'category' => 'dermatology'],
        ['code' => 'fa-gem', 'name_ar' => 'جوهرة', 'color' => '#E91E63', 'category' => 'dermatology'],
        ['code' => 'fa-star', 'name_ar' => 'نجمة', 'color' => '#FF9800', 'category' => 'laser'],
        ['code' => 'fa-droplet', 'name_ar' => 'قطرة', 'color' => '#03A9F4', 'category' => 'dermatology'],
        ['code' => 'fa-spray-can', 'name_ar' => 'بخاخ', 'color' => '#795548', 'category' => 'dermatology'],
        ['code' => 'fa-face-smile', 'name_ar' => 'وجه مبتسم', 'color' => '#FF5722', 'category' => 'dermatology'],
        ['code' => 'fa-spa', 'name_ar' => 'سبا', 'color' => '#9C27B0', 'category' => 'laser'],
        ['code' => 'fa-lightbulb', 'name_ar' => 'مصباح', 'color' => '#FFC107', 'category' => 'laser'],
        
        // أيقونات التغذية
        ['code' => 'fa-apple-alt', 'name_ar' => 'تفاحة', 'color' => '#F44336', 'category' => 'nutrition'],
        ['code' => 'fa-carrot', 'name_ar' => 'جزر', 'color' => '#FF9800', 'category' => 'nutrition'],
        ['code' => 'fa-leaf', 'name_ar' => 'ورقة', 'color' => '#4CAF50', 'category' => 'nutrition'],
        ['code' => 'fa-heartbeat', 'name_ar' => 'نبض القلب', 'color' => '#F44336', 'category' => 'nutrition'],
        ['code' => 'fa-chart-line', 'name_ar' => 'رسم بياني', 'color' => '#2196F3', 'category' => 'nutrition'],
        ['code' => 'fa-weight-scale', 'name_ar' => 'وزن', 'color' => '#9C27B0', 'category' => 'nutrition'],
        
        // أيقونات عامة
        ['code' => 'fa-user-doctor', 'name_ar' => 'طبيب', 'color' => '#2196F3', 'category' => 'general'],
        ['code' => 'fa-stethoscope', 'name_ar' => 'سماعة', 'color' => '#607D8B', 'category' => 'general'],
        ['code' => 'fa-flask', 'name_ar' => 'دورق', 'color' => '#9C27B0', 'category' => 'general'],
        ['code' => 'fa-heart-pulse', 'name_ar' => 'نبض', 'color' => '#F44336', 'category' => 'general'],
        ['code' => 'fa-bone', 'name_ar' => 'عظمة', 'color' => '#FF9800', 'category' => 'general'],
        ['code' => 'fa-lungs', 'name_ar' => 'رئتين', 'color' => '#00BCD4', 'category' => 'general'],
        ['code' => 'fa-brain', 'name_ar' => 'دماغ', 'color' => '#E91E63', 'category' => 'general'],
        ['code' => 'fa-ear-deaf', 'name_ar' => 'أذن', 'color' => '#795548', 'category' => 'general'],
        ['code' => 'fa-hand', 'name_ar' => 'يد', 'color' => '#8BC34A', 'category' => 'general'],
        ['code' => 'fa-shoe-prints', 'name_ar' => 'قدم', 'color' => '#607D8B', 'category' => 'general'],

        // أيقونات العيادة النسائية
        ['code' => 'fa-person-pregnant', 'name_ar' => 'امرأة حامل', 'color' => '#E91E63', 'category' => 'gynecology'],
        ['code' => 'fa-baby', 'name_ar' => 'طفل', 'color' => '#F06292', 'category' => 'gynecology'],
        ['code' => 'fa-baby-carriage', 'name_ar' => 'عربة أطفال', 'color' => '#EC407A', 'category' => 'gynecology'],
        ['code' => 'fa-female', 'name_ar' => 'أنثى', 'color' => '#D81B60', 'category' => 'gynecology'],
        ['code' => 'fa-venus', 'name_ar' => 'زهرة', 'color' => '#C2185B', 'category' => 'gynecology'],
        ['code' => 'fa-heart', 'name_ar' => 'قلب', 'color' => '#E91E63', 'category' => 'gynecology'],
        ['code' => 'fa-ribbon', 'name_ar' => 'شريط', 'color' => '#AD1457', 'category' => 'gynecology'],
        ['code' => 'fa-stethoscope', 'name_ar' => 'سماعة', 'color' => '#880E4F', 'category' => 'gynecology'],
        ['code' => 'fa-hand-holding-medical', 'name_ar' => 'يد طبية', 'color' => '#F48FB1', 'category' => 'gynecology'],
        ['code' => 'fa-briefcase-medical', 'name_ar' => 'حقيبة طبية', 'color' => '#F8BBD0', 'category' => 'gynecology'],
        ['code' => 'fa-dna', 'name_ar' => 'DNA', 'color' => '#CE93D8', 'category' => 'gynecology'],
        ['code' => 'fa-vial', 'name_ar' => 'أنبوب', 'color' => '#BA68C8', 'category' => 'gynecology'],
    ];
}

/**
 * دالة عرض قائمة اختيار الأيقونة
 */
function renderIconSelector($selectedIconCode = 'fa-tooth', $selectedIconColor = '#4CAF50', $selectedIconName = 'سن') {
    $icons = getAvailableIcons();
    
    // تجميع الأيقونات حسب التصنيف
    $categorizedIcons = [];
    foreach ($icons as $icon) {
        $cat = $icon['category'];
        if (!isset($categorizedIcons[$cat])) {
            $categorizedIcons[$cat] = [];
        }
        $categorizedIcons[$cat][] = $icon;
    }
    
    // أسماء التصنيفات
    $categoryNames = [
        'dental' => ['name' => 'إجراءات الأسنان', 'icon' => 'fa-tooth'],
        'dermatology' => ['name' => 'إجراءات الجلدية', 'icon' => 'fa-face-smile'],
        'laser' => ['name' => 'إجراءات الليزر', 'icon' => 'fa-lightbulb'],
        'nutrition' => ['name' => 'إجراءات التغذية', 'icon' => 'fa-apple-alt'],
        'general' => ['name' => 'أيقونات عامة', 'icon' => 'fa-icons']
    ];
    
    ob_start();
    ?>
    <div class="icon-selector-wrapper" data-selected-code="<?php echo htmlspecialchars($selectedIconCode); ?>" data-selected-color="<?php echo htmlspecialchars($selectedIconColor); ?>">
        <label class="form-label fw-semibold">
            <i class="fas fa-icons text-primary me-1"></i>
            أيقونة الخدمة
        </label>
        
        <div class="icon-selector-display" onclick="toggleIconDropdown(this)">
            <div class="d-flex align-items-center gap-3">
                <div class="selected-icon-preview" style="background: <?php echo htmlspecialchars($selectedIconColor); ?>15;">
                    <i class="fas <?php echo htmlspecialchars($selectedIconCode); ?>" style="color: <?php echo htmlspecialchars($selectedIconColor); ?>;"></i>
                </div>
                <div>
                    <div class="fw-semibold"><?php echo htmlspecialchars($selectedIconName); ?></div>
                    <small class="text-muted"><?php echo htmlspecialchars($selectedIconCode); ?></small>
                </div>
            </div>
            <i class="fas fa-chevron-down text-muted"></i>
        </div>
        
        <input type="hidden" name="service_icon_code" id="serviceIconCode" value="<?php echo htmlspecialchars($selectedIconCode); ?>">
        <input type="hidden" name="service_icon_color" id="serviceIconColor" value="<?php echo htmlspecialchars($selectedIconColor); ?>">
        <input type="hidden" name="service_icon_name" id="serviceIconName" value="<?php echo htmlspecialchars($selectedIconName); ?>">
        
        <div class="icon-dropdown-menu">
            <div class="icon-search-wrapper">
                <i class="fas fa-search"></i>
                <input type="text" class="icon-search-input" placeholder="ابحث عن أيقونة...">
            </div>
            
            <div class="icon-categories">
                <?php foreach ($categorizedIcons as $catKey => $catIcons): ?>
                    <?php $catInfo = $categoryNames[$catKey] ?? ['name' => ucfirst($catKey), 'icon' => 'fa-circle']; ?>
                    <div class="icon-category">
                        <div class="icon-category-header">
                            <i class="fas <?php echo $catInfo['icon']; ?>"></i>
                            <span><?php echo $catInfo['name']; ?></span>
                        </div>
                        <div class="icon-grid">
                            <?php foreach ($catIcons as $icon): ?>
                                <div class="icon-option <?php echo ($icon['code'] === $selectedIconCode) ? 'selected' : ''; ?>" 
                                     onclick="selectServiceIcon(this, '<?php echo $icon['code']; ?>', '<?php echo $icon['name_ar']; ?>', '<?php echo $icon['color']; ?>')"
                                     data-code="<?php echo $icon['code']; ?>"
                                     data-name="<?php echo $icon['name_ar']; ?>"
                                     data-color="<?php echo $icon['color']; ?>">
                                    <i class="fas <?php echo $icon['code']; ?>" style="color: <?php echo $icon['color']; ?>;"></i>
                                    <span><?php echo $icon['name_ar']; ?></span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

// ============================================
// معالجة الطلبات (POST/GET Handlers)
// ============================================

// معالجة الإضافة
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'add' && hasPermission('services', 'allow_add')) {
    try {
        $data = [];
        foreach ($_POST as $k => $v) {
            $data[$k] = is_array($v) ? $v : trim($v);
        }
        
        // تنظيف الحقول الرقمية
        $cleanedPrice = 0;
        if (isset($data['price']) && $data['price'] !== '') {
            $cleanedPrice = cleanPrice($data['price']);
        }
        
        $procedureDuration = isset($data['procedure_duration']) && $data['procedure_duration'] !== '' ? (int)cleanPrice($data['procedure_duration']) : 30;
        $recoveryInterval = isset($data['recovery_interval']) && $data['recovery_interval'] !== '' ? (int)cleanPrice($data['recovery_interval']) : 5;
        $followupDays = isset($data['followup_days']) && $data['followup_days'] !== '' ? (int)cleanPrice($data['followup_days']) : null;
        $reminderDays = isset($data['reminder_days']) && $data['reminder_days'] !== '' ? (int)cleanPrice($data['reminder_days']) : null;
        
        // التحقق من الحقول المطلوبة
        if (empty($data['service_name_ar'])) {
            throw new Exception('يرجى إدخال اسم الخدمة بالعربية');
        }
        if (empty($data['department_id'])) {
            throw new Exception('يرجى اختيار القسم');
        }
        // يُسمح بالسعر صفر (خدمات موعد مجانية) ويُرفض فقط أي رقم سالب
        if ($cleanedPrice < 0) {
            throw new Exception('يرجى إدخال سعر صحيح للخدمة (يمكن إدخال 0)');
        }
        
        // التحقق من التكرار
        $check = $pdo->prepare("SELECT id FROM services WHERE service_name_ar = ? AND department_id = ? AND is_active = 1");
        $check->execute([$data['service_name_ar'], $data['department_id']]);
        if ($check->fetch()) {
            throw new Exception('يوجد خدمة بنفس الاسم في هذا القسم');
        }
        
        // جلب نوع القسم لتوليد الرمز
        $deptStmt = $pdo->prepare("SELECT department_type FROM departments WHERE id = ?");
        $deptStmt->execute([$data['department_id']]);
        $dept = $deptStmt->fetch(PDO::FETCH_ASSOC);
        
        $serviceCode = generateServiceCode($pdo, $dept['department_type'] ?? '');
        
        // بدء المعاملة
        $pdo->beginTransaction();
        
        $stmt = $pdo->prepare("
            INSERT INTO services (
                service_code, service_name, service_name_ar, description, description_ar,
                department_id, service_category, price, currency, is_active,
                procedure_duration, recovery_interval,
                requires_followup, followup_days, reminder_days, auto_schedule, followup_template,
                service_icon_code, service_icon_color,
                created_by, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        
        $stmt->execute([
            $serviceCode,
            $data['service_name'] ?? $data['service_name_ar'],
            $data['service_name_ar'],
            $data['description'] ?? null,
            $data['description_ar'] ?? null,
            $data['department_id'],
            $data['service_category'] ?? 'PROCEDURE',
            $cleanedPrice,
            $data['currency'] ?? 'USD',
            1,
            max(0, $procedureDuration),
            max(0, $recoveryInterval),
            isset($data['requires_followup']) ? 1 : 0,
            $followupDays,
            $reminderDays,
            isset($data['auto_schedule']) ? 1 : 1,
            $data['followup_template'] ?? null,
            $data['service_icon_code'] ?? null,
            $data['service_icon_color'] ?? null,
            $_SESSION['user_id']
        ]);
        
        $newId = $pdo->lastInsertId();
        
        // حفظ مواد الخدمة (مستهلكات الإجراء)
        if (function_exists('saveServiceMaterials')) {
            saveServiceMaterials($pdo, $newId, $_POST, $_SESSION['user_id']);
        }
        
        // تسجيل التدقيق
        $auditStmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, table_name, record_id, new_values, ip_address)
            VALUES (?, 'INSERT', 'services', ?, ?, ?)
        ");
        $auditStmt->execute([
            $_SESSION['user_id'],
            $newId,
            json_encode(['name_ar' => $data['service_name_ar'], 'code' => $serviceCode, 'price' => $cleanedPrice], JSON_UNESCAPED_UNICODE),
            $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
        
        $pdo->commit();
        
        $redirectUrl = "services.php?action=view&id={$newId}&msg=success";
        if ($departmentId > 0) {
            $redirectUrl .= "&department_id={$departmentId}";
        }
        header("Location: {$redirectUrl}");
        exit;
        
    } catch (Exception $e) {
        // التحقق من وجود معاملة نشطة قبل محاولة التراجع
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = '❌ ';
        $messageType = 'danger';
        error_log("Service Add Error: " . $e->getMessage());
    }
}

// معالجة التعديل
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'edit' && hasPermission('services', 'allow_edit') && $serviceId > 0) {
    try {
        $data = [];
        foreach ($_POST as $k => $v) {
            $data[$k] = is_array($v) ? $v : trim($v);
        }
        
        // تنظيف الحقول الرقمية
        $cleanedPrice = isset($data['price']) && $data['price'] !== '' ? cleanPrice($data['price']) : 0;
        $procedureDuration = isset($data['procedure_duration']) && $data['procedure_duration'] !== '' ? (int)cleanPrice($data['procedure_duration']) : 30;
        $recoveryInterval = isset($data['recovery_interval']) && $data['recovery_interval'] !== '' ? (int)cleanPrice($data['recovery_interval']) : 5;
        $followupDays = isset($data['followup_days']) && $data['followup_days'] !== '' ? (int)cleanPrice($data['followup_days']) : null;
        $reminderDays = isset($data['reminder_days']) && $data['reminder_days'] !== '' ? (int)cleanPrice($data['reminder_days']) : null;
        
        if (empty($data['service_name_ar'])) {
            throw new Exception('يرجى إدخال اسم الخدمة بالعربية');
        }
        if (empty($data['department_id'])) {
            throw new Exception('يرجى اختيار القسم');
        }
        // يُسمح بالسعر صفر (خدمات موعد مجانية) ويُرفض فقط أي رقم سالب
        if ($cleanedPrice < 0) {
            throw new Exception('يرجى إدخال سعر صحيح للخدمة (يمكن إدخال 0)');
        }
        
        // جلب البيانات القديمة
        $oldData = getServiceById($pdo, $serviceId);
        if (!$oldData) throw new Exception('الخدمة غير موجودة');
        
        // التحقق من التكرار (باستثناء الخدمة الحالية)
        $check = $pdo->prepare("SELECT id FROM services WHERE service_name_ar = ? AND department_id = ? AND id != ? AND is_active = 1");
        $check->execute([$data['service_name_ar'], $data['department_id'], $serviceId]);
        if ($check->fetch()) {
            throw new Exception('يوجد خدمة بنفس الاسم في هذا القسم');
        }
        
        // بدء المعاملة
        $pdo->beginTransaction();
        
        $stmt = $pdo->prepare("
            UPDATE services SET 
                service_name = ?, service_name_ar = ?, 
                description = ?, description_ar = ?,
                department_id = ?, service_category = ?, price = ?, currency = ?,
                procedure_duration = ?, recovery_interval = ?,
                requires_followup = ?, followup_days = ?, reminder_days = ?, 
                auto_schedule = ?, followup_template = ?,
                service_icon_code = ?, service_icon_color = ?,
                updated_at = NOW()
            WHERE id = ?
        ");
        
        $stmt->execute([
            $data['service_name'] ?? $data['service_name_ar'],
            $data['service_name_ar'],
            $data['description'] ?? null,
            $data['description_ar'] ?? null,
            $data['department_id'],
            $data['service_category'] ?? 'PROCEDURE',
            $cleanedPrice,
            $data['currency'] ?? 'USD',
            max(0, $procedureDuration),
            max(0, $recoveryInterval),
            isset($data['requires_followup']) ? 1 : 0,
            $followupDays,
            $reminderDays,
            isset($data['auto_schedule']) ? 1 : 1,
            $data['followup_template'] ?? null,
            $data['service_icon_code'] ?? null,
            $data['service_icon_color'] ?? null,
            $serviceId
        ]);
        
        // إعادة بناء مواد الخدمة (حذف القديم وإعادة الإدراج)
        $pdo->prepare("DELETE FROM service_materials WHERE service_id = ?")->execute([$serviceId]);
        if (function_exists('saveServiceMaterials')) {
            saveServiceMaterials($pdo, $serviceId, $_POST, $_SESSION['user_id']);
        }
        
        // تسجيل التدقيق
        $auditStmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address)
            VALUES (?, 'UPDATE', 'services', ?, ?, ?, ?)
        ");
        $auditStmt->execute([
            $_SESSION['user_id'],
            $serviceId,
            json_encode($oldData, JSON_UNESCAPED_UNICODE),
            json_encode(['name_ar' => $data['service_name_ar'], 'price' => $cleanedPrice], JSON_UNESCAPED_UNICODE),
            $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
        
        $pdo->commit();
        
        $redirectUrl = "services.php?action=view&id={$serviceId}&msg=updated";
        $newDeptId = (int)($data['department_id'] ?? 0);
        if ($newDeptId > 0) {
            $redirectUrl .= "&department_id={$newDeptId}";
        }
        header("Location: {$redirectUrl}");
        exit;
        
    } catch (Exception $e) {
        // التحقق من وجود معاملة نشطة قبل محاولة التراجع
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = '❌ ';
        $messageType = 'danger';
        error_log("Service Update Error: " . $e->getMessage());
    }
}

// معالجة الحذف
if (($action === 'delete' || (isset($_GET['action']) && $_GET['action'] === 'delete')) && hasPermission('services', 'allow_delete') && $serviceId > 0) {
    try {
        $sid = (int)($serviceId ?: $_GET['id']);
        
        // لا يُمنع الحذف إلا عند الاستخدام في موعد أو فاتورة؛ باقي الارتباطات لا تمنعه
        $checks = [
            ['table' => 'appointments', 'label' => 'مواعيد']
        ];
        
        foreach ($checks as $c) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$c['table']} WHERE service_id = ?");
            $stmt->execute([$sid]);
            if ($stmt->fetchColumn() > 0) {
                throw new Exception("لا يمكن الحذف لوجود {$c['label']} مرتبطة");
            }
        }
        
        // الاستخدام في فاتورة سابقة يمنع الحذف (وإن كانت الفاتورة تحتفظ بوصف الخدمة)
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoice_items WHERE service_id = ?");
        $stmt->execute([$sid]);
        if ($stmt->fetchColumn() > 0) {
            $redirectUrl = "services.php?msg=service_in_use&type=warning";
            if ($departmentId > 0) {
                $redirectUrl .= "&department_id={$departmentId}";
            }
            header("Location: {$redirectUrl}");
            exit;
        }
        
        $oldData = getServiceById($pdo, $sid);
        if (!$oldData) throw new Exception('الخدمة غير موجودة');
        
        // بدء المعاملة
        $pdo->beginTransaction();
        
        $stmt = $pdo->prepare("DELETE FROM services WHERE id = ?");
        $stmt->execute([$sid]);
        
        $auditStmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, ip_address)
            VALUES (?, 'DELETE', 'services', ?, ?, ?)
        ");
        $auditStmt->execute([
            $_SESSION['user_id'],
            $sid,
            json_encode($oldData, JSON_UNESCAPED_UNICODE),
            $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
        
        $pdo->commit();
        
        $redirectUrl = "services.php?msg=deleted&type=success";
        if ($departmentId > 0) {
            $redirectUrl .= "&department_id={$departmentId}";
        }
        header("Location: {$redirectUrl}");
        exit;
        
    } catch (Exception $e) {
        // التحقق من وجود معاملة نشطة قبل محاولة التراجع
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $message = '❌ ' . $e->getMessage();
        $messageType = 'warning';
        error_log("Service Delete Error: " . $e->getMessage());
    }
}

// معالجة تبديل الحالة
if (isset($_GET['action']) && in_array($_GET['action'], ['activate', 'deactivate']) && hasPermission('services', 'allow_edit') && isset($_GET['id'])) {
    try {
        $sid = (int)$_GET['id'];
        $newStatus = ($_GET['action'] === 'activate') ? 1 : 0;
        
        $oldData = getServiceById($pdo, $sid);
        if (!$oldData) throw new Exception('الخدمة غير موجودة');
        
        $stmt = $pdo->prepare("UPDATE services SET is_active = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$newStatus, $sid]);
        
        $auditStmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address)
            VALUES (?, ?, 'services', ?, ?, ?, ?)
        ");
        $auditStmt->execute([
            $_SESSION['user_id'],
            $_GET['action'] === 'activate' ? 'ACTIVATE' : 'DEACTIVATE',
            $sid,
            json_encode(['is_active' => $oldData['is_active']], JSON_UNESCAPED_UNICODE),
            json_encode(['is_active' => $newStatus], JSON_UNESCAPED_UNICODE),
            $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
        
        // الحفاظ على فلتر القسم بعد التبديل
        $redirectUrl = "services.php?msg=" . ($newStatus ? 'activated' : 'deactivated') . "&type=success";
        if ($departmentId > 0) {
            $redirectUrl .= "&department_id={$departmentId}";
        }
        header("Location: {$redirectUrl}");
        exit;
        
    } catch (Exception $e) {
        $message = '❌ ';
        $messageType = 'danger';
    }
}

// ============================================
// تضمين الهيدر وبدء العرض
// ============================================
$clinic_info = getClinicInfo($pdo);
include '../../includes/header.php';

// جلب الأقسام للفلتر
$departmentsList = getAllDepartments($pdo);
$selectedDepartmentId = $departmentId;
$selectedDepartment = null;
foreach ($departmentsList as $d) {
    if ($d['id'] == $selectedDepartmentId) {
        $selectedDepartment = $d;
        break;
    }
}
?>



<div class="container-fluid py-4">
    
    <!-- رسائل التنبيه -->
    <?php 
    $alertMsg = $_GET['msg'] ?? $message;
    $alertType = $_GET['type'] ?? $messageType;
    if ($alertMsg):
        $icons = ['success' => 'check-circle', 'danger' => 'exclamation-triangle', 'warning' => 'exclamation-circle'];
    ?>
        <div class="alert alert-<?php echo htmlspecialchars($alertType); ?> alert-dismissible fade show shadow-sm border-0 fade-in-up" 
             role="alert">
            <div class="d-flex align-items-center">
                <i class="fas fa-<?php echo $icons[$alertType] ?? 'info-circle'; ?> fa-2x me-3"></i>
                <div class="flex-grow-1">
                    <?php 
                    $msgs = [
                        'success' => '✅ تم إضافة الخدمة بنجاح',
                        'updated' => '✅ تم تحديث الخدمة بنجاح',
                        'deleted' => '✅ تم حذف الخدمة بنجاح',
                        'activated' => '✅ تم تفعيل الخدمة',
                        'deactivated' => '✅ تم إيقاف الخدمة',
                        'service_in_use' => '⚠️ لا يمكن حذف الخدمة لأنها مستخدمة في فواتير سابقة. يمكنك إيقافها بدلاً من ذلك.'
                    ];
                    echo '<strong>' . htmlspecialchars($msgs[$alertMsg] ?? $alertMsg) . '</strong>';
                    ?>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        </div>
    <?php endif; ?>

    <!-- منتقي القسم (Department Selector) -->
    <?php if (count($departmentsList) > 1): ?>
    <div class="filter-card fade-in-up">
        <div class="d-flex align-items-center gap-3 flex-wrap justify-content-between">
            <div class="d-flex align-items-center gap-3 flex-wrap">
                <i class="fas fa-building fa-lg"></i>
                <span class="fw-bold">اختر القسم:</span>
                <div class="d-flex gap-2 flex-wrap department-selector">
                    <a href="?action=list" class="btn btn-light <?php echo !$selectedDepartmentId ? 'active' : ''; ?>">
                        <i class="fas fa-globe"></i>
                        <span>جميع الأقسام</span>
                    </a>
                    <?php foreach ($departmentsList as $d): ?>
                        <a href="?action=list&department_id=<?php echo $d['id']; ?>" 
                           class="btn btn-light <?php echo $selectedDepartmentId == $d['id'] ? 'active' : ''; ?>">
                            <i class="fas <?php echo !empty($d['department_icon']) ? $d['department_icon'] : 'fa-building'; ?>"></i>
                            <span><?php echo htmlspecialchars($d['department_name']); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php if ($selectedDepartment): ?>
                <div class="btn btn-light active">
                    <i class="fas fa-chart-line"></i>
                    <span>إحصائيات: <?php echo htmlspecialchars($selectedDepartment['department_name']); ?></span>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- رأس الصفحة -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2>
                    <i class="fas fa-procedures me-2"></i>إدارة الخدمات الطبية
                    <?php if ($selectedDepartment): ?>
                        <small class="fs-6 text-muted">- <?php echo htmlspecialchars($selectedDepartment['department_name']); ?></small>
                    <?php endif; ?>
                </h2>
                <p class="mb-0 small">عرض وتحديث الخدمات الطبية المقدمة في المركز</p>
            </div>
            <div class="d-flex gap-2">
                <?php if ($action !== 'list'): ?>
                    <a href="services.php<?php echo $selectedDepartmentId ? '?department_id=' . $selectedDepartmentId : ''; ?>" class="btn btn-light">
                        <i class="fas fa-arrow-right me-2"></i>العودة للقائمة
                    </a>
                <?php endif; ?>
                <?php if (hasPermission('services', 'allow_add') && $action === 'list'): ?>
                    <a href="?action=add<?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" class="btn btn-light">
                        <i class="fas fa-plus me-2"></i>خدمة جديدة
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- عرض القائمة (List View) -->
    <!-- ========================================== -->
    <?php if ($action === 'list'): 
        $departments = getDepartmentsServices($pdo, $selectedDepartmentId);
        $stats = getServicesStatsByDepartment($pdo, $selectedDepartmentId);
    ?>
        
        <!-- شريط البحث والتصفية -->
        <div class="filter-card fade-in-up no-print">
            <form method="GET">
                <input type="hidden" name="action" value="list">
                <?php if ($selectedDepartmentId): ?>
                    <input type="hidden" name="department_id" value="<?php echo $selectedDepartmentId; ?>">
                <?php endif; ?>
                <div class="filter-group">
                    <div class="filter-item">
                        <label class="filter-label"><i class="fas fa-search"></i> بحث</label>
                        <input type="text" name="search" class="filter-input" 
                               placeholder="اسم الخدمة، الرمز، الوصف..." 
                               value="<?php echo htmlspecialchars($search); ?>">
                    </div>
                    <div class="filter-item">
                        <label class="filter-label"><i class="fas fa-filter"></i> تصفية حسب القسم</label>
                        <select name="department_id" class="filter-input" onchange="this.form.submit()">
                            <option value="">جميع الأقسام</option>
                            <?php foreach ($departments as $d): ?>
                                <option value="<?php echo $d['id']; ?>" <?php echo $departmentId == $d['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($d['department_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-item">
                        <button type="submit" class="btn btn-primary-custom">
                            <i class="fas fa-search me-1"></i>تطبيق البحث
                        </button>
                    </div>
                </div>
            </form>
        </div>
        
        <!-- بطاقات الإحصائيات -->
        <div class="stats-grid mb-4">
            <div class="stat-card fade-in-up">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-muted mb-2 small fw-semibold">إجمالي الخدمات</h6>
                        <h3 class="mb-0 fw-bold display-6"><?php echo number_format($stats['total'] ?? 0); ?></h3>
                    </div>
                    <div class="stats-icon primary">
                        <i class="fas fa-list-ul"></i>
                    </div>
                </div>
            </div>
            <div class="stat-card fade-in-up">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-muted mb-2 small fw-semibold">الخدمات النشطة</h6>
                        <h3 class="mb-0 fw-bold display-6 text-success"><?php echo number_format($stats['active'] ?? 0); ?></h3>
                    </div>
                    <div class="stats-icon success">
                        <i class="fas fa-check-circle"></i>
                    </div>
                </div>
            </div>
            <div class="stat-card fade-in-up">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <h6 class="text-muted mb-2 small fw-semibold">تتطلب متابعة</h6>
                        <h3 class="mb-0 fw-bold display-6 text-info"><?php echo number_format($stats['with_followup'] ?? 0); ?></h3>
                    </div>
                    <div class="stats-icon warning">
                        <i class="fas fa-calendar-check"></i>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- قائمة الخدمات -->
        <?php 
        $services = getAllServices($pdo, [
            'search' => $search,
            'department_id' => $departmentId ?: $selectedDepartmentId,
            'status' => $statusFilter
        ]);
        ?>
        
        <?php if (empty($services)): ?>
            <div class="empty-state fade-in-up">
                <i class="fas fa-procedures"></i>
                <h5 class="text-muted mb-3">لا توجد خدمات مطابقة</h5>
                <p class="text-muted mb-4">جرب تعديل معايير البحث أو أضف خدمة جديدة</p>
                <?php if (hasPermission('services', 'allow_add')): ?>
                    <a href="?action=add<?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" class="btn-primary-custom btn-lg">
                        <i class="fas fa-plus me-2"></i>إضافة خدمة جديدة
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="role-grid">
                <?php foreach ($services as $svc): 
                    $iconData = getServiceIcon(
                        $svc['service_icon_code'] ?? null, 
                        $svc['service_icon_color'] ?? null, 
                        $svc['department_type'], 
                        $svc['department_icon'] ?? null
                    );
                    $icon = $iconData['icon'];
                    $iconColor = $iconData['color'];
                ?>
                    <div class="role-card" onclick="window.location.href='?action=view&id=<?php echo (int)$svc['id']; ?><?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>'">
                            <div class="role-card-header">
                                <div class="role-icon-box">
                                    <i class="fas <?php echo htmlspecialchars($icon); ?>" style="color:<?php echo htmlspecialchars($iconColor); ?>;"></i>
                                </div>
                                <div class="role-name-text"><?php echo htmlspecialchars(mb_strimwidth($svc['service_name_ar'], 0, 45, '...')); ?></div>
                                <div class="role-key-text"><?php echo htmlspecialchars($svc['service_code']); ?></div>
                            </div>
                            <div class="role-card-body">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <div>
                                        <span class="service-price"><?php echo formatCurrency($svc['price'], $svc['currency'] ?? 'USD'); ?></span>
                                    </div>
                                    <span class="system-badge <?php echo $svc['is_active'] ? 'active' : 'inactive'; ?>">
                                        <?php echo $svc['is_active'] ? 'نشط' : 'غير نشط'; ?>
                                    </span>
                                </div>
                                <div class="role-desc small mb-2">
                                    <i class="fas fa-building me-1 text-primary"></i> <?php echo htmlspecialchars(mb_strimwidth($svc['department_name'], 0, 25, '...')); ?>
                                    <?php if (!empty($svc['service_name']) && $svc['service_name'] !== $svc['service_name_ar']): ?>
                                    <span class="mx-1">•</span> <?php echo htmlspecialchars(mb_strimwidth($svc['service_name'], 0, 25, '...')); ?>
                                    <?php endif; ?>
                                </div>
                                <div class="role-stats">
                                    <div class="role-stat-item"><i class="fas fa-hourglass-half me-1 text-primary"></i><?php echo (int)$svc['procedure_duration']; ?> د</div>
                                    <?php if ($svc['recovery_interval'] > 0): ?>
                                    <div class="role-stat-item"><i class="fas fa-bed me-1 text-success"></i><?php echo (int)$svc['recovery_interval']; ?> أ</div>
                                    <?php endif; ?>
                                    <div class="role-stat-item"><?php echo renderCategoryBadge($svc['service_category']); ?></div>
                                </div>
                                <div class="mb-2">
                                    <?php echo renderFollowupBadges($svc['requires_followup'], $svc['followup_days'], $svc['reminder_days']); ?>
                                </div>
                                <?php if (!empty($svc['description_ar'])): ?>
                                <p class="role-desc small mb-0 text-muted"><?php echo htmlspecialchars(mb_strimwidth($svc['description_ar'], 0, 80, '...')); ?></p>
                                <?php endif; ?>
                            </div>
                            <div class="role-actions" onclick="event.stopPropagation()">
                                <a href="?action=view&id=<?php echo (int)$svc['id']; ?><?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" class="action-btn view-btn" title="عرض"><i class="fas fa-eye"></i></a>
                                <?php if (hasPermission('services', 'allow_edit')): ?>
                                    <a href="?action=edit&id=<?php echo (int)$svc['id']; ?><?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" class="action-btn edit-btn" title="تعديل"><i class="fas fa-edit"></i></a>
                                    <a href="?action=<?php echo $svc['is_active'] ? 'deactivate' : 'activate'; ?>&id=<?php echo (int)$svc['id']; ?><?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" class="action-btn" onclick="return confirm('هل تريد <?php echo $svc['is_active'] ? 'إيقاف' : 'تفعيل'; ?> هذه الخدمة؟')" title="<?php echo $svc['is_active'] ? 'إيقاف' : 'تفعيل'; ?>"><i class="fas fa-<?php echo $svc['is_active'] ? 'pause' : 'play'; ?>"></i></a>
                                <?php endif; ?>
                                <?php if (hasPermission('services', 'allow_delete')): ?>
                                    <button onclick="confirmDelete(<?php echo (int)$svc['id']; ?>, '<?php echo addslashes(htmlspecialchars($svc['service_name_ar'])); ?>', <?php echo $selectedDepartmentId ?: 0; ?>)" class="action-btn delete-btn" title="حذف"><i class="fas fa-trash-alt"></i></button>
                                <?php endif; ?>
                            </div>
                        </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    <!-- ========================================== -->
    <!-- نموذج الإضافة (Add Form) -->
    <!-- ========================================== -->
    <?php elseif ($action === 'add' && hasPermission('services', 'allow_add')): 
        $departments = getDepartmentsServices($pdo, 0);
        $defaultIcon = 'fa-tooth';
        $defaultColor = '#4CAF50';
        $defaultIconName = 'سن';
        $inventoryItems = function_exists('getInventoryItemsForMaterials') ? getInventoryItemsForMaterials($pdo) : [];
        $serviceMaterials = [];
        
        if ($selectedDepartment) {
            $iconData = getServiceIcon(null, null, $selectedDepartment['department_type'], $selectedDepartment['department_icon']);
            $defaultIcon = $iconData['icon'];
            $defaultColor = $iconData['color'];
            
            $icons = getAvailableIcons();
            foreach ($icons as $icon) {
                if ($icon['code'] === $defaultIcon) {
                    $defaultIconName = $icon['name_ar'];
                    break;
                }
            }
        }
    ?>
        <div class="row justify-content-center fade-in-up">
            <div class="col-lg-9 col-xl-8">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="fas fa-plus-circle text-primary ms-2"></i>إضافة خدمة جديدة</h5>
                    </div>
                    <div class="card-item-body">
                            <?php if ($selectedDepartment): ?>
                                <small class="text-muted fs-6">- <?php echo htmlspecialchars($selectedDepartment['department_name']); ?></small>
                            <?php endif; ?>
                        </h5>
                        <p class="text-muted small mb-4">أدخل معلومات الخدمة الطبية الجديدة</p>
                        <form method="POST" action="?action=add<?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" class="needs-validation" novalidate>
                            <div class="row g-4">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-language text-primary me-1"></i>
                                        اسم الخدمة بالعربية <span class="text-danger">*</span>
                                    </label>
                                    <input type="text" class="form-control" name="service_name_ar" required 
                                           placeholder="مثال: قلع ضرس العقل"
                                           value="<?php echo htmlspecialchars($_POST['service_name_ar'] ?? ''); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-language text-primary me-1"></i>
                                        اسم الخدمة بالإنجليزية
                                    </label>
                                    <input type="text" class="form-control" name="service_name" dir="ltr"
                                           placeholder="Wisdom Tooth Extraction"
                                           value="<?php echo htmlspecialchars($_POST['service_name'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-building text-primary me-1"></i>
                                        القسم <span class="text-danger">*</span>
                                    </label>
                                    <select class="form-select" name="department_id" required id="departmentSelect" onchange="updateDefaultIcon(this.value)">
                                        <option value="">اختر القسم...</option>
                                        <?php foreach ($departments as $d): ?>
                                            <option value="<?php echo $d['id']; ?>" 
                                                    data-icon="<?php echo $d['department_icon'] ?? ''; ?>"
                                                    data-type="<?php echo $d['department_type']; ?>"
                                                    <?php echo ($_POST['department_id'] ?? $selectedDepartmentId) == $d['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($d['department_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if (empty($departments)): ?>
                                        <small class="text-danger">لا توجد أقسام. يرجى إضافة قسم أولاً.</small>
                                    <?php endif; ?>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-tag text-primary me-1"></i>
                                        تصنيف الخدمة <span class="text-danger">*</span>
                                    </label>
                                    <select class="form-select" name="service_category" required>
                                        <option value="CONSULTATION" <?php echo ($_POST['service_category'] ?? '') === 'CONSULTATION' ? 'selected' : ''; ?>>🩺 استشارة</option>
                                        <option value="PROCEDURE" <?php echo ($_POST['service_category'] ?? '') === 'PROCEDURE' ? 'selected' : ''; ?>>🔧 إجراء</option>
                                        <option value="TEST" <?php echo ($_POST['service_category'] ?? '') === 'TEST' ? 'selected' : ''; ?>>🧪 فحص</option>
                                        <option value="TREATMENT" <?php echo ($_POST['service_category'] ?? '') === 'TREATMENT' ? 'selected' : ''; ?>>💊 علاج</option>
                                        <option value="LAB" <?php echo ($_POST['service_category'] ?? '') === 'LAB' ? 'selected' : ''; ?>>🔬 مخبري</option>
                                    </select>
                                </div>
                                
                                <div class="col-12">
                                    <?php 
                                    $selectedIconCode = $_POST['service_icon_code'] ?? $defaultIcon;
                                    $selectedIconColor = $_POST['service_icon_color'] ?? $defaultColor;
                                    $selectedIconName = $_POST['service_icon_name'] ?? $defaultIconName;
                                    echo renderIconSelector($selectedIconCode, $selectedIconColor, $selectedIconName); 
                                    ?>
                                </div>
                                
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-dollar-sign text-primary me-1"></i>
                                        السعر <span class="text-danger">*</span>
                                    </label>
                                    <div class="input-group">
                                        <input type="text" class="form-control" name="price" required 
                                               placeholder="مثال: 150.00 أو 0 لخدمة مجانية"
                                               value="<?php echo htmlspecialchars($_POST['price'] ?? ''); ?>">
                                        <select class="form-select" name="currency" style="max-width: 80px;">
                                            <option value="USD" <?php echo ($_POST['currency'] ?? '') === 'USD' ? 'selected' : ''; ?>>$</option>
                                            <option value="SAR" <?php echo ($_POST['currency'] ?? '') === 'SAR' ? 'selected' : ''; ?>>ر.س</option>
                                            <option value="AED" <?php echo ($_POST['currency'] ?? '') === 'AED' ? 'selected' : ''; ?>>د.إ</option>
                                            <option value="EUR" <?php echo ($_POST['currency'] ?? '') === 'EUR' ? 'selected' : ''; ?>>€</option>
                                        </select>
                                    </div>
                                </div>
                                
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-clock text-primary me-1"></i>
                                        مدة الإجراء (دقيقة)
                                    </label>
                                    <input type="text" class="form-control" name="procedure_duration" 
                                           value="<?php echo htmlspecialchars($_POST['procedure_duration'] ?? '30'); ?>">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-bed text-primary me-1"></i>
                                        فترة التعافي (أيام)
                                    </label>
                                    <input type="text" class="form-control" name="recovery_interval" 
                                           value="<?php echo htmlspecialchars($_POST['recovery_interval'] ?? '5'); ?>">
                                </div>
                                
                                <div class="col-12">
                                    <div class="card border-0 bg-light rounded-4">
                                        <div class="card-body">
                                            <div class="form-check mb-3">
                                                <input class="form-check-input" type="checkbox" name="requires_followup" id="reqFollowup" value="1"
                                                       <?php echo isset($_POST['requires_followup']) ? 'checked' : ''; ?>>
                                                <label class="form-check-label fw-semibold" for="reqFollowup">
                                                    <i class="fas fa-calendar-check text-info me-2"></i>
                                                    هذه الخدمة تحتاج إلى متابعة
                                                </label>
                                            </div>
                                            
                                            <div id="followupSettings" class="row g-3 mt-2" style="display: <?php echo isset($_POST['requires_followup']) ? 'flex' : 'none'; ?>;">
                                                <div class="col-md-4">
                                                    <label class="form-label small">موعد المتابعة بعد</label>
                                                    <div class="input-group">
                                                        <input type="text" class="form-control" name="followup_days" 
                                                               value="<?php echo htmlspecialchars($_POST['followup_days'] ?? '14'); ?>">
                                                        <span class="input-group-text">يوم</span>
                                                    </div>
                                                </div>
                                                <div class="col-md-4">
                                                    <label class="form-label small">تذكير قبل الموعد</label>
                                                    <div class="input-group">
                                                        <input type="text" class="form-control" name="reminder_days" 
                                                               value="<?php echo htmlspecialchars($_POST['reminder_days'] ?? '2'); ?>">
                                                        <span class="input-group-text">يوم</span>
                                                    </div>
                                                </div>
                                                <div class="col-md-4">
                                                    <label class="form-label small">جدولة تلقائية</label>
                                                    <div class="form-check form-switch mt-2">
                                                        <input class="form-check-input" type="checkbox" name="auto_schedule" id="autoSched" value="1" checked>
                                                        <label class="form-check-label small" for="autoSched">إنشاء موعد تلقائي</label>
                                                    </div>
                                                </div>
                                                <div class="col-12">
                                                    <label class="form-label small">نموذج رسالة التذكير</label>
                                                    <textarea class="form-control form-control-sm" name="followup_template" rows="3" 
                                                              placeholder="{patient_name}، نذكركم بموعد المتابعة..."><?php echo htmlspecialchars($_POST['followup_template'] ?? "{patient_name}،\nنذكركم بموعد المتابعة بعد إجراء {service_name}.\nالموعد المقترح: {followup_date}"); ?></textarea>
                                                    <small class="text-muted">المتغيرات: {patient_name}, {service_name}, {followup_date}, {doctor_name}, {clinic_phone}</small>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="col-12">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-align-right text-primary me-1"></i>
                                        الوصف بالعربية
                                    </label>
                                    <textarea class="form-control" name="description_ar" rows="3" 
                                              placeholder="وصف مختصر للخدمة..."><?php echo htmlspecialchars($_POST['description_ar'] ?? ''); ?></textarea>
                                </div>
                                <div class="col-12">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-align-left text-primary me-1"></i>
                                        الوصف بالإنجليزية
                                    </label>
                                    <textarea class="form-control" name="description" rows="3" dir="ltr"
                                              placeholder="Brief service description..."><?php echo htmlspecialchars($_POST['description'] ?? ''); ?></textarea>
                                </div>
                                
                                <?php echo renderMaterialsCard(renderMaterialRow([], $inventoryItems)); ?>
                            </div>
                            
                            <div class="d-flex gap-3 mt-4 pt-3 border-top">
                                <button type="submit" class="btn-primary-custom px-5" <?php echo empty($departments) ? 'disabled' : ''; ?>>
                                    <i class="fas fa-save me-2"></i>حفظ الخدمة
                                </button>
<a href="services.php<?php echo $selectedDepartmentId ? '?department_id=' . $selectedDepartmentId : ''; ?>" class="btn-outline-custom px-4">
                                    <i class="fas fa-times me-2"></i>إلغاء
                                </a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

    <!-- ========================================== -->
    <!-- نموذج التعديل (Edit Form) -->
    <!-- ========================================== -->
    <?php elseif ($action === 'edit' && hasPermission('services', 'allow_edit') && $serviceId > 0): 
        $svc = getServiceById($pdo, $serviceId);
        if (!$svc): header("Location: services.php?msg=notfound&type=danger"); exit; endif;
        $departments = getDepartmentsServices($pdo, 0);
        
        $iconData = getServiceIcon(
            $svc['service_icon_code'] ?? null, 
            $svc['service_icon_color'] ?? null, 
            $svc['department_type'], 
            $svc['department_icon'] ?? null
        );
        $currentIcon = $iconData['icon'];
        $currentColor = $iconData['color'];
        
        $currentIconName = '';
        $icons = getAvailableIcons();
        foreach ($icons as $icon) {
            if ($icon['code'] === $currentIcon) {
                $currentIconName = $icon['name_ar'];
                break;
            }
        }
        $inventoryItems = function_exists('getInventoryItemsForMaterials') ? getInventoryItemsForMaterials($pdo) : [];
        $serviceMaterials = function_exists('getServiceMaterials') ? getServiceMaterials($pdo, $serviceId) : [];
    ?>
        <div class="row justify-content-center fade-in-up">
            <div class="col-lg-9 col-xl-8">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="fas fa-edit text-warning ms-2"></i>
                            تعديل الخدمة: <?php echo htmlspecialchars($svc['service_name_ar']); ?></h5>
                        <small class="text-muted">تحديث معلومات الخدمة الطبية</small>
                    </div>
                    <div class="card-item-body">
                        <form method="POST" action="?action=edit&id=<?php echo $serviceId; ?><?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" class="needs-validation" novalidate>
                            <div class="row g-4">
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-language text-primary me-1"></i>
                                        اسم الخدمة بالعربية <span class="text-danger">*</span>
                                    </label>
                                    <input type="text" class="form-control" name="service_name_ar" required 
                                           value="<?php echo htmlspecialchars($svc['service_name_ar']); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-language text-primary me-1"></i>
                                        اسم الخدمة بالإنجليزية
                                    </label>
                                    <input type="text" class="form-control" name="service_name" dir="ltr"
                                           value="<?php echo htmlspecialchars($svc['service_name'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-building text-primary me-1"></i>
                                        القسم <span class="text-danger">*</span>
                                    </label>
                                    <select class="form-select" name="department_id" required id="departmentSelect" onchange="updateDefaultIcon(this.value)">
                                        <option value="">اختر القسم...</option>
                                        <?php foreach ($departments as $d): ?>
                                            <option value="<?php echo $d['id']; ?>" 
                                                    data-icon="<?php echo $d['department_icon'] ?? ''; ?>"
                                                    data-type="<?php echo $d['department_type']; ?>"
                                                    <?php echo $svc['department_id'] == $d['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($d['department_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-tag text-primary me-1"></i>
                                        تصنيف الخدمة <span class="text-danger">*</span>
                                    </label>
                                    <select class="form-select" name="service_category" required>
                                        <option value="CONSULTATION" <?php echo $svc['service_category'] === 'CONSULTATION' ? 'selected' : ''; ?>>🩺 استشارة</option>
                                        <option value="PROCEDURE" <?php echo $svc['service_category'] === 'PROCEDURE' ? 'selected' : ''; ?>>🔧 إجراء</option>
                                        <option value="TEST" <?php echo $svc['service_category'] === 'TEST' ? 'selected' : ''; ?>>🧪 فحص</option>
                                        <option value="TREATMENT" <?php echo $svc['service_category'] === 'TREATMENT' ? 'selected' : ''; ?>>💊 علاج</option>
                                        <option value="LAB" <?php echo $svc['service_category'] === 'LAB' ? 'selected' : ''; ?>>🔬 مخبري</option>
                                    </select>
                                </div>
                                
                                <div class="col-12">
                                    <?php 
                                    $selectedIconCode = $svc['service_icon_code'] ?? $currentIcon;
                                    $selectedIconColor = $svc['service_icon_color'] ?? $currentColor;
                                    $selectedIconName = $currentIconName ?: 'سن';
                                    echo renderIconSelector($selectedIconCode, $selectedIconColor, $selectedIconName); 
                                    ?>
                                </div>
                                
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-dollar-sign text-primary me-1"></i>
                                        السعر <span class="text-danger">*</span>
                                    </label>
                                    <div class="input-group">
                                        <input type="text" class="form-control" name="price" required
                                               value="<?php echo htmlspecialchars($svc['price']); ?>">
                                        <select class="form-select" name="currency" style="max-width: 80px;">
                                            <option value="USD" <?php echo $svc['currency'] === 'USD' ? 'selected' : ''; ?>>$</option>
                                            <option value="SAR" <?php echo $svc['currency'] === 'SAR' ? 'selected' : ''; ?>>ر.س</option>
                                            <option value="AED" <?php echo $svc['currency'] === 'AED' ? 'selected' : ''; ?>>د.إ</option>
                                            <option value="EUR" <?php echo $svc['currency'] === 'EUR' ? 'selected' : ''; ?>>€</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-clock text-primary me-1"></i>
                                        مدة الإجراء (دقيقة)
                                    </label>
                                    <input type="text" class="form-control" name="procedure_duration" 
                                           value="<?php echo (int)$svc['procedure_duration']; ?>">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-bed text-primary me-1"></i>
                                        فترة التعافي (أيام)
                                    </label>
                                    <input type="text" class="form-control" name="recovery_interval" 
                                           value="<?php echo (int)$svc['recovery_interval']; ?>">
                                </div>
                                
                                <div class="col-12">
                                    <div class="card border-0 bg-light rounded-4">
                                        <div class="card-body">
                                            <div class="form-check mb-3">
                                                <input class="form-check-input" type="checkbox" name="requires_followup" id="reqFollowup" value="1"
                                                       <?php echo $svc['requires_followup'] ? 'checked' : ''; ?>>
                                                <label class="form-check-label fw-semibold" for="reqFollowup">
                                                    <i class="fas fa-calendar-check text-info me-2"></i>
                                                    هذه الخدمة تحتاج إلى متابعة
                                                </label>
                                            </div>
                                            
                                            <div id="followupSettings" class="row g-3 mt-2" style="display: <?php echo $svc['requires_followup'] ? 'flex' : 'none'; ?>;">
                                                <div class="col-md-4">
                                                    <label class="form-label small">موعد المتابعة بعد</label>
                                                    <div class="input-group">
                                                        <input type="text" class="form-control" name="followup_days" 
                                                               value="<?php echo (int)($svc['followup_days'] ?? 14); ?>">
                                                        <span class="input-group-text">يوم</span>
                                                    </div>
                                                </div>
                                                <div class="col-md-4">
                                                    <label class="form-label small">تذكير قبل الموعد</label>
                                                    <div class="input-group">
                                                        <input type="text" class="form-control" name="reminder_days" 
                                                               value="<?php echo (int)($svc['reminder_days'] ?? 2); ?>">
                                                        <span class="input-group-text">يوم</span>
                                                    </div>
                                                </div>
                                                <div class="col-md-4">
                                                    <label class="form-label small">جدولة تلقائية</label>
                                                    <div class="form-check form-switch mt-2">
                                                        <input class="form-check-input" type="checkbox" name="auto_schedule" id="autoSched" value="1"
                                                               <?php echo $svc['auto_schedule'] ? 'checked' : ''; ?>>
                                                        <label class="form-check-label small" for="autoSched">إنشاء موعد تلقائي</label>
                                                    </div>
                                                </div>
                                                <div class="col-12">
                                                    <label class="form-label small">نموذج رسالة التذكير</label>
                                                    <textarea class="form-control form-control-sm" name="followup_template" rows="3"><?php echo htmlspecialchars($svc['followup_template'] ?? ''); ?></textarea>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="col-12">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-align-right text-primary me-1"></i>
                                        الوصف بالعربية
                                    </label>
                                    <textarea class="form-control" name="description_ar" rows="3"><?php echo htmlspecialchars($svc['description_ar'] ?? ''); ?></textarea>
                                </div>
                                <div class="col-12">
                                    <label class="form-label fw-semibold">
                                        <i class="fas fa-align-left text-primary me-1"></i>
                                        الوصف بالإنجليزية
                                    </label>
                                    <textarea class="form-control" name="description" rows="3" dir="ltr"><?php echo htmlspecialchars($svc['description'] ?? ''); ?></textarea>
                                </div>
                                
                                <div class="col-12">
                                    <div class="alert alert-info mb-0 rounded-4">
                                        <i class="fas fa-info-circle me-2"></i>
                                        <strong>معلومات الخدمة:</strong>
                                        رمز الخدمة: <?php echo htmlspecialchars($svc['service_code']); ?> |
                                        القسم: <?php echo htmlspecialchars($svc['department_name'] ?? '-'); ?> |
                                        أضيف في: <?php echo date('Y-m-d', strtotime($svc['created_at'])); ?>
                                        <?php if ($svc['created_by_username']): ?>
                                            | بواسطة: <?php echo htmlspecialchars($svc['created_by_username']); ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                
                                <?php
                                $matRows = '';
                                if (!empty($serviceMaterials)) {
                                    foreach ($serviceMaterials as $sm) {
                                        $matRows .= renderMaterialRow($sm, $inventoryItems);
                                    }
                                } else {
                                    $matRows = renderMaterialRow([], $inventoryItems);
                                }
                                echo renderMaterialsCard($matRows);
                                ?>
                            </div>
                            
                            <div class="d-flex gap-3 mt-4 pt-3 border-top">
                                <button type="submit" class="btn-primary-custom px-5">
                                    <i class="fas fa-save me-2"></i>تحديث الخدمة
                                </button>
                                <a href="services.php?action=view&id=<?php echo $serviceId; ?><?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" class="btn-outline-custom px-4">
                                    <i class="fas fa-times me-2"></i>إلغاء
                                </a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

    <!-- ========================================== -->
    <!-- عرض التفاصيل (View Details) -->
    <!-- ========================================== -->
    <?php elseif ($action === 'view' && $serviceId > 0): 
        $svc = getServiceById($pdo, $serviceId);
        if (!$svc): header("Location: services.php?msg=notfound&type=danger"); exit; endif;
        $serviceMaterials = function_exists('getServiceMaterials') ? getServiceMaterials($pdo, $serviceId) : [];
        
        $usage = $pdo->prepare("
            SELECT 
                COUNT(DISTINCT vs.id) as visits,
                COUNT(DISTINCT a.id) as appointments,
                COUNT(DISTINCT vp.id) as procedures,
                COUNT(DISTINCT ii.id) as invoices
            FROM services s
            LEFT JOIN visit_services vs ON s.id = vs.service_id
            LEFT JOIN appointments a ON s.id = a.service_id  
            LEFT JOIN visit_procedures vp ON s.id = vp.service_id
            LEFT JOIN invoice_items ii ON s.id = ii.service_id
            WHERE s.id = ?
        ");
        $usage->execute([$serviceId]);
        $stats = $usage->fetch(PDO::FETCH_ASSOC);
        
        $iconData = getServiceIcon(
            $svc['service_icon_code'] ?? null, 
            $svc['service_icon_color'] ?? null, 
            $svc['department_type'], 
            $svc['department_icon'] ?? null
        );
        $icon = $iconData['icon'];
        $iconColor = $iconData['color'];
    ?>
        <div class="row justify-content-center fade-in-up">
            <div class="col-lg-9 col-xl-8">
                <div class="form-card role-card card-item">
                    <div class="card-item-body text-center">
                        <div class="service-icon-wrapper mx-auto mb-3" 
                             style="width: 80px; height: 80px; font-size: 2rem; background: linear-gradient(135deg, <?php echo htmlspecialchars($iconColor); ?>20 0%, <?php echo htmlspecialchars($iconColor); ?>10 100%);">
                            <i class="fas <?php echo htmlspecialchars($icon); ?>" style="color: <?php echo htmlspecialchars($iconColor); ?>;"></i>
                        </div>
                        <h4 class="fw-bold"><?php echo htmlspecialchars($svc['service_name_ar']); ?></h4>
                        <?php if (!empty($svc['service_name']) && $svc['service_name'] !== $svc['service_name_ar']): ?>
                            <p class="text-muted" dir="ltr"><?php echo htmlspecialchars($svc['service_name']); ?></p>
                            <?php endif; ?>
                            <div class="d-flex justify-content-center gap-2 flex-wrap">
                                <?php echo renderCategoryBadge($svc['service_category']); ?>
                                <span class="system-badge <?php echo $svc['is_active'] ? 'active' : 'inactive'; ?>">
                                    <i class="fas fa-<?php echo $svc['is_active'] ? 'check-circle' : 'times-circle'; ?> me-1"></i>
                                    <?php echo $svc['is_active'] ? 'نشط' : 'غير نشط'; ?>
                                </span>
                                <span class="system-badge info">
                                    <i class="fas fa-building me-1 text-primary"></i>
                                    <?php echo htmlspecialchars($svc['department_name']); ?>
                                </span>
                            </div>
                        </div>
                        
                        <div class="row g-4 mb-4">
                            <div class="col-md-4">
                                <div class="text-center p-4 rounded-4 bg-light">
                                    <i class="fas fa-tag fa-2x  mb-3"></i>
                                    <h3 class="fw-bold mb-1"><?php echo formatCurrency($svc['price'], $svc['currency']); ?></h3>
                                    <small class="text-muted">السعر</small>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="text-center p-4 rounded-4 bg-light">
                                    <i class="fas fa-clock fa-2x  mb-3"></i>
                                    <h3 class="fw-bold mb-1"><?php echo (int)$svc['procedure_duration']; ?> <small class="fs-6">دقيقة</small></h3>
                                    <small class="text-muted">مدة الإجراء</small>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="text-center p-4 rounded-4 bg-light">
                                    <i class="fas fa-bed fa-2x  mb-3"></i>
                                    <h3 class="fw-bold mb-1"><?php echo (int)$svc['recovery_interval']; ?> <small class="fs-6">أيام</small></h3>
                                    <small class="text-muted">فترة التعافي</small>
                                </div>
                            </div>
                        </div>
                        
                        <div class="row g-3 mb-4">
                            <div class="col-4">
                                <div class="text-center p-3 rounded-4 bg-gradient-light">
                                    <i class="fas fa-user-injured fa-2x text-primary mb-2"></i>
                                    <h4 class="fw-bold mb-0"><?php echo (int)($stats['visits'] ?? 0); ?></h4>
                                    <small class="text-muted">زيارة</small>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="text-center p-3 rounded-4 bg-gradient-light">
                                    <i class="fas fa-calendar-check fa-2x text-success mb-2"></i>
                                    <h4 class="fw-bold mb-0"><?php echo (int)($stats['appointments'] ?? 0); ?></h4>
                                    <small class="text-muted">موعد</small>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="text-center p-3 rounded-4 bg-gradient-light">
                                    <i class="fas fa-syringe fa-2x text-info mb-2"></i>
                                    <h4 class="fw-bold mb-0"><?php echo (int)($stats['procedures'] ?? 0); ?></h4>
                                    <small class="text-muted">إجراء</small>
                                </div>
                            </div>
                        </div>
                        
                        <?php if (!empty($svc['description_ar']) || !empty($svc['description'])): ?>
                        <div class="mb-4">
                            <h6 class="fw-bold text-muted mb-3">
                                <i class="fas fa-info-circle me-2 text-primary"></i>الوصف
                            </h6>
                            <?php if (!empty($svc['description_ar'])): ?>
                                <p class="mb-3 p-3 bg-light rounded-4"><?php echo nl2br(htmlspecialchars($svc['description_ar'])); ?></p>
                            <?php endif; ?>
                            <?php if (!empty($svc['description'])): ?>
                                <p class="text-muted small mb-0 p-3 bg-light rounded-4" dir="ltr"><?php echo nl2br(htmlspecialchars($svc['description'])); ?></p>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        
                        <?php if ($svc['requires_followup']): ?>
                        <div class="alert alert-info mb-4 rounded-4">
                            <h6 class="fw-bold mb-3">
                                <i class="fas fa-calendar-check me-2"></i>إعدادات المتابعة
                            </h6>
                            <div class="row small">
                                <div class="col-md-4 mb-2">
                                    <i class="fas fa-calendar-day me-2"></i>
                                    موعد المتابعة: بعد <strong><?php echo (int)$svc['followup_days']; ?></strong> يوم
                                </div>
                                <?php if ($svc['reminder_days']): ?>
                                    <div class="col-md-4 mb-2">
                                        <i class="fas fa-bell me-2"></i>
                                        التذكير: قبل <strong><?php echo (int)$svc['reminder_days']; ?></strong> أيام
                                    </div>
                                <?php endif; ?>
                                <div class="col-md-4 mb-2">
                                    <i class="fas fa-robot me-2"></i>
                                    الجدولة: <?php echo $svc['auto_schedule'] ? 'تلقائية ✅' : 'يدوية ❌'; ?>
                                </div>
                            </div>
                            <?php if (!empty($svc['followup_template'])): ?>
                                <details class="mt-3">
                                    <summary class="small text-primary fw-semibold">
                                        <i class="fas fa-envelope me-1"></i>عرض نموذج رسالة التذكير
                                    </summary>
                                    <pre class="small mt-2 mb-0 bg-white p-3 rounded-4 border"><?php echo htmlspecialchars($svc['followup_template']); ?></pre>
                                </details>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        
                        <?php if (!empty($serviceMaterials)): ?>
                        <div class="mb-4">
                            <h6 class="fw-bold text-muted mb-3">
                                <i class="fas fa-boxes me-2 text-primary"></i>المواد المستخدمة في هذا الإجراء
                            </h6>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>المادة</th>
                                            <th>النوع</th>
                                            <th class="text-center">الكمية</th>
                                            <th class="text-end">سعر الوحدة</th>
                                            <th class="text-end">الإجمالي</th>
                                            <th>من المستودع</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($serviceMaterials as $m): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($m['display_name'] ?: ($m['material_name_ar'] ?: 'مادة')); ?></td>
                                            <td><?php echo $m['inventory_item_id'] ? 'من المستودع' : 'مادة جديدة'; ?></td>
                                            <td class="text-center"><?php echo htmlspecialchars($m['quantity']); ?></td>
                                            <td class="text-end"><?php echo formatCurrency($m['unit_price'], 'USD'); ?></td>
                                            <td class="text-end"><?php echo formatCurrency($m['quantity'] * $m['unit_price'], 'USD'); ?></td>
                                            <td><?php echo !empty($m['item_code']) ? htmlspecialchars($m['item_code'] . ' (مخزون: ' . $m['current_stock'] . ')') : '<span class="text-muted">—</span>'; ?></td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                        <?php endif; ?>
                        
                        <div class="d-flex gap-3 justify-content-center pt-3 border-top">
                            <?php if (hasPermission('services', 'allow_edit')): ?>
                                <a href="?action=edit&id=<?php echo $serviceId; ?><?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" class="btn btn-warning px-4">
                                    <i class="fas fa-edit me-2"></i>تعديل
                                </a>
                                <a href="?action=<?php echo $svc['is_active'] ? 'deactivate' : 'activate'; ?>&id=<?php echo $serviceId; ?><?php echo $selectedDepartmentId ? '&department_id=' . $selectedDepartmentId : ''; ?>" 
                                   class="btn btn-outline-<?php echo $svc['is_active'] ? 'custom' : 'success'; ?> px-4"
                                   onclick="return confirm('هل تريد <?php echo $svc['is_active'] ? 'إيقاف' : 'تفعيل'; ?> هذه الخدمة؟')">
                                    <i class="fas fa-<?php echo $svc['is_active'] ? 'pause' : 'play'; ?> me-2"></i><?php echo $svc['is_active'] ? 'إيقاف' : 'تفعيل'; ?>
                                </a>
                            <?php endif; ?>
                            <?php if (hasPermission('services', 'allow_delete') && ($stats['invoices'] ?? 0) == 0 && ($stats['appointments'] ?? 0) == 0): ?>
                                <button onclick="confirmDelete(<?php echo $serviceId; ?>, '<?php echo addslashes(htmlspecialchars($svc['service_name_ar'])); ?>', <?php echo $selectedDepartmentId ?: 0; ?>)" 
                                        class="btn btn-outline-danger px-4">
                                    <i class="fas fa-trash-alt me-2"></i>حذف
                                </button>
                            <?php endif; ?>
                            <a href="services.php<?php echo $selectedDepartmentId ? '?department_id=' . $selectedDepartmentId : ''; ?>" class="btn-outline-custom px-4">
                                <i class="fas fa-arrow-right me-2"></i>العودة
                            </a>
                        </div>
                        
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

</div>


<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    // توحيد عرض وارتفاع أزرار الأقسام حسب أطول نص
    (function() {
        var deptBtns = document.querySelectorAll('.department-selector .btn');
        if (deptBtns.length > 1) {
            var maxW = 0, maxH = 0;
            deptBtns.forEach(function(b) {
                b.style.width = 'auto'; b.style.height = 'auto';
                var w = b.offsetWidth, h = b.offsetHeight;
                if (w > maxW) maxW = w; if (h > maxH) maxH = h;
            });
            deptBtns.forEach(function(b) { b.style.width = maxW + 'px'; b.style.height = maxH + 'px'; });
        }
    })();
    
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltipTriggerList.map(function(el) {
        return new bootstrap.Tooltip(el, { trigger: 'hover', placement: 'top' });
    });
    
    const followupCheck = document.getElementById('reqFollowup');
    const followupSettings = document.getElementById('followupSettings');
    if (followupCheck && followupSettings) {
        followupCheck.addEventListener('change', function() {
            followupSettings.style.display = this.checked ? 'flex' : 'none';
        });
    }
    
    const forms = document.querySelectorAll('.needs-validation');
    forms.forEach(form => {
        form.addEventListener('submit', function(e) {
            if (!form.checkValidity()) {
                e.preventDefault();
                e.stopPropagation();
            }
            form.classList.add('was-validated');
        });
    });
    
    window.confirmDelete = function(id, name, departmentId) {
        let url = `services.php?action=delete&id=${id}`;
        if (departmentId) url += `&department_id=${departmentId}`;
        // حل احتياطي إذا تعذّر تحميل SweetAlert2 (شبكة/مانع) يبقى الحذف ممكناً
        if (typeof Swal === 'undefined') {
            if (confirm('هل أنت متأكد من حذف الخدمة ' + name + '؟')) window.location.href = url;
            return;
        }
        Swal.fire({
            title: 'تأكيد الحذف',
            html: `هل أنت متأكد من حذف الخدمة <strong class="text-danger">${name}</strong>؟<br><span class="text-muted">لا يمكن التراجع عن هذا الإجراء!</span>`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            cancelButtonColor: '#3085d6',
            confirmButtonText: 'نعم، احذف',
            cancelButtonText: 'إلغاء',
            reverseButtons: true,
            customClass: {
                popup: 'rounded-4',
                title: 'fw-bold',
                confirmButton: 'btn btn-danger px-4',
                cancelButton: 'btn-outline-custom px-4'
            }
        }).then((result) => {
            if (result.isConfirmed) {
                window.location.href = url;
            }
        });
    };
    
    window.deleteEntity = function(type, id, name) {
        if (!confirm('هل أنت متأكد من حذف (' + name + ') نهائياً؟\n\nسيتم حذف جميع السجلات المرتبطة.\nلا يمكن التراجع عن هذا الإجراء!')) return;
        var fd = new FormData();
        fd.append('csrf_token', '<?php echo generateCSRFToken(); ?>');
        fd.append('entity_type', type);
        fd.append('entity_id', id);
        fetch('../data_previous/delete_handler.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(d => { if (d.success) { location.reload(); } else { alert(d.message); } })
        .catch(() => alert('حدث خطأ'));
    };
    
    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                entry.target.style.opacity = '1';
                entry.target.style.transform = 'translateY(0)';
                observer.unobserve(entry.target);
            }
        });
    }, { threshold: 0.1, rootMargin: '50px' });
    
    document.querySelectorAll('.fade-in-up').forEach(el => {
        el.style.opacity = '0';
        el.style.transform = 'translateY(20px)';
        el.style.transition = 'opacity 0.6s cubic-bezier(0.4, 0, 0.2, 1), transform 0.6s cubic-bezier(0.4, 0, 0.2, 1)';
        observer.observe(el);
    });
    
    const buttons = document.querySelectorAll('.action-btn, .btn');
    buttons.forEach(btn => {
        btn.addEventListener('click', function(e) {
            if (!this.classList.contains('no-ripple')) {
                let ripple = document.createElement('span');
                ripple.classList.add('ripple');
                this.appendChild(ripple);
                let x = e.clientX - e.target.offsetLeft;
                let y = e.clientY - e.target.offsetTop;
                ripple.style.left = `${x}px`;
                ripple.style.top = `${y}px`;
                setTimeout(() => {
                    ripple.remove();
                }, 600);
            }
        });
    });
});

function toggleIconDropdown(element) {
    const wrapper = element.closest('.icon-selector-wrapper');
    const dropdown = wrapper.querySelector('.icon-dropdown-menu');
    
    document.querySelectorAll('.icon-dropdown-menu').forEach(menu => {
        if (menu !== dropdown) {
            menu.classList.remove('show');
        }
    });
    
    dropdown.classList.toggle('show');
}

function selectServiceIcon(element, code, name, color) {
    const wrapper = element.closest('.icon-selector-wrapper');
    const display = wrapper.querySelector('.icon-selector-display');
    const codeInput = wrapper.querySelector('#serviceIconCode');
    const colorInput = wrapper.querySelector('#serviceIconColor');
    const nameInput = wrapper.querySelector('#serviceIconName');
    const dropdown = wrapper.querySelector('.icon-dropdown-menu');
    
    codeInput.value = code;
    colorInput.value = color;
    if (nameInput) nameInput.value = name;
    
    display.innerHTML = `
        <div class="d-flex align-items-center gap-3">
            <div class="selected-icon-preview" style="background: ${color}15;">
                <i class="fas ${code}" style="color: ${color};"></i>
            </div>
            <div>
                <div class="fw-semibold">${name}</div>
                <small class="text-muted">${code}</small>
            </div>
        </div>
        <i class="fas fa-chevron-down text-muted"></i>
    `;
    
    wrapper.querySelectorAll('.icon-option').forEach(opt => {
        opt.classList.remove('selected');
    });
    element.classList.add('selected');
    
    dropdown.classList.remove('show');
}

document.addEventListener('DOMContentLoaded', function() {
    const searchInputs = document.querySelectorAll('.icon-search-input');
    searchInputs.forEach(input => {
        input.addEventListener('input', function(e) {
            const searchTerm = e.target.value.toLowerCase();
            const wrapper = this.closest('.icon-selector-wrapper');
            const options = wrapper.querySelectorAll('.icon-option');
            const categories = wrapper.querySelectorAll('.icon-category');
            
            let hasVisibleInCategory = {};
            
            options.forEach(opt => {
                const name = opt.querySelector('span').textContent.toLowerCase();
                const code = opt.dataset.code.toLowerCase();
                const category = opt.closest('.icon-category');
                
                if (name.includes(searchTerm) || code.includes(searchTerm)) {
                    opt.style.display = 'flex';
                    if (category) {
                        hasVisibleInCategory[category] = true;
                    }
                } else {
                    opt.style.display = 'none';
                }
            });
            
            categories.forEach(cat => {
                const visibleOpts = cat.querySelectorAll('.icon-option[style*="display: flex"], .icon-option:not([style*="display: none"])');
                if (visibleOpts.length === 0) {
                    cat.style.display = 'none';
                } else {
                    cat.style.display = 'block';
                }
            });
        });
    });
    
    document.addEventListener('click', function(e) {
        if (!e.target.closest('.icon-selector-wrapper')) {
            document.querySelectorAll('.icon-dropdown-menu').forEach(menu => {
                menu.classList.remove('show');
            });
        }
    });
});

function updateDefaultIcon(departmentId) {
    const select = document.getElementById('departmentSelect');
    const selected = select.options[select.selectedIndex];
    if (!selected || !departmentId) return;

    const deptIcon = selected.getAttribute('data-icon');
    const deptType = selected.getAttribute('data-type');

    const defaults = {
        'DENTAL': { code: 'fa-tooth', name: 'سن', color: '#4CAF50' },
        'DERMATOLOGY': { code: 'fa-user-doctor', name: 'طبيب', color: '#2196F3' },
        'NUTRITION': { code: 'fa-apple-whole', name: 'تفاحة', color: '#FF9800' },
        'LAB': { code: 'fa-flask', name: 'دورق', color: '#9C27B0' },
        'PHYSIOTHERAPY': { code: 'fa-heart-pulse', name: 'نبض', color: '#F44336' },
        'COSMETIC': { code: 'fa-syringe', name: 'حقنة', color: '#E91E63' },
        'ADMIN': { code: 'fa-users-gear', name: 'إدارة', color: '#607D8B' }
    };

    let icon = defaults[deptType] || { code: 'fa-tooth', name: 'سن', color: '#4CAF50' };

    if (deptIcon && deptIcon.startsWith('fa-')) {
        icon.code = deptIcon;
        const availableIcons = document.querySelectorAll('.icon-option');
        for (const opt of availableIcons) {
            if (opt.dataset.code === deptIcon) {
                icon.name = opt.dataset.name;
                icon.color = opt.dataset.color;
                break;
            }
        }
    }

    const wrapper = document.querySelector('.icon-selector-wrapper');
    if (!wrapper) return;

    const display = wrapper.querySelector('.icon-selector-display');
    const codeInput = wrapper.querySelector('#serviceIconCode');
    const colorInput = wrapper.querySelector('#serviceIconColor');
    const nameInput = wrapper.querySelector('#serviceIconName');

    if (codeInput) codeInput.value = icon.code;
    if (colorInput) colorInput.value = icon.color;
    if (nameInput) nameInput.value = icon.name;

    if (display) {
        display.innerHTML = `
            <div class="d-flex align-items-center gap-3">
                <div class="selected-icon-preview" style="background: ${icon.color}15;">
                    <i class="fas ${icon.code}" style="color: ${icon.color};"></i>
                </div>
                <div>
                    <div class="fw-semibold">${icon.name}</div>
                    <small class="text-muted">${icon.code}</small>
                </div>
            </div>
            <i class="fas fa-chevron-down text-muted"></i>
        `;
    }

    wrapper.querySelectorAll('.icon-option').forEach(opt => {
        opt.classList.toggle('selected', opt.dataset.code === icon.code);
    });
}
</script>

<script>
function addMaterialRow() {
    var tbody = document.getElementById('materialsBody');
    if (!tbody) return;
    var first = tbody.querySelector('tr.material-row');
    if (!first) return;
    var row = first.cloneNode(true);
    row.querySelectorAll('input').forEach(function(inp){
        if (inp.type === 'number') inp.value = (inp.name.indexOf('quantity') > -1 ? '1' : '0');
        else inp.value = '';
    });
    var mode = row.querySelector('select.mat-mode');
    if (mode) mode.value = 'existing';
    var inv = row.querySelector('select.mat-inv');
    if (inv) inv.selectedIndex = 0;
    toggleMaterialFields(row.querySelector('select.mat-mode'));
    tbody.appendChild(row);
}
function toggleMaterialFields(sel) {
    var row = sel.closest('tr');
    if (!row) return;
    var isNew = sel.value === 'new';
    row.querySelectorAll('.mat-inv').forEach(function(el){ el.classList.toggle('d-none', isNew); });
    row.querySelectorAll('.mat-name-ar, .mat-name').forEach(function(el){ el.classList.toggle('d-none', !isNew); });
}
function onInvItemChange(sel) {
    var row = sel.closest('tr');
    if (!row) return;
    var opt = sel.options[sel.selectedIndex];
    var p = opt ? opt.getAttribute('data-price') : null;
    if (p !== null && p !== '') {
        var priceInput = row.querySelector('input[name="material_unit_price[]"]');
        if (priceInput) priceInput.value = p;
    }
}
function removeMaterialRow(btn) {
    var tbody = document.getElementById('materialsBody');
    if (tbody && tbody.querySelectorAll('tr.material-row').length <= 1) return;
    var row = btn.closest('tr');
    if (row) row.remove();
}
</script>

<?php include '../../includes/footer.php'; ?>