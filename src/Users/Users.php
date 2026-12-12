<?php
declare(strict_types=1);

namespace App\Users;

use App\Db;
use App\Web\UserError;

/**
 * 画面を使う人。ログインは ID とパスワード。最初のパスワード（と忘れたとき）は、管理者が出す招待のリンクで本人が決める。
 * リンクの鍵とログインの鍵は DB にハッシュだけ残す。続けて失敗したら15分待ってもらう。
 */
final class Users
{
    public const ROLES = ['office' => '事務', 'view' => '閲覧のみ', 'admin' => '管理者'];
    public const ROLE_NOTE = ['office' => '閲覧・編集・承認・ファイル作成', 'view' => '閲覧のみ（変更不可）', 'admin' => '全機能と利用者管理'];
    public const INVITE_DAYS = 7;
    public const TOKEN_DAYS = 30;
    public const MIN_PASSWORD = 10;
    public const FAIL_MINUTES = 15;
    public const FAIL_PER_LOGIN = 5;
    public const FAIL_PER_IP = 30;
    private const DUMMY = '$2y$12$xyp4hSyFtB.MURPABrHMYeWI0UkXAE/mue12j6XoRJ1GqmGbJJd46';

    public static function normLogin(string $s): string
    {
        return strtolower(trim(mb_convert_kana($s, 'as')));
    }

