<?php
// unauthorized.php - صفحة غير مصرح بالوصول
session_start();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>غير مصرح بالوصول - مركز بي للتجميل و طب الاسنان</title>
    <link href="assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/css/all.min.css" rel="stylesheet">
    <link href="assets/css/custom.css" rel="stylesheet">
    <style>
        body {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: var(--font-family-primary);
        }
        
        .unauthorized-container {
            background: white;
            border-radius: 15px;
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.1);
            padding: 3rem;
            text-align: center;
            max-width: 500px;
            width: 90%;
            margin: 2rem;
        }
        
        .error-icon {
            font-size: 5rem;
            color: #dc3545;
            margin-bottom: 1.5rem;
        }
        
        .error-title {
            color: #dc3545;
            font-weight: 700;
            margin-bottom: 1rem;
            font-size: 2rem;
        }
        
        .error-message {
            color: #6c757d;
            font-size: 1.1rem;
            line-height: 1.6;
            margin-bottom: 2rem;
        }
        
        .btn-group {
            display: flex;
            gap: 1rem;
            justify-content: center;
            flex-wrap: wrap;
        }
        
        .btn {
            padding: 0.75rem 1.5rem;
            border-radius: 8px;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            transition: all 0.3s ease;
        }
        
        .btn-primary {
            background: #007bff;
            color: white;
            border: none;
        }
        
        .btn-secondary {
            background: #6c757d;
            color: white;
            border: none;
        }
        
        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.2);
        }
        
        .contact-info {
            margin-top: 2rem;
            padding-top: 1.5rem;
            border-top: 1px solid #e9ecef;
            font-size: 0.9rem;
            color: #6c757d;
        }
        
        @media (max-width: 576px) {
            .unauthorized-container {
                padding: 2rem 1.5rem;
            }
            
            .error-icon {
                font-size: 4rem;
            }
            
            .error-title {
                font-size: 1.5rem;
            }
            
            .btn-group {
                flex-direction: column;
            }
            
            .btn {
                width: 100%;
                justify-content: center;
            }
        }
    </style>
</head>
<body>
    <div class="unauthorized-container">
        <div class="error-icon">
            <i class="fas fa-ban"></i>
        </div>
        
        <h1 class="error-title">غير مصرح بالوصول</h1>
        
        <div class="error-message">
            <p>عذراً، ليس لديك الصلاحيات الكافية للوصول إلى هذه الصفحة.</p>
            <p>إذا كنت تعتقد أن هذا خطأ، يرجى التواصل مع مسؤول النظام.</p>
        </div>
        
        <div class="btn-group">
            <a href="login.php" class="btn btn-primary">
                <i class="fas fa-home"></i>
                العودة للرئيسية
            </a>
            
            <?php if (isset($_SESSION['user_id'])): ?>
                <a href="pages/dashboard/dashboard.php" class="btn btn-secondary">
                    <i class="fas fa-tachometer-alt"></i>
                    لوحة التحكم
                </a>
            <?php else: ?>
                <a href="logout.php" class="btn btn-secondary">
                    <i class="fas fa-sign-in-alt"></i>
                    تسجيل الدخول
                </a>
            <?php endif; ?>
            
            <a href="javascript:history.back()" class="btn btn-secondary">
                <i class="fas fa-arrow-right"></i>
                العودة للخلف
            </a>
        </div>
        
        <div class="contact-info">
            <p><strong>مركز بي للتجميل و طب الاسنان</strong></p>
            <p>للمساعدة، يرجى التواصل مع الدعم الفني</p>
            <p>
                <i class="fas fa-phone"></i> 
                <a href="tel:+352681008" style="color: #6c757d; text-decoration: none;">+966 12 345 6789</a>
            </p>
        </div>
    </div>

    <script src="assets/js/jquery.min.js"></script>
    <script src="assets/js/bootstrap.bundle.min.js"></script>
    <script>
        // إضافة تأثيرات بسيطة
        $(document).ready(function() {
            $('.unauthorized-container').hide().fadeIn(800);
            
            // إضافة تأثير عند التمرير على الأزرار
            $('.btn').hover(
                function() {
                    $(this).css('transform', 'translateY(-2px)');
                },
                function() {
                    $(this).css('transform', 'translateY(0)');
                }
            );
            
            // عد تنازلي تلقائي للعودة للصفحة الرئيسية بعد 30 ثانية
            setTimeout(function() {
                window.location.href = 'login.php';
            }, 30000);
        });
    </script>
</body>
</html>