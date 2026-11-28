<?php
// api/v1/lib/JwtService.php
/**
 * خدمة توكنات JWT بتوقيع HS256 — تنقية بلا أي اعتماديات خارجية
 * المفتاح يُقرأ من البيئة (.env → JWT_SECRET وفق آلية config/env.php)
 */
class JwtService
{
    private string $secret;
    private int $ttlSeconds;
    private string $issuer;

    public function __construct(string $secret, int $ttlSeconds = 86400, string $issuer = 'mmc-clinicflow-api')
    {
        if ($secret === '') {
            throw new InvalidArgumentException('JWT_SECRET مطلوب');
        }
        $this->secret     = $secret;
        $this->ttlSeconds = $ttlSeconds;
        $this->issuer     = $issuer;
    }

    /** يعيد الخدمة من ثابت JWT_SECRET أو null إن لم يُضبط في البيئة */
    public static function fromEnv(): ?self
    {
        if (!defined('JWT_SECRET') || !is_string(JWT_SECRET) || JWT_SECRET === '') {
            return null;
        }
        return new self(JWT_SECRET);
    }

    /** إصدار توكن وصول جديد: ['token', 'expires_in', 'expires_at'] */
    public function issue(int $userId, string $username): array
    {
        $now    = time();
        $exp    = $now + $this->ttlSeconds;
        $claims = [
            'iss'      => $this->issuer,
            'sub'      => $userId,
            'username' => $username,
            'iat'      => $now,
            'exp'      => $exp,
            'jti'      => bin2hex(random_bytes(8)),
        ];

        return [
            'token'      => $this->encode($claims),
            'expires_in' => $this->ttlSeconds,
            'expires_at' => gmdate('c', $exp),
        ];
    }

    /**
     * تحقق كامل: البنية، الخوارزمية (HS256 حصراً لرفض خدعة alg:none)،
     * التوقيع بمقارنة ثابتة الزمن، المُصدر، والصلاحية الزمنية.
     * @return array|null الادعاءات عند النجاح أو null عند أي فشل
     */
    public function verify(string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$h64, $p64, $s64] = $parts;

        $header = json_decode($this->b64urlDecode($h64), true);
        $claims = json_decode($this->b64urlDecode($p64), true);
        if (!is_array($header) || !is_array($claims)) {
            return null;
        }
        if (($header['alg'] ?? '') !== 'HS256') {
            return null;
        }

        $expected = hash_hmac('sha256', $h64 . '.' . $p64, $this->secret);
        if (!hash_equals($expected, (string)$s64)) {
            return null;
        }

        if (($claims['iss'] ?? '') !== $this->issuer || time() >= (int)($claims['exp'] ?? 0)) {
            return null;
        }

        return $claims;
    }

    private function encode(array $claims): string
    {
        $h64 = $this->b64urlEncode((string)json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p64 = $this->b64urlEncode((string)json_encode($claims));
        $sig = hash_hmac('sha256', $h64 . '.' . $p64, $this->secret);

        return $h64 . '.' . $p64 . '.' . $sig;
    }

    private function b64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function b64urlDecode(string $data): string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
