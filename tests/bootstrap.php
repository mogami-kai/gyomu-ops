<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// テストは必ずテスト用の DB を使う（手元の DB を消さないため）
if (!str_contains((string) getenv('DB_DSN'), 'gyomu_test')) {
    fwrite(STDERR, "DB_DSN がテスト用の DB（gyomu_test）ではありません。\n");
    exit(1);
}
App\Config::all();
