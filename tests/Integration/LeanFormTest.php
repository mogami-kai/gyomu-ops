<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Expense\Claims;
use App\Expense\Prep;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\Import\LineNames;
use App\People\Ledger;

/** 1月分からの新しいフォーム：片道だけ聞き、日数・役割・合計はアプリが埋める（架空の人） */
final class LeanFormTest extends DbTestCase
{
    private function shift(array $rows): void
    {
        $csv = "12月,,,,,," . implode(',', array_fill(0, 31, '')) . "\n従業員名,,,,,," . implode(',', range(1, 31)) . "\n";
        foreach ($rows as $name => $cells) {
            $csv .= $name . ',docomo,フロンチャー,,,,' . implode(',', array_replace(array_fill(0, 31, ''), $cells)) . "\n";
        }
        Importer::import('総合シフト - 12月.csv', $csv);
    }

    private function travel(string $id, string $name, string $store, array $more = []): void
    {
        FormInbox::accept(['form' => 'travel', 'response_id' => $id, 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => array_merge([
            '名前' => $name, '稼働店舗' => $store, '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-05',
            '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '電車の片道' => '600', 'バスの片道' => '200', '備考' => '',
            '電車・バス以外も使いましたか' => 'いいえ', 'ホテルに泊まりましたか' => '泊まっていない',
        ], $more)]);
    }

    /** @return array<string, array> */
    private function lines(): array
    {
        $out = [];
        foreach (Claims::week('2026-12-1')['lines'] as $l) {
            $out[$l['name']] = $l;
        }
        return $out;
    }

    public function testDaysRoleAndFareAreFilled(): void
    {
        foreach (['上田 空', '森 奏', '木村 葵'] as $n) {
            Ledger::add($n);
        }
        $this->shift(['上田 空' => [2 => '太田', 3 => '太田', 4 => '太田'], '森 奏' => [2 => '太田', 3 => '太田', 4 => '太田']]);
        LineNames::store([['day' => '2026-12-01', 'hhmm' => '10:00', 'text' => "ネームです\n\nジョーシン太田イオンモール店　3〜5日\nDL：上田　空（ウエダ　ソラ）\nCL：森　奏（モリ　カナデ）"]]);
        $this->travel('n1', '上田 空', 'ジョーシン 太田イオンモール店', ['電車・バス以外も使いましたか' => 'はい',
            '特急・新幹線の合計' => '1000', 'タクシーの合計' => '0', '有料道路・駐車場の合計' => '500', '車で走った距離（km）' => '10']);
        $this->travel('n2', '森 奏', 'ジョーシン 太田イオンモール店', ['ホテルに泊まりましたか' => '泊まった（自分で払った）', '泊数' => '2', '宿泊費の合計' => '14000',
            '自宅から店までの移動時間（片道）' => '2.5h', 'ホテルと店の間の片道運賃' => '300']);
        $this->travel('n3', '木村 葵', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった（会社・パートナーが取った）',
            '自宅から店までの移動時間（片道）' => '3h', 'ホテルと店の間の片道運賃' => '200']);
        $ls = $this->lines();

        $u = $ls['上田 空'];
        $this->assertSame([3, 'シフト表', 'ディレクター', 'ネーム'], [$u['days'], $u['days_from'], $u['role'], $u['role_from']], '日数はシフト表、役割はネームの DL');
        $un = array_values(preg_grep('/^実施報告が無い日がある（12\/3・12\/4・12\/5/u', $u['soft']));
        $this->assertCount(1, $un, 'シフト表に名前があるだけでは出た証拠にならない');
        $this->assertTrue(Prep::office($un[0]));
        $this->assertSame([3600, 1200], [$u['rail'], $u['bus']], '片道×往復×3日');
        $this->assertSame(['express' => 1000, 'toll' => 500, 'km' => 10], Claims::split($u));
        $this->assertSame(3600 + 1200 + 1500 + 180, $u['claim'], '車は km×18円');
        $this->assertSame([], preg_grep('/^金額相違/u', $u['soft']), '合計はアプリが出すので片道と比べない');

