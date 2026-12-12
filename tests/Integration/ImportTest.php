<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\Expense\Week;
use App\Import\Importer;
use App\Import\ShiftSheet;
use App\People\Ledger;
use App\Web\UserError;

final class ImportTest extends DbTestCase
{
    private const T_HEAD = '明細番号,シフト日,利用日,スタッフコード,スタッフ名,交通手段,交通機関名,出発駅,路線,到着駅,往復/片道,税込金額[円],備考,職種名,店舗名';

    private function transport(array $lines): string
    {
        return "\xEF\xBB\xBF" . self::T_HEAD . "\r\n" . implode("\r\n", $lines) . "\r\n";
    }

    public function testShiftalkTransportByCodeAndReplace(): void
    {
        $id = Ledger::add('上田 空');
        $csv = $this->transport([
            '1,2026/12/3,2026/12/3,fro011,上田 空,鉄道,JR,熊谷,高崎線,太田,往復,1140,,ディレクター,群）ジョーシン太田店',
            '2,2026/12/4,2026/12/4,fro011,上田 空,鉄道,JR,熊谷,高崎線,太田,往復,1140,&#10133;メモ,ディレクター,群）ジョーシン太田店',
            '3,2026/12/4,2026/12/4,fro012,森 奏,バス,市バス,A,,B,片道,220,,クローザー,群）ジョーシン太田店',
        ]);
        $r = Importer::import('download_transportations_1.csv', $csv);
        $this->assertSame('shiftalk_transport', $r['kind']);
        $this->assertSame(3, $r['rows']);
        $this->assertSame(1, $r['unlinked']);
        $this->assertSame($id, (int) Db::value('SELECT person_id FROM person_codes WHERE code = "fro011"'));
        $this->assertSame('➕メモ', json_decode((string) Db::value('SELECT data FROM shiftalk_rows WHERE amount = 1140 AND the_date = "2026-12-04"'), true)['備考']);
        try {
            Importer::import('again.csv', $csv);
            $this->fail('同じ中身は2回入れない');
        } catch (UserError) {
            $this->addToAssertionCount(1);
        }
        // 新しい書き出し：12/4 の額が変わり、12/3 は同じ
        $r2 = Importer::import('download_transportations_2.csv', $this->transport([
            '1,2026/12/3,2026/12/3,fro011,上田 空,鉄道,JR,熊谷,高崎線,太田,往復,1140,,ディレクター,群）ジョーシン太田店',
            '2,2026/12/4,2026/12/4,fro011,上田 空,鉄道,JR,熊谷,高崎線,太田,往復,1240,,ディレクター,群）ジョーシン太田店',
        ]));
        $this->assertSame(2, $r2['changed']);
        $this->assertStringContainsString('前の取り込みにいた 1人がこのファイルに無いため、同じ店・期間のその人の行は外しました（森 奏）', implode("\n", $r2['notes']), '人で絞った書き出しに気づける');
        $this->assertSame(2, (int) Db::value('SELECT COUNT(*) FROM shiftalk_rows WHERE current = 1'));
        $this->assertSame(2380, (int) Db::value('SELECT SUM(amount) FROM shiftalk_rows WHERE current = 1'));
        // 店で絞って書き出したファイル：ほかの店（太田）の行は消さない
        $r3 = Importer::import('download_transportations_3.csv', $this->transport([
            '1,2026/12/4,2026/12/4,fro012,森 奏,鉄道,JR,大宮,東武線,春日部,往復,980,,クローザー,埼）ヤマダデンキＴＬＳ春日部本店',
        ]));
        $this->assertSame(3, (int) Db::value('SELECT COUNT(*) FROM shiftalk_rows WHERE current = 1'));
        $this->assertStringContainsString('このファイルに無い店 1店は、前の取り込みのまま残した（群）ジョーシン太田店）', implode("\n", $r3['notes']));
    }

    public function testReassignedCodeIsNotTrusted(): void
    {
        $a = Ledger::add('遠藤 拓');
        Ledger::linkCode($a, 'fro032', '遠藤 拓');
        Ledger::add('川口 悠');
        $r = Importer::import('t.csv', $this->transport(['1,2026/12/3,2026/12/3,fro032,川口 悠,鉄道,JR,A,,B,往復,500,,キャッチ,栃）ケーズ店']));
        $this->assertSame(1, $r['unlinked']);
        $this->assertNull(Db::value('SELECT person_id FROM shiftalk_rows'));
        $this->assertSame('code', Db::value('SELECT reason FROM unlinked_names'));
        // 手で結ぶと、コードも新しい人に移る
        $b = (int) Db::value('SELECT id FROM people WHERE name_key = ?', [Ledger::key('川口 悠')]);
        Ledger::linkAlias($b, '川口 悠');
        $this->assertSame($b, (int) Db::value('SELECT person_id FROM shiftalk_rows'));
        $this->assertSame($b, (int) Db::value('SELECT person_id FROM person_codes WHERE code = "fro032"'));
    }

