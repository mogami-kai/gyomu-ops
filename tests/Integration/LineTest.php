<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\Expense\Attendance;
use App\Expense\Claims;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\Import\LineReports;
use App\Import\ShiftSheet;
use App\People\Ledger;

/** LINE の実施報告（書き方は 6〜12月の本物 821件に合わせた。人は架空） */
final class LineTest extends DbTestCase
{
    public function testReportsAreReadTheWayStaffWriteThem(): void
    {
        $r = LineReports::parse("青木 健 12/5 店舗名ヤマダ電機春日部\nスタッフ名→青木、西田、森\n\n入店時間→9:35", '2026-12-05', '09:42');
        $this->assertSame(['the_date' => '2026-12-05', 'written' => '', 'store' => 'ヤマダ電機春日部', 'names' => ['青木', '西田', '森']], $r);
        $r = LineReports::parse("岡 陸 11/5 ビックカメラ JR 八王子\nスタッフ名　岡、川口", '2026-11-05', '10:00');
        $this->assertSame('ビックカメラ JR 八王子', $r['store'], '店舗名の字が無い書き方');
        $this->assertSame(['岡', '川口'], $r['names']);
        $r = LineReports::parse("青木 12/5店舗名ビック立川\nスタッフ名→青木、森", '2026-12-06', '09:53');
        $this->assertSame(['2026-12-06', '12/5'], [$r['the_date'], $r['written']], '朝の報告の日付は写し間違い：送った日を使い、書いた日付を残す');
        $r = LineReports::parse("岡 8/30店舗名 エディオン飯田店\nスタッフ名→岡、森", '2026-09-03', '14:42');
        $this->assertSame('2026-08-30', $r['the_date'], '昼より後に送った前の日付は、遅れて出した報告');
        $this->assertNull(LineReports::parse('7/17 店舗名 コジビック橋本 / 日報Googleフォーム完了', '2026-07-17', '20:00'));
        $this->assertNull(LineReports::parse('@All インカムの説明書です', '2026-12-07', '16:33'));
    }

    public function testLineTalkExportIsImportedOnceAndNothingElseIsKept(): void
    {
        $txt = "[LINE] イベント実施報告(TL様)のトーク履歴\n保存日時：2026/12/08 9:00\n\n2026/12/04(金)\n"
            . "09:48\t青木 健\t\"12/4店舗名ビック立川\nスタッフ名→青木、森\n\n入店時間→9:40\"\n"
            . "16:33\t川口 悠\t私用の話（取り込まない）\n";
        $msgs = LineReports::messages($txt);
        $this->assertCount(2, $msgs);
        $this->assertStringContainsString("スタッフ名→青木、森\n\n入店時間→9:40", $msgs[0]['text']);
        $r = Importer::import('[LINE] イベント実施報告(TL様).txt', $txt);
        $this->assertSame(['line', 1], [$r['kind'], $r['rows']]);
        $this->assertSame(0, Importer::import('[LINE] イベント実施報告(TL様) (1).txt', $txt . "\n")['rows'], '同じ報告は2回入らない');
        $this->assertSame(0, (int) Db::value("SELECT COUNT(*) FROM imports WHERE kind = 'line' AND path <> ''"), '元のテキストは残さない');
        $this->assertSame(0, (int) Db::value("SELECT COUNT(*) FROM line_reports WHERE names_raw LIKE '%私用%'"));
    }

    public function testNamesAreReadOnlyFromTheNamesTalk(): void
    {
        $was = ['line_names_talk' => \App\Config::get('line_names_talk', ''), 'line_names_nexcel_talk' => \App\Config::get('line_names_nexcel_talk', '')];
        \App\Config::override(['line_names_talk' => 'テスト ネーム', 'line_names_nexcel_talk' => 'テスト 別ネーム']);
        $post = "2026/12/04(金)\n09:48\t青木 健\t\"ネームです\n\nビックカメラ立川　5-6日\nDL：森　奏（モリ　カナデ）\"\n";
        $r = Importer::import('[LINE] ほかの話.txt', "[LINE] ほかの話のトーク履歴\n保存日時：2026/12/08 9:00\n\n" . $post);
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM line_names'), 'ネームのトークでなければ名前を読まない');
        $this->assertStringContainsString('何も読んでいません', implode(' ', $r['notes']));
        Importer::import('[LINE] テスト ネーム.txt', "[LINE] テスト ネームのトーク履歴\n保存日時：2026/12/08 9:00\n\n" . $post);
        $this->assertSame(['frontier'], array_column(Db::all('SELECT DISTINCT client FROM line_names'), 'client'));
        Importer::import('[LINE] テスト別ネーム.txt', "[LINE] テスト　別ネームのトーク履歴\n保存日時：2026/12/08 9:00\n\n" . str_replace('9:48', '9:49', $post));
        $this->assertContains('nexcel', array_column(Db::all('SELECT DISTINCT client FROM line_names'), 'client'), '空白の違いは同じトーク');
        \App\Config::override($was);
    }

