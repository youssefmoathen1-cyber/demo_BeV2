<?php
// api/v1/lib/ApiRouter.php
/**
 * راوتر بسيط: يطابق المسارات مثل "patients/{id}"
 * القسم المتغير {name} يقبل رقماً صحيحاً موجباً فقط ويُحوَّل إلى int
 */
class ApiRouter
{
    private array $routes = [];

    /** @param array $meta بيانات مرافقة للمسار (مثل مفتاح الموديول للبوابة) تُعاد مع نتيجة المطابقة */
    public function add(string $method, string $pattern, callable $handler, array $meta = []): void
    {
        $this->routes[] = [
            'method'   => strtoupper($method),
            'segments' => $this->split($pattern),
            'handler'  => $handler,
            'meta'     => $meta,
        ];
    }

    /**
     * نتيجة المطابقة إحدى ثلاث:
     * ['status'=>'ok', 'handler'=>callable, 'params'=>array, 'meta'=>array]
     * ['status'=>'405'] — المسار موجود لكن بطريقة أخرى
     * ['status'=>'404']
     */
    public function match(string $method, string $path): array
    {
        $segments = $this->split($path);
        $method   = strtoupper($method);
        $otherMethodExists = false;

        foreach ($this->routes as $route) {
            $params = $this->matchSegments($route['segments'], $segments);
            if ($params === null) {
                continue;
            }
            if ($route['method'] !== $method) {
                $otherMethodExists = true;
                continue;
            }
            return ['status' => 'ok', 'handler' => $route['handler'], 'params' => $params, 'meta' => $route['meta']];
        }

        return ['status' => $otherMethodExists ? '405' : '404'];
    }

    private function split(string $path): array
    {
        return array_values(array_filter(explode('/', trim($path, '/')), static fn ($s) => $s !== ''));
    }

    private function matchSegments(array $pattern, array $segments): ?array
    {
        if (count($pattern) !== count($segments)) {
            return null;
        }

        $params = [];
        foreach ($pattern as $i => $pSeg) {
            $sSeg = (string)$segments[$i];
            if (preg_match('/^\{(\w+)\}$/', $pSeg, $m)) {
                if (!preg_match('/^\d+$/', $sSeg)) {
                    return null;
                }
                $params[$m[1]] = (int)$sSeg;
            } elseif ($pSeg !== $sSeg) {
                return null;
            }
        }
        return $params;
    }
}
