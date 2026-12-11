<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\Expense\Reminder;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\People\Ledger;
use App\Web\Controllers\Files;
use App\Web\Controllers\Home;
use App\Web\Controllers\People;
use App\Web\Controllers\Shift;

/** 画面の数え方（人は架空） */
final class ScreensTest extends DbTestCase
{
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

    private function shift(array $rows): void
    {
        $csv = "12月,,,,,," . implode(',', array_fill(0, 31, '')) . "\n従業員名,,,,,," . implode(',', range(1, 31)) . "\n";
        foreach ($rows as $name => $cells) {
            $csv .= $name . ',docomo,フロンチャー,,,,' . implode(',', array_replace(array_fill(0, 31, ''), $cells)) . "\n";
        }
        Importer::import('総合シフト - 12月.csv', $csv);
    }

    public function testDayoffNotYetIsLastMonthsWorkersWithoutAnAnswer(): void
    {
        foreach (['青木 健', '岡 陸', '森 奏'] as $n) {
            Ledger::add($n);
        }
        $this->shift(['青木 健' => [2 => 'ジョーシン太田'], '岡 陸' => [3 => 'ジョーシン太田']]);
        FormInbox::accept(['form' => 'shift', 'response_id' => 's1', 'email' => null, 'submitted_at' => '2026-12-09 20:00:00',
            'answers' => ['対象の月' => '2027年1月', '名前' => '青木 健', '働き方' => 'フル稼働（休みたい日を選ぶ）']]);
        $this->assertSame(['岡 陸'], Shift::notYet('2027-01'));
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

    public function testHomeKeepsUnsentFilesUntilMarkedEvenWhenLate(): void
    {
        Ledger::add('青木 健');
        FormInbox::accept(['form' => 'travel', 'response_id' => 't1', 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => [
            '名前' => '青木 健', '案件先' => 'フロンチャー', '稼働店舗' => 'ジョーシン 太田イオンモール店', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05',
            '出勤した日数' => '3', '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500',
            '電車の合計' => '3000', 'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない']]);
        FormInbox::accept(['form' => 'travel', 'response_id' => 't2', 'email' => null, 'submitted_at' => '2026-11-30 10:00:00', 'answers' => [
            '名前' => '青木 健', '案件先' => 'フロンチャー', '稼働店舗' => 'ジョーシン 太田イオンモール店', '稼働開始日' => '2026-11-26', '稼働終了日' => '2026-11-28',
            '出勤した日数' => '3', '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500',
            '電車の合計' => '3000', 'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない']]);
        Db::exec("INSERT INTO imports (kind, file_name, sha256, created_at) VALUES ('shiftalk', 'a', REPEAT('0', 64), '2026-12-07 09:00:00')");
        $text = fn(string $day) => array_column(Home::files($day), 1);

        $this->assertSame(['関信越 費用報告書（12月1週まで）を作る（12/10（木）午前まで）'], $text('2026-12-08'), '使い始める前が期限の 11月4週・11月の r6 は出さない');
        $this->assertSame(['関信越 費用報告書（12月1週まで）を作る（遅れ・12/10（木）午前まで）'], $text('2026-12-14'), '月曜を過ぎても消えない');
        $this->assertSame([
            '関信越 費用報告書（12月1週まで）を作る（12/10（木）午前まで）',
            '関信越 実費明細r6 12月を作る（月末まで）',
        ], array_map(fn($s) => str_replace('遅れ・', '', $s), $text('2026-12-28')), '月末の4日前から月のファイル。首都圏は申請が無いので出さない');
        $this->assertContains('関信越 実費明細r6 12月を作る（遅れ・月末まで）', $text('2027-01-05'), '月が変わっても消えない');

        Db::exec("INSERT INTO outputs (kind, period, file_name, path, sha256, submitted_at) VALUES ('kr', '2026-12-1', 'x', 'x', REPEAT('0', 64), '2026-12-10 09:00:00')");
        $this->assertSame([], $text('2026-12-14'), '出した印で消える');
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

    public function testHomeAsksForReceiptPhotosBeforeLineLosesThem(): void
    {
        Ledger::add('岡 陸');
        Db::exec("INSERT INTO imports (kind, file_name, sha256, created_at) VALUES ('shift', 'x', REPEAT('0', 64), '2026-12-01 09:00:00')");
        FormInbox::accept(['form' => 'travel', 'response_id' => 'k1', 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => [
            '名前' => '岡 陸', '案件先' => 'フロンチャー', '稼働店舗' => 'ジョーシン 太田イオンモール店', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05',
            '出勤した日数' => '3', '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500',
            '電車の合計' => '3000', 'バスの合計' => '0', 'タクシーの合計' => '1800', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない']]);
        $todo = Home::receipts('2026-12-08');
        $this->assertCount(1, $todo);
        $this->assertStringStartsWith('領収書の写真がまだ 1件', $todo[0][1]);
        $this->assertSame('/expenses?p=2026-12-1', $todo[0][2]);
        $this->assertSame('warn', $todo[0][4]);
        $this->assertSame('bad', Home::receipts('2026-12-28')[0][4], '月末が近いと赤');

        FormInbox::accept(['form' => 'receipt', 'response_id' => 'k2', 'email' => null, 'submitted_at' => '2026-12-08 10:00:00', 'answers' => [
            '誰の分か（名前）' => '岡 陸', '案件先' => 'フロンチャー', '稼働店舗' => 'ジョーシン 太田イオンモール店', '種類' => 'タクシー', '利用した日' => '2026-12-04', '金額（税込）' => '1800']]);
        $pk = (int) Db::value("SELECT id FROM form_responses WHERE response_id = 'k2'");
        file_put_contents("{$this->tmp}/files/k2.jpg", 'x');
        Db::exec('INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$pk, '写真', 'k2', 'k2.jpg', 'image/jpeg', 1, hash('sha256', 'x'), 'k2.jpg']);
        $this->assertSame([], Home::receipts('2026-12-08'), '写真が届けば消える');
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

    public function testShiftByPersonShowsEachWeekAndCountsOnlyTheShift(): void
    {
        [$people, $perDay] = Shift::people([
            ['name' => '岡 陸', 'date' => '2026-12-04', 'cell' => '群）ジョーシン太田イオンモール店', 'state' => 'ok'],
            ['name' => '青木 健', 'date' => '2026-12-03', 'cell' => 'ビックカメラ立川店', 'state' => ''],
            ['name' => '青木 健', 'date' => '2026-12-04', 'cell' => 'ビックカメラ立川店', 'state' => 'absent'],
            ['name' => '青木 健', 'date' => '2026-12-04', 'cell' => 'ヤマダ横浜', 'state' => ''],
            ['name' => '森 奏', 'date' => '2026-12-04', 'cell' => '群）ジョーシン太田イオンモール店', 'state' => 'extra'],
            ['name' => '森 奏', 'date' => '2026-12-03', 'cell' => '埋めて？', 'state' => 'tbd'],
        ], ['2026-12-03', '2026-12-04']);
        $this->assertSame(['森 奏', '青木 健', '岡 陸'], array_keys($people), '最初に出る日の順');
        $this->assertSame('店が未定', $people['森 奏']['2026-12-03'][0]['store']);
        $this->assertSame('ジョーシン太田イオンモール', $people['岡 陸']['2026-12-04'][0]['store']);
        $this->assertCount(2, $people['青木 健']['2026-12-04'], '同じ日に2か所');
        $this->assertSame(['2026-12-03' => 2, '2026-12-04' => 3], $perDay, '交代で入った人は数えない');
    }

    public function testLedgerMatrixSplitsByCompanyAndRoster(): void
    {
        $month = [
            'p1' => ['pid' => 1, 'name' => 'a', 'stores' => []],
            'p2' => ['pid' => 2, 'name' => 'b', 'stores' => []],
            'p3' => ['pid' => 3, 'name' => 'c', 'stores' => []],
            'kx' => ['pid' => null, 'name' => 'd', 'stores' => []],
        ];
        $mx = People::matrix($month, [1 => 0, 3 => 1], [1 => 'TRENDLINKS', 2 => 'TRENDLINKS', 3 => '協力会社A']);
        $this->assertSame(['own' => [2, 1], 'partner' => [1, 1], 'none' => [1, 0]], $mx);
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
        $this->assertSame(['ng', '起点か終点が空'], $st['岡 陸'], '起点が空＝不足（ファイルが止まる）');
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
