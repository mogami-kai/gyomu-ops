<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\Expense\Claims;
use App\Expense\Prep;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\People\Ledger;

/** 選んだ行の一括承認（12/12）。確認事項の無い承認推奨だけが承認され、確認事項・不備・未提出・承認済は対象外（架空の人） */
final class BulkConfirmTest extends DbTestCase
{
    private const P = '2026-12-2';
    private const KAN = '群）ジョーシン太田店';

    private function travel(string $id, string $name, string $store, array $more = []): void
    {
        FormInbox::accept(['form' => 'travel', 'response_id' => $id, 'email' => null, 'submitted_at' => '2026-12-14 10:00:00', 'answers' => array_merge([
            '名前' => $name, '案件先' => 'フロンチャー', '稼働店舗' => 'その他', '店舗名（「その他」を選んだ人だけ）' => $store, '稼働開始日' => '2026-12-12', '稼働終了日' => '2026-12-12',
            '出勤した日数' => '1', '役割' => 'ディレクター', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '1000', '電車の合計' => '2000',
            'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない',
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

    private function item(string $name): string
    {
        return self::P . '|' . Prep::id(self::P, $this->line($name)['key']);
    }

    private function setUpRows(): void
    {
        Ledger::add('上田 空');
        Importer::import('download_transportations_b.csv', "\xEF\xBB\xBF明細番号,シフト日,利用日,スタッフコード,スタッフ名,交通手段,交通機関名,出発駅,路線,到着駅,往復/片道,税込金額[円],備考,職種名,店舗名\r\n"
            . '1,2026/12/12,2026/12/12,fro011,上田 空,鉄道,JR,A駅,線,B駅,往復,3000,,ディレクター,' . self::KAN . "\r\n");
        $this->travel('r1', '上田 空', self::KAN);
        Ledger::add('岡 陸');
        $this->travel('r2', '岡 陸', 'ノジマ 見本町店');
    }

    public function testOnlyRowsWithoutIssuesAreConfirmedAndLogged(): void
    {
        $this->setUpRows();
        Ledger::add('森 奏');
        $this->travel('r3', '森 奏', 'ビックカメラ 立川店');
        $ueda = $this->line('上田 空');
        $this->assertNotSame([], $ueda['soft'], '額の差で確認待ち');
        $this->assertSame([], $ueda['hard']);
        $this->assertNotSame([], $this->line('岡 陸')['hard'], '地域が分からない店は不備');

        $r = Prep::confirmMany([$this->item('上田 空'), $this->item('岡 陸'), $this->item('森 奏'), self::P . '|d0000000000', 'でたらめ']);
        $this->assertSame(['森 奏'], array_column($r['done'], 'name'), '確認事項のある行は、全選択しても一括では通さない（中身を見て行ごとに承認）');
        $this->assertSame(3, $r['skip'], '確認事項・不備の行と、無い行は数えて飛ばす。形の違う物は数えない');
        $this->assertNull($this->line('上田 空')['mark']);
        $this->assertNotSame([], $this->line('上田 空')['soft'], '確認事項はそのまま見える');
        $this->assertSame(['done', Prep::BULK], [$this->line('森 奏')['mark']['state'], $this->line('森 奏')['mark']['over_reason']]);
        $log = Db::all("SELECT what, before_value, after_value FROM change_log WHERE week_key = ? AND what = '承認'", [self::P]);
        $this->assertSame([['what' => '承認', 'before_value' => '承認前', 'after_value' => '承認済（' . Prep::BULK . '）']], $log);

        $again = Prep::confirmMany([$this->item('森 奏')]);
        $this->assertSame([[], 1], [$again['done'], $again['skip']], '確認済をもう一度送っても重ねない');
    }

    public function testResubmittingAfterApprovalTakesTheApprovalOff(): void
    {
        Ledger::add('森 奏');
        $this->travel('r3', '森 奏', 'ビックカメラ 立川店');
        Prep::confirmMany([$this->item('森 奏')]);
        Db::exec("UPDATE expense_marks SET updated_at = '2026-12-01 11:00:00'");
        Db::exec("UPDATE form_responses SET updated_at = '2026-12-01 10:00:00' WHERE response_id = 'r3'");
        $this->assertSame('done', $this->line('森 奏')['mark']['state']);

        $this->travel('r3', '森 奏', 'ビックカメラ 立川店', ['電車の合計' => '2400']);
        Db::exec("UPDATE form_responses SET updated_at = '2026-12-01 12:30:00' WHERE response_id = 'r3'");
        $l = $this->line('森 奏');
        $this->assertNotSame('done', $l['mark']['state'], '承認のあとに出し直した行は承認済にしない');
        $re = array_values(preg_grep('/^承認のあとに出し直しがあった（12\/1 12:30/u', $l['soft']));
        $this->assertCount(1, $re, implode("\n", $l['soft']));
        $this->assertTrue(Prep::office($re[0]), '本人には催促しない（事務が見て承認する）');
        $this->assertSame([], Prep::confirmMany([$this->item('森 奏')])['done'], '一括では通さない');

        $r = \App\Expense\Edit::save(self::P, Prep::id(self::P, $l['key']), []);
        $this->assertTrue($r['approved'], $r['msg']);
        $l = $this->line('森 奏');
        $this->assertSame(['done', null], [$l['mark']['state'], $l['resubmitted']], '行を開いて承認し直せば、承認済に戻る');
    }

    public function testRowsWithoutIssuesCanAlsoBeApproved(): void
    {
        Ledger::add('森 奏');
        $this->travel('r3', '森 奏', 'ビックカメラ 立川店');
        $mori = $this->line('森 奏');
        $this->assertSame([[], []], [$mori['hard'], $mori['soft']], '確認事項の無い行');
        $r = Prep::confirmMany([$this->item('森 奏')]);
        $this->assertSame(['森 奏'], array_column($r['done'], 'name'), '確認事項が無くても承認の印を付ける（承認前から承認済へ）');
        $this->assertSame('done', $this->line('森 奏')['mark']['state']);
    }

    public function testUndoReturnsOnlyBulkMarks(): void
    {
        $this->setUpRows();
        Ledger::add('森 奏');
        $this->travel('r3', '森 奏', 'ビックカメラ 立川店');
        Prep::confirmMany([$this->item('森 奏')]);
        $this->assertSame(1, Prep::unconfirmMany([$this->item('森 奏')]));
        $this->assertNull($this->line('森 奏')['mark']);

        Db::exec("INSERT INTO expense_marks (person_id, store, week_key, state, over_reason) VALUES (?, ?, ?, 'done', '定期券の区間を確かめた')", [(int) $this->line('上田 空')['person_id'], self::KAN, self::P]);
        $this->assertSame(0, Prep::unconfirmMany([$this->item('上田 空')]), '一行ずつ確かめて確定した印は戻さない');
        $this->assertSame('定期券の区間を確かめた', $this->line('上田 空')['mark']['over_reason']);
    }
}
