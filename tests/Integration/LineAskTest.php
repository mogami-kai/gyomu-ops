<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\Import\LineAsk;

/** 画面の「LINE 更新」：頼む → Mac が1分おきに見に来て受け取る → LINE が届いたら済み */
final class LineAskTest extends DbTestCase
{
    public function testAskIsPickedUpByMacAndDoneWhenLineArrives(): void
    {
        $this->assertNull(LineAsk::poll(['step' => 'done', 'at' => date('Y-m-d H:i:s')]), '頼まれていなければ Mac は何もしない');
        $a = LineAsk::ask(1);
        $b = LineAsk::ask(1);
        $this->assertTrue($a['new']);
        $this->assertFalse($b['new'], '待っている間に押しても1つだけ');
        $this->assertSame('wait', LineAsk::state()['st']);
        $this->assertStringStartsWith('LINE 頼んだ', LineAsk::state()['word']);

        $got = LineAsk::poll(['step' => 'skip', 'why' => '人が使っている（20秒前に操作）', 'at' => date('Y-m-d H:i:s')]);
        $this->assertNotNull($got);
        $this->assertSame('LINE 取り込み中（見送り：人が使っている（20秒前に操作））', LineAsk::state()['word'], 'Mac が見送った訳が出る');
        $this->assertNotNull(LineAsk::poll([]), '届くまでは次に見に来た時も頼みを返す（やり直し）');

        Db::exec("INSERT INTO imports (kind, file_name, sha256, summary, created_at) VALUES ('line', 'line-sync', SHA2(RAND(), 256), '{}', ?)", [date('Y-m-d H:i:s', time() + 1)]);
        $this->assertNull(LineAsk::open(), 'LINE が届いたら済み');
        $this->assertNull(LineAsk::poll([]));
        $this->assertSame('ok', LineAsk::state()['st']);
    }

    public function testMacThatStoppedLookingIsShownAndOldAskCanBeRedone(): void
    {
        Db::exec("INSERT INTO line_mac (id, polled_at) VALUES (1, ?)", [date('Y-m-d H:i:s', strtotime('-30 minutes'))]);
        LineAsk::ask(null);
        $s = LineAsk::state();
        $this->assertSame('bad', $s['st']);
        $this->assertSame('LINE 頼んだ・Mac が止まっている', $s['word']);

        Db::exec('UPDATE line_asks SET asked_at = ?', [date('Y-m-d H:i:s', strtotime('-3 hours'))]);
        $this->assertNull(LineAsk::open(), '2時間たった頼みは待たない');
        $this->assertTrue(LineAsk::ask(null)['new'], '押し直せる');
    }

    public function testNoLineForTwoHoursIsRed(): void
    {
        Db::exec("INSERT INTO imports (kind, file_name, sha256, summary, created_at) VALUES ('line', 'line-sync', SHA2(RAND(), 256), '{}', ?)", [date('Y-m-d H:i:s', strtotime('-3 hours'))]);
        $this->assertSame('bad', LineAsk::state()['st']);
        Db::exec("INSERT INTO imports (kind, file_name, sha256, summary, created_at) VALUES ('line', 'line-sync', SHA2(RAND(), 256), '{}', ?)", [date('Y-m-d H:i:s')]);
        $this->assertSame('ok', LineAsk::state()['st']);
    }
}
