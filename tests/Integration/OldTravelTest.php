<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\Expense\Claims;
use App\Expense\Reminder;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\People\Ledger;

/** 会社の「交通費集計」（旧様式）の取り込みと、欄が無い項目の補い方（人は架空） */
final class OldTravelTest extends DbTestCase
{
    private const HEAD = ['タイムスタンプ', 'メールアドレス', '名前（漢字）', '案件先', '稼働店舗', '店舗名（上の質問その他の方のみ）', '稼働開始日', '稼働終了日',
        '出発駅（電車）', '店舗最寄り駅（電車）', '交通費金額（電車）片道', '交通費集計金額（電車）', '出発駅（バス）', '店舗最寄り駅（バス）', '交通費金額（バス）片道', '交通費集計金額（バス）',
        'ホテル利用', 'ホテル最寄り駅（電車）', 'ホテル最寄り駅（バス）', 'ホテル最寄りからの交通費', '交通費総合計金額'];

    private function old(array $rows): array
    {
        $out = implode(',', self::HEAD) . "\n";
        foreach ($rows as $r) {
            $out .= implode(',', array_map(fn($k) => $r[$k] ?? '', self::HEAD)) . "\n";
        }
        return Importer::import('交通費集計（回答）.csv', $out);
    }

    private function shift(array $rows): void
    {
        $text = "12月,,,,,," . implode(',', array_fill(0, 31, '')) . "\n従業員名,,,,,," . implode(',', range(1, 31)) . "\n";
        foreach ($rows as $name => $cells) {
            $text .= $name . ',docomo,フロンチャー,,,,' . implode(',', array_replace(array_fill(0, 31, ''), $cells)) . "\n";
        }
        Importer::import('総合シフト - 12月.csv', $text);
    }

    private function line(array $week, string $name): array
    {
        foreach ($week['lines'] as $l) {
            if ($l['name'] === $name) {
                return $l;
            }
        }
        $this->fail($name . ' の行が無い');
    }

