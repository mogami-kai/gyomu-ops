<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\Expense\Claims;
use App\Expense\Edit;
use App\Expense\Prep;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\People\Ledger;

/** 一覧の行をその場で直して承認する（12/12）。人は架空 */
final class EditTest extends DbTestCase
{
    private const P = '2026-12-1';
    private const SM = 'ビックカメラ 立川店';
    private const KAN = 'ジョーシン 太田イオンモール店';

    private function travel(string $id, string $name, string $store, array $more = []): void
    {
        Ledger::add($name);
        FormInbox::accept(['form' => 'travel', 'response_id' => $id, 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => array_merge([
            '名前' => $name, '案件先' => 'フロンチャー', '稼働店舗' => $store, '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05',
            '出勤した日数' => '3', '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500',
            '電車の合計' => '3000', 'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない',
        ], $more)]);
    }

    private function line(string $name): array
    {
        foreach (Claims::week(self::P)['lines'] as $l) {
            if ($l['name'] === $name) {
                return $l;
            }
        }
        $this->fail($name . ' の行が無い');
    }

    private function id(string $name): string
    {
        return Prep::id(self::P, $this->line($name)['key']);
    }

    /** 画面の入力欄と同じ：今の数を全部送り、変えた所だけ違う */
    private function form(string $name, array $change): array
    {
        return array_map('strval', $change + Edit::values($this->line($name)));
    }

    public function testChangedNumbersAreKeptAndTheRowIsApproved(): void
    {
        $this->travel('t1', '青木 健', self::SM, ['電車の合計' => '3200']);
        $this->assertSame(['金額相違'], array_map([Prep::class, 'short'], $this->line('青木 健')['soft']));

        $r = Edit::save(self::P, $this->id('青木 健'), $this->form('青木 健', ['rail' => '3,000']));
        $this->assertTrue($r['approved']);
        $l = $this->line('青木 健');
        $this->assertSame([3000, '事務入力', 3000], [$l['rail'], $l['rail_from'], $l['claim']]);
        $this->assertSame('done', $l['mark']['state']);
        $this->assertSame(['rail' => '3000'], array_column(Db::all('SELECT item, value FROM claim_fills'), 'value', 'item'), '変えていない数は残さない（後で申請が直されたら、その値を使う）');
        $this->assertSame([['電車', '3200', '3000'], ['承認', '承認前', '承認済']], array_map('array_values', Db::all('SELECT what, before_value, after_value FROM change_log ORDER BY id')));

        $this->assertSame('青木 健', Edit::unapprove(self::P, $this->id('青木 健')));
        $this->assertNull($this->line('青木 健')['mark'], '承認の取消で承認前へ');
        $this->assertSame(3000, $this->line('青木 健')['rail'], '入れた数はそのまま');

        Edit::save(self::P, $this->id('青木 健'), $this->form('青木 健', ['rail' => '']), false);
        $this->assertSame(3200, $this->line('青木 健')['rail'], '空にすると申請の値に戻る');
    }

    public function testRowWithDefectsIsSavedButNotApproved(): void
    {
        $this->travel('t1', '岡 陸', self::SM, ['起点（自宅の最寄り駅）' => '']);
        $r = Edit::save(self::P, $this->id('岡 陸'), $this->form('岡 陸', ['bus' => '200']));
        $this->assertFalse($r['approved']);
        $this->assertStringContainsString('区間未入力', $r['msg']);
        $this->assertNull($this->line('岡 陸')['mark']);
        $this->assertSame(200, $this->line('岡 陸')['bus'], '数は保存する');
    }

    public function testKanshinetsuHotelNeedsTheHotelName(): void
    {
        $this->travel('t1', '上田 空', self::KAN, ['ホテルに泊まりましたか' => '泊まった', '泊数' => '2', '宿泊費の合計' => '14000']);
        $this->assertSame(['ホテル名・宿泊費未入力'], array_map([Prep::class, 'short'], $this->line('上田 空')['hard']));
        $this->assertFalse(Edit::save(self::P, $this->id('上田 空'), $this->form('上田 空', []))['approved'], '名前が無いままでは承認しない');

        try {
            Edit::save(self::P, $this->id('上田 空'), $this->form('上田 空', ['hotel_amt' => '15000']));
            $this->fail('関信越の宿はホテル名が要る');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ホテル名', $e->getMessage());
        }

        $r = Edit::save(self::P, $this->id('上田 空'), $this->form('上田 空', ['inn' => 'ホテル見本', 'paid_by' => 'person']));
        $this->assertTrue($r['approved'], $r['msg']);
        $this->assertEquals([['ホテル見本', 2, 14000, 'person']], array_map('array_values', Db::all('SELECT hotel, nights, amount, paid_by FROM hotels')));
        $this->assertSame([], $this->line('上田 空')['hard']);
    }

