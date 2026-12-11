<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Expense\Claims;
use App\Expense\Store;
use App\Forms\FormInbox;
use App\Output\Builder;
use App\People\Ledger;

/** フォーム（架空の人）→ 首都圏の内訳書。ひな形は本物（読むだけ）。無ければ飛ばす */
final class ShutokenTest extends DbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!is_file((string) Config::get('templates.shutoken_month'))) {
            $this->markTestSkipped('首都圏のひな形が手元に無い');
        }
        Config::override(['tools_dir' => dirname(__DIR__, 2) . '/tools']);
    }

    private function travel(string $id, string $name, string $store, array $more): void
    {
        FormInbox::accept(['form' => 'travel', 'response_id' => $id, 'email' => null, 'submitted_at' => $more['at'] ?? '2026-12-07 10:00:00', 'answers' => array_merge([
            '名前' => $name, '案件先' => 'フロンチャー', '稼働店舗' => $store, '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-06', '出勤した日数' => '4',
            '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500', '電車の合計' => '4000',
            'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない',
        ], array_diff_key($more, ['at' => 1]))]);
    }

    private function cells(string $path, array $refs): array
    {
        $py = 'import json,sys,openpyxl,warnings;warnings.filterwarnings("ignore");ws=openpyxl.load_workbook(sys.argv[1]).worksheets[0];print(json.dumps({r:ws[r].value for r in sys.argv[2:]},ensure_ascii=False))';
        $out = (string) shell_exec(implode(' ', array_map('escapeshellarg', array_merge([(string) Config::get('python'), '-c', $py, $path], $refs))));
        return json_decode($out, true) ?: [];
    }

    public function testFormsBecomeShutokenRows(): void
    {
        Ledger::add('青木 健');
        Ledger::add('木村 葵');
        $this->travel('r1', '木村 葵', 'ヤマダデンキ Tecc LIFE SELECT 横浜本店', ['電車の合計' => '1600', 'ホテルに泊まりましたか' => '泊まった', '泊数' => '3',
            '宿泊費の合計' => '33000', 'ホテルの最寄り駅' => 'C駅', '自宅から店までの移動時間（片道）' => '2時間30分', '片道の運賃（電車＋バス）' => '800']);
        $this->travel('r2', '青木 健', 'ビックカメラ 立川店', ['役割' => 'ディレクター', '新幹線・特急・有料道路などの合計' => '1020']);
        $this->travel('r3', '青木健', 'ビックカメラ 立川店', ['役割' => 'ディレクター', '新幹線・特急・有料道路などの合計' => '1020', 'at' => '2026-12-06 09:00:00']);

        $lines = Claims::week('2026-12-1')['lines'];
        $this->assertCount(2, $lines, '同じ人・店・週の2回目は1行にまとめる');
        $aoki = $lines[0]['name'] === '青木 健' ? $lines[0] : $lines[1];
        $this->assertStringContainsString('2回ある', implode(' ', $aoki['soft']));

        $id = Builder::build('sm', '2026-12');
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [$id]);
        $this->assertSame(0, (int) $o['blocked'], '重複は止めずに「確かめること」に出す');
        $this->assertStringContainsString('2回ある', implode(' ', json_decode((string) $o['report'], true)['notes']));

        Db::exec("INSERT INTO expense_marks (person_id, store, week_key, state) VALUES (?, ?, '2026-12-1', 'done')", [$aoki['person_id'], $aoki['store']]);
        $id = Builder::build('sm', '2026-12');
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [$id]);
        $r = json_decode((string) $o['report'], true);
        $this->assertSame(0, (int) $o['blocked'], implode("\n", $r['stops']));
        $this->assertStringNotContainsString('2回ある', implode(' ', $r['notes']), '確かめたら消える');
        $this->assertSame('首都圏交通費等内訳書（イベント１２月）.xlsx', $o['file_name']);
        $c = $this->cells($this->tmp . '/out/' . $o['path'], ['B7', 'C7', 'D7', 'F7', 'G7', 'J7', 'P7', 'R7', 'G8', 'J8', 'M8', 'P8', 'Q8', 'R8', 'B9']);
        $this->assertSame(['B7' => '12月①', 'C7' => 3, 'D7' => 6, 'F7' => 'ビックカメラ', 'G7' => 'ビックカメラ立川店', 'J7' => '=4000+1020', 'P7' => '青木健', 'R7' => '無し',
            'G8' => 'ヤマダデンキTLS横浜本店', 'J8' => 1600, 'M8' => 33000, 'P8' => '木村葵', 'Q8' => '2.5h', 'R8' => '有り', 'B9' => null], $c);
        $this->assertSame([], array_filter($r['notes'], fn($n) => str_contains($n, '店名')), '9月にあった店名は聞かない');

        // 9月の内訳書に無い店（12月の足立竹の塚・有明ガーデン）は、店ごとでなく1行で聞く
        Ledger::add('上田 空');
        $this->travel('r4', '上田 空', 'ヤマダデンキ Tecc LIFE SELECT 足立竹の塚店', []);
        $this->travel('r5', '上田 空', 'コジマ×ビックカメラ 有明ガーデン店', ['稼働開始日' => '2026-12-10', '稼働終了日' => '2026-12-13']);
        $r = json_decode((string) Db::value('SELECT report FROM outputs WHERE id = ?', [Builder::build('sm', '2026-12')]), true);
        $names = array_values(array_filter($r['notes'], fn($n) => str_contains($n, '店名')));
        $this->assertSame(['9月の内訳書に無い店名 2店（先方の書き方か確かめる）：ヤマダデンキTLS足立竹の塚店・コジマビックカメラ有明ガーデン店'], $names);
    }

    /** 会社が払った宿（12/11 本人）：本人の申請は 0 でも、事務が入れた額で内訳書に「有り」と宿泊費が入る */
    public function testCompanyPaidHotelGoesIntoTheFile(): void
    {
        $pid = Ledger::add('木村 葵');
        $this->travel('r1', '木村 葵', 'ビックカメラ 立川店', ['電車の合計' => '1000', 'ホテルに泊まりましたか' => Claims::CO_HOTEL, '泊数' => '3',
            '宿泊費の合計' => '0', 'ホテルの最寄り駅' => 'C駅', '自宅から店までの移動時間（片道）' => '2.5h']);
        $r = json_decode((string) Db::value('SELECT report FROM outputs WHERE id = ?', [Builder::build('sm', '2026-12')]), true);
        $this->assertStringContainsString('会社が取った宿の額がまだ', implode(' ', $r['notes']));
        Db::exec("INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount, paid_by) VALUES (?, 'ビックカメラ 立川店', '2026-12-1', 'ホテル見本', 3, 30000, 'company')", [$pid]);
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('sm', '2026-12')]);
        $this->assertSame(['J7' => 1000, 'M7' => 30000, 'Q7' => '2.5h', 'R7' => '有り'], $this->cells($this->tmp . '/out/' . $o['path'], ['J7', 'M7', 'Q7', 'R7']));
    }

    public function testReceiptPhotosArePastedOnSecondSheet(): void
    {
        $kimura = Ledger::add('木村 葵');
        Ledger::add('岡 陸');
        $this->travel('r1', '木村 葵', 'ヤマダデンキ Tecc LIFE SELECT 横浜本店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '3', '宿泊費の合計' => '33000',
            'ホテルの最寄り駅' => 'C駅', '自宅から店までの移動時間（片道）' => '2時間30分']);
        $this->travel('r2', '岡 陸', 'ビックカメラ 立川店', ['タクシーの合計' => '1800']);
        $this->travel('r3', '木村 葵', 'ビックカメラ 立川店', ['稼働開始日' => '2026-12-08', '稼働終了日' => '2026-12-09', '出勤した日数' => '2', '新幹線・特急・有料道路などの合計' => '2040']);
        $chunk = fn(string $t, string $d): string => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 20, 30, 8, 2, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress(str_repeat("\0" . str_repeat("\xf0\xf0\xf0", 20), 30))) . $chunk('IEND', '');
        foreach ([['p1', '2026-12-03', 'ヤマダデンキ Tecc LIFE SELECT 横浜本店', 'ホテル', '33000'], ['p2', '2026-12-08', 'ビックカメラ 立川店', '新幹線・特急', '1020'],
            ['p4', '2026-12-09', 'ビックカメラ 立川店', '新幹線・特急', '1020'], ['p3', '2026-12-20', 'ビックカメラ 立川店', 'ホテル', '9000']] as [$rid, $d, $store, $kind, $yen]) {
            FormInbox::accept(['form' => 'receipt', 'response_id' => $rid, 'email' => null, 'submitted_at' => '2026-12-10 10:00:00', 'answers' => [
                '誰の分か（名前）' => '木村 葵', '案件先' => 'フロンチャー', '稼働店舗' => $store, '種類' => $kind, '利用した日' => $d, '金額（税込）' => $yen]]);
            $pk = (int) Db::value("SELECT id FROM form_responses WHERE response_id = ?", [$rid]);
            // 写真は1枚ずつ中身が違う（同じ中身は同じ写真として1枚に数える）
            $one = substr($png, 0, -12) . $chunk('tEXt', "id\0" . $rid) . substr($png, -12);
            file_put_contents("{$this->tmp}/files/{$rid}.png", $one);
            Db::exec('INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$pk, '写真', $rid, "{$rid}.png", 'image/png', strlen($one), hash('sha256', $one), "{$rid}.png"]);
        }
        $this->assertSame($kimura, (int) Db::value("SELECT person_id FROM form_responses WHERE response_id = 'p1'"));

        $id = Builder::build('sm', '2026-12', '見本 事務');
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [$id]);
        $r = json_decode((string) $o['report'], true);
        $this->assertSame(0, (int) $o['blocked'], implode("\n", $r['stops']));
        $this->assertSame('見本 事務', $r['by'], '誰が作ったかを残す');
        $this->assertNotEmpty($r['rows'], '作った時の行を残す（作った後に何が変わったかを見せる元）');
        $this->assertSame([], $r['open'], '確認待ちのまま作った人は呼んだ側が渡す');
        $due = array_values(array_filter(\App\Output\Due::month('2026-12', \App\Expense\Prep::month('2026-12', '2027-01-05')['entries'], \App\Expense\Prep::month('2026-12', '2027-01-05')['weeks'], '2027-01-05', true), fn($x) => $x['kind'] === 'sm'))[0];
        $this->assertSame('made', $due['st'], '作ったあと何も変わっていなければ作り直しは要らない');
        $this->assertSame([], $due['changes']);
        $k = array_key_first($r['rows']);
        [$n, $st, $c] = $r['rows'][$k];
        $r2 = $r;
        $r2['rows'][$k][2] = $c + 100;
        $r2['sig'] = 'x';
        Db::exec('UPDATE outputs SET report = ? WHERE id = ?', [json_encode($r2, JSON_UNESCAPED_UNICODE), $id]);
        $due = array_values(array_filter(\App\Output\Due::month('2026-12', \App\Expense\Prep::month('2026-12', '2027-01-05')['entries'], \App\Expense\Prep::month('2026-12', '2027-01-05')['weeks'], '2027-01-05', true), fn($x) => $x['kind'] === 'sm'))[0];
        $this->assertSame('redo', $due['st']);
        $this->assertSame([$n . '（' . $st . '）：' . number_format($c + 100) . '円 → ' . number_format($c) . '円'], $due['changes'], '変わった行だけを、作った時と今の額で出す');
        Db::exec('UPDATE outputs SET report = ? WHERE id = ?', [$o['report'], $id]);
        $this->assertStringContainsString('領収書 3枚', $r['log'], '12/20 の領収書はどの申請の期間にも入らないので貼らない');
        $this->assertStringContainsString('岡 陸 ビックカメラ立川店 12月①：領収書の写真が無い（タクシー 1,800円）', implode("\n", $r['notes']));
        $this->assertStringNotContainsString('木村 葵 ヤマダデンキTLS横浜本店 12月①：領収書の写真が無い', implode("\n", $r['notes']));
        $this->assertStringContainsString('領収書の写真が小さい', implode("\n", $r['notes']), '20×30 の写真は小さい');
        $this->assertSame(['J9' => '=4000+1020+1020'], $this->cells($this->tmp . '/out/' . $o['path'], ['J9']), '特急は領収書1枚ずつ足す式');

        $py = 'import json,sys,openpyxl,warnings;warnings.filterwarnings("ignore");ws=openpyxl.load_workbook(sys.argv[1])["領収書等貼付"];'
            . 'print(json.dumps({"B2":ws["B2"].value,"B35":ws["B35"].value,"B36":ws["B36"].value,"B37":ws["B37"].value,"merged":sorted(str(m) for m in ws.merged_cells.ranges),'
            . '"images":[(i.anchor._from.col,i.anchor._from.row) for i in ws._images],"zoom":ws.sheet_view.zoomScale},ensure_ascii=False))';
        $got = json_decode((string) shell_exec(implode(' ', array_map('escapeshellarg', [(string) Config::get('python'), '-c', $py, $this->tmp . '/out/' . $o['path']]))), true);
        $this->assertSame('ヤマダデンキTLS横浜本店', $got['B2'], '1週目は見出しなしで店名から');
        $this->assertSame('2w', $got['B36'], '2週目からは週の見出し');
        $this->assertSame('ビックカメラ立川店', $got['B37']);
        $this->assertSame(40, (int) $got['zoom']);
        $this->assertContains('B2:G3', $got['merged']);
        $this->assertContains('B4:G34', $got['merged']);
        $this->assertContains('B36:AK36', $got['merged']);
        $this->assertContains('B39:G69', $got['merged']);
        $this->assertContains('B37:M38', $got['merged'], '同じ店の2枠は店名を横に結合');
        $this->assertCount(3, $got['images']);
        [[$c0, $r0], [$c1, $r1], [$c2, $r2]] = $got['images'];
        $this->assertTrue($c0 >= 1 && $c0 <= 6 && $r0 >= 3 && $r0 <= 33, '1枚目は B4:G34 の枠の中');
        $this->assertTrue($c1 >= 1 && $c1 <= 6 && $r1 >= 38 && $r1 <= 68, '2枚目は B39:G69 の枠の中');
        $this->assertTrue($c2 >= 7 && $c2 <= 12 && $r2 >= 38 && $r2 <= 68, '3枚目は H39:M69 の枠の中');
    }

    public function testHardStopsAndRules(): void
    {
        Ledger::add('岡 陸');
        $this->travel('r1', '岡 陸', 'ビックカメラ 立川店', ['稼働終了日' => '2026-12-01', '稼働開始日' => '2026-11-30', '出勤した日数' => '2']);
        $this->travel('r2', '北野 楓', 'ビックカメラ 立川店', []);
        $nov = Claims::week('2026-12-1@2026-11')['lines'];
        $this->assertCount(1, $nov);
        $this->assertStringNotContainsString('月をまたいでいる', implode(' ', $nov[0]['hard']), '10/31 先方「首都圏は一括でOK」');
        $this->assertStringContainsString('首都圏は始めの月に一括', implode(' ', $nov[0]['why']));
        $this->travel('r3', '岡 陸', 'ジョーシン 太田イオンモール店', ['稼働開始日' => '2026-11-29', '稼働終了日' => '2026-12-01', '出勤した日数' => '3']);
        $kan = array_values(array_filter(Claims::week('2026-11-4')['lines'], fn($l) => $l['area'] === '関信越'));
        $this->assertStringContainsString('月をまたいでいる', implode(' ', $kan[0]['hard']), '関信越は月で分ける');
        $dec = Claims::week('2026-12-1')['lines'];
        $this->assertStringContainsString('台帳の誰か決まっていない', implode(' ', $dec[0]['hard']));
        $this->assertSame('1.5h', Claims::hours('１時間３０分'));
        $this->assertSame('1.5h', Claims::hours('90分'));
        $this->assertSame('2h', Claims::hours('2.0h'));
        $this->assertSame('', Claims::hours('電車で'));
        $this->assertSame(Store::key('埼）ヤマダデンキＴＬＳ春日部本店'), Store::key('ヤマダデンキ Tecc LIFE SELECT 春日部本店'));
        $this->assertSame('関信越', Store::area('ジョーシン 太田イオンモール店'));
        $this->assertSame(12500, Store::cap('ジョーシン 太田イオンモール店'));
        $this->assertSame('首都圏', Store::area('ビックカメラ 立川店'));
        // 11月・12月のイベントラインで関信越に出てきた店（フォームの一覧は頭の字が無い）
        foreach (['エディオン 松本なぎさ店' => 16700, 'エディオン ららぽーと新三郷店' => 4100, 'ビックカメラ 大宮そごう店' => 4100, 'コジマ×ビックカメラ 熊谷店' => 4100] as $s => $cap) {
            $this->assertSame('関信越', Store::area($s), $s);
            $this->assertSame($cap, Store::cap($s), $s);
        }
        $this->assertSame(Store::key('千）ヤマダデンキＴＬＮｅｗ蘇我店'), Store::key('ヤマダデンキ TL New蘇我店'));
        $this->assertSame(Store::key('千）コジマ×ビックカメラＣＯＴＯＥ流山おおたかの森'), Store::key('コジマ×ビックカメラ COTOE流山おおたかの森店'));
    }

    /** 旧フォーム（会社の交通費集計）の人も、事務が補えば同じ内訳書の1行になる。宿はほとんど会社が払う */
    public function testOldFormRowAfterTheOfficeFillsIt(): void
    {
        Ledger::add('野村 光');
        \App\Import\Importer::import('交通費集計（回答）.csv', "タイムスタンプ,メールアドレス,名前（漢字）,案件先,稼働店舗,店舗名（上の質問その他の方のみ）,稼働開始日,稼働終了日,出発駅（電車）,店舗最寄り駅（電車）,交通費金額（電車）片道,交通費集計金額（電車）,出発駅（バス）,店舗最寄り駅（バス）,交通費金額（バス）片道,交通費集計金額（バス）,ホテル利用,ホテル最寄り駅（電車）,ホテル最寄り駅（バス）,ホテル最寄りからの交通費,交通費総合計金額\n"
            . "2026/12/07 22:10:00,,野村 光,フロンチャー,ビックカメラ 立川店,,2026/12/04,2026/12/06,丙駅,乙駅,2200,4400,,,,,有り,丁駅,,0,4400\n");
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('sm', '2026-12')]);
        $this->assertSame(1, (int) $o['blocked'], '宿泊費と日数が無いうちは出さない');

        $pid = (int) Ledger::byName('野村 光');
        Db::exec("INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount, paid_by) VALUES (?, 'ビックカメラ 立川店', '2026-12-1', 'ホテル見本', 2, 19600, 'company')", [$pid]);
        foreach (['days' => '3', 'move' => '2.5h'] as $k => $v) {
            Db::exec("INSERT INTO claim_fills (person_id, store, week_key, item, value) VALUES (?, 'ビックカメラ 立川店', '2026-12-1', ?, ?)", [$pid, $k, $v]);
        }
        $nomura = array_values(array_filter(Claims::week('2026-12-1')['lines'], fn($l) => $l['name'] === '野村 光'))[0];
        $this->assertSame([24000, 0, 19600], [$nomura['claim'], $nomura['own_hotel'], $nomura['co_amt']], '先方へは会社が払った宿も足して出す。本人に払う宿は 0');
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('sm', '2026-12')]);
        $r = json_decode((string) $o['report'], true);
        $this->assertSame(0, (int) $o['blocked'], implode("\n", $r['stops']));
        $c = $this->cells($this->tmp . '/out/' . $o['path'], ['C7', 'D7', 'G7', 'J7', 'M7', 'P7', 'Q7', 'R7', 'B8']);
        $this->assertSame(['C7' => 4, 'D7' => 6, 'G7' => 'ビックカメラ立川店', 'J7' => 4400, 'M7' => 19600, 'P7' => '野村光', 'Q7' => '2.5h', 'R7' => '有り', 'B8' => null], $c);
    }
}
