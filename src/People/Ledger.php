<?php
declare(strict_types=1);

namespace App\People;

use App\Db;

/**
 * 人財台帳。どの取り込みも、名前とメールからここの1人に結ぶ。
 * 結ぶ順：メール → 前に手で結んだ表記 → 空白などを除いた名前が台帳に1人だけ。似ている名前を勝手に1人にはしない。
 * メールと名前が別の人を指すときは結ばない（要確認）。
 */
final class Ledger
{
    public static function key(?string $name): string
    {
        $s = (string) $name;
        $s = \Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s;
        $s = mb_strtolower($s);
        $s = (string) preg_replace('/[\s\x{3000}・･]+/u', '', $s);
        $s = (string) preg_replace('/(さん|様|殿)$/u', '', $s);
        return $s;
    }

    public static function email(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /** @param array{kana?:string, company?:string, work_style?:string, origin_station?:string, phone?:string} $more */
    public static function add(string $name, array $more = []): int
    {
        $name = trim((string) preg_replace('/[\s\x{3000}]+/u', ' ', $name));
        if (self::key($name) === '') {
            throw new \InvalidArgumentException('氏名が未入力です');
        }
        return Db::insert(
            'INSERT INTO people (name, name_key, kana, company, work_style, origin_station, phone) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$name, self::key($name), $more['kana'] ?? '', $more['company'] ?? 'TRENDLINKS', $more['work_style'] ?? '', $more['origin_station'] ?? '', $more['phone'] ?? '']
        );
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM people WHERE id = ?', [$id]);
    }

    public static function byEmail(string $email): ?int
    {
        $v = Db::value('SELECT person_id FROM person_emails WHERE email = ?', [self::email($email)]);
        return $v === null ? null : (int) $v;
    }

    /** 名前だけで決まる人（手で結んだ表記 → 台帳に1人だけの名前） */
    public static function byName(string $raw): ?int
    {
        $k = self::key($raw);
        if ($k === '') {
            return null;
        }
        $v = Db::value('SELECT person_id FROM person_aliases WHERE alias_key = ?', [$k]);
        if ($v !== null) {
            return (int) $v;
        }
        $ids = array_column(Db::all('SELECT id FROM people WHERE name_key = ? AND active = 1', [$k]), 'id');
        return count($ids) === 1 ? (int) $ids[0] : null;
    }

    /**
     * 名前（とメール）から1人を決める。決まらなければ「結べなかった名前」に残して null。
     * @return array{person_id: ?int, reason: string} reason = email / alias / name / conflict / none / many
     */
    public static function resolve(string $raw, ?string $email, string $source, string $sample = ''): array
    {
        $email = self::email($email);
        $byMail = $email !== '' ? self::byEmail($email) : null;
        $k = self::key($raw);
        $byName = $k !== '' ? self::byName($raw) : null;
        if ($byMail !== null && $byName !== null && $byMail !== $byName) {
            self::noteUnlinked($raw, $source, $sample, 'conflict');
            return ['person_id' => null, 'reason' => 'conflict'];
        }
        if ($byMail !== null) {
            return ['person_id' => $byMail, 'reason' => 'email'];
        }
        if ($byName !== null) {
            if ($email !== '') {
                self::linkEmail($byName, $email, $source);
            }
            $alias = Db::value('SELECT 1 FROM person_aliases WHERE alias_key = ?', [$k]) !== null;
            return ['person_id' => $byName, 'reason' => $alias ? 'alias' : 'name'];
        }
        if ($k === '') {
            return ['person_id' => null, 'reason' => 'none'];
        }
        $many = (int) Db::value('SELECT COUNT(*) FROM people WHERE name_key = ? AND active = 1', [$k]) > 1;
        self::noteUnlinked($raw, $source, $sample, $many ? 'many' : 'none');
        return ['person_id' => null, 'reason' => $many ? 'many' : 'none'];
    }

    /**
     * シフトークのスタッフコードで決める。コードが前と別の名前に付いていたら（付け替え）結ばない。
     * 初めてのコードは名前で決め、決まればコードを覚える
     */
    public static function resolveCode(string $code, string $raw, ?string $email, string $source, string $sample = ''): array
    {
        $code = strtolower(trim($code));
        $row = Db::one('SELECT person_id, name_key FROM person_codes WHERE code = ?', [$code]);
        if ($row !== null) {
            $pid = (int) $row['person_id'];
            if ($row['name_key'] === self::key($raw) || self::byName($raw) === $pid) {
                Db::exec('UPDATE person_codes SET last_seen = CURRENT_TIMESTAMP WHERE code = ?', [$code]);
                return ['person_id' => $pid, 'reason' => 'code'];
            }
            self::noteUnlinked($raw, $source, $sample . '（' . $code . ' は前は別の名前）', 'code');
            return ['person_id' => null, 'reason' => 'code'];
        }
        $r = self::resolve($raw, $email, $source, $sample);
        if ($r['person_id'] !== null) {
            self::linkCode($r['person_id'], $code, $raw);
        }
        return $r;
    }

    public static function linkCode(int $personId, string $code, string $raw): void
    {
        Db::exec(
            'INSERT INTO person_codes (code, person_id, name_key) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE person_id = VALUES(person_id), name_key = VALUES(name_key), last_seen = CURRENT_TIMESTAMP',
            [strtolower(trim($code)), $personId, self::key($raw)]
        );
    }

    /** メールを結ぶ。もう別の人に結んであれば変えない（false） */
    public static function linkEmail(int $personId, string $email, string $source = ''): bool
    {
        $email = self::email($email);
        if ($email === '' || !str_contains($email, '@')) {
            return false;
        }
        $cur = self::byEmail($email);
        if ($cur !== null) {
            return $cur === $personId;
        }
        Db::exec('INSERT INTO person_emails (email, person_id, source) VALUES (?, ?, ?)', [$email, $personId, $source]);
        Db::exec('UPDATE form_responses SET person_id = ?, updated_at = updated_at WHERE email = ? AND person_id IS NULL', [$personId, $email]);
        return true;
    }

    /** 表記を手で結ぶ。前に取り込んで結べなかった行も、この人に結び直す */
    public static function linkAlias(int $personId, string $raw, string $source = 'manual'): void
    {
        $k = self::key($raw);
        if ($k === '' || self::find($personId) === null) {
            throw new \InvalidArgumentException('結ぶ名前か人が分かりません');
        }
        Db::tx(function () use ($personId, $raw, $k, $source): void {
            Db::exec(
                'INSERT INTO person_aliases (alias_key, person_id, raw, source) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE person_id = VALUES(person_id), raw = VALUES(raw), source = VALUES(source)',
                [$k, $personId, $raw, $source]
            );
            self::relink($k, $personId);
            Db::exec('DELETE FROM unlinked_names WHERE name_key = ?', [$k]);
        });
    }

    /**
     * 手で（または LINE の読みで）結んだ表記を外す。その表記で結んだ行とメールも外し、氏名照合の一覧へ戻す（選び直すか、新しい人として登録する）
     * @return array{raw:string, name:string}
     */
    public static function unlinkAlias(string $aliasKey): array
    {
        $a = Db::one('SELECT a.*, p.name, p.name_key FROM person_aliases a JOIN people p ON p.id = a.person_id WHERE a.alias_key = ?', [$aliasKey])
            ?? throw new \InvalidArgumentException('取り消す照合が見つかりません（すでに取り消した可能性があります）');
        $pid = (int) $a['person_id'];
        $k = (string) $a['alias_key'];
        Db::tx(function () use ($a, $pid, $k): void {
            Db::exec('DELETE FROM person_aliases WHERE alias_key = ?', [$k]);
            if ($k === $a['name_key']) {
                return;
            }
            $mails = array_column(Db::all(
                "SELECT e.email FROM person_emails e WHERE e.person_id = ? AND e.source <> 'manual' AND e.created_at >= ?
                   AND e.email IN (SELECT f.email FROM form_responses f WHERE f.name_key = ? AND f.person_id = ? AND f.email IS NOT NULL)",
                [$pid, $a['created_at'], $k, $pid]
            ), 'email');
            foreach ($mails as $m) {
                Db::exec('DELETE FROM person_emails WHERE email = ? AND person_id = ?', [$m, $pid]);
                Db::exec('UPDATE form_responses SET person_id = NULL, updated_at = updated_at WHERE email = ? AND person_id = ?', [$m, $pid]);
            }
            Db::exec('UPDATE form_responses SET person_id = NULL, updated_at = updated_at WHERE name_key = ? AND person_id = ?', [$k, $pid]);
            foreach (['shift_entries', 'shiftalk_rows'] as $t) {
                Db::exec("UPDATE {$t} SET person_id = NULL WHERE name_key = ? AND person_id = ?", [$k, $pid]);
            }
            Db::exec('DELETE FROM person_codes WHERE name_key = ? AND person_id = ?', [$k, $pid]);
            foreach (Db::all('SELECT DISTINCT raw_name FROM line_names WHERE person_id = ?', [$pid]) as $r) {
                if (self::key((string) $r['raw_name']) === $k) {
                    Db::exec('UPDATE line_names SET person_id = NULL WHERE raw_name = ? AND person_id = ?', [$r['raw_name'], $pid]);
                }
            }
            self::noteUnlinked((string) $a['raw'], 'undo', '前は ' . $a['name'], 'undone');
        });
        return ['raw' => (string) $a['raw'], 'name' => (string) $a['name']];
    }

    /** @return list<array> 手で（または LINE の読みで）結んだ表記。新しい順 */
    public static function aliases(int $limit = 50): array
    {
        return Db::all(
            "SELECT a.alias_key, a.raw, a.source, a.created_at, p.name FROM person_aliases a JOIN people p ON p.id = a.person_id
             WHERE a.source IN ('manual', 'line') AND a.alias_key <> p.name_key ORDER BY a.created_at DESC, a.raw LIMIT " . max(1, $limit)
        );
    }

    /** 名前の形が同じで、まだ誰にも結んでいない行をこの人に結ぶ */
    /** 間違えて付けたメールを外す：そのメールで結んでいた答えも外し、名前で同じ人と分かる物だけ結び直す。ほかは氏名照合へ */
    public static function dropEmail(int $personId, string $email): void
    {
        $p = Db::one('SELECT name_key FROM people WHERE id = ?', [$personId]);
        if ($p === null) {
            return;
        }
        Db::tx(function () use ($personId, $email, $p): void {
            $raws = array_unique(array_column(Db::all('SELECT raw_name FROM form_responses WHERE email = ? AND person_id = ?', [$email, $personId]), 'raw_name'));
            Db::exec('DELETE FROM person_emails WHERE email = ? AND person_id = ?', [$email, $personId]);
            Db::exec('UPDATE form_responses SET person_id = NULL, updated_at = updated_at WHERE email = ? AND person_id = ?', [$email, $personId]);
            self::relink((string) $p['name_key'], $personId);
            foreach (Db::all('SELECT alias_key FROM person_aliases WHERE person_id = ?', [$personId]) as $a) {
                self::relink((string) $a['alias_key'], $personId);
            }
            foreach ($raws as $raw) {
                if ((int) Db::value('SELECT COUNT(*) FROM form_responses WHERE email = ? AND raw_name = ? AND person_id IS NULL', [$email, $raw]) > 0) {
                    self::noteUnlinked((string) $raw, 'form', 'メールを外した');
                }
            }
        });
    }

    public static function relink(string $nameKey, int $personId): void
    {
        foreach (['shift_entries', 'shiftalk_rows'] as $t) {
            Db::exec("UPDATE {$t} SET person_id = ? WHERE name_key = ? AND person_id IS NULL", [$personId, $nameKey]);
        }
        Db::exec('UPDATE form_responses SET person_id = ?, updated_at = updated_at WHERE name_key = ? AND person_id IS NULL', [$personId, $nameKey]);
        foreach (Db::all('SELECT DISTINCT code FROM shiftalk_rows WHERE name_key = ? AND code <> ""', [$nameKey]) as $r) {
            self::linkCode($personId, (string) $r['code'], $nameKey);
        }
    }

    /** 後から台帳に足した人の名前を、氏名照合の一覧から外す（メールと名前の食い違いは残す） */
    public static function pruneUnlinked(): int
    {
        $n = 0;
        foreach (Db::all("SELECT name_key, raw FROM unlinked_names WHERE reason <> 'conflict'") as $r) {
            if (self::byName((string) $r['raw']) !== null) {
                $n += Db::exec('DELETE FROM unlinked_names WHERE name_key = ?', [$r['name_key']]);
            }
        }
        return $n;
    }

    public static function noteUnlinked(string $raw, string $source, string $sample, string $reason = 'none'): void
    {
        $k = self::key($raw);
        if ($k === '') {
            return;
        }
        Db::exec(
            'INSERT INTO unlinked_names (name_key, raw, source, reason, sample) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE seen = seen + 1, last_seen = CURRENT_TIMESTAMP, reason = VALUES(reason), sample = VALUES(sample)',
            [$k, mb_substr($raw, 0, 100), $source, $reason, mb_substr($sample, 0, 255)]
        );
    }

    /** 台帳に新しく足して、その表記を結ぶ（結べなかった名前の画面の「新しい人として足す」） */
    public static function addFromUnlinked(string $raw, array $more = []): int
    {
        return Db::tx(function () use ($raw, $more): int {
            $id = self::add($raw, $more);
            self::relink(self::key($raw), $id);
            Db::exec('DELETE FROM unlinked_names WHERE name_key = ?', [self::key($raw)]);
            return $id;
        });
    }

    /** @return list<array> 台帳（メール・表記の数つき） */
    public static function list(bool $withInactive = false): array
    {
        return Db::all(
            'SELECT p.*, (SELECT GROUP_CONCAT(email ORDER BY email SEPARATOR "\n") FROM person_emails e WHERE e.person_id = p.id) AS emails,
                    (SELECT GROUP_CONCAT(raw ORDER BY raw SEPARATOR "\n") FROM person_aliases a WHERE a.person_id = p.id) AS aliases
             FROM people p' . ($withInactive ? '' : ' WHERE p.active = 1') . ' ORDER BY p.kana = "", p.kana, p.name'
        );
    }
}
