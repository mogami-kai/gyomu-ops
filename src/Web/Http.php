<?php
declare(strict_types=1);

namespace App\Web;

final class Http
{
    public static function redirect(string $to): never
    {
        if (($_SERVER['HTTP_X_SWAP'] ?? '') === '1') {
            // 画面の中身だけ差し替える読み込み: 行き先(#以降も)を返し、画面側で読み直す
            header('X-Swap-Location: ' . $to, true, 204);
            exit;
        }
        header('Location: ' . $to, true, 303);
        exit;
    }

    /** 前の画面に戻る(同じサイトのパスだけ) */
    public static function back(string $fallback = '/'): never
    {
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $p = parse_url($ref);
        if ($ref !== '' && ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') === $host) {
            self::redirect(($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : ''));
        }
        self::redirect($fallback);
    }

    /** @param array<string,mixed> $undo 「元に戻す」ボタン(action と送る値) */
    public static function flash(string $type, string $message, array $undo = []): void
    {
        $_SESSION['flash'][] = ['type' => $type, 'message' => $message] + ($undo === [] ? [] : ['undo' => $undo]);
    }

    /** @return list<array{type:string, message:string}> */
    public static function takeFlash(): array
    {
        $f = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return $f;
    }

    public static function post(string $key, string $default = ''): string
    {
        $v = $_POST[$key] ?? $default;
        return is_string($v) ? trim($v) : $default;
    }

    public static function query(string $key, string $default = ''): string
    {
        $v = $_GET[$key] ?? $default;
        return is_string($v) ? trim($v) : $default;
    }

    public static function intPost(string $key): int
    {
        return (int) self::post($key, '0');
    }

    public static function notFound(): never
    {
        http_response_code(404);
        View::page('エラー', 'error', ['message' => 'ページが見つかりません。']);
        exit;
    }

}
