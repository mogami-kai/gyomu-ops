<?php
declare(strict_types=1);

namespace App\Web;

use App\Config;
use App\Web\Controllers\Account;
use App\Web\Controllers\Expenses;
use App\Web\Controllers\Files;
use App\Web\Controllers\Home;
use App\Web\Controllers\Hook;
use App\Web\Controllers\Imports;
use App\Web\Controllers\People;
use App\Web\Controllers\Prep;
use App\Web\Controllers\Settings;
use App\Web\Controllers\Shift;
use App\Web\Controllers\Users;

/**
 * 画面の入口。一人ずつのログイン（ID とパスワード）がないと、ログインと招待のリンクの画面しか開けない。
 * 役割：管理者＝全部と利用者の管理／事務＝見る・直す・ファイルを作る／見るだけ＝変える操作はできない。
 * 受け口（/hook/form は Google から・/hook/line は Mac の LINE から）はログインの代わりに合言葉で確かめる。
 * 接続元は ALLOWED_IPS で絞れる（手元は 127.0.0.1 だけ。本番はインターネットから開くので *）。
 */
final class App
{
    private const ROUTES = [
        ['GET', '#^/login$#', [Account::class, 'loginForm']],
        ['POST', '#^/login$#', [Account::class, 'login']],
        ['POST', '#^/logout$#', [Account::class, 'logout']],
        ['GET', '#^/invite/([A-Za-z0-9_-]{20,64})$#', [Account::class, 'inviteForm']],
        ['POST', '#^/invite/([A-Za-z0-9_-]{20,64})$#', [Account::class, 'invite']],
        ['GET', '#^/users$#', [Users::class, 'index']],
        ['POST', '#^/users$#', [Users::class, 'add']],
        ['POST', '#^/users/(\d+)/invite$#', [Users::class, 'invite']],
        ['POST', '#^/users/(\d+)/role$#', [Users::class, 'role']],
        ['POST', '#^/users/(\d+)/active$#', [Users::class, 'active']],
        ['GET', '#^/settings$#', [Settings::class, 'index']],
        ['POST', '#^/settings/template$#', [Settings::class, 'template']],
        ['GET', '#^/$#', [Home::class, 'index']],
        ['GET', '#^/expenses$#', [Expenses::class, 'index']],
        ['POST', '#^/expenses/mark$#', [Expenses::class, 'mark']],
        ['POST', '#^/expenses/hotel$#', [Expenses::class, 'hotel']],
        ['POST', '#^/expenses/pick$#', [Expenses::class, 'pick']],
        ['POST', '#^/expenses/nofile$#', [Expenses::class, 'nofile']],
        ['POST', '#^/expenses/fill$#', [Expenses::class, 'fill']],
        ['POST', '#^/expenses/receipt$#', [Expenses::class, 'receipt']],
        ['GET', '#^/prep$#', [Prep::class, 'index']],
        ['POST', '#^/prep/remind$#', [Prep::class, 'remind']],
        ['POST', '#^/prep/ok$#', [Prep::class, 'ok']],
        ['POST', '#^/prep/area$#', [Prep::class, 'area']],
        ['GET', '#^/files$#', [Files::class, 'index']],
        ['POST', '#^/files/build$#', [Files::class, 'build']],
        ['POST', '#^/files/separate$#', [Files::class, 'separate']],
        ['POST', '#^/files/book$#', [Files::class, 'book']],
        ['GET', '#^/files/(\d+)/download$#', [Files::class, 'download']],
        ['GET', '#^/files/(\d+)/check$#', [Files::class, 'check']],
        ['POST', '#^/files/(\d+)/submitted$#', [Files::class, 'submitted']],
        ['GET', '#^/shift$#', [Shift::class, 'index']],
        ['GET', '#^/dayoff$#', [Shift::class, 'dayoff']],
        ['GET', '#^/people$#', [People::class, 'index']],
        ['POST', '#^/people$#', [People::class, 'add']],
        ['POST', '#^/people/(\d+)$#', [People::class, 'edit']],
        ['GET', '#^/names$#', [People::class, 'names']],
        ['POST', '#^/names/link$#', [People::class, 'link']],
        ['POST', '#^/names/add$#', [People::class, 'addFromName']],
        ['GET', '#^/imports$#', [Imports::class, 'index']],
        ['POST', '#^/imports$#', [Imports::class, 'upload']],
        ['POST', '#^/line/ask$#', [Imports::class, 'lineAsk']],
        ['GET', '#^/line/state$#', [Imports::class, 'lineState']],
        ['GET', '#^/forms/files/(\d+)$#', [Imports::class, 'formFile']],
    ];

