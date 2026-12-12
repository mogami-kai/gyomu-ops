<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\Expense\Reminder;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\People\Ledger;
use App\Web\Controllers\Files;
use App\Web\Controllers\Shift;

/** 画面の数え方（人は架空） */
final class ScreensTest extends DbTestCase
{
    private function shift(array $rows): void
    {
        $csv = "12月,,,,,," . implode(',', array_fill(0, 31, '')) . "\n従業員名,,,,,," . implode(',', range(1, 31)) . "\n";
        foreach ($rows as $name => $cells) {
            $csv .= $name . ',docomo,フロンチャー,,,,' . implode(',', array_replace(array_fill(0, 31, ''), $cells)) . "\n";
        }
        Importer::import('総合シフト - 12月.csv', $csv);
    }

    public function testReturnTextSpeaksToTheStaffNotTheOffice(): void
    {
        $t = Reminder::returnText(['name' => '西田 翔', 'store' => 'ビックカメラ 立川店', 'source' => 'form', 'stop' => [
            '名前「西田」が台帳の誰か決まっていない（結べない名前で結ぶ）',
            'LINE の実施報告に名前が無い日がある（12/4。休んだか交代か確かめる）',
            '起点か終点が空',
        ]], '2026-12-1');
        $this->assertSame("@西田翔 \n12月1週 ビックカメラ 立川店 の交通費で確認です。\n・12/4 は出勤でしたか（実施報告に名前がありません）\n・起点か終点が空です\n「交通費・宿泊費の申請」の「回答を編集」から直してください。\nよろしくお願いします。", $t);
        $this->assertSame('', Reminder::returnText(['name' => 'x', 'store' => 'y', 'source' => 'form', 'stop' => ['名前「x」が台帳の誰か決まっていない']], '2026-12-1'), '事務の側だけの事は本人に送らない');
    }

    public function testDueFilesAreEndedWeeksWithKanshinetsuAndTheTwoMonthlyFiles(): void
    {
        Ledger::add('青木 健');
        FormInbox::accept(['form' => 'travel', 'response_id' => 't1', 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => [
            '名前' => '青木 健', '案件先' => 'フロンチャー', '稼働店舗' => 'ジョーシン 太田イオンモール店', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05',
            '出勤した日数' => '3', '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500',
            '電車の合計' => '3000', 'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない']]);
        $due = Files::due('2026-12', '2026-12-10');
        $this->assertSame(['関信越 費用報告書 12月1週まで', '関信越 実費明細r6 12月', '首都圏 交通費等内訳書 12月'], array_column($due, 'label'));
        $this->assertSame(['none', 'none', 'none'], array_column($due, 'state'));
    }

    public function testLineStopIsShownAfterTwoHours(): void
    {
        $u = new \ReflectionProperty(\App\Web\Auth::class, 'user');
        $u->setValue(null, ['id' => 1, 'name' => '見本', 'role' => 'office']);
        try {
            $this->assertSame('まだ一度も', \App\Web\View::lineStale());
            Db::exec("INSERT INTO imports (kind, file_name, sha256, created_at) VALUES ('line', 'a', REPEAT('0', 64), ?)", [date('Y-m-d H:i:s', strtotime('-3 hours'))]);
            $this->assertSame(date('n/j G:i', strtotime('-3 hours')), \App\Web\View::lineStale(), '30分おきに届くので、2時間届かなければ止まっている');
            Db::exec("INSERT INTO imports (kind, file_name, sha256, created_at) VALUES ('line', 'b', REPEAT('1', 64), ?)", [date('Y-m-d H:i:s', strtotime('-20 minutes'))]);
            $this->assertNull(\App\Web\View::lineStale());
        } finally {
            $u->setValue(null, null);
        }
        $this->assertNull(\App\Web\View::lineStale(), 'ログイン前の画面には出さない');
    }

