<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Expense\Prep;
use App\Forms\FormInbox;
use App\Import\LineNames;
use App\People\Ledger;

/** フロンチャーのグループのネーム（人は架空） */
final class LineNamesTest extends DbTestCase
{
    private const POST = "@【フロンチャー】 担当\nお世話になっております。\nこちら来週のネームとなっております。\n\n"
        . "ビックカメラ立川3〜6日\nDL：青木　健（アオキ　ケン）★\nCL：3、4日西田　翔（ニシダ　ショウ）→5、6日森　奏（モリ　カナデ）\n\n"
        . "コジビック江戸川3-6日\nDL：岡　陸（オカ　リク）\nCL：3-4日石井　瑞穂（イシイ　ミズホ）\n→5-6日調整中\n5、6日\nCL：川口　悠(カワグチ　ユウ)\n\nご確認よろしくお願いします！";

    public function testReadsStoresDaysRolesAndReplacements(): void
    {
        $b = LineNames::parse(self::POST, '2026-11-29');
        $this->assertSame(['ビックカメラ立川', 'コジビック江戸川', 'コジビック江戸川'], array_column($b, 'store'));
        $this->assertSame(['2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06'], $b[0]['dates'], '送った日より前の日は翌月');
        $p = $b[0]['people'];
        $this->assertSame([['青木 健', 'DL', 4], ['西田 翔', 'CL', 2], ['森 奏', 'CL', 2]], array_map(fn($x) => [$x['name'], $x['role'], count($x['dates'])], $p));
        $this->assertSame(['2026-12-05', '2026-12-06'], $p[2]['dates'], '→ の後は差し替えの人と日');
        $this->assertSame(['岡 陸', '石井 瑞穂'], array_column($b[1]['people'], 'name'), '調整中は人ではない');
        $this->assertSame(['2026-12-05', '2026-12-06'], $b[2]['dates'], '店の無い日の行は前の店の続き');
        $this->assertSame([], LineNames::parse("確定版のネームっていつ来るんですか？\n来週の分です", '2026-12-09'));
        $x = LineNames::parse("5w目のネームです\n\nエディオン飯田店　29〜1日\nDL：岡　陸（オカ　リク）", '2026-10-22');
        $this->assertSame(['2026-10-29', '2026-10-30', '2026-10-31', '2026-11-01'], $x[0]['dates'], '月をまたぐ日');
        $this->assertSame(LineNames::storeKey('コジマ×ビックカメラ江戸川店'), LineNames::storeKey('コジビック江戸川'));
        $this->assertSame(LineNames::storeKey('ヤマダデンキ TLS横浜本店'), LineNames::storeKey('ヤマダ電機横浜本店'));
        $this->assertNotSame(LineNames::storeKey('ヤマダ電機横浜泉店'), LineNames::storeKey('ヤマダ電機横浜本店'));
    }

    public function testUnsubmittedComesFromTheLatestNames(): void
    {
        foreach (['青木 健', '西田 翔', '森 奏', '岡 陸', '石井 瑞穂', '川口 悠'] as $n) {
            Ledger::add($n);
        }
        LineNames::store([
            ['day' => '2026-11-29', 'hhmm' => '23:00', 'text' => self::POST],
            // 翌日に江戸川だけ直した：石井 → 野口（台帳に無い人）
            ['day' => '2026-11-30', 'hhmm' => '10:00', 'text' => "修正後のネームです\n\nコジマ×ビックカメラ江戸川店　3〜6日\nDL：岡　陸（オカ　リク）\nCL：野口　蒼（ノグチ　アオ）"],
        ]);
        $base = ['案件先' => 'フロンチャー', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-06', '出勤した日数' => '4', 'バスの合計' => '0', 'タクシーの合計' => '0',
            '新幹線・特急・有料道路などの合計' => '0', 'ホテルに泊まりましたか' => '泊まっていない', '起点（自宅の最寄り駅）' => 'A駅', '終点（店の最寄り駅）' => 'B駅', '役割' => 'クローザー',
            '片道の運賃（電車＋バス）' => '500', '電車の合計' => '4000'];
        foreach (['青木 健' => 'ビックカメラ 立川店', '岡 陸' => 'コジマ×ビックカメラ 江戸川店'] as $who => $store) {
            FormInbox::accept(['form' => 'travel', 'response_id' => 't-' . $who, 'email' => null, 'submitted_at' => '2026-12-07 10:00:00', 'answers' => $base + ['名前' => $who, '稼働店舗' => $store]]);
        }

        $d = Prep::month('2026-12', '2026-12-10');
        $un = [];
        foreach ($d['entries'] as $e) {
            if ($e['kind'] === 'unsub') {
                $un[$e['name']] = [$e['store'], $e['issues'][0][1]];
            }
        }
        ksort($un);
        $this->assertSame(['森 奏', '西田 翔', '野口 蒼'], array_keys($un), '出した人と、後の発言で外れた人（石井）は入らない。川口は直した発言に居ないので外れる');
        $this->assertSame('ビックカメラ立川', $un['西田 翔'][0]);
        $this->assertStringContainsString('LINE のネームでは 3、4日 に出勤', $un['西田 翔'][1]);
        $this->assertStringContainsString('台帳の誰か決まっていない', $un['野口 蒼'][1]);
        $this->assertSame('2026-11-30 10:00', LineNames::latest());
    }

    public function testHotelCheckLooksForTheCostAndTheReceipt(): void
    {
        $l = ['source' => 'form', 'hotel' => true, 'receipts' => [], 'hotels' => [], 'co_hotels' => [], 'hotel_amt' => 25500, 'nights' => 3, 'co_hotel' => false, 'own_hotel' => 25500];
        $this->assertSame('chk', Prep::hotel($l)['st']);
        $this->assertStringStartsWith('領収書が無い', Prep::hotel($l)['say']);
        $rc = ['kind' => 'ホテル', 'amount' => 25500, 'people' => 1, 'line' => false];
        $this->assertSame(['ok', '宿泊費・領収書あり'], array_values(array_intersect_key(Prep::hotel(['receipts' => [$rc]] + $l), ['st' => 0, 'say' => 0])));
        $this->assertSame('ng', Prep::hotel(['receipts' => [['amount' => 20000] + $rc]] + $l)['st'], '額が違う');
        $this->assertSame(['ng', '宿泊費がまだ'], array_values(array_intersect_key(Prep::hotel(['hotel_amt' => 0, 'own_hotel' => 0] + $l), ['st' => 0, 'say' => 0])));
        $this->assertSame('ok', Prep::hotel(['hotels' => [['hotel' => '宿A', 'nights' => 3, 'amount' => 25500]]] + $l)['st'], '事務が領収書を見て入れた宿');

        // シフトーク（関信越）は泊まったかを聞かない：片道だけの日があれば宿の確認に出す
        $st = ['source' => 'shiftalk', 'hotel' => false, 'hotel_amt' => 0, 'nights' => 0, 'own_hotel' => 0, 'st' => ['oneway_only' => ['2026-12-04']]] + $l;
        $this->assertTrue(Prep::stayed($st));
        $this->assertSame('ng', Prep::hotel($st)['st']);
        $this->assertStringContainsString('片道だけの日 12/4', Prep::hotel($st)['say']);
        $this->assertFalse(Prep::stayed(['st' => ['oneway_only' => []]] + $st), '往復だけなら出さない');
    }
}
