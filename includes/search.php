<?php
/**
 * SearchEngine — نظام البحث الموحد عبر SearchText
 * يعتمد على حقل SearchText المُطبّع مسبقاً للتسريع
 */

class SearchEngine
{
    /**
     * توليد SearchText من اسم المريض
     * يطبق التطبيع الكامل ويزيل المسافات
     */
    public static function makeSearchText($name)
    {
        $text = $name;
        $text = str_replace('الله', '$$ALLAH$$', $text);
        $text = preg_replace('/[إأآا]/u', 'ا', $text);
        $text = preg_replace('/ؤ/u', 'و', $text);
        $text = preg_replace('/ئ/u', 'ي', $text);
        $text = preg_replace('/ة/u', 'ه', $text);
        $text = preg_replace('/\s+/u', '', $text);
        $text = preg_replace('/ال/u', '', $text);
        $text = str_replace('$$ALLAH$$', 'الله', $text);
        return mb_substr($text, 0, 500);
    }

    /**
     * تطبيع نص البحث
     */
    public static function normalizeSearchQuery($query)
    {
        $text = trim($query);
        $text = str_replace('الله', '$$ALLAH$$', $text);
        $text = preg_replace('/[إأآا]/u', 'ا', $text);
        $text = preg_replace('/ؤ/u', 'و', $text);
        $text = preg_replace('/ئ/u', 'ي', $text);
        $text = preg_replace('/ة/u', 'ه', $text);
        $text = preg_replace('/\s+/u', '', $text);
        $text = preg_replace('/ال/u', '', $text);
        $text = str_replace('$$ALLAH$$', 'الله', $text);
        return mb_substr($text, 0, 500);
    }

    /**
     * بناء WHERE للبحث — يستخدم SearchText للاسم + حقول مباشرة للباقي
     * @param array $fieldMap  مثال: ['p.SearchText', 'p.FileUID', 'p.Phone']
     */
    public static function buildWhere($query, $fieldMap)
    {
        $normalized = self::normalizeSearchQuery($query);
        if (mb_strlen($normalized) < 2) return null;

        $words = preg_split('/\s+/', $query);
        $words = array_values(array_filter($words, fn($w) => mb_strlen($w) > 0));

        $params = [];
        $paramIndex = 0;
        $orGroups = [];

        foreach ($fieldMap as $field) {
            // For SearchText field: word-split with AND (all words must match)
            if (strpos($field, 'SearchText') !== false) {
                $andParts = [];
                foreach ($words as $wi => $word) {
                    $nw = self::normalizeSearchQuery($word);
                    if (mb_strlen($nw) < 1) continue;
                    $key = "st{$paramIndex}";
                    $andParts[] = "{$field} LIKE :{$key}";
                    $params[$key] = "%{$nw}%";
                    $paramIndex++;
                }
                if (!empty($andParts)) {
                    $orGroups[] = '(' . implode(' AND ', $andParts) . ')';
                }
            } else {
                // For other fields (FileUID, Phone): search the whole query as one term
                $key = "fd{$paramIndex}";
                $orGroups[] = "{$field} LIKE :{$key}";
                $params[$key] = "%{$normalized}%";
                $paramIndex++;
            }
        }

        if (empty($orGroups)) return null;

        return [
            'sql' => implode(' OR ', $orGroups),
            'params' => $params,
        ];
    }

    /**
     * بحث في جدول Patients عبر SearchText
     */
    public static function searchPatients($db, $query, $extraWhere = '', $extraParams = [], $page = 1, $perPage = 20)
    {
        $where = self::buildWhere($query, ['p.SearchText', 'p.FileUID', 'p.Phone', 'p.Phone2']);
        if (!$where) return ['items' => [], 'total' => 0];

        $sql = $where['sql'];
        $params = $where['params'];
        if ($extraWhere) {
            $sql .= " {$extraWhere}";
            $params = array_merge($params, $extraParams);
        }

        $total = (int)($db->fetch("SELECT COUNT(*) as cnt FROM Patients p WHERE {$sql}", $params)['cnt'] ?? 0);
        $offset = ($page - 1) * $perPage;
        $items = $db->fetchAll(
            "SELECT PatientID AS id, Name AS name, Phone AS phone, FileUID AS file_uid
             FROM Patients p WHERE {$sql} ORDER BY p.Name ASC LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }
}
