<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config;
use App\Users\Users as U;
use App\Web\Auth;
use App\Web\Http;
use App\Web\View;

/** 利用者（管理者だけ）：人を足す・招待のリンクを出す・役割・止める */
final class Users
{
    public static function index(): void
    {
        $invite = $_SESSION['invite'] ?? null;
        unset($_SESSION['invite']);
        View::page('利用者', 'users', ['users' => U::all(), 'invite' => $invite, 'me' => (int) Auth::user()['id']], 'users');
    }

    public static function add(): void
    {
        $r = U::add(Http::post('login'), Http::post('name'), Http::post('role', 'office'));
        self::showInvite($r['id'], $r['token'], $r['until']);
        Http::flash('ok', '利用者を追加しました。下記の文面を LINE で本人へ送付してください。');
        Http::redirect('/users');
    }

    public static function invite(string $id): void
    {
        $r = U::invite((int) $id);
        self::showInvite((int) $id, $r['token'], $r['until']);
        Http::flash('ok', '招待リンクを発行しました。下記の文面を LINE で本人へ送付してください。');
        Http::redirect('/users');
    }

    public static function role(string $id): void
    {
        U::setRole((int) Auth::user()['id'], (int) $id, Http::post('role'));
        Http::flash('ok', '権限を変更しました。');
        Http::redirect('/users');
    }

    public static function active(string $id): void
    {
        $on = Http::post('on') === '1';
        U::setActive((int) Auth::user()['id'], (int) $id, $on);
        Http::flash('ok', $on ? '利用を再開しました。従前のパスワードでログインできます。' : '利用を停止しました。該当者のログインは無効になりました。');
        Http::redirect('/users');
    }

    /** リンクの鍵は DB に残らないので、この1回だけ画面に出す */
    private static function showInvite(int $id, string $token, string $until): void
    {
        $u = \App\Db::one('SELECT * FROM users WHERE id = ?', [$id]);
        $url = self::base() . '/invite/' . $token;
        $_SESSION['invite'] = ['name' => $u['name'], 'text' => U::inviteText($u, $url, $until)];
    }

    public static function base(): string
    {
        $u = rtrim((string) Config::get('app_url', ''), '/');
        if ($u !== '') {
            return $u;
        }
        return (Auth::https() ? 'https' : 'http') . '://' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
}
