<?php
// api/v1/lib/ApiResponse.php
/**
 * مغلفات الاستجابة الموحدة لـ API الإصدار الأول
 * النجاح: {success, code, message, data, meta?, timestamp}
 * الخطأ:  {success, code, message, errors?, timestamp}
 */
class ApiResponse
{
    public static function success($data = [], string $message = 'تم التنفيذ بنجاح', ?array $meta = null): array
    {
        $body = [
            'success'   => true,
            'code'      => 200,
            'message'   => $message,
            'data'      => $data,
            'timestamp' => gmdate('c'),
        ];
        if ($meta !== null) {
            $body['meta'] = $meta;
        }
        return $body;
    }

    public static function error(int $code, string $message, array $errors = []): array
    {
        $body = [
            'success'   => false,
            'code'      => $code,
            'message'   => $message,
            'timestamp' => gmdate('c'),
        ];
        if ($errors !== []) {
            $body['errors'] = $errors;
        }
        return $body;
    }

    public static function send(int $code, array $body): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
