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
        $g = LineNames::parse("ネームです\n\nエディオン飯田店　5-6日\nDL：岡　陸（オカ　リク）\nGL：森　奏（モリ　カナデ）", '2026-12-01');
        $this->assertSame([['岡 陸', 'DL'], ['森 奏', 'GL']], array_map(fn($p) => [$p['name'], $p['role']], $g[0]['people'] ?? []), 'GL の行は DL のままにしない');
        foreach (['エディオン飯田店　30-2日', 'エディオン飯田店　30〜2日'] as $head) {
            $y = LineNames::parse("年末年始のネームです\n\n" . $head . "\nDL：岡　陸（オカ　リク）", '2026-12-05');
            $this->assertSame(['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02'], $y[0]['dates'] ?? null, '年をまたぐ日（早めに送ったネーム）：' . $head);
        }
        $n = LineNames::parse("担当 12月30-2日\n〇池袋\nCL：岡　陸\n(オカ　リク)", '2026-12-05', 'nexcel');
        $this->assertSame(['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02'], $n[0]['dates'] ?? null, 'ネクセルの見出しの「12月30-2日」');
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
        $this->assertSame('申請が無い（LINE のネームでは 3〜6日 に出勤）', $un['野口 蒼'][1], '台帳に無かった人もネームで台帳に載るので、申請が無い人として出る');
        $this->assertSame('2026-11-30 10:00', LineNames::latest());
    }

    /** ネームに出た人は人財台帳に自動で載る。読みと名字が同じ別の字は同じ人。同じ名前が台帳に2人いるときは決めない */
    public function testNamesAreAddedToTheLedger(): void
    {
        LineNames::store([['day' => '2026-11-29', 'hhmm' => '23:00', 'text' => self::POST]]);
        $this->assertSame(6, (int) \App\Db::value('SELECT COUNT(*) FROM people'), '台帳が空でもネームの6人が載る');
        $this->assertSame(0, (int) \App\Db::value('SELECT COUNT(*) FROM line_names WHERE person_id IS NULL'));
        $this->assertSame(0, (int) \App\Db::value('SELECT COUNT(*) FROM unlinked_names'), '氏名照合には出さない');
        $this->assertSame('アオキ ケン', \App\Db::value("SELECT kana FROM people WHERE name = '青木 健'"), '読みも入る');

        LineNames::store([['day' => '2026-12-08', 'hhmm' => '20:00', 'text' => "来週のネームです\n\nビックカメラ立川10〜13日\nDL：青木　建（アオキ　ケン）\nCL：西田　翔太（ニシダ　ショウタ）\nCL：森　加奈（モリ　カナデ）"]]);
        $ao = (int) \App\Db::value("SELECT id FROM people WHERE name = '青木 健'");
        $this->assertSame($ao, Ledger::byName('青木 建'), '読みと名字が同じ字の違いは同じ人の別表記');
        $this->assertNull(\App\Db::value("SELECT id FROM people WHERE name = '森 加奈'"), '読みと名字が同じなので同じ人（新しく足さない）');
        $this->assertNotNull(\App\Db::value("SELECT id FROM people WHERE name = '西田 翔太'"), '読みが違えば別の人');

        Ledger::add('岡 陸');
        LineNames::store([['day' => '2026-12-08', 'hhmm' => '21:00', 'text' => "ヤマダ電機横浜本店10〜13日\nDL：岡　陸（オカ　リク）"]]);
        $this->assertSame(4, (int) \App\Db::value("SELECT COUNT(*) FROM line_names WHERE raw_name = '岡 陸' AND person_id IS NULL"), '同じ名前が台帳に2人いれば決めない（後の4日分）');

        $again = LineNames::store([['day' => '2026-11-29', 'hhmm' => '23:00', 'text' => self::POST]]);
        $this->assertSame(0, $again['rows'], '同じ発言が届き直しても行は増えない');
        $this->assertSame(0, (int) \App\Db::value("SELECT COUNT(*) FROM line_names WHERE posted_day = '2026-11-29' AND person_id IS NULL"), '前に結んだ人は届き直しても外れない');
    }

    /** ネクセルのネーム：送った人の名前・週の見出し・日の行・店の行・次の行のカナ・人ごとの日・「↑」の後の別の組（人は架空） */
    public function testReadsNexcelPosts(): void
    {
        $post = "担当 @先方\nお世話になっております。\nこちらご提案人材です。\n\n12月3週目\n19、20日\n\nヨドバシ錦糸町\n\nDL：青木　健\n(アオキ　ケン)\nCL：西田　翔　19日\n(ニシダ　ショウ)\nGL：森　奏　※コス可能\n(モリ　カナデ)\n\n↑錦糸町セット希望\n\nCL：岡　陸\n(オカ　リク)\n\nヨドバシ池袋希望\nGL：石井　瑞穂\n(イシイ　ミズホ)";
        $b = LineNames::parse($post, '2026-12-09', 'nexcel');
        $this->assertSame(['ヨドバシ錦糸町', '', 'ヨドバシ池袋'], array_column($b, 'store'), '「↑」の後は店の決まっていない組・「〜希望」は店');
        $this->assertSame(['2026-12-19', '2026-12-20'], $b[0]['dates']);
        $this->assertSame([['青木 健', 'アオキ ケン', 'DL', 2], ['西田 翔', 'ニシダ ショウ', 'CL', 1], ['森 奏', 'モリ カナデ', 'GL', 2]],
            array_map(fn($p) => [$p['name'], $p['kana'], $p['role'], count($p['dates'])], $b[0]['people']), 'カナは次の行・名前の後の日・※の注記は外す');

        $w = LineNames::parse("担当 12月1w\n錦糸町\nCL：岡　陸\n(オカ　リク)\n\n〇池袋\nGL：6日\n森　奏\n(モリ　カナデ)", '2026-11-25', 'nexcel');
        $this->assertSame(['2026-12-05', '2026-12-06'], $w[0]['dates'], '日の無い「12月1w」はその週の土日');
        $this->assertSame('ヨドバシ錦糸町', $w[0]['store'], '1行目の送った人の名前を外して見出しを読む・店だけの行');
        $this->assertSame(['ヨドバシ池袋', ['2026-12-06']], [$w[1]['store'], $w[1]['people'][0]['dates']], '「〇池袋」・役割の行だけにある日は次の人の日');

        $x = LineNames::parse("担当 @先方\n31、1日\n\n〇上大岡\nCL：岡　陸\n(オカ　リク)\n2日、3日\nCL：青木　健\n(アオキ　ケン)", '2026-10-21', 'nexcel');
        $this->assertSame(['2026-10-31', '2026-11-01'], $x[0]['people'][0]['dates'], '月をまたぐ日');
        $this->assertSame(['2026-11-02', '2026-11-03'], $x[0]['people'][1]['dates'], '途中の日の行から後は別の日');
        $this->assertSame([], LineNames::parse("先方 12月4Wについて、一旦下記内容で枠は押さえております。\n○ヨドバシカメラ錦糸町\nクローザー⇒2枠", '2026-12-11', 'nexcel'), '先方の枠の連絡はネームではない');
        $this->assertSame([], LineNames::parse("担当 @先方\n10月4w\n24日、25日\n◯ヨドバシ池袋\nCL：岡、起床、出発", '2026-10-24', 'nexcel'), 'カナの無い朝の報告は読まない');
    }

    /** ネクセルは 日×役割 で後の発言を使う。文章の差し替えは、名字が出てくる人を新しい人に替え、書いてある店にする */
    public function testNexcelSlotsAndSwap(): void
    {
        $nx = fn(string $day, string $hm, string $t): array => ['day' => $day, 'hhmm' => $hm, 'text' => $t, 'client' => 'nexcel'];
        LineNames::store([
            $nx('2026-12-02', '18:39', "担当 @先方\n12月12、13日\nこちらでお願い致します。\n\nCL：岡　陸\n(オカ　リク)\nCL：青木　健\n(アオキ　ケン)\n\nGL：森　奏\n(モリ　カナデ)"),
            $nx('2026-12-03', '10:00', "担当 @先方\n12月12、13日\nGL：石井　瑞穂\n(イシイ　ミズホ)\nGL：森　奏\n(モリ　カナデ)"),
            $nx('2026-12-05', '11:59', "担当 @先方\n来週のヨドバシ千葉にご提案させている岡ですが、急遽稼働が難しくなってしまい、\n\nCL：西田　翔\n(ニシダ　ショウ)\n\nに差し替えでのご対応可能でしょうか。"),
        ]);
        $got = [];
        foreach (LineNames::between('2026-12-12', '2026-12-12', 'nexcel') as $r) {
            $got[] = [$r['role'], $r['raw_name'], $r['store']];
        }
        sort($got);
        $this->assertSame([['CL', '西田 翔', 'ヨドバシ千葉'], ['CL', '青木 健', ''], ['GL', '森 奏', ''], ['GL', '石井 瑞穂', '']], $got, 'GL だけ送り直しても CL は前の発言のまま・差し替えた人だけ店が付く');
        $this->assertSame(0, LineNames::store([$nx('2026-12-05', '11:59', "担当 @先方\n来週のヨドバシ千葉にご提案させている岡ですが、急遽稼働が難しくなってしまい、\n\nCL：西田　翔\n(ニシダ　ショウ)\n\nに差し替えでのご対応可能でしょうか。")])['rows'], '差し替えが届き直しても二重にしない');
        $this->assertSame([], LineNames::between('2026-12-12', '2026-12-13', 'frontier'), '取引先で分ける');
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
