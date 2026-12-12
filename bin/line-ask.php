<?php
declare(strict_types=1);

// Mac の30分おきの取り込み（line-sync/home/every30.command）が1分おきに流す。画面で「LINE 更新」が押されていたら、すぐ取り込む。
//   php bin/line-ask.php      頼まれていれば 0 で終わる（頼まれていなければ 1）。Mac の最後の取り込みの様子も本番に伝える
// 宛先と合言葉は line-push.php と同じ ~/.config/gyomu-ops/push.json。合言葉は画面に出さない
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Config;
use App\Forms\FormInbox;

Config::all();
$conf = getenv('GYOMU_PUSH_CONF') ?: ((string) getenv('HOME') . '/.config/gyomu-ops/push.json');
$c = is_file($conf) ? json_decode((string) file_get_contents($conf), true) : null;
if (!is_array($c) || !is_string($c['url'] ?? null) || strlen((string) ($c['secret'] ?? '')) < 32) {
    exit(1);
}
$last = [];
$log = dirname((string) Config::get('line_sync_db')) . '/home_cycle.jsonl';
if (is_file($log) && ($fh = fopen($log, 'r')) !== false) {
    fseek($fh, max(0, filesize($log) - 4000));
    $lines = array_values(array_filter(explode("\n", (string) stream_get_contents($fh)), fn($x) => trim($x) !== ''));
    fclose($fh);
    $j = json_decode((string) end($lines), true);
    if (is_array($j)) {
        $last = array_intersect_key($j, array_flip(['step', 'why', 'error', 'state', 'at']));
    }
}
$body = json_encode(['poll' => $last], JSON_UNESCAPED_UNICODE) ?: '{"poll":{}}';
$ts = (string) time();
$ctx = stream_context_create(['http' => [
    'method' => 'POST', 'timeout' => 20, 'ignore_errors' => true,
    'header' => "Content-Type: application/json\r\nX-Timestamp: {$ts}\r\nX-Signature: " . FormInbox::sign((string) $c['secret'], $ts, $body) . "\r\n",
    'content' => $body,
]]);
$r = json_decode((string) @file_get_contents($c['url'] . '/hook/line', false, $ctx), true);
if (!is_array($r) || ($r['ok'] ?? false) !== true) {
    fwrite(STDERR, "本番に聞けなかった\n");
    exit(1);
}
if (is_array($r['ask'] ?? null)) {
    echo '画面から頼まれた（' . ($r['ask']['at'] ?? '') . "）\n";
    exit(0);
}
exit(1);
