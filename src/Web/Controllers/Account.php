<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Users\Users;
use App\Web\Auth;
use App\Web\Http;
use App\Web\UserError;
use App\Web\View;

/** ログイン・ログアウト・招待のリンクからパスワードを決める */
final class Account
{
    public static function loginForm(): void
    {
        if (Auth::user() !== null) {
            Http::redirect(self::next());
        }
        View::page('ログイン', 'login', ['bare' => true, 'next' => self::next(), 'login' => '']);
    }

    public static function login(): void
    {
        $login = Http::post('login');
        try {
            $u = Users::attempt($login, (string) ($_POST['password'] ?? ''), Auth::ip());
        } catch (UserError $e) {
            http_response_code(401);
            View::page('ログイン', 'login', ['bare' => true, 'next' => self::next(), 'login' => $login, 'error' => $e->getMessage()]);
            return;
        }
        Auth::signIn($u);
        Http::redirect(self::next());
    }

    public static function logout(): void
    {
        Auth::signOut();
        Http::redirect('/login');
    }

    public static function inviteForm(string $token): void
    {
        $u = Users::byInvite($token);
        if ($u === null) {
            http_response_code(410);
        }
        View::page('パスワードを決める', 'invite', ['bare' => true, 'u' => $u]);
    }

    public static function invite(string $token): void
    {
        $u = Users::byInvite($token);
        if ($u === null) {
            http_response_code(410);
            View::page('パスワードを決める', 'invite', ['bare' => true, 'u' => null]);
            return;
        }
        try {
            Users::setPassword((int) $u['id'], (string) ($_POST['password'] ?? ''), (string) ($_POST['password2'] ?? ''));
        } catch (UserError $e) {
            View::page('パスワードを決める', 'invite', ['bare' => true, 'u' => $u, 'error' => $e->getMessage()]);
            return;
        }
        Auth::signIn($u);
        Http::flash('ok', 'パスワードを設定しました。以後はログインID とこのパスワードでログインできます。');
        Http::redirect('/');
    }

    /** ログインのあとに戻る所（このサイトの中のパスだけ） */
    private static function next(): string
    {
        $n = Http::query('next', '/');
        return preg_match('#^/(?![/\\\\])[^\s]*$#', $n) && !str_starts_with($n, '/login') ? $n : '/';
    }
}
