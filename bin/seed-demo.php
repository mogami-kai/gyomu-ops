<?php
declare(strict_types=1);

// 画面を試すための架空のデータ（人の名前・店の流れは架空。本物の人は入れない）。手元の DB だけ。
//   php bin/seed-demo.php            空の DB に入れる
//   php bin/seed-demo.php --again    入れ直す（架空のデータの DB だけ。前のデータを消す）
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Config;
use App\Db;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\People\Ledger;

App\Config::all();
if (!in_array(Config::get('app_env'), ['local', 'test'], true) || !preg_match('/127\.0\.0\.1|localhost/', (string) Config::get('db.dsn'))) {
    fwrite(STDERR, "手元の DB（APP_ENV=local）だけ\n");
    exit(1);
}
if ((int) Db::value('SELECT COUNT(*) FROM people') > 0) {
    if (!in_array('--again', $argv, true) || (int) Db::value("SELECT COUNT(*) FROM people WHERE note <> '架空'") > 0) {
        fwrite(STDERR, "DB が空ではありません（架空のデータだけなら --again で入れ直す）\n");
        exit(1);
    }
    Db::exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['form_files', 'form_responses', 'person_emails', 'person_aliases', 'person_codes', 'shift_entries', 'shiftalk_rows', 'imports', 'unlinked_names', 'expense_marks', 'fixes', 'hotels', 'outputs', 'events', 'line_reports', 'line_names', 'claim_picks', 'claim_fills', 'store_areas', 'reminders', 'change_log', 'people', 'users', 'user_tokens', 'login_fails'] as $t) {
        Db::exec("TRUNCATE TABLE {$t}");
    }
    Db::exec('SET FOREIGN_KEY_CHECKS = 1');
}

$people = [
    ['青木 健', 'アオキ ケン', 'aoki@example.com'], ['上田 空', 'ウエダ ソラ', 'ueda@example.com'], ['石井 瑞穂', 'イシイ ミズホ', 'ishii@example.com'],
    ['岡 陸', 'オカ リク', 'oka@example.com'], ['木村 葵', 'キムラ アオイ', 'kimura@example.com'], ['川口 悠', 'カワグチ ユウ', ''],
    ['森 奏', 'モリ カナデ', ''], ['西田 翔', 'ニシダ ショウ', ''], ['中川 真', 'ナカガワ マコト', 'nakagawa@example.com'], ['野口 蒼', 'ノグチ アオ', 'noguchi@example.com'],
];
foreach ($people as [$name, $kana, $mail]) {
    $id = Ledger::add($name, ['kana' => $kana, 'note' => '架空']);
    if ($mail !== '') {
        Ledger::linkEmail($id, $mail, 'manual');
    }
}
Ledger::linkCode((int) Ledger::byName('上田 空'), 'fro011', '上田 空');
Ledger::linkCode((int) Ledger::byName('森 奏'), 'fro012', '森 奏');
Ledger::linkCode((int) Ledger::byName('中川 真'), 'fro013', '中川 真');
Ledger::linkAlias((int) Ledger::byName('青木 健'), '青木', 'manual');

$head = '明細番号,シフト日,利用日,スタッフコード,スタッフ名,交通手段,交通機関名,出発駅,路線,到着駅,往復/片道,税込金額[円],備考,職種名,店舗名';
$t = ["\xEF\xBB\xBF" . $head];
$n = 1;
foreach (['2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06'] as $d) {
    $t[] = implode(',', [$n++, str_replace('-', '/', $d), str_replace('-', '/', $d), 'fro011', '上田 空', '鉄道', 'JR', '甲駅', '', '乙駅', '往復', '1140', '', 'ディレクター', '群）ジョーシン太田イオンモール店']);
    $t[] = implode(',', [$n++, str_replace('-', '/', $d), str_replace('-', '/', $d), 'fro013', '中川 真', '鉄道', 'JR', '丙駅', '', '丁駅', '往復', '980', '', 'クローザー', '埼）ジョーシン羽生イオンモール店']);
}
$t[] = implode(',', [$n++, '2026/12/03', '2026/12/03', 'fro012', '森 奏', '鉄道', 'JR', '戊駅', '', '乙駅', '往復', '1520', '', 'クローザー', '群）ジョーシン太田イオンモール店']);
$t[] = implode(',', [$n++, '2026/12/04', '2026/12/04', 'fro012', '森 奏', '鉄道', 'JR', '戊駅', '', '乙駅', '片道', '760', '', 'クローザー', '群）ジョーシン太田イオンモール店']);
$t[] = implode(',', [$n++, '2026/12/05', '2026/12/05', 'fro099', '遠藤 拓', '鉄道', 'JR', '己駅', '', '乙駅', '往復', '2000', '', 'クローザー', '群）ジョーシン太田イオンモール店']);
Importer::import('download_transportations_demo.csv', implode("\r\n", $t) . "\r\n");