    public function testTollAndDistanceChangeTheFileSignature(): void
    {
        $l = ['_period' => '2026-12-1', 'key' => 'a', 'who' => 'a', 'start' => '12/3', 'end' => '12/4', 'claim' => 5000, 'rail' => 0, 'bus' => 0, 'taxi' => 0, 'express' => 3000,
            'hotel_amt' => 0, 'own_hotel' => 0, 'days' => 2, 'nights' => 0, 'role' => '', 'move' => '', 'receipts' => []];
        $plain = \App\Output\Due::sig([$l]);
        $this->assertSame($plain, \App\Output\Due::sig([$l + ['toll' => 0, 'km' => 0]]), '有料道路も距離も無い行は前と同じ印（作ったファイルを作り直し扱いにしない）');
        $this->assertNotSame($plain, \App\Output\Due::sig([$l + ['toll' => 2000, 'km' => 0]]), '有料道路を入れたら r6 の列が変わるので作り直す');
        $this->assertNotSame(\App\Output\Due::sig([$l + ['toll' => 2000, 'km' => 0]]), \App\Output\Due::sig([$l + ['toll' => 2000, 'km' => 40]]));
    }

    public function testChangesAfterAFileWasMadeAreListedByRow(): void
    {
        $was = ['2026-12-1|a' => ['青木 健', 'A店', 9200, 'x'], '2026-12-1|b' => ['岡 陸', 'B店', 3000, 'y'], '2026-12-1|c' => ['森 奏', 'C店', 1000, 'z']];
        $now = ['2026-12-1|a' => ['青木 健', 'A店', 9900, 'x2'], '2026-12-1|b' => ['岡 陸', 'B店', 3000, 'y2'], '2026-12-1|d' => ['西田 翔', 'D店', 2000, 'w']];
        $this->assertSame([
            '青木 健（A店）：9,200円 → 9,900円',
            '岡 陸（B店）：額は同じ。内訳・日数・領収書などが変わった',
            '増えた：西田 翔（D店）2,000円',
            '抜けた：森 奏（C店）1,000円',
        ], \App\Output\Due::changes($was, $now));
    }

    public function testDuplicateClaimsUseTheNewestUntilTheOfficePicksOne(): void
    {
        $pid = Ledger::add('上田 空');
        foreach (['d1' => ['2026-12-07 10:00:00', '3000'], 'd2' => ['2026-12-07 12:30:00', '2400']] as $rid => [$at, $rail]) {
            FormInbox::accept(['form' => 'travel', 'response_id' => $rid, 'email' => null, 'submitted_at' => $at, 'answers' => [
                '名前' => '上田 空', '案件先' => 'フロンチャー', '稼働店舗' => 'ジョーシン 太田イオンモール店', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05',
                '出勤した日数' => '3', '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500',
                '電車の合計' => $rail, 'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない']]);
        }
        $l = \App\Expense\Claims::week('2026-12-1')['lines'][0];
        $this->assertSame(2400, $l['rail'], '選ぶまではいちばん新しい物');
        $this->assertCount(1, preg_grep('/^同じ週・同じ店の申請が 2回ある/u', $l['soft']));
        $this->assertSame([false, true], array_column($l['cands'], 'used'));

        Db::exec('INSERT INTO claim_picks (person_id, store, week_key, response_id) VALUES (?, ?, ?, ?)', [$pid, $l['store'], '2026-12-1', 'd1']);
        $l = \App\Expense\Claims::week('2026-12-1')['lines'][0];
        $this->assertSame(3000, $l['rail'], '選んだ物を使う');
        $this->assertSame([], preg_grep('/同じ週・同じ店/u', $l['soft']), '選んだら確かめることから消える');
        $this->assertContains('同じ週・同じ店の申請が 2回。選んだ 12/7 10:00 送信の物を使う', $l['why']);
        $this->assertSame([true, false], array_column($l['cands'], 'used'));
    }