    public static function run(): void
    {
        $local = in_array(Config::get('app_env'), ['local', 'test'], true);
        ini_set('display_errors', $local ? '1' : '0');
        ini_set('log_errors', '1');
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
        if ($path !== '/' && str_ends_with($path, '/')) {
            $path = rtrim($path, '/');
        }
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('Cache-Control: no-store');

        if ($path === '/hook/form') {
            Hook::form($method);
            return;
        }
        if ($path === '/hook/line') {
            Hook::line($method);
            return;
        }

        header('X-Frame-Options: SAMEORIGIN');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; frame-src 'self'; object-src 'self'; form-action 'self'; frame-ancestors 'self'; base-uri 'none'");
        if (!self::ipAllowed((string) ($_SERVER['REMOTE_ADDR'] ?? ''), (string) Config::get('allowed_ips'))) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=UTF-8');
            echo "この接続元からは使えません（ALLOWED_IPS の範囲だけ）。\n";
            return;
        }
        Auth::start();
        try {
            Auth::resolve();
            if ($method === 'POST') {
                Auth::checkCsrf();
            }
            $open = (bool) preg_match('#^/(login|invite/[A-Za-z0-9_-]+)$#', $path);
            if (!$open && Auth::user() === null) {
                $q = (string) ($_SERVER['QUERY_STRING'] ?? '');
                if ($method === 'GET' && $path !== '/') {
                    Http::redirect('/login?next=' . rawurlencode($path . ($q !== '' ? '?' . $q : '')));
                }
                Http::redirect('/login');
            }
            if (!$open && $method === 'POST' && $path !== '/logout' && !Auth::can('edit')) {
                Http::flash('error', '「見るだけ」の役割なので変えられません。変えたいときは管理者に役割を頼んでください。');
                Http::back();
            }
            if ((str_starts_with($path, '/users') || str_starts_with($path, '/settings')) && !Auth::can('admin')) {
                http_response_code(403);
                View::page('エラー', 'error', ['message' => 'この画面は管理者だけが開けます。']);
                return;
            }
            foreach (self::ROUTES as $r) {
                if ($r[0] === $method && preg_match($r[1], $path, $m)) {
                    array_shift($m);
                    if ($method === 'POST' && !$open && $path !== '/logout') {
                        Auth::log(substr(strrchr($r[2][0], '\\') ?: $r[2][0], 1) . '::' . $r[2][1], ['path' => $path]);
                    }
                    try {
                        ($r[2])(...$m);
                    } catch (UserError $e) {
                        Http::flash('error', $e->getMessage());
                        Http::back();
                    }
                    return;
                }
            }
            Http::notFound();
        } catch (\Throwable $e) {
            error_log('[gyomu-ops] ' . $e);
            if (!headers_sent()) {
                http_response_code(500);
            }
            View::page('エラー', 'error', ['message' => $local ? (string) $e : 'エラーが起きました。操作は保存されていないかもしれません。画面を開き直して確かめてください。']);
        }
    }

    public static function ipAllowed(string $ip, string $allowed): bool
    {
        $addr = @inet_pton($ip);
        if ($addr === false) {
            return false;
        }
        foreach (array_filter(array_map('trim', explode(',', $allowed))) as $rule) {
            if ($rule === '*') {
                return true;
            }
            [$net, $bits] = str_contains($rule, '/') ? explode('/', $rule, 2) : [$rule, null];
            $netAddr = @inet_pton($net);
            if ($netAddr === false || strlen($netAddr) !== strlen($addr)) {
                continue;
            }
            $bits = $bits === null ? strlen($addr) * 8 : (int) $bits;
            $bytes = intdiv($bits, 8);
            $rest = $bits % 8;
            if (substr($addr, 0, $bytes) !== substr($netAddr, 0, $bytes)) {
                continue;
            }
            if ($rest === 0 || ((ord($addr[$bytes]) ^ ord($netAddr[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }
        return false;
    }
}