$days = implode(',', range(1, 31));
$row = static fn(string $a, array $cells): string => $a . ',docomo,フロンチャー,,,,' . implode(',', array_replace(array_fill(0, 31, ''), $cells));
$csv = "12月,,,,,," . implode(',', array_fill(0, 31, '')) . "\n従業員名,,,,,,{$days}\n社員,キャリア,補足,性別,希望日収集,スキシ\n"
    . $row('青木(TL)', [2 => 'ビック立川', 3 => 'ビック立川', 4 => 'ビック立川', 5 => 'ビック立川']) . "\n"
    . $row('西田 翔', [2 => 'ビック立川', 3 => 'ビック立川', 4 => 'ビック立川', 5 => 'ビック立川']) . "\n"
    . $row('川口 悠', [3 => 'ジョーシン太田', 4 => 'ジョーシン太田']) . "\n"
    . $row('岡 陸', [2 => 'ヤマダ横浜', 3 => '埋めて？']) . "\n";
Importer::import('総合シフト - 12月.csv', $csv);
// 2回目の取り込み：12/6 の立川が西田 → 森（変わった印と「外れた人」を見る）
Importer::import('総合シフト - 12月 (1).csv', str_replace($row('西田 翔', [2 => 'ビック立川', 3 => 'ビック立川', 4 => 'ビック立川', 5 => 'ビック立川']), $row('西田 翔', [2 => 'ビック立川', 3 => 'ビック立川', 4 => 'ビック立川']) . "\n" . $row('森 奏', [5 => 'ビック立川']), $csv));
// LINE の実施報告（トーク履歴を保存したテキストの形）。12/4 は西田が来ず森が入った。12/5 の太田は日付の写し間違い
$line = "[LINE] イベント実施報告(TL様)のトーク履歴\n保存日時：2026/12/08 9:00\n\n"
    . "2026/12/03(木)\n09:50\t青木 健\t\"12/3店舗名ビックカメラ立川\nスタッフ名→青木、西田\n\n入店時間→9:40\"\n"
    . "10:01\t岡 陸\t\"12/3 店舗名ヤマダ横浜\nスタッフ名→岡\n\n入店時間→9:40\"\n"
    . "2026/12/04(金)\n09:48\t青木 健\t\"12/4店舗名ビックカメラ立川\nスタッフ名→青木、森\"\n"
    . "09:55\t川口 悠\t\"12/4 店舗名 ジョーシン太田\nスタッフ名→川口\"\n"
    . "2026/12/05(土)\n09:47\t青木 健\t\"12/5店舗名ビックカメラ立川\nスタッフ名→青木、西田\"\n"
    . "09:52\t川口 悠\t\"12/4 店舗名 ジョーシン太田\nスタッフ名→川口\"\n";