    /** シフト：月の中を 週 → 現場（取引先・店）に分け、人は役割の順。現場の日と違う人だけ日を付ける（人は架空） */
    public function testShiftMonthIsWeeksOfSitesFromTheNames(): void
    {
        \App\Import\LineNames::store([
            ['day' => '2026-11-29', 'hhmm' => '23:00', 'text' => "ビックカメラ立川3〜6日\nCL：3、4日西田　翔（ニシダ　ショウ）→5、6日森　奏（モリ　カナデ）\nDL：青木　健（アオキ　ケン）"],
            ['day' => '2026-12-02', 'hhmm' => '18:00', 'client' => 'nexcel', 'text' => "担当\n12月12、13日\nCL：岡　陸\n(オカ　リク)"],
            ['day' => '2026-12-09', 'hhmm' => '18:00', 'client' => 'nexcel', 'text' => "担当\n31、1日\n〇上大岡\nCL：石井　瑞穂\n(イシイ　ミズホ)"],
        ]);
        $m = Shift::month('2026-12');
        $this->assertSame(['12月1週', '12月2週', '12月5週'], array_column($m, 'label'));
        $s = $m[0]['sites'][0];
        $this->assertSame(['frontier', 'ビックカメラ立川', '3〜6日'], [$s['client'], $s['store'], Shift::days($s['dates'])]);
        $this->assertSame([['DL', '青木 健', '3〜6日'], ['CL', '西田 翔', '3・4日'], ['CL', '森 奏', '5・6日']], array_map(fn($p) => [$p['role'], $p['name'], Shift::days($p['days'])], $s['people']), 'DL が先・日の順');
        $this->assertSame(['nexcel', '', '12・13日'], [$m[1]['sites'][0]['client'], $m[1]['sites'][0]['store'], Shift::days($m[1]['sites'][0]['dates'])], '店の無い提案は店が空');
        $this->assertSame(['2026-12-31'], $m[2]['sites'][0]['dates'], '月をまたぐ現場は、その月の日だけ');
        $this->assertCount(1, Shift::month('2026-12', 'frontier'));
        $this->assertSame('10/31〜11/2', Shift::days(['2026-10-31', '2026-11-01', '2026-11-02']));
        $this->assertSame('1・3日', Shift::days(['2026-12-03', '2026-12-01']));
    }

    public function testPrepSortsTheMonthIntoShortAndCheckAndMissing(): void
    {
        foreach (['青木 健', '岡 陸', '西田 翔'] as $n) {
            Ledger::add($n);
        }
        $base = ['案件先' => 'フロンチャー', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05', '出勤した日数' => '3', 'バスの合計' => '0', 'タクシーの合計' => '0',
            '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '役割' => 'クローザー'];
        FormInbox::accept(['form' => 'travel', 'response_id' => 't1', 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => $base + [
            '名前' => '青木 健', '稼働店舗' => 'ビックカメラ 立川店', '片道の運賃（電車＋バス）' => '500', '電車の合計' => '3200']]);
        FormInbox::accept(['form' => 'travel', 'response_id' => 't2', 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => array_merge($base, [
            '名前' => '岡 陸', '稼働店舗' => 'ビックカメラ 立川店', '片道の運賃（電車＋バス）' => '500', '電車の合計' => '2000', '起点（自宅の最寄り駅）' => ''])]);
        $this->shift(['西田 翔' => [3 => 'ビック立川', 4 => 'ビック立川']]);

        $d = \App\Expense\Prep::month('2026-12', '2026-12-10');
        $st = [];
        foreach ($d['entries'] as $e) {
            $st[$e['name']] = [$e['st'], $e['short']];
        }
        $this->assertSame(['chk', '金額相違'], $st['青木 健'], '片道×往復×日と合わない＝要確認');
        $this->assertSame(['ng', '区間未入力'], $st['岡 陸'], '起点が空＝不足（ファイルが止まる）');
        $this->assertSame(['ng', '申請なし'], $st['西田 翔']);
        $this->assertSame(['open' => 3, 'ng' => 2, 'chk' => 1], array_intersect_key($d['sum'], ['open' => 0, 'ng' => 0, 'chk' => 0]));
        $this->assertSame('12月3週', $d['later']['label'], 'まだ始まっていない週は一覧に混ぜない');
        $this->assertFalse($d['files']['2026-12-1'][0]['can'] ?? false);

        // 申請が要らないと確かめた人は確認済。行の印（人×店×週）とは混ざらない
        $pid = (int) Ledger::byName('西田 翔');
        Db::exec("INSERT INTO expense_marks (person_id, store, week_key, state, over_reason) VALUES (?, ?, '2026-12-1', 'done', '休み')", [$pid, \App\Expense\Prep::NOFILE . 'ビック立川']);
        $d = \App\Expense\Prep::month('2026-12', '2026-12-10');
        $nishida = array_values(array_filter($d['entries'], fn($e) => $e['name'] === '西田 翔'))[0];
        $this->assertSame('ok', $nishida['st']);
        $this->assertSame(2, $d['sum']['open']);
    }
}
