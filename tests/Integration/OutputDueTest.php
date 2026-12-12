<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Expense\Claims;
use App\Expense\Edit;
use App\Expense\Prep;
use App\Forms\FormInbox;
use App\Output\Due;
use App\People\Ledger;
use App\Util\XlsxSheet;
use App\Util\XlsxWriter;

/** 出力の期日・期間途中の作成・経費一覧の Excel・編集のメモ（12/12）。人は架空 */
final class OutputDueTest extends DbTestCase
{
    private const P = '2026-12-1';
    private const SM = 'ビックカメラ 立川店';

    private function travel(string $id, string $name, array $more = []): void
    {
        Ledger::add($name);
        FormInbox::accept(['form' => 'travel', 'response_id' => $id, 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => array_merge([
            '名前' => $name, '案件先' => 'フロンチャー', '稼働店舗' => self::SM, '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05',
            '出勤した日数' => '3', '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500',
            '電車の合計' => '3000', 'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない',
        ], $more)]);
    }

    private function file(string $kind, string $today): array
    {
        $d = Prep::month('2026-12', $today);
        foreach (Due::month('2026-12', $d['entries'], $d['weeks'], $today, true) as $f) {
            if ($f['kind'] === $kind) {
                return $f;
            }
        }
        $this->fail($kind . ' のファイルが無い');
    }

    private function id(string $name): string
    {
        foreach (Claims::week(self::P)['lines'] as $l) {
            if ($l['name'] === $name) {
                return Prep::id(self::P, $l['key']);
            }
        }
        $this->fail($name . ' の行が無い');
    }

    public function testDefaultDuesFollowTheClientRhythm(): void
    {
        $this->assertSame('2026-12-10', Due::dueDefault('kr', '2026-12-1'), '費用報告書は翌週木曜');
        $this->assertSame('2026-12-31', Due::dueDefault('km', '2026-12'), 'r6 は月末');
        $this->assertNull(Due::dueDefault('sm', '2026-12'), '首都圏は先方が毎回決める');
    }

    /** 首都圏の期日は事務が入れる。過ぎて未提出なら超過。空で既定（無し）に戻る */
    public function testDueCanBeSetAndShowsLate(): void
    {
        $this->travel('t1', '青木 健');
        $sm = $this->file('sm', '2026-12-10');
        $this->assertNull($sm['due']);
        $this->assertFalse($sm['late']);

        Due::setDue('sm', '2026-12', null, '2026-12-08');
        $sm = $this->file('sm', '2026-12-10');
        $this->assertSame(['2026-12-08', true, true], [$sm['due'], $sm['due_set'], $sm['late']]);

        Due::setDue('sm', '2026-12', null, null);
        $this->assertNull($this->file('sm', '2026-12-10')['due']);
    }

    /** 期間の途中でも作れる（作成時に確認を出す）。不備があるうちは作れない */
    public function testFileCanBeMadeBeforeThePeriodEnds(): void
    {
        $this->travel('t1', '青木 健');
        $sm = $this->file('sm', '2026-12-10');
        $this->assertSame('can', $sm['st']);
        $this->assertTrue($sm['can']);
        $this->assertStringContainsString('途中です', implode('', $sm['warn']));
        $this->assertSame([], $sm['why']);

        $this->travel('t2', '岡 陸', ['起点（自宅の最寄り駅）' => '']);
        $sm = $this->file('sm', '2026-12-10');
        $this->assertFalse($sm['can']);
        $this->assertContains('ng', array_column($sm['why'], 1));
    }

    /** 編集の根拠をメモに残す。承認済の行の確認事項にメモが出る */
    public function testMemoIsKeptWithTheApproval(): void
    {
        $this->travel('t1', '青木 健', ['電車の合計' => '3200']);
        $id = $this->id('青木 健');
        $l = Claims::week(self::P)['lines'][0];
        $r = Edit::save(self::P, $id, array_map('strval', ['rail' => '3000', 'memo' => 'LINE 12/9 本人に運賃を確認'] + Edit::values($l)));
        $this->assertTrue($r['approved']);
        $this->assertStringContainsString('メモ', $r['msg']);
        $e = array_values(array_filter(Prep::month('2026-12', '2026-12-10')['entries'], fn($x) => $x['name'] === '青木 健'))[0];
        $this->assertSame(['st' => 'ok', 'why' => 'LINE 12/9 本人に運賃を確認', 'memo' => 'LINE 12/9 本人に運賃を確認'], Prep::status($e));
    }

    /** 経費一覧の Excel：期間に掛かる行だけ。Excel として読める */
    public function testExportListForAnyPeriod(): void
    {
        $this->travel('t1', '青木 健');
        $rows = Prep::exportRows('2026-12-01', '2026-12-31', '2026-12-10');
        $this->assertCount(1, $rows);
        $this->assertSame(['青木 健', self::SM, '2026-12-03', 3000, '承認推奨'], [$rows[0][1], $rows[0][2], $rows[0][4], $rows[0][7], $rows[0][15]]);
        $this->assertSame([], Prep::exportRows('2026-12-06', '2026-12-31', '2026-12-10'), '12/3〜12/5 の行は 12/6 以降に掛からない');

        $path = $this->tmp . '/list.xlsx';
        XlsxWriter::write($path, '経費一覧', Prep::EXPORT_HEAD, $rows);
        $sheets = XlsxSheet::read($path);
        $this->assertArrayHasKey('経費一覧', $sheets);
        $flat = json_encode($sheets['経費一覧'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('青木 健', $flat);
        $this->assertStringContainsString('うち会社・パートナー負担', $flat);
    }
}
