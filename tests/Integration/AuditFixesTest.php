<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Expense\Claims;
use App\Expense\Reminder;
use App\Expense\Separate;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\Output\Builder;
use App\People\Ledger;
use App\Web\Controllers\Files;

/** LINE の業務と突き合わせて見つけた所（12/10 夜・架空の人） */
final class AuditFixesTest extends DbTestCase
{
    private const HEAD = '明細番号,シフト日,利用日,スタッフコード,スタッフ名,交通手段,交通機関名,出発駅,路線,到着駅,往復/片道,税込金額[円],備考,職種名,店舗名';

    private function shiftalk(array $rows): void
    {
        $n = 0;
        $lines = array_map(function (array $r) use (&$n): string {
            return ++$n . ",{$r[0]},{$r[0]},{$r[1]},{$r[2]},鉄道,JR,A駅,線,B駅,{$r[4]},{$r[5]},,{$r[6]},{$r[3]}";
        }, $rows);
        Importer::import('download_transportations_' . bin2hex(random_bytes(2)) . '.csv', "\xEF\xBB\xBF" . self::HEAD . "\r\n" . implode("\r\n", $lines) . "\r\n");
    }

    private function travel(string $id, string $name, string $store, array $more = []): void
    {
        FormInbox::accept(['form' => 'travel', 'response_id' => $id, 'email' => null, 'submitted_at' => '2026-12-14 10:00:00', 'answers' => array_merge([
            '名前' => $name, '案件先' => 'フロンチャー', '稼働店舗' => $store, '稼働開始日' => '2026-12-12', '稼働終了日' => '2026-12-13', '出勤した日数' => '2',
            '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500', '電車の合計' => '2000',
            'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない',
        ], $more)]);
    }

