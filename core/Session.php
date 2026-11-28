<?php
class Session
{
    public static function start()
    {
        if (session_status() === PHP_SESSION_NONE) {
            try {
                $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                           || ($_SERVER['SERVER_PORT'] ?? 80) == 443;

                $scriptDir = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
                $cookiePath = $scriptDir !== '/' ? $scriptDir . '/' : '/';

                @ini_set('session.use_only_cookies', '1');
                @ini_set('session.cookie_httponly', '1');
                @ini_set('session.cookie_secure', $isHttps ? '1' : '0');
                @ini_set('session.cookie_samesite', 'Lax');
                @ini_set('session.cookie_path', $cookiePath);
                @ini_set('session.use_trans_sid', '0');

                session_start();
            } catch (\Exception $e) {
                // Session ini settings may fail on some hosts, try basic start
                if (session_status() === PHP_SESSION_NONE) {
                    @session_start();
                }
            }
        }
    }

    public static function set($key, $value)
    {
        $_SESSION[$key] = $value;
    }

    public static function get($key, $default = null)
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function has($key)
    {
        return isset($_SESSION[$key]);
    }

    public static function remove($key)
    {
        unset($_SESSION[$key]);
    }

    public static function destroy()
    {
        $_SESSION = [];
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params["path"],
                $params["domain"],
                $params["secure"],
                $params["httponly"]
            );
        }
        session_destroy();
    }

    public static function isLoggedIn()
    {
        return self::has('user_id');
    }

    public static function requireLogin()
    {
        if (!self::isLoggedIn()) {
            redirect('auth/login');
        }
    }

    public static function getRole()
    {
        return self::get('role', '');
    }

    public static function getUserId()
    {
        return self::get('user_id');
    }

    public static function getFullName()
    {
        return self::get('full_name', '');
    }

    public static function getBranchId()
    {
        return self::get('branch_id', 1);
    }

    public static function getUserRole()
    {
        return self::getRole();
    }

    public static function isAdmin()
    {
        return strtolower(self::getRole()) === 'admin';
    }

    public static function isDoctor()
    {
        return strtolower(self::getRole()) === 'doctor';
    }

    public static function isReceptionist()
    {
        return strtolower(self::getRole()) === 'receptionist';
    }

    public static function isAccountant()
    {
        return strtolower(self::getRole()) === 'accountant';
    }

    public static function setLanguage($lang)
    {
        self::set('language', $lang);
    }

    public static function getLanguage()
    {
        return self::get('language', DEFAULT_LANGUAGE);
    }

    public static function requireRole($roles)
    {
        if (!self::isLoggedIn()) {
            redirect('auth/login');
        }
        $roles = is_array($roles) ? $roles : [$roles];
        if (!in_array(strtolower(self::getRole()), array_map('strtolower', $roles))) {
            http_response_code(403);
            die('غير مصرح بالوصول');
        }
    }

    public static function checkTimeout()
    {
        if (!self::isLoggedIn()) {
            return;
        }
        $lastActivity = self::get('last_activity', 0);
        $timeout = SESSION_TIMEOUT * 60;
        if (time() - $lastActivity > $timeout) {
            Audit::log('تسجيل_خروج', 'Sessions', Session::getUserId(), null, json_encode(['reason' => 'session_timeout']));
            self::destroy();
            redirect('auth/login?expired=1');
        }
        self::set('last_activity', time());
    }
}
