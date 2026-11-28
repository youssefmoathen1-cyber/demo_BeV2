<?php
/**
 * Simple File-Based Query Cache
 * يخزن نتائج الاستعلامات المتكررة في ملفات مؤقتة لتقليل ضغط قاعدة البيانات
 */
class QueryCache {
    private static $cacheDir = null;
    private static $loaded = [];

    /**
     * تهيئة مجلد التخزين المؤقت
     */
    private static function init() {
        if (self::$cacheDir !== null) return;
        self::$cacheDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache';
        if (!is_dir(self::$cacheDir)) {
            @mkdir(self::$cacheDir, 0755, true);
        }
    }

    /**
     * الحصول على قيمة من التخزين المؤقت
     * @param string $key مفتاح التخزين
     * @param int $ttl مدة الصلاحية بالثواني (افتراضي 300 = 5 دقائق)
     * @return mixed|null القيمة المخزنة أو null إذا انتهت الصلاحية
     */
    public static function get($key, $ttl = 300) {
        self::init();
        $cacheFile = self::$cacheDir . DIRECTORY_SEPARATOR . md5($key) . '.cache';

        if (!file_exists($cacheFile)) return null;

        $data = @file_get_contents($cacheFile);
        if ($data === false) return null;

        $cached = @json_decode($data, true);
        if (!is_array($cached) || !isset($cached['time']) || !array_key_exists('value', $cached)) return null;

        $effectiveTtl = $ttl;
        if (isset($cached['ttl']) && (int)$cached['ttl'] > 0) {
            $effectiveTtl = (int)$cached['ttl'];
        }

        if (time() - $cached['time'] > $effectiveTtl) {
            @unlink($cacheFile);
            return null;
        }

        return $cached['value'];
    }

    /**
     * تخزين قيمة في التخزين المؤقت
     * @param string $key مفتاح التخزين
     * @param mixed $value القيمة المراد تخزينها
     * @param int $ttl مدة الصلاحية بالثواني (0 = بدون انتهاء)
     */
    public static function set($key, $value, $ttl = 0) {
        self::init();
        $cacheFile = self::$cacheDir . DIRECTORY_SEPARATOR . md5($key) . '.cache';
        $data = json_encode(['time' => time(), 'ttl' => $ttl, 'value' => $value]);
        @file_put_contents($cacheFile, $data, LOCK_EX);
    }

    /**
     * حذف مفتاح من التخزين المؤقت
     * @param string $key مفتاح التخزين
     */
    public static function forget($key) {
        self::init();
        $cacheFile = self::$cacheDir . DIRECTORY_SEPARATOR . md5($key) . '.cache';
        if (file_exists($cacheFile)) {
            @unlink($cacheFile);
        }
    }

    /**
     * مسح جميع التخزين المؤقت
     */
    public static function flush() {
        self::init();
        $files = glob(self::$cacheDir . DIRECTORY_SEPARATOR . '*.cache');
        foreach ($files as $file) {
            @unlink($file);
        }
    }

    /**
     * الحصول على نتيجة استعلام أو تنفيذه وتخزينه
     * @param PDO $pdo
     * @param string $sql استعلام SQL
     * @param array $params المعاملات
     * @param int $ttl مدة الصلاحية بالثواني
     * @return array
     */
    public static function remember($pdo, $sql, $params = [], $ttl = 300) {
        $key = $sql . '|' . serialize($params);
        $cached = self::get($key, $ttl);
        if ($cached !== null) {
            return $cached;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::set($key, $result);
        return $result;
    }

    /**
     * الحصول على نتيجة استعلام لصف واحد أو تنفيذه وتخزينه
     * @param PDO $pdo
     * @param string $sql استعلام SQL
     * @param array $params المعاملات
     * @param int $ttl مدة الصلاحية بالثواني
     * @return array|null
     */
    public static function rememberOne($pdo, $sql, $params = [], $ttl = 300) {
        $key = $sql . '|' . serialize($params);
        $cached = self::get($key, $ttl);
        if ($cached !== null) {
            return $cached;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $result = $result ?: null;
        self::set($key, $result);
        return $result;
    }
}
