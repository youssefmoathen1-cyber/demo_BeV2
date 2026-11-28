<?php
// api/v1/lib/ApiAuthException.php
/** استثناء مصادقة API يحمل كود HTTP جاهزاً للتحويل إلى مغلف استجابة موحد */
class ApiAuthException extends RuntimeException
{
    private int $statusCode;

    public function __construct(int $statusCode, string $message)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
