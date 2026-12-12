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

    /** 誤った照合を取り消す：その表記で結んだシフト・申請・メールを外し、照合待ちに戻す。正しい人に照合し直せる */
    public function testWrongMatchCanBeUndone(): void
    {
        $mori = Ledger::add('森 奏');
        $endo = Ledger::add('遠藤 拓');
        $imp = Db::insert('INSERT INTO imports (kind, file_name, sha256) VALUES ("shift", "b.bin", REPEAT("b", 64))');
        Db::exec('INSERT INTO shift_entries (import_id, store, the_date, raw_name, name_key) VALUES (?, "長野店", "2026-12-03", "えんどう", ?)', [$imp, Ledger::key('えんどう')]);
        Ledger::resolve('えんどう', null, 'shift');
        Ledger::linkAlias($mori, 'えんどう');
        $this->assertSame(['person_id' => $mori, 'reason' => 'alias'], Ledger::resolve('えんどう', 'endo@example.com', 'form'));
        $this->assertSame($mori, Ledger::byEmail('endo@example.com'));
        Db::exec("INSERT INTO form_responses (form, response_id, email, submitted_at, answers, name_key, person_id) VALUES ('travel', 'e1', 'endo@example.com', NOW(), '{}', ?, ?)", [Ledger::key('えんどう'), $mori]);
        $this->assertSame([['raw' => 'えんどう', 'name' => '森 奏']], array_map(fn($a) => ['raw' => $a['raw'], 'name' => $a['name']], Ledger::aliases()));

        $this->assertSame(['raw' => 'えんどう', 'name' => '森 奏'], Ledger::unlinkAlias(Ledger::key('えんどう')));
        $this->assertNull(Db::value('SELECT person_id FROM shift_entries'));
        $this->assertNull(Db::value("SELECT person_id FROM form_responses WHERE response_id = 'e1'"));
        $this->assertNull(Ledger::byEmail('endo@example.com'), '照合で覚えたメールも外す');
        $this->assertSame('undone', Db::value('SELECT reason FROM unlinked_names WHERE name_key = ?', [Ledger::key('えんどう')]));
        $this->assertSame([], Ledger::aliases());

        Ledger::linkAlias($endo, 'えんどう');
        $this->assertSame($endo, (int) Db::value('SELECT person_id FROM shift_entries'));
        $this->assertSame($endo, (int) Db::value("SELECT person_id FROM form_responses WHERE response_id = 'e1'"));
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

    public function testWrongEmailCanBeDropped(): void
    {
        $a = Ledger::add('青木 健');
        Ledger::linkEmail($a, 'shared@example.com', 'manual');
        \App\Forms\FormInbox::accept(['form' => 'travel', 'response_id' => 'e1', 'email' => 'shared@example.com', 'submitted_at' => '2026-12-07 10:00:00', 'answers' => ['名前' => '青木 健']]);
        \App\Forms\FormInbox::accept(['form' => 'travel', 'response_id' => 'e2', 'email' => 'shared@example.com', 'submitted_at' => '2026-12-07 11:00:00', 'answers' => ['名前' => 'アオキ']]);
        $this->assertSame([$a, $a], array_map('intval', array_column(Db::all("SELECT person_id FROM form_responses ORDER BY response_id"), 'person_id')), 'メールで同じ人に結ばれていた');

        Ledger::dropEmail($a, 'shared@example.com');
        $this->assertSame(0, (int) Db::value('SELECT COUNT(*) FROM person_emails WHERE person_id = ?', [$a]));
        $this->assertSame([$a, null], array_map(fn($v) => $v === null ? null : (int) $v, array_column(Db::all('SELECT person_id FROM form_responses ORDER BY response_id'), 'person_id')), '名前が同じ答えは残し、違う答えは外す');
        $this->assertSame(1, (int) Db::value("SELECT COUNT(*) FROM unlinked_names WHERE name_key = ?", [Ledger::key('アオキ')]), '外した答えは氏名照合へ');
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
