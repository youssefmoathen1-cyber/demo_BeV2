<?php
// api/v1/lib/ApiKernel.php
/**
 * نواة API: تسجيل المسارات، حل الهوية (جلسة أو توكن Bearer)، بوابات RBAC، وتوحيد الأخطاء.
 * handle() نقية وقابلة للاختبار: لا تطبع ولا تلمس HTTP مباشرة — تعيد [code, envelope].
 *
 * قاعدة أمان الكتابة: POST/PUT/DELETE تتطلب توكن Bearer ولا تُقبل عبر الجلسة
 * تفادياً لهجمات CSRF (الكوكي يُرفَق تلقائياً بينما التوكن لا يُرسل إلا عمداً).
 */
class ApiKernel
{
    private ApiRouter $router;
    private $pdo;

    /** @var callable|null fn(string $module, string $permission): bool — يُحقن في الاختبارات ويتجاوز سياسة التوكن */
    private $authorize;

    private ?JwtService $jwt;

    public function __construct($pdo, ?callable $authorize = null, ?JwtService $jwt = null)
    {
        $this->pdo       = $pdo;
        $this->authorize = $authorize;
        $this->jwt       = $jwt;
        $this->router    = new ApiRouter();
        $this->registerRoutes();
    }

    private function registerRoutes(): void
    {
        // المصادقة
        $this->router->add('POST', 'auth/login', function ($routeParams, $input, $ctx) {
            return api_auth_login($this->pdo, $routeParams, $input, $ctx, $this->jwt);
        }, ['access' => 'public']);

        $this->router->add('GET', 'auth/me', function ($routeParams, $input, $ctx) {
            return api_auth_me($this->pdo, $routeParams, $input, $ctx);
        }, ['access' => 'any']);

        // المرضى — قراءة بالوضعين (جلسة/توكن) وكتابة بتوكن فقط
        $this->router->add('GET', 'patients', function ($routeParams, $input, $ctx) {
            return api_patients_list($this->pdo, $routeParams, $input, $ctx);
        }, ['module' => 'patients', 'access' => 'any']);

        $this->router->add('GET', 'patients/{id}', function ($routeParams, $input, $ctx) {
            return api_patients_show($this->pdo, $routeParams, $input, $ctx);
        }, ['module' => 'patients', 'access' => 'any']);

        $this->router->add('POST', 'patients', function ($routeParams, $input, $ctx) {
            return api_patients_create($this->pdo, $routeParams, $input, $ctx);
        }, ['module' => 'patients', 'permission' => 'allow_add', 'access' => 'token']);

        $this->router->add('PUT', 'patients/{id}', function ($routeParams, $input, $ctx) {
            return api_patients_update($this->pdo, $routeParams, $input, $ctx);
        }, ['module' => 'patients', 'permission' => 'allow_edit', 'access' => 'token']);

        // الفواتير — قراءة فقط في هذا الإصدار
        $this->router->add('GET', 'invoices', function ($routeParams, $input, $ctx) {
            return api_invoices_list($this->pdo, $routeParams, $input, $ctx);
        }, ['module' => 'invoices', 'access' => 'any']);

        $this->router->add('GET', 'invoices/{id}', function ($routeParams, $input, $ctx) {
            return api_invoices_show($this->pdo, $routeParams, $input, $ctx);
        }, ['module' => 'invoices', 'access' => 'any']);
    }

