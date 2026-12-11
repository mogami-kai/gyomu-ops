<?php
declare(strict_types=1);

namespace Tests\Integration;

use App\Config;
use App\Db;
use App\Forms\FormInbox;
use App\Forms\FormRejected;
use App\Users\Users;
use App\Web\Controllers\Hook;
use App\Web\UserError;

/** ログイン・招待のリンク・役割・LINE の受け口（人は架空） */
final class UsersTest extends DbTestCase
{
    private function adminWithPassword(string $login = 'boss'): int
    {
        $r = Users::add($login, '架空 管理', 'admin');
        Users::setPassword($r['id'], 'long-enough-pass', 'long-enough-pass');
        return $r['id'];
    }

    public function testInviteLinkSetsPasswordOnceAndThenLoginWorks(): void
    {
        $r = Users::add(' Tanaka ', '田中 一', 'office');
        $u = Users::byInvite($r['token']);
        $this->assertSame('tanaka', $u['login'], 'ID は小文字・空白なし');
        $this->assertNull($u['pass_hash']);
        $this->assertNotSame($r['token'], Db::value('SELECT invite_hash FROM users WHERE id = ?', [$r['id']]), 'DB には鍵そのものを残さない');
        Users::setPassword($r['id'], 'sora-to-umi-2026', 'sora-to-umi-2026');
        $this->assertNull(Users::byInvite($r['token']), 'リンクは1回だけ');
        $this->assertSame($r['id'], (int) Users::attempt('TANAKA', 'sora-to-umi-2026', '203.0.113.5')['id']);
    }

