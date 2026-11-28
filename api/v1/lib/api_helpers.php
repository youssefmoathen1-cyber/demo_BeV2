<?php
// api/v1/lib/api_helpers.php
/** أدوات مشتركة لمعالجات API v1 */

/** ترقيم الصفحات: يعيد [page, perPage, offset] بحدود آمنة (perPage بين 1 و100) */
function api_pagination(array $query): array
{
    $page    = max(1, (int)($query['page'] ?? 1));
    $perPage = min(100, max(1, (int)($query['per_page'] ?? 20)));
    return [$page, $perPage, ($page - 1) * $perPage];
}

/** فلتر حالة نصي اختياري: '' إذا غاب، قيمة من المسموحة، أو استثناء عند غير المسموح */
function api_status_filter(array $query, string $key, array $allowed): string
{
    $value = strtoupper(trim((string)($query[$key] ?? '')));
    if ($value === '') {
        return '';
    }
    if (!in_array($value, $allowed, true)) {
        throw new InvalidArgumentException("قيمة غير مسموحة للمعامل {$key}. المسموح: " . implode(', ', $allowed));
    }
    return $value;
}

/** معرف صحيح اختياري من الاستعلام أو null، مع رفض أي شيء آخر برقم غير صالح */
function api_int_param(array $query, string $key): ?int
{
    if (!isset($query[$key]) || $query[$key] === '') {
        return null;
    }
    if (!preg_match('/^\d+$/', (string)$query[$key])) {
        throw new InvalidArgumentException("المعامل {$key} يجب أن يكون رقماً صحيحاً");
    }
    return (int)$query[$key];
}