    public function testCompanyPaidHotelIsNotPaidToTheStaff(): void
    {
        $this->travel('t1', '森 奏', self::SM, ['ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '9000', '自宅から店までの移動時間（片道）' => '2h', '電車の合計' => '1000']);
        Edit::save(self::P, $this->id('森 奏'), $this->form('森 奏', ['inn' => 'ホテルB', 'paid_by' => 'company']));
        $l = $this->line('森 奏');
        $this->assertSame([9000, 0, 9000], [$l['hotel_amt'], $l['own_hotel'], $l['pay']['company']], '先方への宿泊費は同じ。本人に払う分は0');
        $this->assertSame(['ホテルB', 'company'], [Edit::inn($l)['inn'], Edit::inn($l)['paid_by']]);
    }

    public function testMissingClaimIsApprovedOnlyWithAReason(): void
    {
        Ledger::add('西田 翔');
        $csv = "12月,,,,,," . implode(',', array_fill(0, 31, '')) . "\n従業員名,,,,,," . implode(',', range(1, 31)) . "\n"
            . '西田 翔,docomo,フロンチャー,,,,' . implode(',', array_replace(array_fill(0, 31, ''), [3 => 'ビック立川'])) . "\n";
        Importer::import('総合シフト - 12月.csv', $csv);
        $id = Prep::id(self::P, 'u:p' . Ledger::byName('西田 翔'));
        try {
            Edit::save(self::P, $id, ['note' => '']);
            $this->fail('理由が要る');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('理由', $e->getMessage());
        }
        $this->assertTrue(Edit::save(self::P, $id, ['note' => '欠勤のため'])['approved']);
        $e = array_values(array_filter(Prep::month('2026-12', '2026-12-10')['entries'], fn($e) => $e['name'] === '西田 翔'))[0];
        $this->assertSame('欠勤のため', $e['nofile']['over_reason']);
        Edit::unapprove(self::P, $id);
        $e = array_values(array_filter(Prep::month('2026-12', '2026-12-10')['entries'], fn($e) => $e['name'] === '西田 翔'))[0];
        $this->assertNull($e['nofile']);
    }

    public function testEditedShiftalkFareGoesToTheWeeklyReport(): void
    {
        Ledger::add('上田 空');
        Importer::import('download_transportations_b.csv', "\xEF\xBB\xBF明細番号,シフト日,利用日,スタッフコード,スタッフ名,交通手段,交通機関名,出発駅,路線,到着駅,往復/片道,税込金額[円],備考,職種名,店舗名\r\n"
            . '1,2026/12/03,2026/12/03,fro011,上田 空,鉄道,JR,A駅,線,B駅,往復,3000,,ディレクター,群）ジョーシン太田店' . "\r\n"
            . '2,2026/12/03,2026/12/03,fro011,上田 空,タクシー,,A,,B,片道,1500,,ディレクター,群）ジョーシン太田店' . "\r\n");
        $this->assertSame('shiftalk', $this->line('上田 空')['source']);
        Edit::save(self::P, $this->id('上田 空'), $this->form('上田 空', ['rail' => '2800', 'taxi' => '1200', 'days' => '5']));
        $l = $this->line('上田 空');
        $this->assertSame([2800, 1200, 1], [$l['rail'], $l['taxi'], $l['days']], 'シフトークの行の日数はシフトークの日のまま');

        $dir = $this->tmp . '/in';
        mkdir($dir);
        (new \ReflectionMethod(\App\Output\Builder::class, 'weekInput'))->invoke(null, self::P, $dir);
        $fix = array_map(fn($x) => str_getcsv($x, ',', '"', ''), array_slice(file($dir . '/直し.csv', FILE_IGNORE_NEW_LINES), 1));
        $this->assertContains(['上田 空', '往復料金', '2800'], array_map(fn($r) => [$r[1], $r[2], $r[3]], $fix));
        $this->assertContains('1200', array_column(array_filter($fix, fn($r) => $r[2] === 'タクシー'), 3), '店のタクシーはシフトーク 1,500 の代わりに 1,200');
    }
}