        $m = $ls['森 奏'];
        $this->assertSame('クローザー', $m['role']);
        $this->assertSame([600 * 2 + 300 * 2 * 2, 400], [$m['rail'], $m['bus']], '宿泊有りは1往復＋ホテル⇄店を泊数ぶん（関信越）');
        $this->assertSame(14000, $m['hotel_amt']);

        $k = $ls['木村 葵'];
        $this->assertTrue($k['co_hotel'], '会社・パートナーが取った宿');
        $this->assertSame(1200, $k['rail'], '首都圏の宿泊有りは1往復だけ');
        $days = array_values(preg_grep('/^出勤した日数が分からない/u', $k['hard']));
        $this->assertCount(1, $days, 'シフトにも無い人は日数が分からない（事務が入れる）');
        $this->assertTrue(Prep::office($days[0]));

        foreach (['2026-12-03', '2026-12-04', '2026-12-05'] as $i => $d) {
            \App\Db::exec('INSERT INTO line_reports (msg_key, posted_day, posted_at, the_date, store_raw, names_raw) VALUES (?, ?, ?, ?, ?, ?)', ['k' . $i, $d, '10:00', $d, 'ジョーシン太田', '上田 空、森 奏']);
        }
        $u = $this->lines()['上田 空'];
        $this->assertSame('シフト表・実施報告', $u['days_from'], '実施報告で出たのが分かった日');
        $this->assertSame([], preg_grep('/^実施報告が無い日/u', $u['soft']));
    }

    /** 泊数が出た日より少ない（途中で家に帰った）：1往復と決めつけず聞く。事務が往復の回数を入れたら、その回数で計算 */
    public function testTripsHomeDuringAStay(): void
    {
        $pid = Ledger::add('森 奏');
        $this->shift(['森 奏' => [2 => '太田', 3 => '太田', 4 => '太田']]);
        $this->travel('n1', '森 奏', 'ジョーシン 太田イオンモール店', ['ホテルに泊まりましたか' => '泊まった（自分で払った）', '泊数' => '1', '宿泊費の合計' => '7000',
            '自宅から店までの移動時間（片道）' => '2.5h', 'ホテルと店の間の片道運賃' => '300']);
        $m = $this->lines()['森 奏'];
        $this->assertCount(1, preg_grep('/^泊数（1泊）が出た日（3日）より少ない/u', $m['soft']), implode("\n", $m['soft']));
        $this->assertSame(600 * 2 + 300 * 2, $m['rail'], 'まだ1往復で計算');
        $say = \App\Expense\Reminder::returnText($m, '2026-12-1');
        $this->assertStringContainsString('3日出て、泊まったのは 1泊です。途中で家に帰った日があれば、その日を教えてください', $say);
        $this->assertStringContainsString('この LINE に返してください。', $say, '聞くだけの時はフォームを直させない');
        \App\Db::exec('INSERT INTO claim_fills (person_id, store, week_key, item, value) VALUES (?, ?, ?, ?, ?)', [$pid, 'ジョーシン 太田イオンモール店', '2026-12-1', 'trips', '2']);
        $m = $this->lines()['森 奏'];
        $this->assertSame([600 * 2 * 2 + 300 * 2, 200 * 2 * 2], [$m['rail'], $m['bus']], '家との往復2回＋ホテル⇄店1泊');
        $this->assertSame([], preg_grep('/^泊数（/u', $m['soft']));
    }

    /** 領収書のフォームを1つに：パートナー会社が取った宿も「払った人」で分かる（何人分かは1行に1人） */
    public function testOneReceiptFormSaysWhoPaid(): void
    {
        foreach (['上田 空', '森 奏'] as $n) {
            Ledger::add($n);
        }
        foreach (['上田 空' => 'n1', '森 奏' => 'n2'] as $n => $id) {
            $this->travel($id, $n, 'ジョーシン 太田イオンモール店', ['ホテルに泊まりましたか' => '泊まった（会社・パートナーが取った）', 'ホテルと店の間の片道運賃' => '0']);
        }
        FormInbox::accept(['form' => 'receipt', 'response_id' => 'rc1', 'email' => 'partner@example.com', 'submitted_at' => '2026-12-07 11:00:00', 'answers' => [
            '誰の分か（名前）' => "上田 空\n森 奏", '払った人' => 'パートナー会社', '会社名（パートナー会社のとき）' => '株式会社見本', '案件先' => 'フロンチャー',
            '稼働店舗' => 'ジョーシン 太田イオンモール店', '種類' => 'ホテル', '利用した日' => '2026-12-03', '泊数（ホテルのときだけ）' => '2',
            'ホテル名（ホテルのときだけ）' => 'ホテル見本', '金額（税込）' => '28000']]);
        $pk = (int) \App\Db::value("SELECT id FROM form_responses WHERE response_id = 'rc1'");
        \App\Db::exec('INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$pk, '写真', 'rc1', 'rc1.pdf', 'application/pdf', 10, hash('sha256', 'rc1'), 'rc1.pdf']);
        $r = $this->lines()['森 奏']['receipts'][0] ?? null;
        $this->assertNotNull($r, '何人分かの領収書が、名前で両方の行に付く');
        $this->assertSame(['partner', true, 'ホテル見本', 2], [$r['paid'], $r['partner'], $r['hotel'], $r['people']]);
        $this->assertSame(['person', 'company', ''], [\App\Expense\Receipts::paid('自分（立替）'), \App\Expense\Receipts::paid('TRENDLINKS'), \App\Expense\Receipts::paid('')]);
    }

    /** 3フォーム版（12/12）：宿泊費・移動時間・払った人を聞かず、領収書の種類は「用途」。メールは集めない */
    public function testThreeFormVersion(): void
    {
        Ledger::add('木村 葵');
        $this->travel('n1', '木村 葵', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった（自分で払った）', '泊数' => '2', 'ホテルと店の間の片道運賃' => '200']);
        $k = $this->lines()['木村 葵'];
        $this->assertSame(0, $k['hotel_amt']);
        $this->assertCount(1, preg_grep('/^宿泊費がまだ（フォームでは聞かない/u', $k['hard']), implode("\n", $k['hard']));
        $move = array_values(preg_grep('/^移動時間がまだ/u', $k['soft']));
        $this->assertCount(1, $move, '首都圏の宿泊有りは移動時間を事務が入れる');
        $this->assertTrue(Prep::office($move[0]));

        FormInbox::accept(['form' => 'receipt', 'response_id' => 'rc9', 'email' => '', 'submitted_at' => '2026-12-07 11:00:00', 'answers' => [
            '誰の分か（名前）' => '木村 葵', '稼働店舗' => 'ビックカメラ 立川店', '利用した日' => '2026-12-03', '用途' => 'ホテル', '金額（税込）' => '15000']]);
        $pk = (int) \App\Db::value("SELECT id FROM form_responses WHERE response_id = 'rc9'");
        \App\Db::exec('INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$pk, '写真', 'rc9', 'rc9.pdf', 'application/pdf', 10, hash('sha256', 'rc9'), 'rc9.pdf']);
        $k = $this->lines()['木村 葵'];
        $this->assertSame(['ホテル', ''], [$k['receipts'][0]['kind'] ?? null, $k['receipts'][0]['paid'] ?? null], '「用途」を種類として読む');
        $this->assertSame([15000, 15000, '領収書'], [$k['hotel_amt'], $k['own_hotel'], $k['hotel_from'] ?? null], '自分で払った宿は領収書の額');
        $this->assertSame([], preg_grep('/^宿泊費/u', $k['hard']), implode("\n", $k['hard']));
    }

    private function hotelReceipt(string $id, string $who, string $day, string $amount): void
    {
        FormInbox::accept(['form' => 'receipt', 'response_id' => $id, 'email' => '', 'submitted_at' => '2026-12-07 11:00:00', 'answers' => [
            '誰の分か（名前）' => $who, '稼働店舗' => 'ビックカメラ 立川店', '利用した日' => $day, '用途' => 'ホテル', '金額（税込）' => $amount]]);
        $pk = (int) \App\Db::value('SELECT id FROM form_responses WHERE response_id = ?', [$id]);
        \App\Db::exec('INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$pk, '写真', $id, $id . '.pdf', 'application/pdf', 10, hash('sha256', $id), $id . '.pdf']);
    }

    public function testThreeFormHotelReceiptIsNotCountedTwiceOrForEveryone(): void
    {
        Ledger::add('木村 葵');
        Ledger::add('上田 空');
        $stay = ['ホテルに泊まりましたか' => '泊まった（自分で払った）', '泊数' => '2', 'ホテルと店の間の片道運賃' => '200'];
        $this->travel('n1', '木村 葵', 'ビックカメラ 立川店', $stay);
        $this->travel('n2', '上田 空', 'ビックカメラ 立川店', $stay);
        $this->hotelReceipt('rc1', '木村 葵', '2026-12-03', '15000');
        $this->hotelReceipt('rc2', '木村 葵', '2026-12-03', '15000');
        $this->hotelReceipt('rc3', '上田 空、木村 葵', '2026-12-03', '30000');

        $l = $this->lines();
        $this->assertSame([0, 0], [$l['木村 葵']['hotel_amt'], $l['上田 空']['hotel_amt']], '何人分かの1枚があると、1人分が分からないので自動では入れない');
        $this->assertCount(1, preg_grep('/^宿泊費がまだ（宿の領収書が何人分か/u', $l['上田 空']['hard']), implode("\n", $l['上田 空']['hard']));
        $this->assertTrue(Prep::hotelOffice(Prep::hotel($l['上田 空'])), '事務が入れる（本人には催促しない）');

        \App\Db::exec("DELETE ff FROM form_files ff JOIN form_responses r ON r.id = ff.response_pk WHERE r.response_id = 'rc3'");
        \App\Db::exec("DELETE FROM form_responses WHERE response_id = 'rc3'");
        $k = $this->lines()['木村 葵'];
        $this->assertSame([15000, 15000], [$k['hotel_amt'], $k['pay']['person']], '同じ日・同じ額の2枚は1回だけ数える');
        $this->assertCount(1, preg_grep('/^領収書の重複の疑い/u', $k['soft']), implode("\n", $k['soft']));
    }

    public function testOfficeFillsWhatTheFormDoesNotAsk(): void
    {
        $pid = Ledger::add('上田 空');
        $this->travel('n1', '上田 空', 'ジョーシン 太田イオンモール店');
        $u = $this->lines()['上田 空'];
        $role = array_values(preg_grep('/^役割が分からない/u', $u['soft']));
        $this->assertCount(1, $role, '関信越で役割が分からない');
        $this->assertTrue(Prep::office($role[0]));
        foreach (['days' => '2', 'role' => 'キャッチ'] as $item => $v) {
            \App\Db::exec('INSERT INTO claim_fills (person_id, store, week_key, item, value) VALUES (?, ?, ?, ?, ?)', [$pid, 'ジョーシン 太田イオンモール店', '2026-12-1', $item, $v]);
        }
        $u = $this->lines()['上田 空'];
        $this->assertSame([2, 'キャッチ', 2400, 800], [$u['days'], $u['role'], $u['rail'], $u['bus']]);
        $this->assertSame([], preg_grep('/^(出勤した日数|役割が)/u', array_merge($u['hard'], $u['soft'])));
    }
}