    public function testStaffListAddsPeopleWithoutPrivateColumns(): void
    {
        $csv = "スタッフコード,スタッフID,ログインPW,苗字,名前,よみ（苗字）,よみ（なまえ）,性別,生年月日,TEL（携帯）,メールアドレス（携帯）\n"
            . "fro000,fro000,x,記入,例,きにゅう,れい,男,2000/01/01,000,a@example.com\n"
            . "　fro041　,fro041,x,石井,瑞穂,いしい,みずほ,女,2000/01/01,000,b@example.com\n"
            . "fro042,,x,,,,,,,,\n";
        $r = Importer::import('関信越スタッフ情報.csv', $csv);
        $this->assertSame('staff', $r['kind']);
        $this->assertSame(1, (int) Db::value('SELECT COUNT(*) FROM people'));
        $p = Db::one('SELECT * FROM people');
        $this->assertSame('石井 瑞穂', $p['name']);
        $this->assertSame('イシイ ミズホ', $p['kana']);
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM person_emails'));
        $this->assertSame((int) $p['id'], (int) Db::value('SELECT person_id FROM person_codes WHERE code = "fro041"'));
    }

    public function testStaffListTrustsTheCodeColumnLikeShiftalk(): void
    {
        $csv = "スタッフコード,スタッフID,ログインPW,苗字,名前,よみ（苗字）,よみ（なまえ）\n"
            . "fro016,fro016,x,上田,空,うえだ,そら\n"
            . "fro026,fro016,x,北村,海,きたむら,うみ\n"
            . "fro045　,fro045,x,石井,瑞穂,いしい,みずほ\n"
            . "fro035,fro035,x,フロンチャー,テスト,,\n";
        $r = Importer::import('関信越スタッフ情報.csv', $csv);
        $this->assertSame(0, $r['unlinked'], implode(' / ', $r['notes']));
        $this->assertSame(3, (int) Db::value('SELECT COUNT(*) FROM people'));
        $code = fn(string $c): string => (string) Db::value('SELECT p.name FROM person_codes c JOIN people p ON p.id = c.person_id WHERE c.code = ?', [$c]);
        $this->assertSame('上田 空', $code('fro016'));
        $this->assertSame('北村 海', $code('fro026'));
        $this->assertSame('石井 瑞穂', $code('fro045'));
    }

    public function testShiftSheetTab(): void
    {
        $oka = Ledger::add('岡 陸');
        Ledger::linkAlias($oka, '岡');
        $days = implode(',', range(1, 31));
        $row = fn(string $a, string $f, array $cells): string => $a . ',docomo,フロンチャー,男性,,' . $f . ',' . implode(',', array_replace(array_fill(0, 31, ''), $cells));
        $csv = "12月,,,,,," . implode(',', array_fill(0, 31, '月')) . "\n"
            . "従業員名,,,,,,{$days},合計日数,不足分\n"
            . "社員,キャリア,補足,性別,希望日収集,スキシ\n"
            . $row('岡(TL)', '', [2 => 'ビック立川', 3 => 'ビック立川', 4 => '埋めて？']) . "\n"
            . $row('西田', '', [5 => 'ヤマダ春日部']) . "\n";
        $r = Importer::import('総合シフト - 12月（帯）.csv', $csv);
        $this->assertSame('shift', $r['kind']);
        $this->assertSame(4, $r['rows']);
        $this->assertSame(1, $r['unlinked']);
        $this->assertSame(2, (int) Db::value('SELECT COUNT(*) FROM shift_entries WHERE status = "ok" AND person_id IS NOT NULL'));
        $this->assertSame('tbd', Db::value('SELECT status FROM shift_entries WHERE the_date = ?', [date('Y') . '-12-05']));
        $this->assertSame('12月（帯）', Db::value('SELECT DISTINCT tab FROM shift_entries'));
        $this->assertSame('岡', ShiftSheet::cleanName('岡(TL)'));
        $this->assertSame(2027, ShiftSheet::year(1, 'x.csv', '2026-12-10'));
        $this->assertSame(2026, ShiftSheet::year(11, 'x.csv', '2026-12-10'));
    }

