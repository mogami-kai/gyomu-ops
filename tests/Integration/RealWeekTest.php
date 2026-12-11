<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\Output\Builder;
use App\People\Ledger;

/**
 * 本物（LINE に届いた 10月のシフトークの CSV）をアプリに取り込み、アプリで作った 10月1週 の表が、
 * 検査済みの道具に同じ CSV を直接渡して作った表と1セルも違わないかを見る。本物は読むだけ。無ければ飛ばす。
 */
final class RealWeekTest extends DbTestCase
{
    private const DIR = '/claude-ws/projects/assign-ai/data/line-sync/store/attachments/a6ee151993d2/';

    private function real(string $f): string
    {
        return (string) getenv('HOME') . self::DIR . $f;
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!is_file($this->real('f799af779fbb3000.csv')) || !is_file((string) Config::get('templates.kanshinetsu_week'))) {
            $this->markTestSkipped('本物の CSV が手元に無い');
        }
        Config::override(['tools_dir' => dirname(__DIR__, 2) . '/tools']);
    }

    private function importReal(): void
    {
        foreach (['f799af779fbb3000.csv', '54d7fced08a4b719.csv'] as $f) {
            $bytes = (string) file_get_contents($this->real($f));
            $t = Importer::table($f, $bytes);
            $col = array_flip($t['header']);
            foreach ($t['rows'] as $r) {
                $n = trim((string) ($r['cells'][$col['スタッフ名']] ?? ''));
                if ($n !== '' && Ledger::byName($n) === null) {
                    Ledger::add($n);
                }
            }
            Importer::import($f, $bytes);
        }
    }

    private function same(string $a, string $b): string
    {
        $out = (string) shell_exec(escapeshellarg((string) Config::get('python')) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/tests/compare_xlsx.py') . ' ' . escapeshellarg($a) . ' ' . escapeshellarg($b) . ' 2>&1');
        return trim($out);
    }

    public function testAppWeekEqualsToolOnRealShiftalk(): void
    {
        $this->importReal();
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM unlinked_names'));
        $id = Builder::build('kw', '2026-10-1');
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [$id]);
        $mine = $this->tmp . '/out/' . $o['path'];
        $this->assertFileExists($mine);

        $direct = $this->tmp . '/direct';
        mkdir($direct);
        $cmd = [(string) Config::get('python'), dirname(__DIR__, 2) . '/tools/make_week.py', '--name', '10月1週', '--start', '2026-10-01', '--end', '2026-10-04',
            '--csv', $this->real('f799af779fbb3000.csv'), $this->real('54d7fced08a4b719.csv'), '--out', $direct];
        exec(implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>&1', $log, $code);
        $this->assertSame(0, $code, implode("\n", $log));
        $want = glob($direct . '/*.xlsx')[0];
        $this->assertSame(basename($want), $o['file_name'], '名前も同じ（止まった所の有無も同じ）');
        $res = $this->same($mine, $want);
        $this->assertStringStartsWith('SAME', $res, $res);
    }

    public function testMonthEqualsSumOfAppWeeks(): void
    {
        $this->importReal();
        Builder::build('kw', '2026-10-1');
        $id = Builder::build('km', '2026-10');
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [$id]);
        $r = json_decode((string) $o['report'], true);
        $this->assertSame(0, (int) $o['blocked'], implode("\n", $r['stops']));
        $this->assertSame('【フロンチャー】10月期_実費明細r6_RedSoKSイベント.xlsx', $o['file_name']);
        $this->assertMatchesRegularExpression('/総計 ([\d,]+)円?｜週の表から \1/u', $r['log']);
        $this->assertSame([], array_filter(\App\Expense\Week::partsOfMonth('2026-10'), fn($p) => str_contains($p, '@')));
    }

    public function testFormOverridesShiftalkAndFlagsDifference(): void
    {
        $this->importReal();
        $row = Db::one("SELECT * FROM shiftalk_rows WHERE kind = '交通費' AND the_date = '2026-10-02' AND store LIKE '埼%' ORDER BY id LIMIT 1");
        $pid = (int) $row['person_id'];
        $name = (string) Ledger::find($pid)['name'];
        Ledger::linkEmail($pid, 'staff1@example.com');
        $st = (int) Db::value("SELECT SUM(amount) FROM shiftalk_rows WHERE kind = '交通費' AND person_id = ? AND store = ? AND the_date BETWEEN '2026-10-01' AND '2026-10-04' AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.\"交通手段\"')) <> 'タクシー'", [$pid, $row['store']]);
        FormInbox::accept(['form' => 'travel', 'response_id' => 'r-real-1', 'email' => 'staff1@example.com', 'submitted_at' => '2026-10-05 10:00:00', 'answers' => [
            '名前' => $name, '案件先' => 'フロンチャー', '稼働店舗' => 'その他', '店舗名（「その他」を選んだ人だけ）' => $row['store'],
            '稼働開始日' => '2026-10-01', '稼働終了日' => '2026-10-04', '出勤した日数' => '2', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅',
            '電車の合計' => (string) ($st + 100), 'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない',
        ]]);
        $lines = array_values(array_filter(\App\Expense\Claims::week('2026-10-1')['lines'], fn($l) => $l['person_id'] === $pid && $l['store'] === $row['store']));
        $this->assertCount(1, $lines);
        $this->assertSame('both', $lines[0]['source']);
        $this->assertContains('defect', $lines[0]['tags']);
        $this->assertStringContainsString('金額相違：フォームとシフトークで電車＋バスが違う', implode(' ', $lines[0]['stop']));
        $id = Builder::build('kw', '2026-10-1');
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [$id]);
        $r = json_decode((string) $o['report'], true);
        $this->assertSame(0, (int) $o['blocked'], '金額相違は止めずに「確かめること」へ（フォームの額を使う）');
        $this->assertStringContainsString('金額相違', implode(' ', $r['notes']));
        $want = (string) shell_exec(escapeshellarg((string) Config::get('python')) . ' -c ' . escapeshellarg('import sys,glob,csv;print(open(glob.glob(sys.argv[1]+"/in/直し.csv")[0],encoding="utf-8-sig").read())') . ' ' . escapeshellarg(dirname($this->tmp . '/out/' . $o['path'], 2)));
        $this->assertStringContainsString('"' . $name . '",往復料金,' . ($st + 100), $want, 'フォームの額が週の表へ渡る');
    }
}
