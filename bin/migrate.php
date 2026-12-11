<?php
declare(strict_types=1);

// database/migrations/ の番号つきの SQL を、まだ入れていない物だけ順に入れる。
//   php bin/migrate.php          入れる
//   php bin/migrate.php --fresh  テスト用の DB だけ：全部消して入れ直す
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Db;

App\Config::all();
$fresh = in_array('--fresh', $argv, true);
$db = (string) Db::value('SELECT DATABASE()');
if ($fresh) {
    if (!str_contains($db, 'test')) {
        fwrite(STDERR, "--fresh はテスト用の DB（名前に test）だけ。今の DB：{$db}\n");
        exit(1);
    }
    Db::exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (Db::all('SHOW TABLES') as $r) {
        Db::exec('DROP TABLE `' . str_replace('`', '', (string) array_values($r)[0]) . '`');
    }
    Db::exec('SET FOREIGN_KEY_CHECKS = 1');
}
App\Schema::migrate(function (string $v): void {
    echo "入れた：{$v}\n";
});
echo "DB {$db} は最新\n";
