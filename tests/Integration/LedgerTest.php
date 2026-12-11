<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\People\Ledger;

final class LedgerTest extends DbTestCase
{
    public function testKeyIgnoresSpacesWidthAndHonorific(): void
    {
        $this->assertSame(Ledger::key('青木 健'), Ledger::key('青木　健'));
        $this->assertSame(Ledger::key('青木健'), Ledger::key(' 青木 健さん '));
        $this->assertSame('abc', Ledger::key('ＡＢＣ'));
        $this->assertNotSame(Ledger::key('青木 健'), Ledger::key('青木 建'));
    }

    public function testExactNameLinksAndLearnsEmail(): void
    {
        $id = Ledger::add('青木 健');
        $r = Ledger::resolve('青木健', 'Aoki@Example.com', 'form');
        $this->assertSame(['person_id' => $id, 'reason' => 'name'], $r);
        $this->assertSame($id, Ledger::byEmail('aoki@example.com'));
        // 次からはメールで決まる（名前の書き方が違っても）
        $this->assertSame(['person_id' => $id, 'reason' => 'email'], Ledger::resolve('あおき けん', 'aoki@example.com', 'form'));
    }

    public function testSimilarNameIsNotMergedButRemembered(): void
    {
        Ledger::add('上田 空');
        $r = Ledger::resolve('上田 そら', null, 'shift', '12/3 長野店');
        $this->assertNull($r['person_id']);
        $this->assertSame(1, (int) Db::value('SELECT COUNT(*) FROM unlinked_names'));
        Ledger::resolve('上田そら', null, 'shift');
        $this->assertSame(2, (int) Db::value('SELECT seen FROM unlinked_names'));
    }

    public function testManualAliasRelinksEarlierRows(): void
    {
        $id = Ledger::add('上田 空');
        $imp = Db::insert('INSERT INTO imports (kind, file_name, sha256) VALUES ("shift", "a.csv", REPEAT("a", 64))');
        Db::exec('INSERT INTO shift_entries (import_id, store, the_date, raw_name, name_key) VALUES (?, "長野店", "2026-12-03", "上田 そら", ?)', [$imp, Ledger::key('上田 そら')]);
        Ledger::resolve('上田 そら', null, 'shift');
        Ledger::linkAlias($id, '上田 そら');
        $this->assertSame($id, (int) Db::value('SELECT person_id FROM shift_entries'));
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM unlinked_names'));
        $this->assertSame(['person_id' => $id, 'reason' => 'alias'], Ledger::resolve('上田そら', null, 'shift'));
    }

    public function testEmailAndNamePointingToDifferentPeopleStops(): void
    {
        $a = Ledger::add('石井 瑞穂');
        $b = Ledger::add('岡 陸');
        Ledger::linkEmail($a, 'ishii@example.com');
        $r = Ledger::resolve('岡 陸', 'ishii@example.com', 'form');
        $this->assertSame(['person_id' => null, 'reason' => 'conflict'], $r);
        $this->assertSame('conflict', Db::value('SELECT reason FROM unlinked_names'));
        $this->assertNotSame($b, Ledger::byEmail('ishii@example.com'));
    }

    public function testTwoPeopleWithSameNameAreNotGuessed(): void
    {
        Ledger::add('木村 葵');
        Ledger::add('木村 葵', ['kana' => 'キムラ アオイ']);
        $this->assertSame('many', Ledger::resolve('木村葵', null, 'shift')['reason']);
    }

    public function testEmailAlreadyLinkedElsewhereIsNotMoved(): void
    {
        $a = Ledger::add('遠藤 拓');
        $b = Ledger::add('川口 悠');
        $this->assertTrue(Ledger::linkEmail($a, 'x@example.com'));
        $this->assertFalse(Ledger::linkEmail($b, 'x@example.com'));
        $this->assertSame($a, Ledger::byEmail('x@example.com'));
    }
}