    public function testOldFormBecomesAClaimAndTheOfficeFillsWhatItLacks(): void
    {
        foreach (['青木 健', '岡 陸', '森 奏'] as $n) {
            Ledger::add($n);
        }
        $this->shift(['青木 健' => [2 => 'ビック立川', 3 => 'ビック立川', 4 => 'ビック立川']]);
        $r = $this->old([
            // シフト表の日数を使う（3日）。片道 500×往復×3日＝3,000 と合う
            ['タイムスタンプ' => '2026/12/07 10:00:00', '名前（漢字）' => '青木 健', '案件先' => '株式会社フロンチャー', '稼働店舗' => 'ビックカメラ 立川店',
             '稼働開始日' => '2026/12/03', '稼働終了日' => '2026/12/05', '出発駅（電車）' => 'A駅', '店舗最寄り駅（電車）' => 'B駅',
             '交通費金額（電車）片道' => '400', '交通費集計金額（電車）' => '2400', '交通費金額（バス）片道' => '100', '交通費集計金額（バス）' => '600',
             'ホテル利用' => '無し', '交通費総合計金額' => '3000'],
            // シフト表に無い人：運賃から日数を出す（2,000 ÷（500×2）＝2日）
            ['タイムスタンプ' => '2026/12/07 11:00:00', '名前（漢字）' => '岡 陸', '案件先' => 'フロンチャー', '稼働店舗' => 'その他', '店舗名（上の質問その他の方のみ）' => 'ヤマダデンキ 横浜店',
             '稼働開始日' => '2026/12/03', '稼働終了日' => '2026/12/04', '出発駅（電車）' => 'C駅', '店舗最寄り駅（電車）' => 'D駅',
             '交通費金額（電車）片道' => '500', '交通費集計金額（電車）' => '2000', 'ホテル利用' => '無し', '交通費総合計金額' => '2000'],
            // 泊まった：宿泊費・泊数・移動時間・出勤日数は旧様式に無い
            ['タイムスタンプ' => '2026/12/07 12:00:00', '名前（漢字）' => '森 奏', '案件先' => 'フロンチャー', '稼働店舗' => 'ビックカメラ 立川店',
             '稼働開始日' => '2026/12/03', '稼働終了日' => '2026/12/05', '出発駅（電車）' => 'E駅', '店舗最寄り駅（電車）' => 'B駅',
             '交通費金額（電車）片道' => '3000', '交通費集計金額（電車）' => '6000', 'ホテル利用' => '有り', 'ホテル最寄り駅（電車）' => 'B駅', 'ホテル最寄りからの交通費' => '0', '交通費総合計金額' => '6000'],
            ['タイムスタンプ' => '', '名前（漢字）' => '', '稼働開始日' => ''],
        ]);
        $this->assertSame('old_travel', $r['kind'] ?? null);
        $this->assertSame(3, (int) Db::value("SELECT COUNT(*) FROM form_responses WHERE form = 'travel' AND response_id LIKE 'old:%'"));

        $w = Claims::week('2026-12-1');
        $aoki = $this->line($w, '青木 健');
        $this->assertSame([3, 'シフト表'], [$aoki['days'], $aoki['days_from']]);
        $this->assertSame(['実施報告が無い日がある（12/3・12/4・12/5。シフト表に名前があるだけでは出た証拠にならない。LINE で出勤を確かめる）'], $aoki['soft']);
        foreach (['2026-12-03', '2026-12-04', '2026-12-05'] as $i => $d) {
            Db::exec('INSERT INTO line_reports (msg_key, posted_day, posted_at, the_date, store_raw, names_raw) VALUES (?, ?, ?, ?, ?, ?)', ['a' . $i, $d, '10:00', $d, 'ビックカメラ立川', '青木 健']);
        }
        $w = Claims::week('2026-12-1');
        $aoki = $this->line($w, '青木 健');
        $this->assertTrue($aoki['old']);
        $this->assertSame([3, 'シフト表・実施報告'], [$aoki['days'], $aoki['days_from']]);
        $this->assertSame([], $aoki['hard']);
        $this->assertSame([], $aoki['soft'], '片道×往復×日と合う');

        $oka = $this->line($w, '岡 陸');
        $this->assertSame('ヤマダデンキ 横浜店', $oka['store'], '「その他」は下の店名を使う');
        $this->assertSame([2, '運賃から逆算'], [$oka['days'], $oka['days_from']]);

        $mori = $this->line($w, '森 奏');
        $this->assertSame(0, $mori['days']);
        $this->assertContains('宿泊費がまだ（旧フォームに欄が無い。宿の領収書を見て、行を開いて入れる。ほとんどは会社が払った宿）', $mori['hard']);
        $this->assertNotEmpty(preg_grep('/^出勤した日数が分からない/u', $mori['hard']));
        $this->assertNotEmpty(preg_grep('/^移動時間がまだ/u', $mori['soft']));
        $this->assertSame('', Reminder::returnText($mori, '2026-12-1'), '事務が入れる物は本人に送らない');

        // 事務が領収書から宿を、表から日数と移動時間を入れる → 止まる理由が消える
        $pid = (int) Ledger::byName('森 奏');
        Db::exec("INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount, paid_by) VALUES (?, 'ビックカメラ 立川店', '2026-12-1', 'ホテル見本', 2, 14000, 'person')", [$pid]);
        foreach (['days' => '3', 'move' => '2時間30分'] as $k => $v) {
            Db::exec("INSERT INTO claim_fills (person_id, store, week_key, item, value) VALUES (?, 'ビックカメラ 立川店', '2026-12-1', ?, ?)", [$pid, $k, $v]);
        }
        $mori = $this->line(Claims::week('2026-12-1'), '森 奏');
        $this->assertSame([3, '事務入力', 2, 14000, '2.5h'], [$mori['days'], $mori['days_from'], $mori['nights'], $mori['hotel_amt'], $mori['move']]);
        $this->assertSame([], $mori['hard']);
        $this->assertSame(20000, $mori['claim']);

        // 同じ表をもう一度入れても増えない
        $again = $this->old([
            ['タイムスタンプ' => '2026/12/07 10:00:00', '名前（漢字）' => '青木 健', '案件先' => '株式会社フロンチャー', '稼働店舗' => 'ビックカメラ 立川店',
             '稼働開始日' => '2026/12/03', '稼働終了日' => '2026/12/05', '出発駅（電車）' => 'A駅', '店舗最寄り駅（電車）' => 'B駅',
             '交通費金額（電車）片道' => '400', '交通費集計金額（電車）' => '2400', '交通費金額（バス）片道' => '100', '交通費集計金額（バス）' => '600',
             'ホテル利用' => '無し', '交通費総合計金額' => '3000'],
        ]);
        $this->assertSame(3, (int) Db::value("SELECT COUNT(*) FROM form_responses WHERE form = 'travel'"));
        $this->assertSame(0, $again['changed'] ?? null);
    }

    public function testOldFormTakesTaxiFromTheReceipt(): void
    {
        Ledger::add('岡 陸');
        $this->old([['タイムスタンプ' => '2026/12/07 11:00:00', '名前（漢字）' => '岡 陸', '案件先' => 'フロンチャー', '稼働店舗' => 'ビックカメラ 立川店',
            '稼働開始日' => '2026/12/03', '稼働終了日' => '2026/12/04', '出発駅（電車）' => 'C駅', '店舗最寄り駅（電車）' => 'D駅',
            '交通費金額（電車）片道' => '500', '交通費集計金額（電車）' => '2000', 'ホテル利用' => '無し', '交通費総合計金額' => '2000']]);
        FormInbox::accept(['form' => 'receipt', 'response_id' => 'r1', 'email' => null, 'submitted_at' => '2026-12-07 12:00:00', 'answers' => [
            '誰の分か（名前）' => '岡 陸', '案件先' => 'フロンチャー', '稼働店舗' => 'ビックカメラ 立川店', '種類' => 'タクシー', '利用した日' => '2026-12-04', '金額（税込）' => '1800']]);
        $pk = (int) Db::value("SELECT id FROM form_responses WHERE response_id = 'r1'");
        file_put_contents("{$this->tmp}/files/r1.pdf", '%PDF-1.4 見本');
        Db::exec("INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, '写真', 'r1', 'r1.pdf', 'application/pdf', 10, ?, 'r1.pdf')", [$pk, hash('sha256', 'r1')]);

        $oka = $this->line(Claims::week('2026-12-1'), '岡 陸');
        $this->assertSame([1800, '領収書'], [$oka['taxi'], $oka['taxi_from'] ?? null]);
        $this->assertSame(3800, $oka['claim']);
        $this->assertSame([], $oka['hard'], '領収書と申請が食い違わない');
    }
}
