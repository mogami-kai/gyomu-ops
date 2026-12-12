<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Expense\Claims;
use App\Forms\FormInbox;
use App\Import\Importer;
use App\People\Ledger;
use App\Web\UserError;

/** フォームの回答のスプレッドシート（TL回収（回答））を Excel で落として置く。シフトークの Excel と旧フォームも（人は架空） */
final class FormSheetTest extends DbTestCase
{
    private const TRAVEL = ['タイムスタンプ', 'メールアドレス', '名前', '案件先', '稼働店舗', '店舗名（「その他」を選んだ人だけ）', '稼働開始日', '稼働終了日', '出勤した日数', '役割',
        '起点（自宅の最寄り駅）', '終点（店の最寄り駅）', '片道の運賃（電車＋バス）', '電車の合計', 'バスの合計', 'タクシーの合計', '新幹線・特急・有料道路などの合計', '備考',
        'ホテルに泊まりましたか', '泊数', '宿泊費の合計', 'ホテルの最寄り駅', '自宅から店までの移動時間（片道）'];
    private const RECEIPT = ['タイムスタンプ', 'メールアドレス', '誰の分か（名前）', '出した人（本人以外が出すときだけ）', '案件先', '稼働店舗', '店舗名（「その他」を選んだ人だけ）',
        '種類', '利用した日', '泊数（ホテルのときだけ）', '金額（税込）', '領収書に登録番号（T と13桁の数字）がありますか', '備考', '領収書の写真'];
    private const PARTNER = ['タイムスタンプ', 'メールアドレス', '会社名', '出した人の名前', '案件先', '稼働店舗', '店舗名（「その他」を選んだ人だけ）', '泊まった人の名前（全員）',
        '種類', '利用した日', '泊数（ホテルのときだけ）', 'ホテル名（ホテルのときだけ）', '金額（税込）', '領収書に登録番号（T と13桁の数字）がありますか', '備考', '領収書の写真'];

