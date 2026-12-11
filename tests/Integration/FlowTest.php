<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Expense\ChangeLog;
use App\Expense\Claims;
use App\Expense\Prep;
use App\Expense\Store;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\Output\Builder;
use App\Output\Due;
use App\People\Ledger;

/** 提出管理の再設計書（12/11）の受け入れ条件（架空の人） */
final class FlowTest extends DbTestCase
{
    private const HEAD = '明細番号,シフト日,利用日,スタッフコード,スタッフ名,交通手段,交通機関名,出発駅,路線,到着駅,往復/片道,税込金額[円],備考,職種名,店舗名';
    private const KAN = '群）ジョーシン太田店';

    private function shiftalkCsv(array $rows): string
    {
        $n = 0;
        $lines = array_map(function (array $r) use (&$n): string {
            return ++$n . ",{$r[0]},{$r[0]},fro011,上田 空,鉄道,JR,A駅,線,B駅,往復,{$r[1]},,ディレクター," . self::KAN;
        }, $rows);
        return "\xEF\xBB\xBF" . self::HEAD . "\r\n" . implode("\r\n", $lines) . "\r\n";
    }

    private function travel(string $id, string $name, string $store, array $more = []): void
    {
        FormInbox::accept(['form' => 'travel', 'response_id' => $id, 'email' => null, 'submitted_at' => '2026-12-14 10:00:00', 'answers' => array_merge([
            '名前' => $name, '案件先' => 'フロンチャー', '稼働店舗' => 'その他', '店舗名（「その他」を選んだ人だけ）' => $store, '稼働開始日' => '2026-12-12', '稼働終了日' => '2026-12-13',
            '出勤した日数' => '2', '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500', '電車の合計' => '2000',
            'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない',
        ], $more)]);
    }

    private function line(string $name): array
    {
        foreach (Claims::week('2026-12-2')['lines'] as $l) {
            if ($l['name'] === $name) {
                return $l;
            }
        }
        $this->fail($name . ' の行が無い');
    }

    private function due(string $kind): array
    {
        $d = Prep::month('2026-12', '2027-01-05');
        foreach (Due::month('2026-12', $d['entries'], $d['weeks'], '2027-01-05', true) as $f) {
            if ($f['kind'] === $kind) {
                return $f;
            }
        }
        $this->fail($kind . ' のファイルが無い');
    }

    /** 店名から地域が分からない店は首都圏にしない。選ぶまで不備で、どのファイルも作れない */
    public function testUnknownStoreIsNotShutokenUntilChosen(): void
    {
        Ledger::add('岡 陸');
        $this->travel('r1', '岡 陸', 'ノジマ 見本町店');
        $l = $this->line('岡 陸');
        $this->assertSame(Store::UNKNOWN, $l['area']);
        $this->assertStringContainsString('地域が分からない', implode(' ', $l['hard']));
        $sm = $this->due('sm');
        $this->assertSame('no', $sm['st']);
        $this->assertContains('area', array_column($sm['why'], 1));
        $this->assertFalse($sm['can']);

        Store::choose('ノジマ 見本町店', '神');
        $l = $this->line('岡 陸');
        $this->assertSame('首都圏', $l['area']);
        $this->assertStringNotContainsString('地域が分からない', implode(' ', $l['hard']));
    }

    /** 役割の出どころが食い違ったら、片方で上書きせずに確かめる（シフトークはディレクター・ネームはクローザー） */
    public function testRoleConflictIsChecked(): void
    {
        Ledger::add('上田 空');
        Importer::import('download_transportations_a.csv', $this->shiftalkCsv([['2026/12/12', 3000], ['2026/12/13', 3000]]));
        \App\Import\LineNames::store([['day' => '2026-12-10', 'hhmm' => '10:00', 'text' => "ネームです\n\nジョーシン太田店　12〜13日\nCL：上田　空（ウエダ　ソラ）"]]);
        FormInbox::accept(['form' => 'travel', 'response_id' => 'n1', 'email' => null, 'submitted_at' => '2026-12-14 10:00:00', 'answers' => [
            '名前' => '上田 空', '稼働店舗' => 'その他', '店舗名（「その他」を選んだ人だけ）' => self::KAN, '稼働開始日' => '2026-12-12', '稼働終了日' => '2026-12-13',
            '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '電車の片道' => '1500', 'バスの片道' => '0',
            '電車・バス以外も使いましたか' => 'いいえ', 'ホテルに泊まりましたか' => '泊まっていない']]);
        $l = $this->line('上田 空');
        $this->assertSame(['ディレクター', 'シフトーク'], [$l['role'], $l['role_from']]);
        $c = array_values(preg_grep('/^役割がシフトーク（ディレクター）とネーム（クローザー）で違う/u', $l['soft']));
        $this->assertCount(1, $c, implode("\n", $l['soft']));
        $this->assertTrue(Prep::office($c[0]));
    }

