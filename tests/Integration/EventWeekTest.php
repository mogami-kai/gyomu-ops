<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Expense\Claims;
use App\Expense\Week;
use App\Import\Importer;
use App\Output\Builder;
use App\People\Ledger;

/** 行事の週：本物の「イベント費用（10月2週分）」は 10/9〜10/12（金〜月）。月曜は前の週のファイルに入る（架空の人） */
final class EventWeekTest extends DbTestCase
{
    private const HEAD = '明細番号,シフト日,利用日,スタッフコード,スタッフ名,交通手段,交通機関名,出発駅,路線,到着駅,往復/片道,税込金額[円],備考,職種名,店舗名';

    public function testEventKeys(): void
    {
        $k = Week::eventKeys(['2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14']);
        $this->assertSame(['2026-12-2'], array_values(array_unique($k)), '金〜月は1つの週');
        $k = Week::eventKeys(['2026-10-30', '2026-10-31', '2026-11-01', '2026-11-02', '2026-11-03']);
        $this->assertSame(['2026-10-5'], array_values(array_unique($k)), '金〜火（文化の日）も前の週＝先方の表の 10月⑤');
        $k = Week::eventKeys(['2026-12-24', '2026-12-25', '2026-12-26', '2026-12-27', '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31']);
        $this->assertSame('2026-12-4', $k['2026-12-27']);
        $this->assertSame('2026-12-5', $k['2026-12-28'], '木で終わる続きは月曜で切る（12月④ と ⑤ は別の行事）');
        $k = Week::eventKeys(['2026-12-12', '2026-12-14', '2026-12-15']);
        $this->assertSame('2026-12-3', $k['2026-12-14'], '日曜が空いていれば月曜はその週');
        $k = Week::eventKeys(['2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16']);
        $this->assertSame('2026-12-3', $k['2026-12-14'], '水曜まで続けば月曜で切る');
        $this->assertSame('10月5週(11月1日～3日)', Week::partLabel('2026-10-5@2026-11', '2026-11-03'));
        // 2027-01-31 と 02-28 は日曜：金〜月の月曜が次の月の1日に出る
        $this->assertSame('2027-01-4@2027-02', Week::carry('2027-01-4'));
        $this->assertSame('2027-01-4@2027-02', Week::partsOfMonth('2027-02')[0]);
        $this->assertSame(['2027-01-4', '2027-02', '2027-02-01', '2027-02-01'], Week::part('2027-01-4@2027-02'));
        $this->assertSame('1月4週(2月1日)', Week::partLabel('2027-01-4@2027-02'));
        $this->assertNull(Week::carry('2026-12-2'));
        $this->assertNull(Week::carry('2026-10-5'), '月をまたぐ週は今までどおり');
        $this->assertSame(['2026-11-4@2026-12', '2026-12-1'], array_slice(Week::partsOfMonth('2026-12'), 0, 2), '12/1 は火曜：金〜火の行事なら 11月4週(12月1日)');
    }

    public function testMondayOnTheFirstOfNextMonth(): void
    {
        Ledger::add('上田 空');
        $rows = [];
        foreach (['2027/1/29', '2027/1/30', '2027/1/31', '2027/2/1', '2027/2/5'] as $i => $d) {
            $rows[] = ($i + 1) . ",{$d},{$d},fro011,上田 空,鉄道,JR,熊谷,高崎線,太田,往復,1140,,ディレクター,群）ジョーシン太田店";
        }
        Importer::import('download_transportations_1.csv', "\xEF\xBB\xBF" . self::HEAD . "\r\n" . implode("\r\n", $rows) . "\r\n");
        $days = fn(string $p): array => array_merge(...array_map(fn($l) => [$l['start'] . '~' . $l['end']], Claims::week($p)['lines']));
        $this->assertSame(['2027-01-29~2027-01-31'], $days('2027-01-4'));
        $this->assertSame(['2027-02-01~2027-02-01'], $days('2027-01-4@2027-02'), '2/1 はどの週からも落ちない');
        $this->assertSame(['2027-02-05~2027-02-05'], $days('2027-02-1'));
    }