Importer::import('[LINE] イベント実施報告(TL様).txt', $line);
// フロンチャーのグループのネーム（架空）。12/2 に横浜の CL を差し替えた（後の発言を使う）
\App\Import\LineNames::store([
    ['day' => '2026-12-01', 'hhmm' => '23:10', 'text' => "@【フロンチャー】 担当\nお世話になっております。\nこちら来週のネームとなっております。\n\nビックカメラ立川3〜6日\nDL：青木　健（アオキ　ケン）\nCL：川口　悠（カワグチ　ユウ）\nCL：3、4日西田　翔（ニシダ　ショウ）→5、6日森　奏（モリ　カナデ）\n\nヤマダ電機横浜本店3-6日\nDL：木村　葵（キムラ　アオイ）★\nCL：4-6日石井　瑞穂（イシイ　ミズホ）\nCL：3日岡　陸（オカ　リク）\nCL：野口　蒼（ノグチ　アオ）\n\nご確認よろしくお願いします！"],
    ['day' => '2026-12-02', 'hhmm' => '18:40', 'text' => "@【フロンチャー】 担当\nこちら修正後のネームとなっております。\n\nヤマダ電機横浜本店3-6日\nDL：木村　葵（キムラ　アオイ）★\nCL：4-6日石井　瑞穂（イシイ　ミズホ）\nCL：3日岡　陸（オカ　リク）\n→4-6日橋本　凛（ハシモト　リン）\nCL：野口　蒼（ノグチ　アオ）"],
]);
// ネクセルのグループのネーム（架空）。週と日の見出し・店・次の行のカナ。12/5 に文章で差し替え（三浦 → 藤本）
\App\Import\LineNames::store(array_map(fn(array $m): array => $m + ['client' => 'nexcel'], [
    ['day' => '2026-12-02', 'hhmm' => '18:39', 'text' => "担当 @先方\nお世話になっております。\n12月12、13日\nこちらでお願い致します。\n\nCL：三浦　陽\n(ミウラ　ヒナタ)\n\nGL：高田　結\n(タカダ　ユイ)"],
    ['day' => '2026-12-05', 'hhmm' => '11:59', 'text' => "担当 @先方\n来週のヨドバシ千葉にご提案させている三浦ですが、急遽稼働が難しくなってしまい、\n\nCL：藤本　蓮\n(フジモト　レン)\n\nに差し替えでのご対応可能でしょうか。"],
    ['day' => '2026-12-09', 'hhmm' => '14:53', 'text' => "担当 @先方\nこちらご提案人材です。\n\n12月3週目\n19、20日\n\nヨドバシ錦糸町\n\nDL：岡　陸\n(オカ　リク)\nCL：高田　結　19日\n(タカダ　ユイ)\nGL：内田　花\n(ウチダ　ハナ)"],
]));
foreach ([['s-1', '西田 翔', 'フル稼働（休みたい日を選ぶ）', ['1/3（土）', '1/4（日）', '1/12（月・祝）']], ['s-2', '森 奏', 'スポット（出られる日を選ぶ）', ['1/3（土）', '1/10（土）', '1/11（日）']],
    ['s-3', '青木 健', 'フル稼働（休みたい日を選ぶ）', ['1/4（日）']]] as [$rid, $who, $how, $picked]) {
    FormInbox::accept(['form' => 'shift', 'response_id' => $rid, 'email' => null, 'submitted_at' => '2026-12-09 20:00:00', 'answers' => array_filter([
        '対象の月' => '2027年1月', '名前' => $who, '働き方' => $how,
        str_starts_with($how, 'フル') ? '休みたい日（あてはまる日を全部）' : '出られる日（あてはまる日を全部）' => $picked,
        'その他・補足' => $rid === 's-1' ? '1/12 は午前だけなら出られます' : '',
    ])]);
}

foreach ([['n-1', '青木 健', 'アオキ ケン', 'aoki@example.com', '甲駅'], ['n-2', '岡 陸', 'オカ リク', 'oka@example.com', '丙駅'], ['n-3', '森 奏', 'モリ カナデ', 'mori@example.com', '丁駅']] as [$rid, $who, $kana, $mail, $st]) {
    FormInbox::accept(['form' => 'roster', 'response_id' => $rid, 'email' => $mail, 'submitted_at' => '2026-11-20 12:00:00', 'answers' => [
        '名前' => $who, 'フリガナ' => $kana, '所属' => $who === '森 奏' ? '株式会社見本' : 'TRENDLINKS', '最寄駅' => $st, '携帯番号' => '090-0000-0000', '緊急連絡先との関係' => '母', '緊急連絡先' => '090-0000-0001',
        '住所の郵便番号' => '000-0000', '住所' => '架空県架空市1-1']]);
}

$base = ['案件先' => 'フロンチャー', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-06', '出勤した日数' => '4', 'バスの合計' => '0', 'タクシーの合計' => '0',
    '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない', '起点（自宅の最寄り駅）' => '甲駅', '終点（店の最寄り駅）' => '乙駅'];
