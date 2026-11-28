<?php
class Validator
{
    private $errors = [];
    private $data = [];

    public function __construct($data = [])
    {
        $this->data = $data;
    }

    public function required($field, $message = null)
    {
        $value = $this->data[$field] ?? '';
        if (trim((string)$value) === '') {
            $this->errors[$field] = $message ?? "حقل {$field} مطلوب";
        }
        return $this;
    }

    public function minLength($field, $length, $message = null)
    {
        $value = $this->data[$field] ?? '';
        if (mb_strlen($value) < $length) {
            $this->errors[$field] = $message ?? "يجب أن يكون {$field} {$length} أحرف على الأقل";
        }
        return $this;
    }

    public function maxLength($field, $length, $message = null)
    {
        $value = $this->data[$field] ?? '';
        if (mb_strlen($value) > $length) {
            $this->errors[$field] = $message ?? "يجب أن لا يتجاوز {$field} {$length} حرفاً";
        }
        return $this;
    }

    public function email($field, $message = null)
    {
        $value = $this->data[$field] ?? '';
        if (!empty($value) && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $this->errors[$field] = $message ?? 'البريد الإلكتروني غير صالح';
        }
        return $this;
    }

    public function numeric($field, $message = null)
    {
        $value = $this->data[$field] ?? '';
        if (!empty($value) && !is_numeric($value)) {
            $this->errors[$field] = $message ?? 'يجب أن يكون رقماً';
        }
        return $this;
    }

    public function integer($field, $message = null)
    {
        $value = $this->data[$field] ?? '';
        if (!empty($value) && !filter_var($value, FILTER_VALIDATE_INT)) {
            $this->errors[$field] = $message ?? 'يجب أن يكون عدداً صحيحاً';
        }
        return $this;
    }

    public function match($field, $matchField, $message = null)
    {
        $value = $this->data[$field] ?? '';
        $match = $this->data[$matchField] ?? '';
        if ($value !== $match) {
            $this->errors[$field] = $message ?? 'القيم غير متطابقة';
        }
        return $this;
    }

    public function unique($field, $table, $column, $exceptId = null, $message = null)
    {
        $value = $this->data[$field] ?? '';
        if (empty($value)) return $this;

        $sql = "SELECT COUNT(*) FROM {$table} WHERE {$column} = :val";
        $params = ['val' => $value];

        if ($exceptId !== null) {
            $sql .= " AND id != :id";
            $params['id'] = $exceptId;
        }

        $db = Database::getInstance();
        $count = $db->fetch($sql, $params)['COUNT(*)'] ?? 0;

        if ($count > 0) {
            $this->errors[$field] = $message ?? 'هذه القيمة موجودة مسبقاً';
        }
        return $this;
    }

    public function inArray($field, array $allowed, $message = null)
    {
        $value = $this->data[$field] ?? '';
        if (!empty($value) && !in_array($value, $allowed)) {
            $this->errors[$field] = $message ?? 'قيمة غير مسموح بها';
        }
        return $this;
    }

    public function custom($field, callable $callback, $message = null)
    {
        $value = $this->data[$field] ?? '';
        if (!$callback($value, $this->data)) {
            $this->errors[$field] = $message ?? "قيمة {$field} غير صالحة";
        }
        return $this;
    }

    public function passes()
    {
        return empty($this->errors);
    }

    public function fails()
    {
        return !$this->passes();
    }

    public function errors()
    {
        return $this->errors;
    }

    public function firstError()
    {
        return !empty($this->errors) ? reset($this->errors) : '';
    }

    public function getError($field)
    {
        return $this->errors[$field] ?? '';
    }

    public static function sanitize($data)
    {
        if (is_array($data)) {
            return array_map([self::class, 'sanitize'], $data);
        }
        return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
    }
}