    public function testFriToMonShiftalkStaysInOneWeek(): void
    {
        Ledger::add('上田 空');
        Ledger::add('森 奏');
        $rows = [];
        $n = 0;
        foreach (['2026/12/11', '2026/12/12', '2026/12/13', '2026/12/14'] as $d) {
            $rows[] = ++$n . ",{$d},{$d},fro011,上田 空,鉄道,JR,熊谷,高崎線,太田,往復,1140,,ディレクター,群）ジョーシン太田店";
        }
        foreach (['2026/12/14', '2026/12/15'] as $d) {
            $rows[] = ++$n . ",{$d},{$d},fro012,森 奏,鉄道,JR,大宮,東武線,春日部,往復,980,,クローザー,埼）ヤマダデンキＴＬＳ春日部本店";
        }
        Importer::import('download_transportations_1.csv', "\xEF\xBB\xBF" . self::HEAD . "\r\n" . implode("\r\n", $rows) . "\r\n");

        $w2 = Claims::week('2026-12-2');
        $this->assertSame('2026-12-14', $w2['to']);
        $ota = array_values(array_filter($w2['lines'], fn($l) => str_contains($l['store'], '太田')));
        $this->assertCount(1, $ota);
        $this->assertSame(['2026-12-11', '2026-12-14', 4], [$ota[0]['start'], $ota[0]['end'], $ota[0]['days']]);
        $this->assertSame([], array_filter($w2['lines'], fn($l) => str_contains($l['store'], '春日部')), '月〜火だけの行事は次の週');

        $w3 = Claims::week('2026-12-3');
        $this->assertSame([], array_filter($w3['lines'], fn($l) => str_contains($l['store'], '太田')), '太田の月曜は次の週に入れない');
        $this->assertCount(1, array_filter($w3['lines'], fn($l) => str_contains($l['store'], '春日部')));

        if (!is_file((string) Config::get('templates.kanshinetsu_week'))) {
            return;
        }
        Config::override(['tools_dir' => dirname(__DIR__, 2) . '/tools']);
        $id = Builder::build('kw', '2026-12-2');
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [$id]);
        $this->assertSame(0, (int) $o['blocked'], (string) $o['report']);
        $cells = (string) shell_exec(escapeshellarg((string) Config::get('python')) . ' -c ' . escapeshellarg(
            'import sys,openpyxl;wb=openpyxl.load_workbook(sys.argv[1]);print("|".join(sorted({str(ws["C2"].value)[:10]+"~"+str(ws["E2"].value)[:10] for ws in wb.worksheets if ws["C2"].value and ws.title!="記入例"})))'
        ) . ' ' . escapeshellarg($this->tmp . '/out/' . $o['path']));
        $this->assertSame('2026-12-11~2026-12-14', trim($cells), '実施日は 金〜月（本物の 10月2週 と同じ形）');
    }

    /** 本物：TL「関信越、11/1～11/3分です。」（10/30〜11/3 の行事の 11月の側） */
    public function testMonthCrossingEventKeepsItsTuesday(): void
    {
        Ledger::add('森 奏');
        $rows = [];
        foreach (['2026/10/30', '2026/10/31', '2026/11/1', '2026/11/2', '2026/11/3', '2026/11/6'] as $i => $d) {
            $rows[] = ($i + 1) . ",{$d},{$d},fro012,森 奏,鉄道,JR,大宮,東武線,春日部,往復,980,,クローザー,埼）ヤマダデンキＴＬＳ春日部本店";
        }
        Importer::import('download_transportations_1.csv', "\xEF\xBB\xBF" . self::HEAD . "\r\n" . implode("\r\n", $rows) . "\r\n");
        $nov = Claims::week('2026-10-5@2026-11');
        $this->assertSame(['2026-11-01', '2026-11-03', 3], [$nov['lines'][0]['start'], $nov['lines'][0]['end'], $nov['lines'][0]['days']]);
        $this->assertSame(['2026-11-06'], [Claims::week('2026-11-1')['lines'][0]['start']], '11/2・11/3 は 11月1週に入れない');
        if (!is_file((string) Config::get('templates.kanshinetsu_week'))) {
            return;
        }
        Config::override(['tools_dir' => dirname(__DIR__, 2) . '/tools']);
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('kw', '2026-10-5@2026-11')]);
        $this->assertStringContainsString('10月5週(11月1日～3日)', $o['file_name']);
        $this->assertStringContainsString('10月5週(11月1日～3日)分の関信越', Builder::message($o), 'LINE に貼る文もファイルの名前と同じ');
    }

    public function testShinkansenFromShiftalkIsExpress(): void
    {
        Ledger::add('上田 空');
        Importer::import('download_transportations_1.csv', "\xEF\xBB\xBF" . self::HEAD . "\r\n" . implode("\r\n", [
            '1,2026/12/4,2026/12/3,fro011,上田 空,新幹線／特急,JR,東京,上越新幹線,高崎,片道,4000,,ディレクター,群）ジョーシン太田店',
            '2,2026/12/4,2026/12/4,fro011,上田 空,鉄道,JR,高崎,両毛線,太田,往復,1140,,ディレクター,群）ジョーシン太田店',
            '3,2026/12/5,2026/12/5,fro011,上田 空,鉄道,JR,高崎,両毛線,太田,往復,1140,,ディレクター,群）ジョーシン太田店',
        ]) . "\r\n");
        $l = Claims::week('2026-12-1')['lines'][0];
        $this->assertSame([2280, 4000, 6280], [$l['rail'], $l['express'], $l['claim']], '新幹線は特急等（合計には入る）');
        $this->assertSame(['express' => 4000, 'toll' => 0, 'km' => 0], Claims::split($l), 'r6 の K列（特急・再掲）に出る');
        $this->assertSame([], preg_grep('/特急と有料道路/u', array_merge($l['hard'], $l['soft'])));
    }
}