    private function receipt(string $id, string $who, ?string $email, string $store, string $date, string $yen, bool $photo = false): void
    {
        FormInbox::accept(['form' => 'receipt', 'response_id' => $id, 'email' => $email, 'submitted_at' => '2026-12-14 11:00:00', 'answers' => [
            '誰の分か（名前）' => $who, '案件先' => 'フロンチャー', '稼働店舗' => $store, '種類' => 'ホテル', '利用した日' => $date, '金額（税込）' => $yen]]);
        $pk = (int) Db::value('SELECT id FROM form_responses WHERE response_id = ?', [$id]);
        $file = $photo ? "{$id}.jpg" : "{$id}.pdf";
        if ($photo) {
            $im = imagecreatetruecolor(900, 1200);
            imagefill($im, 0, 0, imagecolorallocate($im, 250, 250, 240));
            imagejpeg($im, "{$this->tmp}/files/{$file}");
        } else {
            file_put_contents("{$this->tmp}/files/{$file}", '%PDF-1.4 見本');
        }
        Db::exec('INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$pk, '写真', $id, $file, $photo ? 'image/jpeg' : 'application/pdf', 10, hash('sha256', $id), $file]);
    }

    /** 12/12〜13 の飯田は、関信越のイベントとエディオン契約が同じ日にある：シフトークの人は関信越、フォームだけの人が別ファイル */
    public function testSeparateContractIsOnlyForPeopleOutsideShiftalk(): void
    {
        Separate::add('エディオン飯田', 'エディオン飯田', '2026-12-12', '2026-12-13');
        Ledger::add('上田 空');
        Ledger::add('森 奏');
        $this->shiftalk([['2026/12/12', 'fro011', '上田 空', '長）エディオン飯田インター店', '往復', 3000, 'ディレクター'], ['2026/12/13', 'fro011', '上田 空', '長）エディオン飯田インター店', '往復', 3000, 'ディレクター']]);
        $this->travel('r1', '森 奏', 'エディオン 飯田インター店');
        $by = [];
        foreach (Claims::week('2026-12-2')['lines'] as $l) {
            $by[$l['name']] = $l['separate'];
        }
        $this->assertSame(['上田 空' => null, '森 奏' => 'エディオン飯田'], $by);
    }

    /** 単発の店は決め打ちにしない：事務が提出ファイルの画面で、月の店×週ごとに選ぶ。選んだ所だけ別ファイルになり、出すファイルにも並ぶ */
    public function testOfficePicksSeparateStores(): void
    {
        Ledger::add('岡 陸');
        Ledger::add('森 奏');
        $this->travel('r1', '岡 陸', 'ビックカメラ 立川店');
        $this->travel('r2', '森 奏', 'エディオン 飯田インター店');
        $this->travel('r3', '森 奏', 'エディオン 飯田インター店', ['稼働開始日' => '2026-12-26', '稼働終了日' => '2026-12-27']);
        $g = [];
        foreach (Separate::groups('2026-12') as $x) {
            $g[$x['name'] . ' ' . $x['from']] = $x;
        }
        $this->assertSame(['エディオン飯田インター店 2026-12-12', 'ビックカメラ立川店 2026-12-12', 'エディオン飯田インター店 2026-12-26'], array_keys($g));
        $this->assertSame([null, null, null], array_column($g, 'label'), '何も選ばなければ別ファイルにしない');
        $this->assertSame('エディオン飯田インター', $g['エディオン飯田インター店 2026-12-12']['guess']);
        $this->assertSame('ヤマダデンキTLS横浜本店', Separate::guess('ヤマダデンキ TLS横浜本店'), '「本店」の「店」は外さない');
        $a = $g['エディオン飯田インター店 2026-12-12']['id'];
        $b = $g['エディオン飯田インター店 2026-12-26']['id'];

        $this->assertSame(1, Separate::save('2026-12', [$a => 'エディオン飯田']));
        $sep = function (): array {
            $o = [];
            foreach (['2026-12-2', '2026-12-4'] as $p) {
                foreach (Claims::week($p)['lines'] as $l) {
                    if ($l['name'] === '森 奏') {
                        $o[$l['start']] = $l['separate'];
                    }
                }
            }
            return $o;
        };
        $this->assertSame(['2026-12-12' => 'エディオン飯田', '2026-12-26' => null], $sep());
        Builder::build('sm', '2026-12');
        $this->assertSame('【エディオン飯田】首都圏交通費等内訳書（イベント１２月）.xlsx', Db::value("SELECT file_name FROM outputs WHERE kind = 'ss'"));
        $due = array_column(Files::due('2026-12', '2026-12-31'), 'state', 'label');
        $this->assertArrayHasKey('【エディオン飯田】首都圏交通費等内訳書 12月', $due, '出すファイルに並ぶ');

        // 月まるごとの決まりがあっても、外した週だけ外れる
        Separate::add('エディオン飯田', 'エディオン飯田', '2026-12-01', '2026-12-31');
        $this->assertSame(1, Separate::save('2026-12', [$b => 'エディオン飯田']));
        $this->assertSame(['2026-12-12' => null, '2026-12-26' => 'エディオン飯田'], $sep());
        $this->assertSame(0, Separate::save('2026-12', [$b => 'エディオン飯田']), '同じなら何もしない');

        $this->expectException(\App\Web\UserError::class);
        Separate::save('2026-12', [$b => '新/三郷']);
    }

    /** 関信越はシフトークだけで宿が分からない（10/8 先方「宿泊関連の費用…金額が分からない」）：事務が入れた宿がその行の宿になる */
    public function testHotelForShiftalkOnlyLine(): void
    {
        $pid = Ledger::add('上田 空');
        $this->shiftalk([['2026/12/12', 'fro011', '上田 空', '群）ジョーシン太田店', '片道', 1500, 'ディレクター'], ['2026/12/13', 'fro011', '上田 空', '群）ジョーシン太田店', '片道', 1500, 'ディレクター']]);
        $l = Claims::week('2026-12-2')['lines'][0];
        $this->assertStringContainsString('泊まったなら、行を開いて宿を入れる', implode(' ', $l['soft']));
        Db::exec('INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount) VALUES (?, ?, ?, ?, ?, ?)', [$pid, '群）ジョーシン太田店', '2026-12-2', 'ホテル見本', 1, 7800]);
        $l = Claims::week('2026-12-2')['lines'][0];
        $this->assertSame([true, 1, 7800, 3000 + 7800], [$l['hotel'], $l['nights'], $l['hotel_amt'], $l['claim']]);
        $this->assertStringNotContainsString('片道しか無い日', implode(' ', $l['soft']));
    }

    /** 代表が代わりに出す領収書：出した人のメールをスタッフに結ばない。何部屋か入った1枚は名前ごとの行に付く */
    public function testReceiptsSentForOthers(): void
    {
        $a = Ledger::add('上田 空');
        $b = Ledger::add('森 奏');
        $this->receipt('x1', '上田 空', 'boss@example.com', 'ビックカメラ 立川店', '2026-12-12', '9000');
        $this->receipt('x2', '森 奏', 'boss@example.com', 'ビックカメラ 立川店', '2026-12-12', '9000');
        $this->assertSame([$a, $b], array_map('intval', array_column(Db::all('SELECT person_id FROM form_responses ORDER BY id'), 'person_id')));
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM person_emails'));
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM unlinked_names'));

        Db::exec('DELETE FROM form_files');
        Db::exec('DELETE FROM form_responses');
        $this->receipt('g1', '上田 空、森 奏', 'boss@example.com', 'ビックカメラ 立川店', '2026-12-12', '18000');
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM unlinked_names'), '2人の名前を1人として「結べない名前」にしない');
        $this->travel('t1', '上田 空', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '9000', '電車の合計' => '1000']);
        $this->travel('t2', '森 奏', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '9000', '電車の合計' => '1000']);
        foreach (Claims::week('2026-12-2')['lines'] as $l) {
            $this->assertCount(1, $l['receipts'], $l['name']);
            $this->assertStringNotContainsString('宿泊費が領収書の額と違う', implode(' ', $l['hard']), $l['name']);
            $this->assertStringContainsString('何人分かまとめた物', implode(' ', $l['soft']), $l['name']);
        }
    }

    /**
     * 関信越の週は、先方の費用報告書（その月の表・全社の行）のフロンチャーの行に先週分までを入れて出す（11/29 の実物）。
     * 先方は週と r6 を1円まで合わせる（10/8）：出したあとに週の計算を作り直したら、費用報告書を出し直すまで r6 は止まる
     */
    public function testWeeklyCostReportAndMonthWaitsForTheResentReport(): void
    {
        if (!is_file((string) Config::get('templates.kanshinetsu_week')) || !is_file((string) Config::get('templates.kanshinetsu_month'))) {
            $this->markTestSkipped('関信越のひな形が手元に無い');
        }
        $tools = dirname(__DIR__, 2) . '/tools';
        Config::override(['tools_dir' => $tools, 'template_dir' => $this->tmp . '/tpl']);
        exec(escapeshellarg((string) Config::get('python')) . ' ' . escapeshellarg($tools . '/tests/fake_book.py') . ' ' . escapeshellarg($this->tmp . '/book.xlsx') . ' 2026-12 2>&1', $out, $rc);
        $this->assertSame(0, $rc, implode("\n", $out));
        \App\Output\Templates::put('kanshinetsu_report', $this->tmp . '/book.xlsx');
        $this->assertSame(12, \App\Output\Templates::month('kanshinetsu_report'));
        foreach (['上田 空', '森 奏', '川口 凛'] as $n) {
            Ledger::add($n);
        }
        $this->shiftalk([
            ['2026/12/5', 'fro011', '上田 空', '群）ジョーシン太田店', '往復', 3000, 'ディレクター'],
            ['2026/12/6', 'fro011', '上田 空', '群）ジョーシン太田店', '往復', 3000, 'ディレクター'],
            ['2026/12/5', 'fro012', '森 奏', '群）ジョーシン太田店', '往復', 2000, 'クローザー'],
            ['2026/12/6', 'fro012', '森 奏', '群）ジョーシン太田店', '往復', 2000, 'クローザー'],
            ['2026/12/4', 'fro013', '川口 凛', '埼）ヤマダデンキＴＬＳ春日部本店', '往復', 1100, 'ディレクター'],
            ['2026/12/5', 'fro013', '川口 凛', '埼）ヤマダデンキＴＬＳ春日部本店', '往復', 1100, 'ディレクター'],
            ['2026/12/6', 'fro013', '川口 凛', '埼）ヤマダデンキＴＬＳ春日部本店', '往復', 1100, 'ディレクター'],
        ]);
        $id = Builder::build('kr', '2026-12-1');
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [$id]);
        $r = json_decode((string) $o['report'], true);
        $this->assertSame(0, (int) $o['blocked'], (string) $o['report']);
        $this->assertSame('【フロンチャー】費用報告書（12月）.xlsx', $o['file_name'], '先方から届いた表と同じ名前');
        $this->assertSame(['群）ジョーシン太田店 12/5〜12/6' => 9091, '埼）ヤマダデンキＴＬＳ春日部本店 12/4' => 1000, '埼）ヤマダデンキＴＬＳ春日部本店 12/5〜12/6' => 2000], $r['totals']);
        $this->assertStringContainsString('人数が表は', implode("\n", $r['notes']), '先方の表の人数とシフトークが違えば知らせる');
        $this->assertSame("関信越、先週分までです。", Builder::message($o));
        $z = new \ZipArchive();
        $this->assertTrue($z->open($this->tmp . '/out/' . $o['path']) === true);
        $sheet = (string) $z->getFromName('xl/worksheets/sheet1.xml');
        $this->assertMatchesRegularExpression('#<c r="S11"[^>]*><v>9091</v>#', $sheet, '太田の行の宿泊交通費（税抜）');
        $this->assertMatchesRegularExpression('#<c r="Z11"[^>]*><v>4</v>#', $sheet, '現地採用（2人×2日）');
        $this->assertMatchesRegularExpression('#<c r="S8"[^>]*><v>12345</v>#', $sheet, 'ほかの会社の行はそのまま');
        $this->assertDoesNotMatchRegularExpression('#<c r="S14"[^>]*><v>#', $sheet, 'これからの週は入れない');
        $this->assertSame([], Db::all("SELECT id FROM outputs WHERE kind = 'kw' AND submitted_at IS NOT NULL"));

        Db::exec('UPDATE outputs SET submitted_at = NOW() WHERE id = ?', [$id]);
        Builder::build('kw', '2026-12-1');
        $m = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('km', '2026-12')]);
        $this->assertStringContainsString('費用報告書を出し直していない', implode("\n", json_decode((string) $m['report'], true)['stops']));

        $again = Builder::build('kr', '2026-12-1');
        $this->assertSame('【フロンチャー】費用報告書（12月）.xlsx', Db::value('SELECT file_name FROM outputs WHERE id = ?', [$again]), '出し直しも同じ名前');
        Db::exec('UPDATE outputs SET submitted_at = NOW() WHERE id = ?', [$again]);
        $m = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('km', '2026-12')]);
        $this->assertStringNotContainsString('出し直していない', (string) $m['report']);
    }

    /** 前の週を直してから今週分を作ると、前の週の計算も作り直して入れる。r6 は作り直す前の古い週の計算では作らない */
    public function testEarlierWeekEditGoesIntoTheNextReport(): void
    {
        if (!is_file((string) Config::get('templates.kanshinetsu_week')) || !is_file((string) Config::get('templates.kanshinetsu_month'))) {
            $this->markTestSkipped('関信越のひな形が手元に無い');
        }
        $tools = dirname(__DIR__, 2) . '/tools';
        Config::override(['tools_dir' => $tools, 'template_dir' => $this->tmp . '/tpl']);
        exec(escapeshellarg((string) Config::get('python')) . ' ' . escapeshellarg($tools . '/tests/fake_book.py') . ' ' . escapeshellarg($this->tmp . '/book.xlsx') . ' 2026-12 2>&1', $out, $rc);
        $this->assertSame(0, $rc, implode("\n", $out));
        \App\Output\Templates::put('kanshinetsu_report', $this->tmp . '/book.xlsx');
        $ueda = Ledger::add('上田 空');
        Ledger::add('森 奏');
        $this->shiftalk([
            ['2026/12/5', 'fro011', '上田 空', '群）ジョーシン太田店', '往復', 3000, 'ディレクター'],
            ['2026/12/6', 'fro011', '上田 空', '群）ジョーシン太田店', '往復', 3000, 'ディレクター'],
            ['2026/12/11', 'fro012', '森 奏', '栃）コジマ×ビックカメラさくら店', '往復', 2000, 'クローザー'],
            ['2026/12/12', 'fro012', '森 奏', '栃）コジマ×ビックカメラさくら店', '往復', 2000, 'クローザー'],
        ]);
        $k1 = Builder::build('kr', '2026-12-1');
        $k2 = Builder::build('kr', '2026-12-2');
        Db::exec('UPDATE outputs SET submitted_at = NOW() WHERE id IN (?, ?)', [$k1, $k2]);
        $was = json_decode((string) Db::value('SELECT report FROM outputs WHERE id = ?', [$k2]), true)['totals']['群）ジョーシン太田店 12/5〜12/6'];

        Db::exec('INSERT INTO claim_fills (person_id, store, week_key, item, value) VALUES (?, ?, ?, ?, ?)', [$ueda, '群）ジョーシン太田店', '2026-12-1', 'rail', '9000']);
        $m = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('km', '2026-12')]);
        $this->assertSame(1, (int) $m['blocked']);
        $this->assertStringContainsString('12月1週の申請が費用報告書を作ったあとに変わった', implode("\n", json_decode((string) $m['report'], true)['stops']));

        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('kr', '2026-12-2')]);
        $r = json_decode((string) $o['report'], true);
        $this->assertGreaterThan($was, $r['totals']['群）ジョーシン太田店 12/5〜12/6'], '1週目の直した額が入る');
        $this->assertSame(['額を直した：群）ジョーシン太田店 12/5〜12/6 ' . number_format($was) . '円 → ' . number_format($r['totals']['群）ジョーシン太田店 12/5〜12/6']) . '円'], $r['diff']);
        $this->assertStringStartsWith('関信越、先週分までを直したので、改めて送ります。', Builder::message($o));

        Db::exec('UPDATE outputs SET submitted_at = NOW() WHERE id = ?', [$o['id']]);
        $m = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('km', '2026-12')]);
        $this->assertSame(0, (int) $m['blocked'], (string) $m['report']);
        $this->assertSame(9000, json_decode((string) $m['report'], true)['totals']['12月1週 上田 空 群）ジョーシン太田店']);

        $same = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('kr', '2026-12-2')]);
        $this->assertSame('関信越、先週分までです。', Builder::message($same), '何も変わっていなければ「直した」と書かない');
    }

    /** 先方の r6 は宿の領収書を「領収書等貼付_宿泊費」に貼って出す（10月の本物）。アプリから作っても貼られる */
    public function testMonthPastesHotelReceipts(): void
    {
        if (!is_file((string) Config::get('templates.kanshinetsu_week')) || !is_file((string) Config::get('templates.kanshinetsu_month'))) {
            $this->markTestSkipped('関信越のひな形が手元に無い');
        }
        Config::override(['tools_dir' => dirname(__DIR__, 2) . '/tools']);
        $pid = Ledger::add('上田 空');
        $this->travel('t1', '上田 空', 'ジョーシン 太田イオンモール店', ['稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-04',
            'ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '7800']);
        $this->receipt('h1', '上田 空', null, 'ジョーシン 太田イオンモール店', '2026-12-03', '7800', true);
        Db::exec('INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount) VALUES (?, ?, ?, ?, ?, ?)', [$pid, 'ジョーシン 太田イオンモール店', '2026-12-1', 'ホテル見本', 1, 7800]);
        $w = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('kw', '2026-12-1')]);
        $this->assertSame(0, (int) $w['blocked'], (string) $w['report']);
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('km', '2026-12')]);
        $z = new \ZipArchive();
        $this->assertTrue($z->open($this->tmp . '/out/' . $o['path']) === true);
        $this->assertNotFalse($z->locateName("xl/media/receipt1.jpeg"), "宿の領収書が r6 に入っている");
        $this->assertStringNotContainsString('宿の領収書が無い', (string) $o['report']);
        $html = (string) file_get_contents($this->tmp . '/out/' . json_decode((string) $o['report'], true)['html']);
        $this->assertStringNotContainsString('泊数を日数と同じにした', $html, '分かっている泊数（1泊）を渡す');
        $l = Claims::week('2026-12-1')['lines'][0];
        $this->assertStringNotContainsString('ホテルの名前', Reminder::returnText($l + ['stop' => ['ホテルの名前と料金がまだ（1泊・申請 7,800円。領収書を見て入れる）', '起点か終点が空']], '2026-12-1'), '事務がやることは本人に送らない');
    }

    /** 協力会社の人には直接聞かない（8/5 管理「パートナーは会社経由でしか聞いたらあかん」）。会社あての文に分ける */
    public function testPartnerStaffAreAskedThroughTheirCompany(): void
    {
        Ledger::add('上田 空');
        Ledger::add('森 奏', ['company' => '株式会社見本']);
        $this->shiftalk([
            ['2026/12/12', 'fro011', '上田 空', '群）ジョーシン太田店', '片道', 1500, 'ディレクター'], ['2026/12/13', 'fro011', '上田 空', '群）ジョーシン太田店', '片道', 1500, 'ディレクター'],
            ['2026/12/12', 'fro012', '森 奏', '群）ジョーシン太田店', '片道', 1500, 'クローザー'], ['2026/12/13', 'fro012', '森 奏', '群）ジョーシン太田店', '片道', 1500, 'クローザー'],
        ]);
        $r = Reminder::make('2026-12-2');
        $this->assertStringContainsString('@上田空', $r['shiftalk']);
        $this->assertStringNotContainsString('森', $r['shiftalk']);
        $this->assertSame(['株式会社見本'], array_keys($r['via']));
        $this->assertStringContainsString('森 奏さん', $r['via']['株式会社見本']);
        $this->assertStringContainsString('ご本人へお伝えいただけますでしょうか', $r['via']['株式会社見本']);
        $l = array_values(array_filter(Claims::week('2026-12-2')['lines'], fn($l) => $l['name'] === '森 奏'))[0];
        $this->assertStringNotContainsString('@', Reminder::returnText($l + ['stop' => ['片道しか無い日がある（12/12・12/13。帰りの入力漏れか確かめる）']], '2026-12-2'));
    }

    /** 宿は本人が払うときも会社が払うときもある（12/11 本人）。会社が払った宿は先方へ出すが、本人には払わず・聞かない */
    public function testCompanyPaidHotel(): void
    {
        $a = Ledger::add('上田 空');
        $this->travel('t1', '上田 空', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => Claims::CO_HOTEL, '泊数' => '1', '宿泊費の合計' => '9000',
            '電車の合計' => '1000', '自宅から店までの移動時間（片道）' => '2.5h']);
        $line = fn(string $name = '上田 空') => array_values(array_filter(Claims::week('2026-12-2')['lines'], fn($l) => $l['name'] === $name))[0];
        $l = $line();
        $this->assertSame([true, 0, 0, 1], [$l['hotel'], $l['hotel_amt'], $l['own_hotel'], $l['nights']], '会社が取った宿に本人が書いた額は使わない');
        $this->assertStringContainsString('会社が取った宿の額がまだ', implode(' ', $l['soft']));
        $this->assertSame([], $l['hard']);
        $this->assertSame('', Reminder::returnText($l, '2026-12-2'), '事務の仕事は本人に送らない');

        Db::exec("INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount, paid_by) VALUES (?, 'ビックカメラ 立川店', '2026-12-2', 'ホテル見本', 1, 9800, 'company')", [$a]);
        $l = $line();
        $this->assertSame([9800, 0, 9800, 1, 1000 + 9800], [$l['hotel_amt'], $l['own_hotel'], $l['co_amt'], $l['nights'], $l['claim']]);
        $this->assertStringContainsString('会社が払った宿の領収書の写真が無い', implode(' ', $l['soft']));
        $this->assertSame(0, Reminder::make('2026-12-2')['count_receipts'], '会社が払った宿の領収書は本人に催促しない');

        $this->receipt('x1', '上田 空', null, 'ビックカメラ 立川店', '2026-12-12', '9500');
        $l = $line();
        $this->assertStringContainsString('会社が払った宿の額が領収書と違う', implode(' ', $l['hard']));
        $this->assertSame('', Reminder::returnText($l, '2026-12-2'));
        Db::exec('UPDATE hotels SET amount = 9500');
        $l = $line();
        $this->assertSame([], array_merge($l['hard'], $l['soft']));
        $this->assertStringContainsString('会社が払った（本人には払わない', implode(' ', $l['why']));

        // 自分で払ったと答えて額が 0：本人に聞く（会社が取った宿なら選び直してもらう）
        Ledger::add('森 奏');
        $this->travel('t2', '森 奏', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '0',
            '電車の合計' => '1000', '自宅から店までの移動時間（片道）' => '2.5h']);
        $this->assertStringContainsString('「' . Claims::CO_HOTEL . '」を選ぶ', Reminder::returnText($line('森 奏'), '2026-12-2'));

        // 関信越：会社が取った宿は「領収書から本人の宿を入れる」の止まりにしない。入れた宿は週の表に入る
        $b = Ledger::add('木村 葵');
        $this->travel('t3', '木村 葵', 'ジョーシン 太田イオンモール店', ['ホテルに泊まりましたか' => Claims::CO_HOTEL, '泊数' => '1', '宿泊費の合計' => '0']);
        $l = $line('木村 葵');
        $this->assertSame('関信越', $l['area']);
        $this->assertStringNotContainsString('ホテルの名前と料金がまだ', implode(' ', $l['hard']));
        Db::exec("INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount, paid_by) VALUES (?, ?, '2026-12-2', 'ホテル見本', 1, 7800, 'company')", [$b, $l['store']]);
        $l = $line('木村 葵');
        $this->assertSame([7800, 0, 1], [$l['hotel_amt'], $l['own_hotel'], $l['nights']]);
        $this->assertStringNotContainsString('会社が取った宿の額がまだ', implode(' ', $l['soft']));
    }

    /** 領収書が届いていない人の催促（11/2「領収書がまだ集まってないので…請求できない」）。届いた人は出さない */
    public function testReceiptReminder(): void
    {
        Ledger::add('上田 空');
        Ledger::add('森 奏');
        $this->travel('t1', '上田 空', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '9000', 'タクシーの合計' => '1200']);
        $this->travel('t2', '森 奏', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '9000']);
        $this->receipt('x2', '森 奏', null, 'ビックカメラ 立川店', '2026-12-12', '9000');
        $r = Reminder::make('2026-12-2');
        $this->assertSame(1, $r['count_receipts']);
        $this->assertStringContainsString('🔥領収書　未提出者🔥', $r['receipts']);
        $this->assertStringContainsString('宿泊費 9,000円・タクシー 1,200円', $r['receipts']);
        $this->assertStringNotContainsString('森', $r['receipts']);
    }
}