    /**
     * @param string     $method      طريقة HTTP
     * @param string     $path        المسار بعد البادئة مثل "patients/5"
     * @param array      $query       معاملات الاستعلام ($_GET)
     * @param array|null $ctxOverride تجاوز سياق الجلسة (للاختبارات)
     * @param array      $headers     الترويسات مفاتيحها صغيرة الحروف (authorization=...)
     * @param array      $body        حمولة JSON للطلبات غير GET
     * @return array{0:int, 1:array} [httpCode, envelope]
     */
    public function handle(
        string $method,
        string $path,
        array $query = [],
        ?array $ctxOverride = null,
        array $headers = [],
        array $body = []
    ): array {
        $method = strtoupper($method);

        $match = $this->router->match($method, $path);
        if ($match['status'] === '404') {
            return [404, ApiResponse::error(404, 'المسار غير موجود')];
        }
        if ($match['status'] === '405') {
            return [405, ApiResponse::error(405, 'الطريقة غير مسموحة لهذا المسار')];
        }

        // دمج المدخلات: الجسم يتقدم على الاستعلام عند التعارض
        $input = array_merge($query, $body);

        try {
            // مسار عام: بلا بوابة هوية إطلاقاً (تسجيل الدخول نفسه)
            if (($match['meta']['access'] ?? 'any') === 'public') {
                return ($match['handler'])($match['params'], $input, []);
            }

            // 1) حل الهوية — التجاوز الصريح (اختبارات) يتقدم ويحاكي وضع الجلسة
            $authHeader = trim((string)($headers['authorization'] ?? ''));
            if ($ctxOverride !== null) {
                $via = 'session';
                // تطبيع شكل التجاوز: مفاتيحه user_id/employee_id/role_key
                $user = [
                    'id'          => isset($ctxOverride['user_id']) ? (int)$ctxOverride['user_id'] : 0,
                    'username'    => $ctxOverride['username'] ?? null,
                    'full_name'   => $ctxOverride['full_name'] ?? null,
                    'role_key'    => $ctxOverride['role_key'] ?? null,
                    'role_id'     => $ctxOverride['role_id'] ?? null,
                    'employee_id' => $ctxOverride['employee_id'] ?? null,
                    'email'       => null,
                ];
            } elseif ($authHeader !== '') {
                [$via, $user] = $this->resolveTokenIdentity($authHeader);
            } elseif (isset($_SESSION['user_id'])) {
                $via  = 'session';
                $user = $this->sessionIdentity();
            } else {
                return [401, ApiResponse::error(401, 'مطلوب تسجيل دخول أو توكن Bearer')];
            }

            $ctx = [
                'user_id'     => (int)$user['id'],
                'employee_id' => isset($user['employee_id']) && $user['employee_id'] !== null ? (int)$user['employee_id'] : null,
                'role_key'    => $user['role_key'] ?? null,
                'auth_via'    => $via,
                'user'        => $user,
            ];

            // 2) سياسة الكتابة: توكن فقط — تُخفى عند حقن بوابة مخصصة (سياق اختبارات)
            if ($method !== 'GET' && $via !== 'token' && $this->authorize === null) {
                return [403, ApiResponse::error(403, 'عمليات الكتابة تتطلب توكن Bearer في هذا الإصدار')];
            }

            // 3) بوابة RBAC على مستوى الموديول قبل أي استعلام
            $module     = $match['meta']['module'] ?? null;
            $permission = $match['meta']['permission'] ?? 'allow_view';
            if ($module !== null && !$this->gateFor($ctx)($module, $permission)) {
                return [403, ApiResponse::error(403, 'ليست لديك صلاحية تنفيذ هذا الإجراء')];
            }

            return ($match['handler'])($match['params'], $input, $ctx);
        } catch (ApiAuthException $e) {
            return [$e->getStatusCode(), ApiResponse::error($e->getStatusCode(), $e->getMessage())];
        } catch (InvalidArgumentException $e) {
            return [400, ApiResponse::error(400, $e->getMessage())];
        } catch (PDOException $e) {
            error_log('API v1 PDOException: ' . $e->getMessage());
            return [500, ApiResponse::error(500, 'خطأ في الخادم أثناء معالجة الطلب')];
        } catch (Throwable $e) {
            error_log('API v1 Exception: ' . $e->getMessage());
            return [500, ApiResponse::error(500, 'خطأ غير متوقع')];
        }
    }

    /**
     * تحقق الترويسة والتوكن وجلب المستخدم الحالي من القاعدة.
     * @return array{0:string, 1:array} [via='token', user]
     * @throws ApiAuthException بحالة جاهزة عند أي فشل
     */
    private function resolveTokenIdentity(string $authHeader): array
    {
        if (!preg_match('/^Bearer\s+(\S+)$/i', $authHeader, $m)) {
            throw new ApiAuthException(401, 'صيغة ترويسة Authorization غير صحيحة');
        }
        if ($this->jwt === null) {
            throw new ApiAuthException(503, 'خدمة التوكنات غير مهيأة على الخادم (JWT_SECRET)');
        }
        $claims = $this->jwt->verify($m[1]);
        if ($claims === null) {
            throw new ApiAuthException(401, 'رمز غير صالح أو منتهي الصلاحية');
        }

        $user = $this->loadUserById((int)$claims['sub']);
        if ($user === null) {
            throw new ApiAuthException(401, 'حساب التوكن غير متاح');
        }
        return ['token', $user];
    }

    /** استعلام مطابق لتحديث الجلسة في config/config.php لضمان تطابق الأدوار والحقول */
    private function loadUserById(int $userId): ?array
    {
        try {
            $stmt = $this->pdo->prepare("
                SELECT u.id, u.username, u.full_name, u.role_id, u.employee_id, r.role_key
                FROM users u LEFT JOIN roles r ON u.role_id = r.id
                WHERE u.id = ? AND u.is_active = 1 LIMIT 1
            ");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (PDOException $e) {
            error_log('API token user load: ' . $e->getMessage());
            return null;
        }
    }

    private function sessionIdentity(): array
    {
        return [
            'id'          => (int)$_SESSION['user_id'],
            'username'    => $_SESSION['username'] ?? null,
            'full_name'   => $_SESSION['full_name'] ?? null,
            'role_key'    => $_SESSION['role_key'] ?? null,
            'role_id'     => isset($_SESSION['role_id']) ? (int)$_SESSION['role_id'] : null,
            'employee_id' => (isset($_SESSION['employee_id']) && $_SESSION['employee_id'] !== '') ? (int)$_SESSION['employee_id'] : null,
            'email'       => $_SESSION['email'] ?? null,
        ];
    }

    /** البوابة الفعلية حسب وضع المصادقة: جلسة → hasPermission العام، توكن → مسار DB للمستخدم */
    private function gateFor(array $ctx): callable
    {
        if ($this->authorize !== null) {
            return fn (string $module, string $permission): bool => ($this->authorize)($module, $permission);
        }
        if (($ctx['auth_via'] ?? '') === 'token') {
            $uid = (int)$ctx['user_id'];
            return fn (string $module, string $permission): bool =>
                (new Permissions($this->pdo))->hasPermission($module, $permission, [], $uid);
        }
        return static fn (string $module, string $permission): bool => hasPermission($module, $permission);
    }
}