    private function book(array $sheets): string
    {
        $json = $this->tmp . '/spec.json';
        $out = $this->tmp . '/book-' . bin2hex(random_bytes(3)) . '.xlsx';
        file_put_contents($json, json_encode($sheets, JSON_UNESCAPED_UNICODE));
        exec(escapeshellarg((string) Config::get('python')) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/tests/fake_sheet.py') . ' ' . escapeshellarg($out) . ' ' . escapeshellarg($json) . ' 2>&1', $o, $rc);
        $this->assertSame(0, $rc, implode("\n", $o));
        return (string) file_get_contents($out);
    }

    private function row(array $head, array $v): array
    {
        return array_map(fn($k) => $v[$k] ?? '', $head);
    }

    private function travel(string $name, string $at, array $more = []): array
    {
        return $this->row(self::TRAVEL, $more + ['タイムスタンプ' => ['t' => $at], '名前' => $name, '案件先' => 'フロンチャー', '稼働店舗' => 'ビックカメラ 立川店',
            '稼働開始日' => ['d' => '2026-12-03'], '稼働終了日' => ['d' => '2026-12-06'], '出勤した日数' => 4, '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅',
            '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => 500, '電車の合計' => 4000, 'バスの合計' => 0, 'タクシーの合計' => 0, '新幹線・特急・有料道路などの合計' => 0,
            'ホテルに泊まりましたか' => '泊まっていない']);
    }

    private function line(string $name): array
    {
        foreach (Claims::week('2026-12-1')['lines'] as $l) {
            if ($l['name'] === $name) {
                return $l;
            }
        }
        $this->fail($name . ' の行が無い');
    }

    public function testResponseBookWithEveryFormTab(): void
    {
        foreach (['上田 空', '森 奏', '岡 陸'] as $n) {
            Ledger::add($n);
        }
        // sync.gs で先に届いていた答え：シートの同じ答え（送った時刻と名前が同じ）は重ねない
        FormInbox::accept(['form' => 'travel', 'response_id' => 'g-mori', 'email' => null, 'submitted_at' => '2026-12-07 11:00:00', 'answers' => [
            '名前' => '森 奏', '案件先' => 'フロンチャー', '稼働店舗' => 'ビックカメラ 立川店', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-06', '出勤した日数' => '4',
            '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'C駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '300', '電車の合計' => '2400',
            'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない']]);
        $first = [
            '交通費' => [self::TRAVEL,
                $this->travel('上田 空', '2026-12-07 10:00:00'),
                $this->travel('森 奏', '2026-12-07 11:00:00', ['起点（自宅の最寄り駅）' => 'C駅', '片道の運賃（電車＋バス）' => 300, '電車の合計' => 2400])],
            '領収書' => [self::RECEIPT, $this->row(self::RECEIPT, ['タイムスタンプ' => ['t' => '2026-12-07 12:00:00'], '誰の分か（名前）' => '上田 空', '案件先' => 'フロンチャー',
                '稼働店舗' => 'ビックカメラ 立川店', '種類' => 'タクシー', '利用した日' => ['d' => '2026-12-04'], '金額（税込）' => 1800, '領収書に登録番号（T と13桁の数字）がありますか' => 'ある',
                '領収書の写真' => 'https://drive.google.com/open?id=FAKE_photo_1'])],
            'パートナー領収書' => [self::PARTNER, $this->row(self::PARTNER, ['タイムスタンプ' => ['t' => '2026-12-08 09:00:00'], '会社名' => '見本会社', '出した人の名前' => '見本 担当',
                '案件先' => 'フロンチャー', '稼働店舗' => 'ビックカメラ 立川店', '泊まった人の名前（全員）' => "岡 陸\n森 奏", '種類' => 'ホテル', '利用した日' => ['d' => '2026-12-03'],
                '泊数（ホテルのときだけ）' => 2, 'ホテル名（ホテルのときだけ）' => 'ホテル見本', '金額（税込）' => 22000, '領収書に登録番号（T と13桁の数字）がありますか' => 'ある'])],
            'シフト提出' => [['タイムスタンプ', '名前', '対象の月'], [['t' => '2026-12-01 08:00:00'], '上田 空', '2027年1月']],
            '空' => [],
        ];
        $bytes = $this->book($first);
        $r = Importer::import('TL回収（回答）.xlsx', $bytes);
        $this->assertSame('フォームの回答・交通費・宿泊費 2件・フォームの回答・領収書 1件・フォームの回答・パートナー会社の領収書 1件', $r['label']);
        $this->assertContains('領収書：写真はシートからは入らない（sync.gs で届くか、明細の「LINE で届いた領収書を足す」で入れる）', $r['notes']);

        $this->assertSame(2, (int) Db::value("SELECT COUNT(*) FROM form_responses WHERE form = 'travel'"), '森は sync.gs の答えと同じ');
        $t = Db::one("SELECT * FROM form_responses WHERE form = 'travel' AND response_id LIKE 'sheet:%'");
        $a = json_decode((string) $t['answers'], true);
        $this->assertSame(['2026-12-07 10:00:00', '2026/12/03', '4000'], [$t['submitted_at'], $a['稼働開始日'], $a['電車の合計']]);
        $rc = json_decode((string) Db::value("SELECT answers FROM form_responses WHERE form = 'receipt'"), true);
        $this->assertSame(['FAKE_photo_1'], $rc['領収書の写真']);

        $ueda = $this->line('上田 空');
        $this->assertSame(['form', 4, 4000, []], [$ueda['source'], $ueda['days'], $ueda['claim'], $ueda['hard']]);

        // 同じファイルはもう入らない
        try {
            Importer::import('TL回収（回答）.xlsx', $bytes);
            $this->fail('同じ中身は2回入れない');
        } catch (UserError $e) {
            $this->assertStringContainsString('取込済', $e->getMessage());
        }

        // 次の日に落とし直した：上田は回答を編集（同じ行が新しくなる）、岡が増えた
        $first['交通費'][1] = $this->travel('上田 空', '2026-12-08 08:00:00', ['電車の合計' => 4400, '片道の運賃（電車＋バス）' => 550]);
        $first['交通費'][] = $this->travel('岡 陸', '2026-12-08 08:30:00');
        $r = Importer::import('TL回収（回答） (1).xlsx', $this->book($first));
        $this->assertSame(3, (int) Db::value("SELECT COUNT(*) FROM form_responses WHERE form = 'travel'"));
        $this->assertSame(1, (int) Db::value("SELECT COUNT(*) FROM form_responses WHERE form = 'receipt'"), '領収書は前と同じ');
        $this->assertSame(4400, $this->line('上田 空')['claim']);
        $this->assertSame([], $this->line('上田 空')['dups'], '編集は同じ答え');

        // 後から sync.gs で岡の答えが届く：シートから入れた答えに ID が付くだけ
        FormInbox::accept(['form' => 'travel', 'response_id' => 'g-oka', 'email' => null, 'submitted_at' => '2026-12-08 08:30:00', 'answers' => json_decode((string) Db::value(
            "SELECT answers FROM form_responses WHERE form = 'travel' AND raw_name = '岡 陸'"), true)]);
        $this->assertSame(3, (int) Db::value("SELECT COUNT(*) FROM form_responses WHERE form = 'travel'"));
        $this->assertSame('g-oka', Db::value("SELECT response_id FROM form_responses WHERE form = 'travel' AND raw_name = '岡 陸'"));

        // Excel は秒を四捨五入し、sync.gs は切り捨てる：1秒ずれて届いても同じ答え
        $first['交通費'][] = $this->travel('森 奏', '2026-12-08 09:15:30');
        Importer::import('TL回収（回答） (1b).xlsx', $this->book($first));
        FormInbox::accept(['form' => 'travel', 'response_id' => 'g-mori', 'email' => null, 'submitted_at' => '2026-12-08 09:15:29', 'answers' => json_decode((string) Db::value(
            "SELECT answers FROM form_responses WHERE form = 'travel' AND raw_name = '森 奏' AND submitted_at = '2026-12-08 09:15:30'"), true)]);
        $this->assertSame(1, (int) Db::value("SELECT COUNT(*) FROM form_responses WHERE form = 'travel' AND raw_name = '森 奏' AND submitted_at >= '2026-12-08'"), '1秒の差は同じ答え');
        $first['交通費'] = array_slice($first['交通費'], 0, -1);

        // 上田の答えは sync.gs で届いていなかった。上田が編集し、その編集が sync.gs で先に届く（一時は2件）→ 次にシートを入れれば1件にまとまる
        $a = json_decode((string) Db::value("SELECT answers FROM form_responses WHERE form = 'travel' AND raw_name = '上田 空'"), true);
        FormInbox::accept(['form' => 'travel', 'response_id' => 'g-ueda', 'email' => null, 'submitted_at' => '2026-12-09 07:00:00', 'answers' => ['電車の合計' => '4800'] + $a]);
        $this->assertSame(2, (int) Db::value("SELECT COUNT(*) FROM form_responses WHERE form = 'travel' AND raw_name = '上田 空'"));
        $first['交通費'][1] = $this->travel('上田 空', '2026-12-09 07:00:00', ['電車の合計' => 4800, '片道の運賃（電車＋バス）' => 550]);
        Importer::import('TL回収（回答） (2).xlsx', $this->book($first));
        $this->assertSame(['g-ueda'], array_column(Db::all("SELECT response_id FROM form_responses WHERE form = 'travel' AND raw_name = '上田 空'"), 'response_id'));
        $this->assertSame(4800, $this->line('上田 空')['claim']);
    }

    public function testShiftalkExcelWithDateCells(): void
    {
        Ledger::add('上田 空');
        $head = ['明細番号', 'シフト日', '利用日', 'スタッフコード', 'スタッフ名', '交通手段', '交通機関名', '出発駅', '路線', '到着駅', '往復/片道', '税込金額[円]', '備考', '職種名', '店舗名'];
        $r = Importer::import('download_transportations.xlsx', $this->book(['交通費' => [$head,
            [1, ['d' => '2026-12-03'], ['d' => '2026-12-03'], 'fro011', '上田 空', '鉄道', 'JR', '熊谷', '高崎線', '太田', '往復', 1140, '', 'ディレクター', '群）ジョーシン太田店'],
            [2, ['d' => '2026-12-04'], ['d' => '2026-12-04'], 'fro011', '上田 空', '鉄道', 'JR', '熊谷', '高崎線', '太田', '往復', 1140, '', 'ディレクター', '群）ジョーシン太田店'],
        ]]));
        $this->assertSame(['shiftalk_transport', 2], [$r['kind'], $r['rows']]);
        $this->assertSame(['2026-12-03', '2026-12-04'], array_column(Db::all('SELECT the_date FROM shiftalk_rows ORDER BY the_date'), 'the_date'));
    }

    /** 関信越：シフトークの交通費と旧フォームが同じ週・同じ店。宿（会社払い）を事務が入れれば、週の表・費用報告書・r6 まで出る */
    public function testKanshinetsuOldFormRowReachesTheFiles(): void
    {
        if (!is_file((string) Config::get('templates.kanshinetsu_week')) || !is_file((string) Config::get('templates.kanshinetsu_month'))) {
            $this->markTestSkipped('関信越のひな形が手元に無い');
        }
        $tools = dirname(__DIR__, 2) . '/tools';
        Config::override(['tools_dir' => $tools, 'template_dir' => $this->tmp . '/tpl']);
        exec(escapeshellarg((string) Config::get('python')) . ' ' . escapeshellarg($tools . '/tests/fake_book.py') . ' ' . escapeshellarg($this->tmp . '/report.xlsx') . ' 2026-12 2>&1', $o, $rc);
        $this->assertSame(0, $rc, implode("\n", $o));
        \App\Output\Templates::put('kanshinetsu_report', $this->tmp . '/report.xlsx');
        $pid = Ledger::add('上田 空');
        Ledger::add('川口 凛');
        $head = ['明細番号', 'シフト日', '利用日', 'スタッフコード', 'スタッフ名', '交通手段', '交通機関名', '出発駅', '路線', '到着駅', '往復/片道', '税込金額[円]', '備考', '職種名', '店舗名'];
        Importer::import('download_transportations.xlsx', $this->book(['交通費' => [$head,
            [1, ['d' => '2026-12-05'], ['d' => '2026-12-05'], 'fro011', '上田 空', '鉄道', 'JR', 'A駅', '線', 'B駅', '片道', 1500, '', 'ディレクター', '群）ジョーシン太田店'],
            [2, ['d' => '2026-12-06'], ['d' => '2026-12-06'], 'fro011', '上田 空', '鉄道', 'JR', 'B駅', '線', 'A駅', '片道', 1500, '', 'ディレクター', '群）ジョーシン太田店'],
            // 先方の表にある、ほかの店（ひな形の見本どおり）
            [3, ['d' => '2026-12-04'], ['d' => '2026-12-04'], 'fro013', '川口 凛', '鉄道', 'JR', 'C駅', '線', 'D駅', '往復', 1100, '', 'ディレクター', '埼）ヤマダデンキＴＬＳ春日部本店'],
            [4, ['d' => '2026-12-05'], ['d' => '2026-12-05'], 'fro013', '川口 凛', '鉄道', 'JR', 'C駅', '線', 'D駅', '往復', 1100, '', 'ディレクター', '埼）ヤマダデンキＴＬＳ春日部本店'],
            [5, ['d' => '2026-12-06'], ['d' => '2026-12-06'], 'fro013', '川口 凛', '鉄道', 'JR', 'C駅', '線', 'D駅', '往復', 1100, '', 'ディレクター', '埼）ヤマダデンキＴＬＳ春日部本店'],
        ]]));
        $old = ['タイムスタンプ', 'メールアドレス', '名前（漢字）', '案件先', '稼働店舗', '店舗名（上の質問その他の方のみ）', '稼働開始日', '稼働終了日',
            '出発駅（電車）', '店舗最寄り駅（電車）', '交通費金額（電車）片道', '交通費集計金額（電車）', 'ホテル利用', '交通費総合計金額'];
        Importer::import('交通費集計（回答）.xlsx', $this->book(['フォームの回答 1' => [$old,
            [['t' => '2026-12-07 20:00:00'], '', '上田 空', 'フロンチャー', 'ジョーシン 太田店', '', ['d' => '2026-12-05'], ['d' => '2026-12-06'], 'A駅', 'B駅', 1500, 3000, '有り', 3000],
        ]]));
        $ueda = $this->line('上田 空');
        $this->assertSame(['both', true, 'ディレクター', 2], [$ueda['source'], $ueda['old'], $ueda['role'], $ueda['days']]);
        $this->assertNotSame([], preg_grep('/^宿泊費がまだ（旧フォーム/u', $ueda['hard']));

        Db::exec("INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount, paid_by) VALUES (?, '群）ジョーシン太田店', '2026-12-1', 'ホテル見本', 1, 7800, 'company')", [$pid]);
        $ueda = $this->line('上田 空');
        $this->assertSame([[], 10800, 0], [$ueda['hard'], $ueda['claim'], $ueda['own_hotel']]);

        foreach (['kw' => '2026-12-1', 'kr' => '2026-12-1'] as $kind => $p) {
            $out = Db::one('SELECT * FROM outputs WHERE id = ?', [\App\Output\Builder::build($kind, $p)]);
            $this->assertSame(0, (int) $out['blocked'], $kind . ' ' . $out['report']);
        }
        $this->assertSame(9818, json_decode((string) $out['report'], true)['totals']['群）ジョーシン太田店 12/5〜12/6'] ?? null, '交通費 3,000＋会社が払った宿 7,800 の税抜');
        Db::exec('UPDATE outputs SET submitted_at = NOW() WHERE id = ?', [$out['id']]);
        $m = Db::one('SELECT * FROM outputs WHERE id = ?', [\App\Output\Builder::build('km', '2026-12')]);
        $this->assertSame(0, (int) $m['blocked'], (string) $m['report']);
    }

    public function testOldFormExcelAndTheNewFormWins(): void
    {
        Ledger::add('青木 健');
        $head = ['タイムスタンプ', 'メールアドレス', '名前（漢字）', '案件先', '稼働店舗', '店舗名（上の質問その他の方のみ）', '稼働開始日', '稼働終了日',
            '出発駅（電車）', '店舗最寄り駅（電車）', '交通費金額（電車）片道', '交通費集計金額（電車）', 'ホテル利用', '交通費総合計金額'];
        $r = Importer::import('交通費集計（回答）.xlsx', $this->book(['フォームの回答 1' => [$head,
            [['t' => '2026-12-07 10:00:00'], '', '青木 健', 'フロンチャー', 'ビックカメラ 立川店', '', ['d' => '2026-12-03'], ['d' => '2026-12-04'], 'A駅', 'B駅', 500, 2000, '無し', 2000],
        ]]));
        $this->assertSame(['old_travel', 1], [$r['kind'], $r['rows']]);
        $aoki = $this->line('青木 健');
        $this->assertSame([true, '2026-12-03', 2, '運賃から逆算'], [$aoki['old'], $aoki['start'], $aoki['days'], $aoki['days_from']]);

        // 同じ週・同じ店を新しいフォームでも出した：新しいフォームを使い、重複の確認は出さない
        FormInbox::accept(['form' => 'travel', 'response_id' => 'g1', 'email' => null, 'submitted_at' => '2026-12-06 09:00:00', 'answers' => [
            '名前' => '青木 健', '案件先' => 'フロンチャー', '稼働店舗' => 'ビックカメラ 立川店', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-04', '出勤した日数' => '2',
            '役割' => 'クローザー', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '片道の運賃（電車＋バス）' => '500', '電車の合計' => '2000',
            'バスの合計' => '0', 'タクシーの合計' => '0', '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない']]);
        $aoki = $this->line('青木 健');
        $this->assertSame([false, 'g1', 'クローザー'], [$aoki['old'], $aoki['form']['response_id'], $aoki['role']], '先に送った新フォームでも新フォームを使う');
        $this->assertSame([], $aoki['soft']);
        $this->assertContains('旧フォームでも出している（新しいフォームの方を使う）', $aoki['why']);
    }
}
