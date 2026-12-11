<?php
declare(strict_types=1);

namespace App;

final class Config
{
    private static ?array $values = null;

    public static function all(): array
    {
        if (self::$values === null) {
            self::loadDotEnv(dirname(__DIR__) . '/.env');
            self::$values = require dirname(__DIR__) . '/config.php';
            date_default_timezone_set(self::$values['timezone']);
        }
        return self::$values;
    }

    public static function get(string $path, mixed $default = null): mixed
    {
        $v = self::all();
        foreach (explode('.', $path) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) {
                return $default;
            }
            $v = $v[$k];
        }
        return $v;
    }

    /** テスト用に設定を差し替える */
    public static function override(array $values): void
    {
        self::$values = array_replace_recursive(self::all(), $values);
    }

    private static function loadDotEnv(string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $line, 2));
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            if (preg_match('/^[A-Z0-9_]+$/', $k) && getenv($k) === false) {
                putenv("{$k}={$v}");
            }
        }
    }
}