    public function testSecondDownloadOfTheSameTabReplacesTheFirst(): void
    {
        $this->assertSame('12月', ShiftSheet::tab('総合シフト - 12月 (1).csv', 12));
        $this->assertSame('12月', ShiftSheet::tab('総合シフト - 12月（2）.csv', 12));
    }

    private function shift(string $file, array $rows): void
    {
        $days = implode(',', range(1, 31));
        $csv = "12月,,,,,," . implode(',', array_fill(0, 31, '')) . "\n従業員名,,,,,,{$days}\n";
        foreach ($rows as $name => $cells) {
            $csv .= $name . ',docomo,フロンチャー,,,,' . implode(',', array_replace(array_fill(0, 31, ''), $cells)) . "\n";
        }
        Importer::import($file, $csv);
    }

    public function testReportDecidesWhoWorkedAndMovesTheExpectedFare(): void
    {
        foreach (['青木 健', '西田 翔', '森 奏'] as $n) {
            Ledger::add($n);
        }
        // 12/3〜12/5 ビック立川：青木・西田（配列の 2 = 3日）
        $this->shift('総合シフト - 12月.csv', ['青木 健' => [2 => 'ビック立川', 3 => 'ビック立川', 4 => 'ビック立川'], '西田 翔' => [2 => 'ビック立川', 3 => 'ビック立川', 4 => 'ビック立川']]);
        Importer::line('t', '', [
            ['day' => '2026-12-03', 'hhmm' => '09:50', 'text' => "12/3店舗名ビックカメラ立川\nスタッフ名→青木、西田"],
            ['day' => '2026-12-04', 'hhmm' => '09:48', 'text' => "12/4店舗名ビックカメラ立川\nスタッフ名→青木"],
            ['day' => '2026-12-04', 'hhmm' => '10:30', 'text' => "12/4店舗名ビックカメラ立川\nスタッフ名→森"],
            ['day' => '2026-12-04', 'hhmm' => '10:31', 'text' => "12/4店舗名ビックカメラ立川\nスタッフ名→森"],
        ]);
        $a = Attendance::compare('2026-12-01', '2026-12-06');
        $cell = $a['cells']['2026-12-04']['ビック立川'];
        $this->assertCount(1, $cell['present'], '入店の報告と遅れて来た人の報告を合わせる');
        $this->assertSame(['西田 翔'], array_map(fn($e) => $e['pname'], $cell['absent']));
        $this->assertSame([['date' => '2026-12-04', 'cell' => 'ビック立川', 'name' => '森', 'person_id' => (int) Db::value("SELECT id FROM people WHERE name = '森 奏'"), 'pname' => '森 奏']], $cell['extra'], '同じ報告が2回でも1人');
        $this->assertSame(2, Attendance::issues($a));

        FormInbox::accept(['form' => 'travel', 'response_id' => 'n1', 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => [
            '名前' => '西田 翔', '案件先' => 'フロンチャー', '稼働店舗' => 'ビックカメラ 立川店', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05', '出勤した日数' => '3',
            '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500', '電車の合計' => '3000',
            'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない']]);
        $w = Claims::week('2026-12-1');
        $nishida = array_values(array_filter($w['lines'], fn($l) => $l['name'] === '西田 翔'))[0];
        $this->assertContains('LINE の実施報告に名前が無い日がある（12/4。休んだか交代か確かめる）', $nishida['soft']);
        $un = array_column($w['unsubmitted'], 'days', 'name');
        $this->assertSame(['2026-12-04'], $un['森 奏'] ?? null, '交代で入った人の分が未提出に出る');
        $this->assertSame(['2026-12-03', '2026-12-04', '2026-12-05'], $un['青木 健'] ?? null);
    }
}
