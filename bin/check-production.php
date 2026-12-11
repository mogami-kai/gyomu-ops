<?php
declare(strict_types=1);

// 本番の点検（サーバーで: sudo -u gyomu php bin/check-production.php）。値そのもの（合言葉・パスワード）は出さない。
// NG が1つでもあれば 1 で終わる。「まだ」は本人の作業待ち（ひな形・最初の管理者）で、動きは止めない。
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Config;
use App\Db;
use App\Output\Templates;

Config::all();
$ng = 0;
$say = static function (string $st, string $msg) use (&$ng): void {
    if ($st === 'NG') {
        $ng++;
    }
    echo str_pad($st, 4) . ' ' . $msg . "\n";
};
$root = dirname(__DIR__);

$say(Config::get('app_env') === 'production' ? 'OK' : 'NG', 'APP_ENV=' . Config::get('app_env'));
$url = (string) Config::get('app_url');
$say(str_starts_with($url, 'https://') ? 'OK' : 'NG', 'APP_URL ' . ($url !== '' ? $url : '（空）'));
$say(trim((string) Config::get('allowed_ips')) === '*' ? 'OK' : 'NG', 'ALLOWED_IPS=* （インターネットから開く。守りはログイン）');
$env = $root . '/.env';
$say(is_file($env) && (fileperms($env) & 0o007) === 0 ? 'OK' : 'NG', '.env はほかの利用者から読めない');
foreach (['form_secret' => 'FORM_SECRET（フォーム）', 'line_secret' => 'LINE_SECRET（Mac の LINE）'] as $k => $label) {
    $say(strlen((string) Config::get($k)) >= 32 ? 'OK' : 'NG', $label . ' が 32文字以上');
}

try {
    Db::value('SELECT 1');
    $have = array_column(Db::all('SELECT version FROM schema_migrations'), 'version');
    $want = array_map(fn($f) => substr(basename($f), 0, 4), array_filter(glob($root . '/database/migrations/[0-9][0-9][0-9][0-9]_*.sql') ?: [], fn($f) => !str_ends_with($f, '.down.sql')));
    $miss = array_diff($want, $have);
    $say($miss === [] ? 'OK' : 'NG', 'DB につながる・テーブルは最新' . ($miss ? '（足りない: ' . implode(',', $miss) . '）' : ''));
    $admins = (int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND pass_hash IS NOT NULL");
    $say($admins > 0 ? 'OK' : 'まだ', $admins > 0 ? "管理者 {$admins}人" : '管理者がまだパスワードを決めていない（招待のリンクを開く）');
    $users = (int) Db::value('SELECT COUNT(*) FROM users WHERE active = 1 AND pass_hash IS NOT NULL');
    echo "     使える利用者 {$users}人\n";
    $line = Db::value("SELECT MAX(at) FROM events WHERE action = 'line'");
    echo '     LINE を最後に受け取った: ' . ($line ?? 'まだ') . "\n";
} catch (\Throwable $e) {
    $say('NG', 'DB: ' . $e->getMessage());
}

foreach (['storage_dir', 'out_dir', 'template_dir', 'session_dir'] as $k) {
    $d = (string) Config::get($k);
    $say($d !== '' && is_dir($d) && is_writable($d) ? 'OK' : 'NG', "{$k} に書ける（{$d}）");
}

$py = (string) Config::get('python');
$out = [];
exec(escapeshellarg($py) . ' -c ' . escapeshellarg('import openpyxl, lxml, PIL, pypdfium2, pillow_heif; print("ok")') . ' 2>&1', $out, $rc);
$say($rc === 0 ? 'OK' : 'NG', 'Python の道具（openpyxl・lxml・Pillow・pypdfium2・pillow-heif）' . ($rc ? '：' . implode(' ', array_slice($out, -1)) : ''));
$say(is_file('/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc') || PHP_OS_FAMILY === 'Darwin' ? 'OK' : 'NG', '日本語の字（領収書の見本の画像）');

foreach (Templates::LABELS as $k => $label) {
    $s = Templates::state($k);
    $where = $k === 'kanshinetsu_report' ? '（事務が「提出ファイル」の「表を置く」で、先方から届いたその月の表を置く）' : ' のひな形（管理者が「設定」で置く）';
    $say($s['ok'] ? 'OK' : 'まだ', $label . ($s['ok'] ? '' : $where));
}

echo $ng === 0 ? "\n点検 NG なし\n" : "\n点検 NG {$ng}件\n";
exit($ng === 0 ? 0 : 1);
