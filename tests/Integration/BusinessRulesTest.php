<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Expense\Claims;
use App\Expense\Week;
use App\Forms\FormInbox;
use App\Output\Builder;
use App\People\Ledger;

/** LINE の実物から決めた決まり（架空の人）：領収書の突き合わせ・単発契約の店・訂正版・起点・年またぎ */
final class BusinessRulesTest extends DbTestCase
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

    private function receipt(string $id, string $name, string $store, string $kind, string $date, string $yen): void
    {
        FormInbox::accept(['form' => 'receipt', 'response_id' => $id, 'email' => null, 'submitted_at' => '2026-12-08 10:00:00', 'answers' => [
            '誰の分か（名前）' => $name, '案件先' => 'フロンチャー', '稼働店舗' => $store, '種類' => $kind, '利用した日' => $date, '金額（税込）' => $yen]]);
        $pk = (int) Db::value('SELECT id FROM form_responses WHERE response_id = ?', [$id]);
        $chunk = fn(string $t, string $d): string => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 900, 1200, 8, 0, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress(str_repeat("\0" . str_repeat("\xf0", 900), 1200))) . $chunk('IEND', '');
        file_put_contents("{$this->tmp}/files/{$id}.png", $png);
        Db::exec('INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$pk, '写真', $id, "{$id}.png", 'image/png', strlen($png), hash('sha256', $png), "{$id}.png"]);
    }

    public function testReceiptAmountsAreMatchedLikeTheClientDoes(): void
    {
        Ledger::add('木村 葵');
        Ledger::add('西田 翔');
        $this->travel('r1', '木村 葵', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '3', '宿泊費の合計' => '33000',
            'ホテルの最寄り駅' => 'C駅', '自宅から店までの移動時間（片道）' => '2時間', '電車の合計' => '1000']);
        $this->receipt('p1', '木村 葵', 'ビックカメラ 立川店', 'ホテル', '2026-12-03', '30000');
        $this->travel('r2', '西田 翔', 'ビックカメラ 立川店', []);
        $this->receipt('p2', '西田 翔', 'ビックカメラ 立川店', 'タクシー', '2026-12-04', '1800');

        $lines = [];
        foreach (Claims::week('2026-12-1')['lines'] as $l) {
            $lines[$l['name']] = $l;
        }
        $this->assertContains('宿泊費が領収書の額と違う（申請 33,000 ／ 領収書 30,000）', $lines['木村 葵']['hard']);
        $this->assertContains('タクシーの領収書（1,800円）があるのに、申請のタクシーが 0', $lines['西田 翔']['hard'], '9月の先方の指摘「領収書ありだが金額記載なし」');
        $this->assertSame([], array_filter($lines['木村 葵']['soft'], fn($s) => str_contains($s, '小さい')), '900×1200 は小さくない');

        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('sm', '2026-12')]);
        $this->assertSame(1, (int) $o['blocked']);
        $this->assertStringStartsWith('（直してから）', $o['file_name']);
    }

    public function testSeparateContractStoreGetsItsOwnFile(): void
    {
        \App\Expense\Separate::add('エディオン飯田', 'エディオン飯田', '2026-12-01', '2026-12-31');
        Ledger::add('岡 陸');
        Ledger::add('森 奏');
        $this->travel('r1', '岡 陸', 'ビックカメラ 立川店', []);
        $this->travel('r2', '森 奏', 'エディオン 飯田店', []);

        $id = Builder::build('sm', '2026-12');
        $all = Db::all('SELECT * FROM outputs ORDER BY id');
        $this->assertCount(2, $all);
        $this->assertSame('【エディオン飯田】首都圏交通費等内訳書（イベント１２月）.xlsx', $all[0]['file_name']);
        $this->assertSame('ss', $all[0]['kind']);
        $this->assertSame((int) $all[1]['id'], $id, '返すのは本体');
        $this->assertSame('首都圏交通費等内訳書（イベント１２月）.xlsx', $all[1]['file_name']);
        $r = json_decode((string) $all[1]['report'], true);
        $this->assertSame(['12月① 岡 陸 ビックカメラ立川店'], array_keys($r['totals']), '本体に二重に入れない');
        $this->assertStringContainsString('単発契約の店（エディオン飯田）は入れていない', implode("\n", $r['notes']));
        $this->assertSame(['12月① 森 奏 エディオン飯田店'], array_keys(json_decode((string) $all[0]['report'], true)['totals']));
        $this->assertStringContainsString('エディオン飯田の交通費等内訳書（12月分）を送ります。', Builder::message($all[0]));
    }

    public function testRemakeAfterSubmittingIsACorrectionWithWhatChanged(): void
    {
        Ledger::add('岡 陸');
        Ledger::add('木村 葵');
        $this->travel('r1', '岡 陸', 'ビックカメラ 立川店', []);
        $first = Builder::build('sm', '2026-12');
        $this->assertStringContainsString("12月分の首都圏の交通費等内訳書を送ります。\nご確認よろしくお願いいたします。", Builder::message(Db::one('SELECT * FROM outputs WHERE id = ?', [$first])));

        $again = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('sm', '2026-12')]);
        $this->assertSame('首都圏交通費等内訳書（イベント１２月）.xlsx', $again['file_name'], '出す前の作り直しは訂正版にしない');

        Db::exec('UPDATE outputs SET submitted_at = NOW() WHERE id = ?', [$first]);
        $this->travel('r2', '岡 陸', 'ビックカメラ 立川店', ['電車の合計' => '4400', '片道の運賃（電車＋バス）' => '550', 'at' => '2026-12-11 10:00:00']);
        $this->travel('r3', '木村 葵', 'ビックカメラ 立川店', ['at' => '2026-12-11 11:00:00']);
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('sm', '2026-12')]);
        $this->assertSame('【訂正版】首都圏交通費等内訳書（イベント１２月）.xlsx', $o['file_name']);
        $r = json_decode((string) $o['report'], true);
        $this->assertSame($first, $r['base']['id'], '比べるのは出した版');
        $this->assertContains('額を直した：12月① 岡 陸 ビックカメラ立川店 4,000円 → 4,400円', $r['diff']);
        $this->assertContains('足した：12月① 木村 葵 ビックカメラ立川店 4,000円', $r['diff']);
        $msg = Builder::message($o);
        $this->assertStringContainsString('12月分の首都圏の交通費等内訳書を直したので、改めて送ります。', $msg);
        $this->assertStringContainsString('・足した：12月① 木村 葵 ビックカメラ立川店 4,000円', $msg);
    }

    public function testChangedStartingStationAsksWhy(): void
    {
        Ledger::add('岡 陸');
        $this->travel('r0', '岡 陸', 'ビックカメラ 立川店', ['稼働開始日' => '2026-11-26', '稼働終了日' => '2026-11-29', 'at' => '2026-11-30 10:00:00']);
        $this->travel('r1', '岡 陸', 'ビックカメラ 立川店', ['起点（自宅の最寄り駅）' => 'D駅']);
        $l = Claims::week('2026-12-1')['lines'][0];
        $this->assertContains('起点が前の申請（11/26〜：A駅）と違う（備考なし）。変えた理由を本人に聞いて残す', $l['soft']);
        $this->assertSame([], array_filter(Claims::week('2026-11-4')['lines'][0]['soft'], fn($s) => str_contains($s, '起点')), '最初の申請は比べる物が無い');
    }

    public function testYearEndWeekIsSplitAtDecember31(): void
    {
        $this->assertSame('2026-12-5', Week::key('2026-12-31'));
        $this->assertSame(['2026-12-5', '2026-12-5@2027-01'], Week::parts('2026-12-5'));
        $this->assertSame(['2026-12-5', '2026-12', '2026-12-28', '2026-12-31'], Week::part('2026-12-5'));
        $this->assertSame(['2026-12-5', '2027-01', '2027-01-01', '2027-01-03'], Week::part('2026-12-5@2027-01'));
        $this->assertSame('12月5週(1月1日～3日)', Week::partLabel('2026-12-5@2027-01'));
        $this->assertSame('2026-12-5@2027-01', Week::partsOfMonth('2027-01')[0], '1月の月次の頭は、12月5週の1月の側');
        $this->assertNotContains('2026-12-5', Week::partsOfMonth('2027-01'));
        $this->assertContains('2026-12-5', Week::partsOfMonth('2026-12'));
    }
}
