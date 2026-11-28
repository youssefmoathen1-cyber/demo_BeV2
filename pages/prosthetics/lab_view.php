<?php
// pages/prosthetics/lab_view.php
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('prosthetics', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

$labId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$labId) {
    showMessage('error', 'معرف المختبر غير صالح');
    echo "<script>window.location.href = '../prosthetics/prosthetics.php?tab=labs';</script>";
    exit;
}

// جلب بيانات المختبر
try {
    $stmt = $pdo->prepare("
        SELECT l.*,
               (SELECT COUNT(*) FROM lab_requests WHERE lab_id = l.id AND request_type = 'PROSTHETIC') as requests_count,
               (SELECT SUM(cost_estimate) FROM lab_requests WHERE lab_id = l.id AND request_type = 'PROSTHETIC') as total_estimated,
               (SELECT SUM(final_cost) FROM lab_requests WHERE lab_id = l.id AND request_type = 'PROSTHETIC') as total_cost,
               (SELECT COUNT(*) FROM lab_requests WHERE lab_id = l.id AND request_type = 'PROSTHETIC' AND status = 'IN_PROGRESS') as in_progress_count,
               (SELECT COUNT(*) FROM lab_requests WHERE lab_id = l.id AND request_type = 'PROSTHETIC' AND status = 'READY') as ready_count,
               u.username as approved_by_name
        FROM laboratories l
        LEFT JOIN users u ON l.approved_by = u.id
        WHERE l.id = ? AND l.lab_type IN ('DENTAL', 'PROSTHETIC')
    ");
    $stmt->execute([$labId]);
    $lab = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$lab) {
        showMessage('error', 'المختبر غير موجود');
        echo "<script>window.location.href = '../prosthetics/prosthetics.php?tab=labs';</script>";
        exit;
    }
    
    // جلب آخر الطلبات للمختبر
    $requestsStmt = $pdo->prepare("
        SELECT lr.*, p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               st.type_name_ar as work_type_name
        FROM lab_requests lr
        LEFT JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN employees d ON lr.doctor_id = d.id
        LEFT JOIN lab_service_types st ON lr.service_type_id = st.id
        WHERE lr.lab_id = ? AND lr.request_type = 'PROSTHETIC'
        ORDER BY lr.created_at DESC
        LIMIT 10
    ");
    $requestsStmt->execute([$labId]);
    $recentRequests = $requestsStmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("Error fetching lab: " . $e->getMessage());
    showMessage('error', 'حدث خطأ في قاعدة البيانات');
    echo "<script>window.location.href = '../prosthetics/prosthetics.php?tab=labs';</script>";
    exit;
}

// دالة مساعدة لعرض الرسائل
function showMessage($type, $message) {
    $_SESSION['message'] = ['type' => $type, 'text' => $message];
}

function formatCurrency($amount) {
    if (empty($amount) || $amount === null) return '0.00';
    return number_format((float)$amount, 2);
}

function formatDateTime($datetime) {
    if (empty($datetime)) return '---';
    return date('Y/m/d H:i', strtotime($datetime));
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="row">
        <div class="dashboard-content mt-4">
            <div class="container-fluid">
                <?php
                // عرض الرسائل
                if (isset($_SESSION['message'])) {
                    $message = $_SESSION['message'];
                    $alertClass = $message['type'] === 'success' ? 'alert-success' : 'alert-danger';
                    echo "<div class='alert {$alertClass} alert-dismissible fade show' role='alert'>
                            <i class='fas fa-info-circle ms-2'></i>
                            {$message['text']}
                            <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
                          </div>";
                    unset($_SESSION['message']);
                }
                ?>
                

                <div class="row">
                    <div class="col-md-8">
                        <!-- معلومات المختبر -->
                        <div class="role-card card-item mb-4">
                            <div class="card-item-body">
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات أساسية</div>
                                        <p><strong>الاسم بالعربية:</strong> <?php echo htmlspecialchars($lab['lab_name_ar']); ?></p>
                                        <p><strong>الاسم بالإنجليزية:</strong> <?php echo htmlspecialchars($lab['lab_name']); ?></p>
                                        <p><strong>نوع المختبر:</strong> 
                                            <?php
                                            $labTypes = [
                                                'DENTAL' => 'طب أسنان',
                                                'PROSTHETIC' => 'تركيبات سنية',
                                                'MEDICAL' => 'طبي عام'
                                            ];
                                            echo $labTypes[$lab['lab_type']] ?? $lab['lab_type'];
                                            ?>
                                        </p>
                                        <p><strong>التخصص:</strong> <?php echo htmlspecialchars($lab['specialization'] ?? '---'); ?></p>
                                        <p><strong>مدة التنفيذ المتوقعة:</strong> <?php echo $lab['turnaround_time'] ? $lab['turnaround_time'] . ' يوم' : '---'; ?></p>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="section-title"><i class="fas fa-phone ms-2"></i>معلومات الاتصال</div>
                                        <p><strong>شخص الاتصال:</strong> <?php echo htmlspecialchars($lab['contact_person'] ?? '---'); ?></p>
                                        <p><strong>الهاتف:</strong> <?php echo htmlspecialchars($lab['phone'] ?? '---'); ?></p>
                                        <p><strong>المحمول:</strong> <?php echo htmlspecialchars($lab['mobile'] ?? '---'); ?></p>
                                        <p><strong>البريد الإلكتروني:</strong> <?php echo htmlspecialchars($lab['email'] ?? '---'); ?></p>
                                    </div>
                                </div>
                                
                                <div class="row mt-3">
                                    <div class="col-12">
                                        <div class="section-title"><i class="fas fa-map-marker-alt ms-2"></i>العنوان</div>
                                        <p><?php echo htmlspecialchars($lab['address'] ?? 'لا يوجد'); ?></p>
                                        <p><strong>المدينة:</strong> <?php echo htmlspecialchars($lab['city'] ?? '---'); ?> | 
                                           <strong>الدولة:</strong> <?php echo htmlspecialchars($lab['country'] ?? '---'); ?></p>
                                    </div>
                                </div>
                                
                                <?php if (!empty($lab['payment_terms'])): ?>
                                <div class="row mt-3">
                                    <div class="col-12">
                                        <div class="section-title"><i class="fas fa-file-invoice-dollar ms-2"></i>شروط الدفع</div>
                                        <div class="bg-light p-3 rounded">
                                            <?php echo nl2br(htmlspecialchars($lab['payment_terms'])); ?>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>
                                
                                <?php if (!empty($lab['bank_name']) || !empty($lab['bank_account_number'])): ?>
                                <div class="row mt-3">
                                    <div class="col-12">
                                        <div class="section-title"><i class="fas fa-university ms-2"></i>معلومات بنكية</div>
                                        <div class="row">
                                            <div class="col-md-6">
                                                <p><strong>اسم البنك:</strong> <?php echo htmlspecialchars($lab['bank_name'] ?? '---'); ?></p>
                                            </div>
                                            <div class="col-md-6">
                                                <p><strong>رقم الحساب:</strong> <?php echo htmlspecialchars($lab['bank_account_number'] ?? '---'); ?></p>
                                            </div>
                                            <div class="col-md-6">
                                                <p><strong>الآيبان (IBAN):</strong> <?php echo htmlspecialchars($lab['iban'] ?? '---'); ?></p>
                                            </div>
                                            <div class="col-md-6">
                                                <p><strong>الرقم الضريبي:</strong> <?php echo htmlspecialchars($lab['tax_number'] ?? '---'); ?></p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>
                                
                                <?php if (!empty($recentRequests)): ?>
                                <div class="row mt-4">
                                    <div class="col-12">
                                        <div class="section-title"><i class="fas fa-clipboard-list ms-2"></i>آخر الطلبات</div>
                                        <div class="table-responsive">
                                            <table class="table table-sm">
                                                <thead>
                                                    <tr>
                                                        <th>رقم الطلب</th>
                                                        <th>المريض</th>
                                                        <th>الطبيب</th>
                                                        <th>نوع التركيبة</th>
                                                        <th>التاريخ</th>
                                                        <th>الحالة</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($recentRequests as $req): ?>
                                                    <tr>
                                                        <td><code><?php echo htmlspecialchars($req['request_number']); ?></code></td>
                                                        <td><?php echo htmlspecialchars($req['first_name'] . ' ' . $req['last_name']); ?></td>
                                                        <td><?php echo htmlspecialchars($req['doctor_name']); ?></td>
                                                        <td><?php echo htmlspecialchars($req['work_type_name']); ?></td>
                                                        <td><?php echo formatDateTime($req['created_at']); ?></td>
                                                        <td>
                                                            <?php
                                                            $statusLabels = [
                                                                'REQUESTED' => 'قيد الطلب',
                                                                'SENT_TO_LAB' => 'مرسل للمختبر',
                                                                'IN_PROGRESS' => 'قيد التنفيذ',
                                                                'READY' => 'جاهز للتسليم',
                                                                'DELIVERED' => 'تم التسليم',
                                                                'APPROVED' => 'معتمد'
                                                            ];
                                                            echo $statusLabels[$req['status']] ?? $req['status'];
                                                            ?>
                                                        </td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                        <div class="text-center mt-2">
                                            <a href="../prosthetics/prosthetics.php?tab=requests&lab_id=<?php echo $lab['id']; ?>" class="btn btn-sm btn-outline-primary">
                                                <i class="fas fa-search ms-1"></i>عرض جميع الطلبات
                                            </a>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    
                    <div class="col-md-4">
                        <!-- بطاقة الحالة والتقييم -->
                        <div class="role-card card-item mb-4">
                            <div class="card-item-body">
                                <div class="section-title"><i class="fas fa-chart-simple ms-2"></i>الحالة</div>
                                <div class="text-center mb-3">
                                    <?php if ($lab['is_active']): ?>
                                    <span class="badge bg-success fs-5 px-3 py-2">
                                        <i class="fas fa-check-circle"></i> نشط
                                    </span>
                                    <?php else: ?>
                                    <span class="badge bg-secondary fs-5 px-3 py-2">
                                        <i class="fas fa-ban"></i> غير نشط
                                    </span>
                                    <?php endif; ?>
                                    <br><br>
                                    <?php if ($lab['is_approved']): ?>
                                    <span class="badge bg-primary">
                                        <i class="fas fa-check-circle"></i> معتمد
                                    </span>
                                    <?php else: ?>
                                    <span class="badge bg-warning text-dark">
                                        <i class="fas fa-clock"></i> قيد المراجعة
                                    </span>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="section-title mt-3"><i class="fas fa-star ms-2"></i>التقييم</div>
                                <div class="text-center">
                                    <h3 class="mb-0"><?php echo number_format($lab['quality_rating'] ?? 0, 1); ?>/5</h3>
                                    <p class="text-muted">تقييم الجودة</p>
                                    <div class="rating-stars mb-2">
                                        <?php for($i = 1; $i <= 5; $i++): ?>
                                            <?php if($i <= round($lab['quality_rating'] ?? 0)): ?>
                                                <i class="fas fa-star text-warning"></i>
                                            <?php else: ?>
                                                <i class="far fa-star text-warning"></i>
                                            <?php endif; ?>
                                        <?php endfor; ?>
                                    </div>
                                    <h3 class="mb-0 mt-3"><?php echo number_format($lab['delivery_speed_rating'] ?? 0, 1); ?>/5</h3>
                                    <p class="text-muted">سرعة التسليم</p>
                                    <div class="rating-stars">
                                        <?php for($i = 1; $i <= 5; $i++): ?>
                                            <?php if($i <= round($lab['delivery_speed_rating'] ?? 0)): ?>
                                                <i class="fas fa-star text-warning"></i>
                                            <?php else: ?>
                                                <i class="far fa-star text-warning"></i>
                                            <?php endif; ?>
                                        <?php endfor; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- إحصائيات سريعة -->
                        <div class="role-card card-item mb-4">
                            <div class="card-item-body">
                                <div class="section-title"><i class="fas fa-chart-line ms-2"></i>إحصائيات سريعة</div>
                                <div class="row text-center">
                                    <div class="col-6 mb-3">
                                        <h4 class="mb-0 text-primary"><?php echo $lab['requests_count'] ?? 0; ?></h4>
                                        <small class="text-muted">إجمالي الطلبات</small>
                                    </div>
                                    <div class="col-6 mb-3">
                                        <h4 class="mb-0 text-warning"><?php echo $lab['in_progress_count'] ?? 0; ?></h4>
                                        <small class="text-muted">قيد التنفيذ</small>
                                    </div>
                                    <div class="col-6 mb-3">
                                        <h4 class="mb-0 text-success"><?php echo $lab['ready_count'] ?? 0; ?></h4>
                                        <small class="text-muted">جاهز للتسليم</small>
                                    </div>
                                    <div class="col-6 mb-3">
                                        <h4 class="mb-0 text-info"><?php echo formatCurrency($lab['total_cost'] ?? 0); ?></h4>
                                        <small class="text-muted">إجمالي التكلفة</small>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- معلومات التسجيل -->
                        <div class="role-card card-item">
                            <div class="card-body">
                                <div class="section-title"><i class="fas fa-clock ms-2"></i>معلومات التسجيل</div>
                                <p><strong>تاريخ الإنشاء:</strong> <?php echo formatDateTime($lab['created_at']); ?></p>
                                <p><strong>آخر تحديث:</strong> <?php echo formatDateTime($lab['updated_at']); ?></p>
                                <?php if ($lab['approved_at']): ?>
                                <p><strong>تاريخ الاعتماد:</strong> <?php echo formatDateTime($lab['approved_at']); ?></p>
                                <p><strong>معتمد بواسطة:</strong> <?php echo htmlspecialchars($lab['approved_by_name'] ?? '---'); ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
.role-card card-item {
    background: var(--card-bg);
    border-radius: 12px;
    box-shadow: var(--shadow-sm);
    border: none;
}

.section-title {
    color: var(--secondary);
    font-size: 1rem;
    font-weight: 600;
    margin-bottom: 15px;
    padding-bottom: 10px;
    border-bottom: 2px solid var(--border-color);
}

.section-title i {
    color: var(--primary);
    margin-left: 8px;
}

.rating-stars {
    color: var(--warning);
    font-size: 1rem;
}

.badge {
    font-size: 0.9rem;
    padding: 8px 15px;
}
</style>

<?php include '../../includes/footer.php'; ?>