    /** フォームが宿泊費だけなら、交通費はシフトークの分を使う（人×店×日で重ねない） */
    public function testFormWithOnlyHotelKeepsShiftalkFares(): void
    {
        Ledger::add('上田 空');
        Importer::import('download_transportations_a.csv', $this->shiftalkCsv([['2026/12/12', 3000], ['2026/12/13', 3000]]));
        $this->travel('r1', '上田 空', self::KAN, ['電車の合計' => '0', '片道の運賃（電車＋バス）' => '0', 'ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '7800', 'ホテルの最寄り駅' => 'C駅']);
        $l = $this->line('上田 空');
        $this->assertSame(['both', 6000, 'シフトーク', 7800, 13800], [$l['source'], $l['rail'], $l['fare_from'], $l['hotel_amt'], $l['claim']]);
    }

    /** フォームの期間に無い日はシフトークの分を足す。期間内で額が違えば差額つきで確認待ち（フォームの額を使う） */
    public function testShiftalkDaysOutsideFormAreAddedAndDifferenceIsChecked(): void
    {
        Ledger::add('上田 空');
        Importer::import('download_transportations_b.csv', $this->shiftalkCsv([['2026/12/11', 3000], ['2026/12/12', 3000]]));
        $this->travel('r1', '上田 空', self::KAN, ['稼働開始日' => '2026-12-12', '稼働終了日' => '2026-12-12', '出勤した日数' => '1', '電車の合計' => '2000']);
        $l = $this->line('上田 空');
        $this->assertSame(2000 + 3000, $l['rail'], '12/12 はフォーム、12/11 はシフトーク');
        $this->assertStringContainsString('フォームの期間に無い日', (string) $l['merge']);
        $this->assertStringContainsString('差 1,000円', implode(' ', $l['soft']));
    }

    /** 同じファイルを何度取り込んでも額は増えない */
    public function testReimportDoesNotAddUp(): void
    {
        Ledger::add('上田 空');
        $csv = $this->shiftalkCsv([['2026/12/12', 3000], ['2026/12/13', 3000]]);
        Importer::import('download_transportations_c.csv', $csv);
        $once = $this->line('上田 空')['claim'];
        try {
            Importer::import('download_transportations_c2.csv', $csv);
            $this->fail('同じ中身は断る');
        } catch (\App\Web\UserError) {
        }
        $this->assertSame(6000, $once);
        // 期間が重なる次の書き出し（前の2行＋新しい1行）を入れても、重なった分は足さない
        Importer::import('download_transportations_d.csv', $this->shiftalkCsv([['2026/12/12', 3000], ['2026/12/13', 3000], ['2026/12/9', 3000]]));
        $this->assertSame(9000, $this->line('上田 空')['claim']);
    }

    /** 会社手配の宿は先方へは出すが、本人には払わない（二重に払わない） */
    public function testCompanyHotelIsClaimedButNotPaidToPerson(): void
    {
        $pid = Ledger::add('岡 陸');
        $this->travel('r1', '岡 陸', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '9000', 'ホテルの最寄り駅' => 'C駅', '自宅から店までの移動時間（片道）' => '2時間']);
        Db::exec("INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount, paid_by) VALUES (?, 'ビックカメラ 立川店', '2026-12-2', 'ホテル見本', 1, 12000, 'company')", [$pid]);
        $l = $this->line('岡 陸');
        $this->assertSame(['person' => 9000, 'company' => 12000, 'partner' => 0], $l['pay']);
        $this->assertSame(21000, $l['hotel_amt']);
        $t = Due::totals([$l]);
        $this->assertSame([9000, 12000, 2000 + 21000], [$t['own'], $t['company'], $t['gross']]);
        $this->assertSame((int) floor(23000 / 1.1 + 0.5), $t['net']);
    }

    /** 作ったあとに申請が変われば「要再作成」。出力済と提出済は別 */
    public function testChangedAfterOutputNeedsRebuild(): void
    {
        if (!is_file((string) Config::get('templates.shutoken_month'))) {
            $this->markTestSkipped('首都圏のひな形が手元に無い');
        }
        Config::override(['tools_dir' => dirname(__DIR__, 2) . '/tools']);
        Ledger::add('岡 陸');
        $this->travel('r1', '岡 陸', 'ビックカメラ 立川店');
        $this->assertSame('can', $this->due('sm')['st']);
        $id = Builder::build('sm', '2026-12');
        $this->assertSame('made', $this->due('sm')['st']);
        Db::exec('UPDATE outputs SET submitted_at = NOW() WHERE id = ?', [$id]);
        $this->assertSame('sent', $this->due('sm')['st']);
        $this->travel('r1', '岡 陸', 'ビックカメラ 立川店', ['電車の合計' => '2400', '片道の運賃（電車＋バス）' => '600']);
        $f = $this->due('sm');
        $this->assertSame('redo', $f['st']);
        $this->assertSame(2400, $f['tot']['gross']);
    }

    /** 直した記録は人×店×週ごとに残り、明細から読める */
    public function testChangeLogIsKeptPerLine(): void
    {
        $pid = Ledger::add('岡 陸');
        ChangeLog::add($pid, 'ビックカメラ 立川店', '2026-12-2', '宿', '', '会社払いの宿 ホテル見本 1泊 12,000円');
        ChangeLog::add($pid, Prep::NOFILE . 'ビックカメラ 立川店', '2026-12-2', '申請なし', '', '休んだ');
        $log = ChangeLog::forWeeks(['2026-12-2']);
        $this->assertCount(2, $log[ChangeLog::key($pid, 'ビックカメラ立川店', '2026-12-2')]);
    }
}