    /** @return array{id:int, token:string, until:string} */
    public static function add(string $login, string $name, string $role): array
    {
        $login = self::normLogin($login);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,39}$/', $login)) {
            throw new UserError('ログインID は半角の英数字にしてください（3〜40字。. _ - も使える）');
        }
        if ($name === '' || mb_strlen($name) > 80) {
            throw new UserError('氏名を入力してください');
        }
        if (!isset(self::ROLES[$role])) {
            throw new UserError('役割を選んでください');
        }
        if (Db::value('SELECT id FROM users WHERE login = ?', [$login]) !== null) {
            throw new UserError("ログインID「{$login}」はもう使われています");
        }
        $id = Db::insert('INSERT INTO users (login, name, role) VALUES (?, ?, ?)', [$login, $name, $role]);
        return ['id' => $id] + self::invite($id);
    }

    /**
     * 招待のリンクの鍵（パスワードを決め直すときも同じ）。鍵はここで1回だけ返す。今のパスワードはリンクを使うまでそのまま
     * @return array{token:string, until:string}
     */
    public static function invite(int $id): array
    {
        $token = self::random(24);
        $until = date('Y-m-d H:i:s', time() + self::INVITE_DAYS * 86400);
        Db::exec('UPDATE users SET invite_hash = ?, invite_until = ? WHERE id = ?', [hash('sha256', $token), $until, $id]);
        return ['token' => $token, 'until' => $until];
    }

    public static function byInvite(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{20,64}$/', $token)) {
            return null;
        }
        return Db::one('SELECT * FROM users WHERE invite_hash = ? AND invite_until > NOW() AND active = 1', [hash('sha256', $token)]);
    }

    /** 招待のリンクから。ほかの端末のログインは切れる */
    public static function setPassword(int $id, string $pw, string $pw2): void
    {
        $u = Db::one('SELECT * FROM users WHERE id = ?', [$id]);
        if ($u === null) {
            throw new UserError('利用者が見つかりません');
        }
        if ($pw !== $pw2) {
            throw new UserError('2回入れたパスワードが違います');
        }
        if (mb_strlen($pw) < self::MIN_PASSWORD) {
            throw new UserError('パスワードは ' . self::MIN_PASSWORD . ' 文字以上にしてください');
        }
        if (self::normLogin($pw) === $u['login'] || str_contains(self::normLogin($pw), $u['login'])) {
            throw new UserError('パスワードにログインID を入れないでください');
        }
        Db::exec('UPDATE users SET pass_hash = ?, invite_hash = NULL, invite_until = NULL, ver = ver + 1 WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
        Db::exec('DELETE FROM user_tokens WHERE user_id = ?', [$id]);
    }

    /** 合っていれば利用者の行。違う・止めた・まだ決めていない は同じ言い方で止める（だれがいるかを教えない） */
    public static function attempt(string $login, string $pw, string $ip): array
    {
        $login = mb_substr(self::normLogin($login), 0, 40);
        $since = date('Y-m-d H:i:s', time() - self::FAIL_MINUTES * 60);
        $byLogin = (int) Db::value('SELECT COUNT(*) FROM login_fails WHERE login = ? AND at > ?', [$login, $since]);
        $byIp = self::realIp($ip) ? (int) Db::value('SELECT COUNT(*) FROM login_fails WHERE ip = ? AND at > ?', [$ip, $since]) : 0;
        if ($byLogin >= self::FAIL_PER_LOGIN || $byIp >= self::FAIL_PER_IP) {
            throw new UserError('失敗が続いたので止めています。' . self::FAIL_MINUTES . '分ほど待ってからやり直してください');
        }
        $u = $login === '' ? null : Db::one('SELECT * FROM users WHERE login = ?', [$login]);
        $ok = password_verify($pw, (string) ($u['pass_hash'] ?? self::DUMMY)) && $u !== null && (int) $u['active'] === 1 && $u['pass_hash'] !== null;
        if (!$ok) {
            Db::exec('INSERT INTO login_fails (login, ip) VALUES (?, ?)', [$login, mb_substr($ip, 0, 45)]);
            throw new UserError('ID かパスワードが違います');
        }
        if (password_needs_rehash((string) $u['pass_hash'], PASSWORD_DEFAULT)) {
            Db::exec('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $u['id']]);
        }
        Db::exec('DELETE FROM login_fails WHERE login = ? OR at < ?', [$login, date('Y-m-d H:i:s', time() - 86400)]);
        Db::exec('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$u['id']]);
        return $u;
    }

    /** ログインしたままにする鍵（端末ごと）。鍵はここで1回だけ返す */
    public static function issueToken(int $userId): string
    {
        $t = self::random(32);
        $ver = (int) Db::value('SELECT ver FROM users WHERE id = ?', [$userId]);
        Db::exec('DELETE FROM user_tokens WHERE expires_at < NOW()');
        Db::exec('INSERT INTO user_tokens (user_id, token_hash, ver, expires_at) VALUES (?, ?, ?, ?)', [$userId, hash('sha256', $t), $ver, date('Y-m-d H:i:s', time() + self::TOKEN_DAYS * 86400)]);
        return $t;
    }

    /** 鍵が生きていれば利用者の行。使うたびに期限を延ばす（1時間に1回だけ書く） */
    public static function byToken(string $t): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{40,64}$/', $t)) {
            return null;
        }
        $r = Db::one(
            'SELECT u.*, t.id AS token_id, t.last_seen_at FROM user_tokens t JOIN users u ON u.id = t.user_id
              WHERE t.token_hash = ? AND t.expires_at > NOW() AND t.ver = u.ver AND u.active = 1 AND u.pass_hash IS NOT NULL',
            [hash('sha256', $t)]
        );
        if ($r !== null && strtotime((string) $r['last_seen_at']) < time() - 3600) {
            Db::exec('UPDATE user_tokens SET last_seen_at = NOW(), expires_at = ? WHERE id = ?', [date('Y-m-d H:i:s', time() + self::TOKEN_DAYS * 86400), $r['token_id']]);
        }
        return $r;
    }

    public static function dropToken(string $t): void
    {
        Db::exec('DELETE FROM user_tokens WHERE token_hash = ?', [hash('sha256', $t)]);
    }

    public static function setRole(int $actor, int $id, string $role): void
    {
        if (!isset(self::ROLES[$role])) {
            throw new UserError('役割を選んでください');
        }
        if ($role !== 'admin') {
            self::keepAnAdmin($actor, $id, '自分の役割は変えられません（ほかの管理者に頼む）');
        }
        Db::exec('UPDATE users SET role = ? WHERE id = ?', [$role, $id]);
    }

    /** 止めると、その人のログインはすぐ切れる。戻すと、前のパスワードでまた入れる */
    public static function setActive(int $actor, int $id, bool $on): void
    {
        if (!$on) {
            self::keepAnAdmin($actor, $id, '自分は止められません');
        }
        Db::exec('UPDATE users SET active = ?, ver = ver + 1 WHERE id = ?', [$on ? 1 : 0, $id]);
        Db::exec('DELETE FROM user_tokens WHERE user_id = ?', [$id]);
    }

    /** @return list<array> */
    public static function all(): array
    {
        return Db::all("SELECT * FROM users ORDER BY active DESC, FIELD(role, 'admin', 'office', 'view'), id");
    }

    public static function stateOf(array $u): array
    {
        if ((int) $u['active'] !== 1) {
            return ['止めた', 'muted'];
        }
        if ($u['pass_hash'] === null) {
            return $u['invite_until'] !== null && strtotime((string) $u['invite_until']) > time()
                ? ['招待中（' . date('n/j', strtotime((string) $u['invite_until'])) . 'まで）', 'info']
                : ['招待が切れた', 'warn'];
        }
        return ['使える', 'ok'];
    }

    /** LINE で本人にそのまま送る文 */
    public static function inviteText(array $u, string $url, string $until): string
    {
        $first = $u['pass_hash'] === null;
        return $u['name'] . "さん\n"
            . ($first ? "TL 回収（フロンチャーの交通費・宿泊の回収）の画面を使えるようにしました。\n下のリンクを開いて、パスワードを決めてください" : "下のリンクを開いて、パスワードを決め直してください")
            . '（' . date('n/j', strtotime($until)) . "まで・1回だけ使えます）。\n" . $url . "\nログインID：" . $u['login'];
    }

    public static function realIp(string $ip): bool
    {
        return $ip !== '' && !in_array($ip, ['127.0.0.1', '::1'], true);
    }

    private static function keepAnAdmin(int $actor, int $id, string $self): void
    {
        if ($actor === $id) {
            throw new UserError($self);
        }
        $u = Db::one('SELECT role, active FROM users WHERE id = ?', [$id]);
        if ($u !== null && $u['role'] === 'admin' && (int) $u['active'] === 1
            && (int) Db::value("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1 AND pass_hash IS NOT NULL AND id <> ?", [$id]) === 0) {
            throw new UserError('管理者が1人もいなくなるので変えられません');
        }
    }

    private static function random(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
