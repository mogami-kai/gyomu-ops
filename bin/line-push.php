<?php
declare(strict_types=1);

// この Mac の LINE の保存（line-sync）から、実施報告とフロンチャーのグループ（ネーム）の発言を本番の /hook/line へ送る。
//   php bin/line-push.php --init https://〜.ts.net:8443   宛先と合言葉（ここで作る）を ~/.config/gyomu-ops/push.json に置く（権限 600）
//   php bin/line-push.php                                 前回送れた日の3日前から送る（初回は120日分。同じ発言は本番で1回だけ入る）
//   php bin/line-push.php --all                           120日分を送り直す
// 30分おきの取り込み（line-sync/home/every30.command）が、取り込むたびにこれを流す（line-sync/home/settings.json の after）。
// 合言葉は画面に出さない。本番の .env の LINE_SECRET には deploy/setup-ubuntu.sh が同じ値を入れる。
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Config;
use App\Forms\FormInbox;
use App\Import\LineNames;
use App\Import\LineReports;

Config::all();
$conf = getenv('GYOMU_PUSH_CONF') ?: ((string) getenv('HOME') . '/.config/gyomu-ops/push.json');
$args = array_slice($argv, 1);

if (($args[0] ?? '') === '--init') {
    $url = rtrim((string) ($args[1] ?? ''), '/');
    if (!preg_match('#^(https://[A-Za-z0-9.-]+|http://(127\.0\.0\.1|localhost))(:\d+)?$#', $url)) {
        fwrite(STDERR, "使い方: php bin/line-push.php --init https://〜.ts.net:8443\n");
        exit(1);
    }
    $c = is_file($conf) ? (json_decode((string) file_get_contents($conf), true) ?: []) : [];
    $c['url'] = $url;
    $c['secret'] = (string) ($c['secret'] ?? '') !== '' ? $c['secret'] : bin2hex(random_bytes(32));
    save($conf, $c);
    echo "置いた: {$conf}（宛先 {$url}。合言葉はこのファイルの中だけ）\n";
    exit(0);
}

if (!is_file($conf)) {
    echo "本番の宛先がまだ（php bin/line-push.php --init <本番の URL>）。送らなかった\n";
    exit(0);
}
$c = json_decode((string) file_get_contents($conf), true);
if (!is_array($c) || !is_string($c['url'] ?? null) || strlen((string) ($c['secret'] ?? '')) < 32) {
    fwrite(STDERR, "{$conf} が読めない（url と secret）\n");
    exit(1);
}
$all = in_array('--all', $args, true);
$since = !$all && isset($c['last_day']) ? date('Y-m-d', strtotime($c['last_day'] . ' -3 day')) : date('Y-m-d', strtotime('-120 day'));
$db = (string) Config::get('line_sync_db');
try {
    $reports = LineReports::fromLineSync($db, LineReports::talk(), $since);
    $names = [];
    foreach (LineNames::talks() as $client => $talk) {
        try {
            array_push($names, ...array_map(fn(array $m): array => $m + ['client' => $client], LineReports::fromLineSync($db, $talk, $since)));
        } catch (\App\Web\UserError $e) {
            fwrite(STDERR, $e->getMessage() . "（ネームはこのトークを飛ばした）\n");
        }
    }
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$body = json_encode(['reports' => $reports, 'names' => $names], JSON_UNESCAPED_UNICODE) ?: '';
$ts = (string) time();
$ctx = stream_context_create(['http' => [
    'method' => 'POST', 'timeout' => 120, 'ignore_errors' => true,
    'header' => "Content-Type: application/json\r\nX-Timestamp: {$ts}\r\nX-Signature: " . FormInbox::sign((string) $c['secret'], $ts, $body) . "\r\n",
    'content' => $body,
]]);
$res = @file_get_contents($c['url'] . '/hook/line', false, $ctx);
$status = (int) (preg_match('#^HTTP/\S+ (\d+)#', (string) ($http_response_header[0] ?? ''), $m) ? $m[1] : 0);
$r = json_decode((string) $res, true);
if ($status !== 200 || !is_array($r) || ($r['ok'] ?? false) !== true) {
    fwrite(STDERR, sprintf("本番へ送れなかった（%s %s）\n", $status ?: 'つながらない', is_array($r) ? (string) ($r['error'] ?? '') : ''));
    exit(1);
}
$days = array_merge(array_column($reports, 'day'), array_column($names, 'day'));
$c['last_day'] = $days === [] ? ($c['last_day'] ?? $since) : max($days);
save($conf, $c);
printf("本番へ送った（%s から）：実施報告 %d件（新しく %d件）・ネーム %d件（新しく %d行）\n", $since, $r['reports']['seen'], $r['reports']['rows'], $r['names']['seen'], $r['names']['rows']);

function save(string $path, array $c): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    file_put_contents($path . '.part', json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    chmod($path . '.part', 0600);
    rename($path . '.part', $path);
}