    /** Excel の総合シフト：同じ月のタブはシートの名前で分ける（消し合わない）。日付の書式の見出しも読む。日が読めないタブは前のシフトを消さない */
    public function testShiftWorkbookKeepsEachTab(): void
    {
        $py = <<<'PY'
import sys, datetime, openpyxl
wb = openpyxl.Workbook()
wb.remove(wb.active)
for name, dated, person, store in [('12月', False, '岡 陸', 'ビック立川'), ('12月（帯）', True, '西田 翔', 'ヤマダ春日部'), ('12月（空）', None, '森 奏', 'コジマ宇都宮')]:
    ws = wb.create_sheet(name)
    ws.append(['12月'] + [''] * 36)
    head = ['従業員名', '', '', '', '', '']
    for d in range(1, 32):
        if dated:
            head.append(datetime.datetime(2026, 12, d))
        else:
            head.append(d if dated is False else '')
    ws.append(head)
    if dated:
        for c in ws[2][6:]:
            c.number_format = 'd'
    ws.append([person, 'docomo', 'フロンチャー', '', '', ''] + ['', '', store, store] + [''] * 27)
wb.save(sys.argv[1])
PY;
        $path = $this->tmp . '/shift.bin';
        exec(implode(' ', array_map('escapeshellarg', [(string) \App\Config::get('python'), '-c', $py, $path])) . ' 2>&1', $o, $rc);
        $this->assertSame(0, $rc, implode("\n", $o));
        $r = Importer::import('総合シフト 2026.xlsx', (string) file_get_contents($path));
        $this->assertSame(4, $r['rows']);
        $this->assertStringContainsString('前のシフトはそのまま', implode("\n", $r['notes']));
        $tabs = Db::all('SELECT tab, the_date, raw_name FROM shift_entries WHERE current = 1 ORDER BY tab, the_date');
        $this->assertSame([
            ['tab' => '12月', 'the_date' => '2026-12-03', 'raw_name' => '岡 陸'],
            ['tab' => '12月', 'the_date' => '2026-12-04', 'raw_name' => '岡 陸'],
            ['tab' => '12月（帯）', 'the_date' => '2026-12-03', 'raw_name' => '西田 翔'],
            ['tab' => '12月（帯）', 'the_date' => '2026-12-04', 'raw_name' => '西田 翔'],
        ], $tabs);
    }

    public function testWeekNames(): void
    {
        $this->assertSame('2026-12-1', Week::key('2026-12-03'));
        $this->assertSame('2026-12-1', Week::key('2026-12-06'));
        $this->assertSame('2026-10-5', Week::key('2026-10-30'));
        $this->assertSame('2026-10-5', Week::key('2026-11-01'));
        $this->assertSame('2026-11-1', Week::key('2026-11-02'));
        $this->assertSame('2026-12-5', Week::key('2026-12-31'));
        $this->assertSame(['2026-11-30', '2026-12-06'], Week::range('2026-12-1'));
        $this->assertSame('12月1週', Week::label('2026-12-1'));
        $this->assertSame('9月①', Week::circled('2026-09-1'));
        $this->assertSame(['2026-12-1', '2026-12-2', '2026-12-3', '2026-12-4', '2026-12-5'], Week::ofMonth('2026-12'));
        $this->assertSame('2026-11-4', Week::shift('2026-12-1', -1));
    }

    public function testShiftReportSaysWhatToSendInstead(): void
    {
        try {
            Importer::import('shift_report_1.csv', "報告書No.,回答数,報告書名,シフト稼動日,スタッフコード,スタッフ名,店舗\n1,1,日報,2026/12/3,fro011,上田 空,群）ジョーシン太田店\n");
            $this->fail('シフト報告書は入れない');
        } catch (UserError $e) {
            $this->assertStringContainsString('シフト報告書', $e->getMessage());
            $this->assertStringContainsString('download_transportations', $e->getMessage());
        }
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM imports'));
    }

    public function testBrokenExcelSaysHowToRecover(): void
    {
        try {
            Importer::import('download_transportations_x.xlsx', "PK\x03\x04" . str_repeat("\0", 40) . 'こわれた');
            $this->fail('壊れた Excel は入れない');
        } catch (UserError $e) {
            $this->assertStringContainsString('Excel として読めませんでした', $e->getMessage());
        }
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM imports'));
    }

    public function testUnknownFileIsRefused(): void
    {
        $this->expectException(UserError::class);
        Importer::import('x.csv', "a,b\n1,2\n");
    }
}
