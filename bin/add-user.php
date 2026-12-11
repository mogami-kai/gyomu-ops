<?php
declare(strict_types=1);

// 利用者を足して、招待のリンクを出す（サーバーで。最初の管理者を作るとき。2人目からは画面の「利用者」で）。
//   sudo -u gyomu php bin/add-user.php <ログインID> <名前> [office|view|admin]          LINE で本人に送る文を出す
//   sudo -u gyomu php bin/add-user.php <ログインID> <名前> admin --link-only             リンクだけ（setup-ubuntu.sh が使う）
// もういる ID で、まだパスワードを決めていなければリンクを出し直す。決めてあれば何もしない。
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Config;
use App\Db;
use App\Users\Users;
use App\Web\UserError;

Config::all();
$args = array_values(array_filter(array_slice($argv, 1), fn($a) => !str_starts_with($a, '--')));
$linkOnly = in_array('--link-only', $argv, true);
[$login, $name, $role] = $args + [null, null, 'office'];
if ($login === null || $name === null) {
    fwrite(STDERR, "使い方: php bin/add-user.php <ログインID> <名前> [office|view|admin] [--link-only]\n");
    exit(1);
}
$base = rtrim((string) Config::get('app_url'), '/');
if (!str_starts_with($base, 'https://') && Config::get('app_env') === 'production') {
    fwrite(STDERR, "APP_URL（https://〜）がまだ。.env に入れてから\n");
    exit(1);
}
try {
    $u = Db::one('SELECT * FROM users WHERE login = ?', [Users::normLogin($login)]);
    if ($u !== null && $u['pass_hash'] !== null) {
        echo "「{$u['login']}」はもうパスワードを決めてあります（出し直すときは画面の「利用者」で）\n";
        exit(0);
    }
    $r = $u === null ? Users::add($login, $name, $role) : ['id' => (int) $u['id']] + Users::invite((int) $u['id']);
} catch (UserError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$u = Db::one('SELECT * FROM users WHERE id = ?', [$r['id']]);
$url = $base . '/invite/' . $r['token'];
echo $linkOnly ? $url . "\n（" . date('n/j', strtotime($r['until'])) . "まで・1回だけ。ログインID：{$u['login']}）\n" : Users::inviteText($u, $url, $r['until']) . "\n";
