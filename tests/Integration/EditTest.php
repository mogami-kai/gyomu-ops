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
        $this->assertSame(['電車', '3000', '申請の値に戻す'], array_values(Db::one('SELECT what, before_value, after_value FROM change_log ORDER BY id DESC LIMIT 1')), '戻したことも記録に残す');
    }

    /** 二人が同じ行を開いて、後から保存した人は断る（先の人の修正を黙って消さない）。途中で断った保存は何も残さない */
    public function testSecondEditorDoesNotOverwriteTheFirst(): void
    {
        $this->travel('t1', '川口 悠', self::SM);
        $v = Edit::version($this->line('川口 悠'));
        $a = $this->form('川口 悠', ['rail' => '1500', 'v' => $v]);
        $b = $this->form('川口 悠', ['bus' => '200', 'v' => $v]);
        $this->assertTrue(Edit::save(self::P, $this->id('川口 悠'), $a)['approved']);
        try {
            Edit::save(self::P, $this->id('川口 悠'), $b);
            $this->fail('後から保存した人を断る');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ほかの人が直しています', $e->getMessage());
        }
        $this->assertSame([1500, 0], [$this->line('川口 悠')['rail'], $this->line('川口 悠')['bus']]);

        $before = (int) Db::value('SELECT COUNT(*) FROM change_log');
        try {
            Edit::save(self::P, $this->id('川口 悠'), $this->form('川口 悠', ['rail' => '1600', 'move' => 'あとで']));
            $this->fail('読めない移動時間は断る');
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame([1500, $before], [$this->line('川口 悠')['rail'], (int) Db::value('SELECT COUNT(*) FROM change_log')], '断ったときは電車の額も記録も残さない');
    }

    /** 同じ週に2回送った人：古い方を選ぶと、その申請の数で承認する（画面に出ていた新しい方の数を事務の入力にしない）。あとから選び直せる */
    public function testPickingTheOlderSubmissionUsesItsNumbers(): void
    {
        $this->travel('t1', '石井 瑞穂', self::SM, ['出勤した日数' => '4', '電車の合計' => '4000']);
        FormInbox::accept(['form' => 'travel', 'response_id' => 't2', 'email' => null, 'submitted_at' => '2026-12-08 10:00:00', 'answers' => [
            '名前' => '石井 瑞穂', '案件先' => 'フロンチャー', '稼働店舗' => self::SM, '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05',
            '出勤した日数' => '3', '役割' => 'キャッチ', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500',
            '電車の合計' => '3000', 'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない']]);
        $l = $this->line('石井 瑞穂');
        $this->assertSame([3, 3000, 't2'], [$l['days'], $l['rail'], $l['form']['response_id']], '初めは新しい方');

        $r = Edit::save(self::P, $this->id('石井 瑞穂'), $this->form('石井 瑞穂', ['response_id' => 't1']));
        $this->assertTrue($r['approved'], $r['msg']);
        $l = $this->line('石井 瑞穂');
        $this->assertSame([4, 4000, 'クローザー', 't1'], [$l['days'], $l['rail'], $l['role'], $l['form']['response_id']]);
        $this->assertSame([], Db::all('SELECT item FROM claim_fills'), '前の申請の数は事務の入力にしない');

        $this->assertNotSame([], $l['cands'], '選んだあとも選び直せる');
        Edit::save(self::P, $this->id('石井 瑞穂'), $this->form('石井 瑞穂', ['response_id' => 't2', 'rail' => '2900']));
        $l = $this->line('石井 瑞穂');
        $this->assertSame([3, 2900, 't2'], [$l['days'], $l['rail'], $l['form']['response_id']], '選び直しと一緒に変えた数は残る');
    }

    public function testRowWithDefectsIsSavedButNotApproved(): void
    {
        $this->travel('t1', '岡 陸', self::SM, ['起点（自宅の最寄り駅）' => '']);
        $r = Edit::save(self::P, $this->id('岡 陸'), $this->form('岡 陸', ['bus' => '200']));
        $this->assertFalse($r['approved']);
        $this->assertStringContainsString('区間未入力', $r['msg']);
        $this->assertNull($this->line('岡 陸')['mark']);
        $this->assertSame(200, $this->line('岡 陸')['bus'], '数は保存する');

        $r = Edit::save(self::P, $this->id('岡 陸'), $this->form('岡 陸', ['origin' => '立川', 'dest' => 'B駅']));
        $this->assertTrue($r['approved'], '起点を事務が入れれば承認できる：' . $r['msg']);
        $l = $this->line('岡 陸');
        $this->assertSame(['立川', 'B駅'], [$l['origin'], $l['dest']]);
        $this->assertSame(['origin' => '立川'], array_column(Db::all("SELECT item, value FROM claim_fills WHERE item IN ('origin', 'dest')"), 'value', 'item'), '変えていない終点は残さない');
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
