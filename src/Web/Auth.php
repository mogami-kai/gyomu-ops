<?php
declare(strict_types=1);

namespace App\Web;

use App\Config;
use App\Db;
use App\Users\Users;

final class Auth
{
    public const COOKIE = 'gyomu_auth';
    private static ?array $user = null;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $dir = (string) Config::get('session_dir', '');
        if ($dir !== '' && is_dir($dir)) {
            session_save_path($dir);
            ini_set('session.gc_maxlifetime', '86400');
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '100');
        }
        session_name('gyomu_session');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => self::https()]);
        session_start();
        if (!isset($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
    }

    /** クッキーのログインの鍵から、今の利用者を決める */
    public static function resolve(): void
    {
        $t = $_COOKIE[self::COOKIE] ?? '';
        self::$user = is_string($t) && $t !== '' ? Users::byToken($t) : null;
    }

    public static function user(): ?array
    {
        return self::$user;
    }

    public static function can(string $what): bool
    {
        $role = (string) (self::$user['role'] ?? '');
        return match ($what) {
            'admin' => $role === 'admin',
            'edit' => in_array($role, ['admin', 'office'], true),
            default => $role !== '',
        };
    }

    public static function signIn(array $u): void
    {
        $t = Users::issueToken((int) $u['id']);
        setcookie(self::COOKIE, $t, ['expires' => time() + Users::TOKEN_DAYS * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => self::https()]);
        session_regenerate_id(true);
        self::$user = Users::byToken($t);
        self::log('login', ['path' => '/login']);
    }

    public static function signOut(): void
    {
        $t = $_COOKIE[self::COOKIE] ?? '';
        if (is_string($t) && $t !== '') {
            Users::dropToken($t);
        }
        self::log('logout', []);
        setcookie(self::COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => self::https()]);
        $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
        session_regenerate_id(true);
        self::$user = null;
    }

    /** 何をしたかの控え（誰が・どの画面の操作か）。中身の個人の情報は残さない */
    public static function log(string $action, array $detail): void
    {
        Db::exec('INSERT INTO events (ip, user_id, action, detail) VALUES (?, ?, ?, ?)', [
            mb_substr(self::ip(), 0, 45), self::$user['id'] ?? null, mb_substr($action, 0, 60), json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    public static function ip(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    public static function https(): bool
    {
        return ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
    }

    public static function csrf(): string
    {
        return (string) ($_SESSION['csrf'] ?? '');
    }

    public static function checkCsrf(): void
    {
        $t = $_POST['_csrf'] ?? '';
        if (!is_string($t) || !hash_equals(self::csrf(), $t)) {
            $max = (string) ini_get('post_max_size');
            $bytes = (int) $max * (['K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper(substr($max, -1))] ?? 1);
            $tooBig = $_POST === [] && $bytes > 0 && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $bytes;
            http_response_code($tooBig ? 413 : 400);
            View::page('エラー', 'error', ['message' => $tooBig
                ? 'ファイルの容量が上限を超えたため受け付けられませんでした（' . ini_get('post_max_size') . 'B まで）。'
                : '画面の有効期限が切れました。前の画面に戻り、読み込み直してからやり直してください。', 'bare' => self::$user === null]);
            exit;
        }
    }
}