    public function testPasswordRules(): void
    {
        $r = Users::add('suzuki', '鈴木 二', 'office');
        foreach ([['short', 'short', '10'], ['abcdefghijk', 'abcdefghijX', '2回'], ['suzuki-12345', 'suzuki-12345', 'ログインID']] as [$a, $b, $msg]) {
            try {
                Users::setPassword($r['id'], $a, $b);
                $this->fail('通ってはいけない: ' . $a);
            } catch (UserError $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        }
    }

    public function testExpiredInviteIsDead(): void
    {
        $r = Users::add('sato', '佐藤 三', 'view');
        Db::exec('UPDATE users SET invite_until = ? WHERE id = ?', [date('Y-m-d H:i:s', time() - 60), $r['id']]);
        $this->assertNull(Users::byInvite($r['token']));
    }

    public function testWrongPasswordAndUnknownIdSaySameThingAndLockAfterFive(): void
    {
        $this->adminWithPassword();
        $msgs = [];
        foreach (['boss', 'nobody'] as $login) {
            try {
                Users::attempt($login, 'wrong-wrong-wrong', '');
            } catch (UserError $e) {
                $msgs[] = $e->getMessage();
            }
        }
        $this->assertSame(['ID かパスワードが違います', 'ID かパスワードが違います'], $msgs, '誰がいるかを教えない');
        for ($i = 0; $i < 4; $i++) {
            try {
                Users::attempt('boss', 'wrong-wrong-wrong', '');
            } catch (UserError) {
            }
        }
        try {
            Users::attempt('boss', 'long-enough-pass', '');
            $this->fail('5回失敗したら、合っていても15分は止める');
        } catch (UserError $e) {
            $this->assertStringContainsString('待って', $e->getMessage());
        }
    }

    public function testManyFailsFromOneRealIpStopThatIpButLocalhostIsNotCountedTogether(): void
    {
        $this->adminWithPassword();
        for ($i = 0; $i < Users::FAIL_PER_IP; $i++) {
            Db::exec('INSERT INTO login_fails (login, ip) VALUES (?, ?)', ["x{$i}", '198.51.100.7']);
            Db::exec('INSERT INTO login_fails (login, ip) VALUES (?, ?)', ["y{$i}", '127.0.0.1']);
        }
        $this->assertSame('boss', Users::attempt('boss', 'long-enough-pass', '127.0.0.1')['login'], '接続元が分からない（127.0.0.1）ときは ID ごとだけで数える');
        $this->expectException(UserError::class);
        Users::attempt('boss', 'long-enough-pass', '198.51.100.7');
    }

    public function testTokenDiesWhenStoppedOrPasswordChanged(): void
    {
        $actor = $this->adminWithPassword();
        $r = Users::add('kato', '加藤 四', 'office');
        Users::setPassword($r['id'], 'first-pass-0001', 'first-pass-0001');
        $t = Users::issueToken($r['id']);
        $this->assertSame('kato', Users::byToken($t)['login']);
        Users::invite($r['id']);
        $this->assertNotNull(Users::byToken($t), 'リンクを出しただけでは切れない');
        Users::setPassword($r['id'], 'second-pass-0002', 'second-pass-0002');
        $this->assertNull(Users::byToken($t), 'パスワードを決め直したら、ほかの端末は切れる');
        $t2 = Users::issueToken($r['id']);
        Users::setActive($actor, $r['id'], false);
        $this->assertNull(Users::byToken($t2), '止めたらすぐ切れる');
        Users::setActive($actor, $r['id'], true);
        $this->assertSame('kato', Users::attempt('kato', 'second-pass-0002', '')['login'], '戻せば前のパスワードで入れる');
    }

    public function testAdminCannotLockEveryoneOut(): void
    {
        $boss = $this->adminWithPassword();
        $other = Users::add('vice', '架空 副', 'admin')['id'];
        foreach ([fn() => Users::setRole($boss, $boss, 'view'), fn() => Users::setActive($boss, $boss, false), fn() => Users::setRole($other, $boss, 'office')] as $i => $f) {
            try {
                $f();
                $this->fail("止めるべき {$i}");
            } catch (UserError) {
            }
        }
        Users::setPassword($other, 'other-pass-12345', 'other-pass-12345');
        Users::setRole($other, $boss, 'office');
        $this->assertSame('office', Db::value('SELECT role FROM users WHERE id = ?', [$boss]), 'ほかに管理者がいれば変えられる');
    }

    public function testDuplicateAndBadLoginIds(): void
    {
        Users::add('ito', '伊藤 五', 'office');
        foreach (['ito', 'ab', 'た なか', '-x-'] as $bad) {
            try {
                Users::add($bad, '誰か', 'office');
                $this->fail($bad);
            } catch (UserError) {
            }
        }
        $this->assertSame(1, (int) Db::value('SELECT COUNT(*) FROM users'));
    }

    public function testInviteTextIsReadyToSend(): void
    {
        $r = Users::add('mori', '森 六', 'office');
        $u = Db::one('SELECT * FROM users WHERE id = ?', [$r['id']]);
        $t = Users::inviteText($u, 'https://example.test:8443/invite/' . $r['token'], '2026-12-18 10:00:00');
        $this->assertStringStartsWith("森 六さん\nTL 回収", $t);
        $this->assertStringContainsString("12/18まで・1回だけ使えます", $t);
        $this->assertStringEndsWith("/invite/{$r['token']}\nログインID：mori", $t);
    }

    public function testLineHookStoresReportsAndNamesOnceAndChecksSecret(): void
    {
        $secret = str_repeat('k', 40);
        $body = '{"reports":[],"names":[]}';
        $ts = (string) time();
        FormInbox::verify($ts, FormInbox::sign($secret, $ts, $body), $body, null, $secret);
        try {
            FormInbox::verify($ts, FormInbox::sign((string) Config::get('form_secret'), $ts, $body), $body, null, $secret);
            $this->fail('フォームの合言葉では LINE の受け口に入れない');
        } catch (FormRejected $e) {
            $this->assertSame(401, $e->status);
        }
        $names = [['day' => '2026-12-01', 'hhmm' => '18:00', 'text' => "ネームです\n\nジョーシン太田店　3〜5日\nDL：架空　一（カクウ　ハジメ）"]];
        $a = Hook::acceptLine(['reports' => [], 'names' => $names]);
        $b = Hook::acceptLine(['reports' => [], 'names' => $names]);
        $this->assertGreaterThan(0, $a['names']['rows']);
        $this->assertSame(0, $b['names']['rows'], '同じ発言は2回入らない');
        $this->expectException(FormRejected::class);
        Hook::acceptLine(['names' => [['day' => '12/1', 'hhmm' => '18:00', 'text' => 'x']]]);
    }
}
