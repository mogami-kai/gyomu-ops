<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Expense\Claims;
use App\Forms\FormInbox;
use App\Output\Builder;
use App\People\Ledger;

/** 特急と有料道路・駐車場は先方の r6 で別の列（K 再掲・P）。同じ領収書が2回届いたら気づく（架空の人） */
final class SplitTest extends DbTestCase
{
    private function travel(string $id, string $name, string $store, array $more = []): void
    {
        FormInbox::accept(['form' => 'travel', 'response_id' => $id, 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => array_merge([
            '名前' => $name, '案件先' => 'フロンチャー', '稼働店舗' => $store, '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-04', '出勤した日数' => '2',
            '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500', '電車の合計' => '2000',
            'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない',
        ], $more)]);
    }

    private function receipt(string $id, string $who, string $store, string $kind, string $date, string $yen, string $sha = '', array $more = []): void
    {
        FormInbox::accept(['form' => 'receipt', 'response_id' => $id, 'email' => null, 'submitted_at' => '2026-12-07 11:00:00', 'answers' => array_merge([
            '誰の分か（名前）' => $who, '案件先' => 'フロンチャー', '稼働店舗' => $store, '種類' => $kind, '利用した日' => $date, '金額（税込）' => $yen], $more)]);
        $pk = (int) Db::value('SELECT id FROM form_responses WHERE response_id = ?', [$id]);
        $im = imagecreatetruecolor(900, 1200);
        imagefill($im, 0, 0, imagecolorallocate($im, 250, 250, 240));
        imagejpeg($im, "{$this->tmp}/files/{$id}.jpg");
        Db::exec('INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$pk, '写真', $id, "{$id}.jpg", 'image/jpeg', 10, hash('sha256', $sha !== '' ? $sha : $id), "{$id}.jpg"]);
    }

    private function cells(string $path, string $sheet, array $refs): array
    {
        $py = 'import json,sys,openpyxl,warnings;warnings.filterwarnings("ignore");ws=openpyxl.load_workbook(sys.argv[1])[sys.argv[2]];print(json.dumps({r:ws[r].value for r in sys.argv[3:]},ensure_ascii=False))';
        $out = (string) shell_exec(implode(' ', array_map('escapeshellarg', array_merge([(string) Config::get('python'), '-c', $py, $path, $sheet], $refs))));
        return json_decode($out, true) ?: [];
    }

    public function testOldFormSplitsByReceiptKind(): void
    {
        Ledger::add('上田 空');
        $this->travel('t1', '上田 空', 'ジョーシン 太田イオンモール店', ['新幹線・特急・有料道路などの合計' => '3500']);
        $this->receipt('r1', '上田 空', 'ジョーシン 太田イオンモール店', '新幹線・特急', '2026-12-03', '1500');
        $this->receipt('r2', '上田 空', 'ジョーシン 太田イオンモール店', '有料道路', '2026-12-03', '1200');
        $this->receipt('r3', '上田 空', 'ジョーシン 太田イオンモール店', '駐車場', '2026-12-04', '800');
        $l = Claims::week('2026-12-1')['lines'][0];
        $this->assertSame(['express' => 1500, 'toll' => 2000, 'km' => 0], Claims::split($l));
    }

    public function testWeekAndR6GetSeparateColumns(): void
    {
        if (!is_file((string) Config::get('templates.kanshinetsu_week')) || !is_file((string) Config::get('templates.kanshinetsu_month'))) {
            $this->markTestSkipped('関信越のひな形が手元に無い');
        }
        Config::override(['tools_dir' => dirname(__DIR__, 2) . '/tools']);
        Ledger::add('上田 空');
        $this->travel('t1', '上田 空', 'ジョーシン 太田イオンモール店', ['新幹線・特急・有料道路などの合計' => '3000']);
        $this->receipt('r1', '上田 空', 'ジョーシン 太田イオンモール店', '新幹線・特急', '2026-12-03', '1000');
        $this->receipt('r2', '上田 空', 'ジョーシン 太田イオンモール店', '有料道路', '2026-12-03', '2000');
        $w = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('kw', '2026-12-1')]);
        $this->assertSame(0, (int) $w['blocked'], (string) $w['report']);
        $this->assertContains(5000, json_decode((string) $w['report'], true)['totals'] ?? [], '週の合計は前と同じ（電車 2,000＋特急 1,000＋有料道路 2,000）');
        $m = Db::one('SELECT * FROM outputs WHERE id = ?', [Builder::build('km', '2026-12')]);
        $r = json_decode((string) $m['report'], true);
        $this->assertSame([], $r['stops'] ?? [], (string) $m['report']);
        $this->assertStringNotContainsString('その他', implode("\n", $r['check_list'] ?? []), '有料道路は明細の P列に入る（「その他は入れていない」と言わない）');
        $c = $this->cells($this->tmp . '/out/' . $m['path'], '実費請求書', ['F5', 'J5', 'K5', 'N5', 'O5', 'P5', 'Q5']);
        $this->assertSame('上田空', $c['F5']);
        $this->assertSame([3000, 1000, 0, 2000], [$c['J5'], $c['K5'], $c['O5'], $c['P5']], '鉄道運賃は特急込み、特急は再掲、有料道路は P、走行距離は 0');
        $this->assertStringStartsWith('=IF(O5', (string) $c['N5'], '自動車料金は原本の式のまま');
    }

    /** 点検の層：誰が直すか（本人に聞く／事務が入れる） */
    public function testWhoFixesIt(): void
    {
        $this->assertSame('', \App\Expense\Prep::by('ok', true, true), '直すことが無い行は誰でもない');
        $this->assertSame('self', \App\Expense\Prep::by('unsub', true, false));
        $this->assertSame('office', \App\Expense\Prep::by('ng', false, true));
        $this->assertSame('both', \App\Expense\Prep::by('chk', true, true));
        $this->assertTrue(\App\Expense\Prep::office('領収書の重複の疑い（12/3 ホテル 9,000円が2枚。写真を見て、同じ物なら片方を消す。別の部屋・別の人の分なら確認済みにする）'));
        $this->assertTrue(\App\Expense\Prep::office('特急と有料道路の内訳が分からない（申請の合計 3,000円・領収書 0円）'));
        $this->assertFalse(\App\Expense\Prep::office('二重請求の疑い：宿の領収書は会社が払った物なのに、本人も宿泊費 9,000円を出している（本人が払った宿か聞く）'));
        $this->assertTrue(\App\Expense\Prep::office('有料道路・駐車場・車 2,000円：首都圏の内訳書に欄が無いので鉄道運賃に入れている（先方に書き方を確かめる）'));
        $this->assertFalse(\App\Expense\Prep::office('起点か終点が空'));
    }

    public function testSameReceiptTwice(): void
    {
        Ledger::add('木村 葵');
        $this->travel('t1', '木村 葵', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '9000',
            'ホテルの最寄り駅' => 'C駅', '自宅から店までの移動時間（片道）' => '2h', 'ホテルと店の間の片道運賃' => '0', '電車の合計' => '1000']);
        $this->receipt('r1', '木村 葵', 'ビックカメラ 立川店', 'ホテル', '2026-12-03', '9000', 'same');
        $this->receipt('r2', '木村 葵', 'ビックカメラ 立川店', 'ホテル', '2026-12-03', '9000', 'same');
        $l = Claims::week('2026-12-1')['lines'][0];
        $this->assertCount(1, $l['receipts'], '中身が同じ写真は1枚として数える');
        $this->assertSame([], preg_grep('/重複/u', $l['soft']), implode("\n", $l['soft']));
        $this->assertNotEmpty(preg_grep('/^同じ写真が2回届いた/u', $l['why']));

        $this->receipt('r3', '木村 葵', 'ビックカメラ 立川店', 'ホテル', '2026-12-03', '9000', 'other');
        $l = Claims::week('2026-12-1')['lines'][0];
        $this->assertCount(1, preg_grep('/^領収書の重複の疑い/u', $l['soft']), '別の写真で同じ日・同じ額は疑いとして確かめる');
    }

    /** 会社・パートナーが払った宿の領収書があるのに、本人も宿泊費を出していたら止める */
    public function testHotelPaidByCompanyIsNotClaimedTwice(): void
    {
        Ledger::add('木村 葵');
        $this->travel('t1', '木村 葵', 'ビックカメラ 立川店', ['ホテルに泊まりましたか' => '泊まった', '泊数' => '1', '宿泊費の合計' => '9000',
            'ホテルの最寄り駅' => 'C駅', '自宅から店までの移動時間（片道）' => '2h', 'ホテルと店の間の片道運賃' => '0', '電車の合計' => '1000']);
        $this->receipt('r1', '木村 葵', 'ビックカメラ 立川店', 'ホテル', '2026-12-03', '9000', '', ['払った人' => 'TRENDLINKS']);
        $l = Claims::week('2026-12-1')['lines'][0];
        $this->assertCount(1, preg_grep('/^二重請求の疑い：宿の領収書は会社が払った物/u', $l['hard']), implode("\n", $l['hard']));
        $this->assertStringContainsString('このホテルは会社が払った領収書が届いています。ご自分で払っていなければ、宿泊費を 0 にしてください', \App\Expense\Reminder::returnText($l, '2026-12-1'));
    }

    /** 今のフォームは特急と有料道路が1つの欄。領収書で分けられなければ推し量らずに事務が入れる */
    public function testUnknownTollSplitIsAskedNotGuessed(): void
    {
        $pid = Ledger::add('上田 空');
        $this->travel('t1', '上田 空', 'ジョーシン 太田イオンモール店', ['新幹線・特急・有料道路などの合計' => '3000']);
        $l = Claims::week('2026-12-1')['lines'][0];
        $this->assertCount(1, preg_grep('/^特急と有料道路の内訳が分からない/u', $l['soft']), implode("\n", $l['soft']));
        Db::exec('INSERT INTO claim_fills (person_id, store, week_key, item, value) VALUES (?, ?, ?, ?, ?)', [$pid, 'ジョーシン 太田イオンモール店', '2026-12-1', 'toll', '2000']);
        $l = Claims::week('2026-12-1')['lines'][0];
        $this->assertSame(['express' => 1000, 'toll' => 2000, 'km' => 0], Claims::split($l));
        $this->assertSame([], preg_grep('/^特急と有料道路/u', $l['soft']));
    }
}
