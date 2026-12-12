<?php
declare(strict_types=1);

// Mac の line-sync が保存した LINE の「イベント実施報告」を読んで、アプリに入れる（LINE の保存は読むだけ）。
//   php bin/line-import.php          前回の続きから（直前の3日も読み直す。同じ報告は2回入らない）
//   php bin/line-import.php --all    全部読み直す
// 30分おきの取り込み（line-sync/home/every30.command）が、取り込むたびにこれを流す（line-sync/home/settings.json の after）
// LINE を新しくするのは line-sync（「LINE更新して」）。そのあとにこれを流す。
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Config;
use App\Db;
use App\Import\Importer;
use App\Import\LineReports;

Config::all();
date_default_timezone_set((string) Config::get('timezone'));
// 手元のデモ（架空の人だけの DB）には本物の LINE を入れない。30分おきの取り込み（line-sync）から呼ばれても、ここで止まる
if ((int) Db::value('SELECT COUNT(*) FROM people') > 0 && (int) Db::value("SELECT COUNT(*) FROM people WHERE note <> '架空'") === 0) {
    echo "この DB は架空のデータ（デモ）なので、LINE は入れない\n";
    exit(0);
}
$since = null;
if (!in_array('--all', $argv, true)) {
    $last = Db::value('SELECT MAX(posted_day) FROM line_reports');
    $since = $last ? date('Y-m-d', strtotime($last . ' -3 day')) : null;
}
try {
    $messages = LineReports::fromLineSync((string) Config::get('line_sync_db'), LineReports::talk(), $since);
    $r = Importer::line('line-sync：' . LineReports::talk(), json_encode($messages) ?: '', $messages);
} catch (\Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$seen = json_decode((string) Db::value('SELECT summary FROM imports WHERE id = ?', [$r['id']]), true)['seen'] ?? 0;
printf("LINE 実施報告：読んだ %d件・新しく入れた %d件%s\n", $seen, $r['rows'], $since ? "（{$since} から）" : '（全部）');
$n = \App\Import\LineNames::refresh();
if ($n !== null) {
    printf("LINE ネーム（%s）：読んだ %d件・新しく入れた %d行\n", implode('・', \App\Import\LineNames::talks()), $n['seen'], $n['rows']);
}