$forms = [
    ['r-1', 'aoki@example.com', ['名前' => '青木 健', '稼働店舗' => 'ビックカメラ 立川店', '役割' => 'ディレクター', '片道の運賃（電車＋バス）' => '500', '電車の合計' => '4000', '新幹線・特急・有料道路などの合計' => '1020']],
    ['r-2', 'kimura@example.com', ['名前' => '木村 葵', '稼働店舗' => 'ヤマダデンキ Tecc LIFE SELECT 横浜本店', '役割' => 'クローザー', '片道の運賃（電車＋バス）' => '800', '電車の合計' => '1600',
        'ホテルに泊まりましたか' => '泊まった', '泊数' => '3', '宿泊費の合計' => '33000', 'ホテルの最寄り駅' => '庚駅', 'ホテルと店の間の片道運賃' => '0', '自宅から店までの移動時間（片道）' => '2時間30分']],
    ['r-3', 'ishii@example.com', ['名前' => '石井 瑞穂', '稼働店舗' => 'ヤマダデンキ Tecc LIFE SELECT 横浜本店', '役割' => 'クローザー', '片道の運賃（電車＋バス）' => '420', '電車の合計' => '3000', '稼働開始日' => '2026-12-04', '出勤した日数' => '3']],
    ['r-4', 'ueda@example.com', ['名前' => '上田 空', '稼働店舗' => 'ジョーシン 太田イオンモール店', '役割' => 'ディレクター', '片道の運賃（電車＋バス）' => '570', '電車の合計' => '4660',
        'ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '7800', 'ホテルの最寄り駅' => '乙駅', 'ホテルと店の間の片道運賃' => '0']],
    // 会社が取った宿（12/11 本人「本人も会社もどちらもある」）：本人は宿泊費 0 で出す。額は事務が入れる
    ['r-6', 'kawaguchi@example.com', ['名前' => '川口 悠', '稼働店舗' => 'ビックカメラ 立川店', '役割' => 'クローザー', '片道の運賃（電車＋バス）' => '650', '電車の合計' => '1300',
        'ホテルに泊まりましたか' => \App\Expense\Claims::CO_HOTEL, '泊数' => '3', '宿泊費の合計' => '0', 'ホテルの最寄り駅' => '辛駅', 'ホテルと店の間の片道運賃' => '0', '自宅から店までの移動時間（片道）' => '2.5h']],
];
// 泊まったのに領収書がまだ届いていない人
$forms[] = ['r-7', 'noguchi@example.com', ['名前' => '野口 蒼', '稼働店舗' => 'ヤマダデンキ Tecc LIFE SELECT 横浜本店', '役割' => 'クローザー', '片道の運賃（電車＋バス）' => '1200', '電車の合計' => '2400',
    'ホテルに泊まりましたか' => '泊まった', '泊数' => '3', '宿泊費の合計' => '25500', 'ホテルの最寄り駅' => '乙駅', 'ホテルと店の間の片道運賃' => '0', '自宅から店までの移動時間（片道）' => '2時間']];
foreach ($forms as [$rid, $mail, $a]) {
    FormInbox::accept(['form' => 'travel', 'response_id' => $rid, 'email' => $mail, 'submitted_at' => '2026-12-07 21:00:00', 'answers' => array_merge($base, $a)]);
}
// 1月分からの新しいフォーム：片道だけ聞く。日数はシフト表、合計はアプリが出す
FormInbox::accept(['form' => 'travel', 'response_id' => 'r-5', 'email' => 'oka@example.com', 'submitted_at' => '2026-12-07 21:00:00', 'answers' => [
    '名前' => '岡 陸', '稼働店舗' => 'ヤマダデンキ Tecc LIFE SELECT 横浜本店', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-03',
    '起点（自宅の最寄り駅）' => '甲駅', '終点（店の最寄り駅）' => '乙駅', '電車の片道' => '300', 'バスの片道' => '0', '備考' => '',
    '電車・バス以外も使いましたか' => 'いいえ', 'ホテルに泊まりましたか' => '泊まっていない']]);
// 同じ週・同じ店を2回出した人（前の日に4日で出し、直して3日で出し直した）
FormInbox::accept(['form' => 'travel', 'response_id' => 'r-3a', 'email' => 'ishii@example.com', 'submitted_at' => '2026-12-06 19:00:00', 'answers' => array_merge($base, $forms[2][2],
    ['電車の合計' => '3360', '稼働開始日' => '2026-12-03', '出勤した日数' => '4'])]);
// 会社の旧フォーム「交通費集計」（12月の2回目まで）。西田は旧フォームだけ（宿泊費・移動時間の欄が無い）。岡は新しいフォームでも出した（新しい方を使う）
Importer::import('交通費集計（回答）.csv', 'タイムスタンプ,メールアドレス,名前（漢字）,案件先,稼働店舗,店舗名（上の質問その他の方のみ）,稼働開始日,稼働終了日,出発駅（電車）,店舗最寄り駅（電車）,交通費金額（電車）片道,交通費集計金額（電車）,出発駅（バス）,店舗最寄り駅（バス）,交通費金額（バス）片道,交通費集計金額（バス）,ホテル利用,ホテル最寄り駅（電車）,ホテル最寄り駅（バス）,ホテル最寄りからの交通費,交通費総合計金額' . "\n"
    . "2026/12/07 22:10:00,,西田 翔,フロンチャー,ビックカメラ 立川店,,2026/12/03,2026/12/05,壬駅,乙駅,1500,3000,,,,,有り,乙駅,,0,3000\n"
    . "2026/12/06 08:00:00,,岡 陸,フロンチャー,ヤマダデンキ Tecc LIFE SELECT 横浜本店,,2026/12/03,2026/12/03,丙駅,乙駅,300,600,,,,,無し,,,,600\n");
$dir = rtrim((string) Config::get('storage_dir'), '/') . '/demo';
@mkdir($dir, 0700, true);
$py = 'import sys;sys.path.insert(0,sys.argv[1]);import make_receipts as mr;from PIL import Image,ImageDraw' . "\n"
    . 'im=Image.new("RGB",(900,1300),"white");d=ImageDraw.Draw(im);d.rectangle((20,20,880,1280),outline="black",width=4)' . "\n"
    . 'y=80' . "\n" . 'for t,s in zip(sys.argv[3].split("|"),(70,40,40,60,34)):' . "\n"
    . '    d.text((70,y),t,fill="black",font=mr.jp_font(s));y+=s*2+30' . "\n"
    . 'im.save(sys.argv[2])';
$receipts = [
    ['p-1', '木村 葵', 'ヤマダデンキ Tecc LIFE SELECT 横浜本店', 'ホテル', '2026-12-03', '33000', '領収書（架空）|ホテルサンプル庚駅前|木村 葵 様　3泊|¥33,000|見本・本物ではありません'],
    ['p-2', '青木 健', 'ビックカメラ 立川店', '新幹線・特急', '2026-12-03', '1020', '領収書（架空）|特急券サンプル|青木 健 様|¥1,020|見本・本物ではありません'],
    ['p-3', '上田 空', 'ジョーシン 太田イオンモール店', 'ホテル', '2026-12-05', '7800', '領収書（架空）|ホテルサンプル乙駅前|上田 空 様　1泊|¥7,800|見本・本物ではありません'],
];
foreach ($receipts as [$rid, $who, $store, $kind, $d, $yen, $text]) {
    $file = "{$dir}/{$rid}.png";
    shell_exec(implode(' ', array_map('escapeshellarg', [(string) Config::get('python'), '-c', $py, (string) Config::get('tools_dir'), $file, $text])));
    FormInbox::accept(['form' => 'receipt', 'response_id' => $rid, 'email' => null, 'submitted_at' => '2026-12-08 09:00:00', 'answers' => [
        '誰の分か（名前）' => $who, '案件先' => 'フロンチャー', '稼働店舗' => $store, '種類' => $kind, '利用した日' => $d, '金額（税込）' => $yen]]);
    $pk = (int) Db::value('SELECT id FROM form_responses WHERE response_id = ?', [$rid]);
    $b = (string) file_get_contents($file);
    Db::exec('INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$pk, '領収書の写真', $rid, "{$rid}.png", 'image/png', strlen($b), hash('sha256', $b), "demo/{$rid}.png"]);
}
// 画面を試す利用者（架空・手元だけ）。パスワードは3人とも demo-pass-2026
foreach ([['demo-admin', '見本 管理者', 'admin'], ['demo-office', '見本 事務', 'office'], ['demo-view', '見本 見るだけ', 'view']] as [$login, $name, $role]) {
    Db::exec('INSERT INTO users (login, name, role, pass_hash) VALUES (?, ?, ?, ?)', [$login, $name, $role, password_hash('demo-pass-2026', PASSWORD_DEFAULT)]);
}
echo "架空のデータを入れました：人 " . Db::value('SELECT COUNT(*) FROM people') . "・フォーム " . Db::value('SELECT COUNT(*) FROM form_responses') . "・シフトーク " . Db::value('SELECT COUNT(*) FROM shiftalk_rows') . "行・利用者 3（demo-admin／demo-office／demo-view）\n";
