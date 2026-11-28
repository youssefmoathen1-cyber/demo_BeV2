<?php
/**
 * TOTP Helper Class - Time-based One-Time Password
 * متوافقة مع RFC 6238 (Google Authenticator, Authy, Microsoft Authenticator)
 */
class TOTP {
    private $digits = 6;
    private $period = 30;
    private $algorithm = 'sha1';

    /**
     * التحقق من رمز TOTP
     * @param string $secret المفتاح السري (base32)
     * @param string $code الرمز المدخل
     * @param int $window عدد الفترات المسموحة قبل/بعد (±1 = 30 ثانية قبل وبعد)
     * @return bool
     */
    public function verify($secret, $code, $window = 1) {
        $code = str_replace(' ', '', $code);
        if (!preg_match('/^\d{6}$/', $code)) return false;
        
        $timeSlice = floor(time() / $this->period);
        
        for ($i = -$window; $i <= $window; $i++) {
            $calculatedCode = $this->generateCode($secret, $timeSlice + $i);
            if (hash_equals($calculatedCode, $code)) {
                return true;
            }
        }
        return false;
    }

    /**
     * توليد رمز TOTP لوقت معين
     */
    public function generateCode($secret, $timeSlice = null) {
        if ($timeSlice === null) $timeSlice = floor(time() / $this->period);
        
        $key = $this->base32Decode($secret);
        $counter = pack('N*', 0) . pack('N*', $timeSlice); // 8 bytes big-endian
        $hash = hash_hmac($this->algorithm, $counter, $key, true);
        
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $binary = (
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF)
        );
        
        $code = $binary % pow(10, $this->digits);
        return str_pad($code, $this->digits, '0', STR_PAD_LEFT);
    }

    /**
     * توليد مفتاح سري عشوائي (base32)
     */
    public function generateSecret($length = 20) {
        $bytes = random_bytes($length);
        return $this->base32Encode($bytes);
    }

    /**
     * إنشاء URI لـ QR code (متوافق مع Google Authenticator)
     * otpauth://totp/Label?secret=XXX&issuer=AppName
     */
    public function getQRCodeUrl($label, $secret, $issuer = 'MMC ClinicFlow') {
        $params = [
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => strtoupper($this->algorithm),
            'digits' => $this->digits,
            'period' => $this->period
        ];
        return 'otpauth://totp/' . urlencode($issuer . ':' . $label) . '?' . http_build_query($params);
    }

    /**
     * توليد رموز احتياطية (8 رموز، 8 أرقام لكل رمز)
     */
    public function generateBackupCodes($count = 8) {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $codes[] = str_pad(random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        }
        return $codes;
    }

    private function base32Decode($base32) {
        $base32chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $base32 = strtoupper($base32);
        $bits = '';
        for ($i = 0; $i < strlen($base32); $i++) {
            $val = strpos($base32chars, $base32[$i]);
            if ($val === false) continue;
            $bits .= str_pad(decbin($val), 5, '0', STR_PAD_LEFT);
        }
        $bytes = '';
        for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
            $bytes .= chr(bindec(substr($bits, $i, 8)));
        }
        return $bytes;
    }

    private function base32Encode($bytes) {
        $base32chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bits = '';
        for ($i = 0; $i < strlen($bytes); $i++) {
            $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }
        $output = '';
        for ($i = 0; $i + 5 <= strlen($bits); $i += 5) {
            $val = bindec(substr($bits, $i, 5));
            $output .= $base32chars[$val];
        }
        return $output;
    }
}