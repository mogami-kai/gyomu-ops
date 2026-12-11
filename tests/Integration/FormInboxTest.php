<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Db;
use App\Forms\FormInbox;
use App\Forms\FormRejected;
use App\People\Ledger;

final class FormInboxTest extends DbTestCase
{
    private function travel(string $rid, string $at, array $over = []): array
    {
        return [
            'form' => 'travel', 'response_id' => $rid, 'email' => 'aoki@example.com', 'submitted_at' => $at,
            'answers' => $over + ['名前' => '青木 健', '稼働店舗' => '長野店', '稼働開始日' => '2026-12-03', '稼働終了日' => '2026-12-07', '電車の合計' => '4000'],
        ];
    }

    public function testSignatureAndClock(): void
    {
        $body = '{"x":1}';
        $ts = (string) 1_900_000_000;
        $sig = FormInbox::sign('test-secret-0123456789abcdef', $ts, $body);
        FormInbox::verify($ts, $sig, $body, 1_900_000_100);
        $this->addToAssertionCount(1);
        foreach ([[$ts, 'bad', 1_900_000_000], [$ts, $sig, 1_900_001_000], [$ts, $sig . '0', 1_900_000_000]] as [$t, $s, $now]) {
            try {
                FormInbox::verify($t, $s, $body, $now);
                $this->fail('通ってはいけない');
            } catch (FormRejected $e) {
                $this->assertSame(401, $e->status);
            }
        }
        try {
            FormInbox::verify($ts, $sig, $body . ' ', 1_900_000_000);
            $this->fail('中身を変えたら通らない');
        } catch (FormRejected) {
            $this->addToAssertionCount(1);
        }
    }

    public function testSameAnswerTwiceIsOneRowAndEditWins(): void
    {
        $id = Ledger::add('青木 健');
        $a = FormInbox::accept($this->travel('r1', '2026-12-07 20:00:00'));
        $b = FormInbox::accept($this->travel('r1', '2026-12-07 20:00:00'));
        $this->assertTrue($a['created']);
        $this->assertFalse($b['created']);
        $this->assertFalse($b['changed']);
        $this->assertSame($id, $a['person_id']);
        $c = FormInbox::accept($this->travel('r1', '2026-12-08 09:00:00', ['電車の合計' => '4200']));
        $this->assertTrue($c['changed']);
        // 古い版が後から届いても戻らない
        FormInbox::accept($this->travel('r1', '2026-12-07 20:00:00'));
        $this->assertSame(1, (int) Db::value('SELECT COUNT(*) FROM form_responses'));
        $this->assertSame('4200', json_decode((string) Db::value('SELECT answers FROM form_responses'), true)['電車の合計']);
    }

    public function testUnknownPersonIsKeptAndLinkedLater(): void
    {
        $r = FormInbox::accept($this->travel('r2', '2026-12-07 20:00:00', ['名前' => '森 奏']) + ['email' => 'mori@example.com']);
        $this->assertNull($r['person_id']);
        $this->assertSame(1, (int) Db::value('SELECT COUNT(*) FROM unlinked_names'));
        $id = Ledger::add('森 かなで');
        Ledger::linkAlias($id, '森 奏');
        $this->assertSame($id, (int) Db::value('SELECT person_id FROM form_responses'));
    }

    public function testRosterAddsPersonWithEmail(): void
    {
        $r = FormInbox::accept(['form' => 'roster', 'response_id' => 'm1', 'email' => 'nishida@example.com', 'submitted_at' => '2026-12-01 10:00:00',
            'answers' => ['名前' => '西田　翔', 'フリガナ' => 'ニシダ ショウ', '所属' => '株式会社サンプル', '最寄駅' => '大宮', '携帯番号' => '090-0000-0000']]);
        $this->assertSame('new', $r['reason']);
        $p = Ledger::find((int) $r['person_id']);
        $this->assertSame('西田 翔', $p['name']);
        $this->assertSame('株式会社サンプル', $p['company']);
        $this->assertSame((int) $r['person_id'], Ledger::byEmail('nishida@example.com'));
        // 直した答えで情報が新しくなる（人は増えない）
        FormInbox::accept(['form' => 'roster', 'response_id' => 'm1', 'email' => 'nishida@example.com', 'submitted_at' => '2026-12-02 10:00:00',
            'answers' => ['名前' => '西田 翔', 'フリガナ' => 'ニシダ ショウ', '所属' => '株式会社サンプル', '最寄駅' => '浦和', '携帯番号' => '090-0000-0000']]);
        $this->assertSame(1, (int) Db::value('SELECT COUNT(*) FROM people'));
        $this->assertSame('浦和', Ledger::find((int) $r['person_id'])['origin_station']);
    }

    public function testFileIsStoredOnce(): void
    {
        $p = $this->travel('r3', '2026-12-07 20:00:00');
        $p['form'] = 'receipt';
        $p['answers'] = ['誰の分か（名前）' => '青木 健', '種類' => 'ホテル', '金額（税込）' => '8800'];
        $p['files'] = [['question' => '領収書の写真', 'file_id' => 'F1', 'name' => 'a.jpg', 'mime' => 'image/jpeg', 'data' => base64_encode('JPEGDATA')]];
        FormInbox::accept($p);
        FormInbox::accept($p);
        $this->assertSame(1, (int) Db::value('SELECT COUNT(*) FROM form_files'));
        $path = (string) Db::value('SELECT path FROM form_files');
        $this->assertSame('JPEGDATA', file_get_contents($this->tmp . '/files/' . $path));
    }

    /** sync.gs は答えを送ってから写真を1枚ずつ送る（1回 50MB まで）。1件の答えに写真が足されていく */
    public function testAnswerThenPhotosOneByOne(): void
    {
        $p = $this->travel('r4', '2026-12-07 20:00:00');
        $p['form'] = 'receipt';
        $p['answers'] = ['誰の分か（名前）' => '青木 健', '種類' => 'ホテル', '金額（税込）' => '8800'];
        $p['files'] = [];
        FormInbox::accept($p);
        foreach (['F1' => 'ONE', 'F2' => 'TWO', 'F1 ' => 'ONE'] as $id => $data) {
            $p['files'] = [['question' => '領収書の写真', 'file_id' => trim($id), 'name' => 'a.jpg', 'mime' => 'image/jpeg', 'data' => base64_encode($data)]];
            FormInbox::accept($p);
        }
        $this->assertSame(1, (int) Db::value('SELECT COUNT(*) FROM form_responses'));
        $this->assertSame(2, (int) Db::value('SELECT COUNT(*) FROM form_files'));
        $body = json_encode($p, JSON_UNESCAPED_UNICODE);
        $ts = (string) time();
        FormInbox::verify($ts, hash_hmac('sha256', $ts . '.' . $body, 'test-secret-0123456789abcdef'), $body);
        $this->addToAssertionCount(1);
    }

    public function testRejectsUnknownForm(): void
    {
        $this->expectException(FormRejected::class);
        FormInbox::accept(['form' => 'x', 'response_id' => 'a', 'submitted_at' => '2026-12-01', 'answers' => []]);
    }
}
