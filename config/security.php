<?php
/**
 * ClinicFlow Security Configuration
 * الإصدار: 3.4.0
 */

class SecurityManager {
    
    // توليد وتوثيق توكن CSRF
    public static function generateCSRFToken(): string {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
    
    public static function verifyCSRFToken(string $token): bool {
        if (empty($_SESSION['csrf_token']) || empty($token)) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $token);
    }
    
    public static function regenerateCSRFToken(): void {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    
    // تنظيف المدخلات ومنع XSS
    public static function sanitizeInput($data, $allowHTML = false): mixed {
        if (is_array($data)) {
            return array_map(fn($item) => self::sanitizeInput($item, $allowHTML), $data);
        }
        
        $data = trim($data);
        $data = stripslashes($data);
        
        if ($allowHTML) {
            return htmlspecialchars($data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        
        return htmlspecialchars(strip_tags($data), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    
    // التحقق من صلاحيات المستخدم
    public static function checkPermission(PDO $pdo, int $userId, string $module, string $action): bool {
        try {
            // Super Admin (user_id=1) له جميع الصلاحيات
            if ($userId === 1) {
                return true;
            }
            
            // التحقق من الصلاحيات عبر user_permissions (مع دمج صلاحيات الدور)
            $stmt = $pdo->prepare("
                SELECT COALESCE(
                    (SELECT up.$action FROM user_permissions up JOIN modules m ON up.module_id = m.id
                     WHERE up.user_id = ? AND m.module_key = ? AND up.is_active = 1 LIMIT 1),
                    (SELECT rp.$action FROM role_permissions rp JOIN modules m ON rp.module_id = m.id
                     JOIN users u ON u.role_id = rp.role_id
                     WHERE u.id = ? AND m.module_key = ? AND rp.is_active = 1 LIMIT 1),
                    0
                ) AS allowed
            ");
            $stmt->execute([$userId, $module, $userId, $module]);
            $permission = $stmt->fetch();

            return $permission && (int)$permission['allowed'] === 1;
            
        } catch (PDOException $e) {
            error_log("Permission check error: " . $e->getMessage());
            return false;
        }
    }
    
    // منع SQL Injection عبر Prepared Statements
    public static function prepareQuery(PDO $pdo, string $sql, array $params = []): PDOStatement {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }
    
    // التحقق من معدل الطلبات (Rate Limiting)
    public static function checkRateLimit(string $action, int $limit = 100, int $window = 3600): bool {
        $key = "rate_limit_{$action}_" . ($_SESSION['user_id'] ?? $_SERVER['REMOTE_ADDR']);
        $now = time();
        
        if (!isset($_SESSION[$key])) {
            $_SESSION[$key] = [];
        }
        
        // تنظيف الطلبات القديمة
        $_SESSION[$key] = array_filter($_SESSION[$key], fn($t) => $t > ($now - $window));
        
        if (count($_SESSION[$key]) >= $limit) {
            return false;
        }
        
        $_SESSION[$key][] = $now;
        return true;
    }
}

// دوال مساعدة سريعة
function csrf_token(): string {
    return SecurityManager::generateCSRFToken();
}

function verify_csrf(string $token): bool {
    return SecurityManager::verifyCSRFToken($token);
}

function sanitize($data, bool $allowHTML = false) {
    return SecurityManager::sanitizeInput($data, $allowHTML);
}

function check_perm(PDO $pdo, int $userId, string $module, string $action): bool {
    return SecurityManager::checkPermission($pdo, $userId, $module, $action);
}
?>
