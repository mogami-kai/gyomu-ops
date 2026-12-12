<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Db;
use App\Import\LineNames;
use App\People\Ledger;
use App\Web\Http;
use App\Web\UserError;
use App\Web\View;

/** 人財台帳と、フォームの氏名を台帳の人に結ぶ照合（人財台帳から開く） */
final class People
{
    /** 人財台帳：フロンチャー・ネクセルのネームに出た人と、フォームを送った人。氏名とメールアドレス（フォームの回答で入る） */
    public static function index(): void
    {
        LineNames::enroll();
        Ledger::pruneUnlinked();
        $q = Http::query('q');
        $t = Http::query('t') === 'nomail' ? 'nomail' : 'all';
        $all = Db::all(
            'SELECT p.id, p.name, p.kana, (SELECT GROUP_CONCAT(e.email ORDER BY e.created_at SEPARATOR "\n") FROM person_emails e WHERE e.person_id = p.id) AS emails,
                    (SELECT GROUP_CONCAT(a.raw ORDER BY a.raw SEPARATOR "\n") FROM person_aliases a WHERE a.person_id = p.id) AS aliases
             FROM people p
             WHERE p.active = 1 AND (EXISTS (SELECT 1 FROM line_names n WHERE n.person_id = p.id) OR EXISTS (SELECT 1 FROM form_responses f WHERE f.person_id = p.id))
             ORDER BY p.kana = "", p.kana, p.name'
        );
        $n = ['all' => count($all), 'nomail' => count(array_filter($all, fn(array $p): bool => (string) $p['emails'] === ''))];
        $rows = array_values(array_filter($all, function (array $p) use ($q, $t): bool {
            if ($t === 'nomail' && (string) $p['emails'] !== '') {
                return false;
            }
            if ($q === '') {
                return true;
            }
            $k = Ledger::key($q);
            return str_contains(Ledger::key($p['name']), $k) || str_contains(Ledger::key($p['kana']), $k) || str_contains(Ledger::key((string) $p['aliases']), $k) || str_contains((string) $p['emails'], mb_strtolower($q));
        }));
        View::page('人財台帳', 'people', ['rows' => $rows, 'n' => $n, 'q' => $q, 'view' => $t, 'unlinked' => (int) Db::value('SELECT COUNT(*) FROM unlinked_names')], 'people');
    }

    /** 氏名とメールアドレスを直す（メールは足す・外す。別の人に付いているメールは付けない） */
    public static function edit(string $id): void
    {
        $p = Ledger::find((int) $id) ?? throw new UserError('該当者が人財台帳に登録されていません');
        $name = trim((string) preg_replace('/[\s\x{3000}]+/u', ' ', Http::post('name', $p['name'])));
        if (Ledger::key($name) === '') {
            throw new UserError('氏名は空欄にできません');
        }
        if ($name !== $p['name']) {
            Db::exec('UPDATE people SET name = ?, name_key = ? WHERE id = ?', [$name, Ledger::key($name), (int) $id]);
            Ledger::linkAlias((int) $id, $p['name'], 'rename');
            if (Ledger::key($name) !== $p['name_key']) {
                Ledger::relink(Ledger::key($name), (int) $id);
            }
        }
        $have = array_column(Db::all('SELECT email FROM person_emails WHERE person_id = ?', [(int) $id]), 'email');
        foreach (array_intersect(array_map('strval', (array) ($_POST['drop'] ?? [])), $have) as $m) {
            Ledger::dropEmail((int) $id, $m);
        }
        $mail = Http::post('email');
        if ($mail !== '' && !in_array(Ledger::email($mail), $have, true)) {
            if (!str_contains($mail, '@') || !Ledger::linkEmail((int) $id, $mail, 'manual')) {
                Http::flash('error', 'このメールアドレスは登録できませんでした（形式が違うか、別の人に登録済です）');
                Http::redirect('/people?q=' . rawurlencode(Http::query('q')));
            }
        }
        Http::flash('ok', $name . ' を更新しました');
        Http::redirect('/people?q=' . rawurlencode(Http::query('q')));
    }

    public static function names(): void
    {
        Ledger::pruneUnlinked();
        $rows = Db::all('SELECT * FROM unlinked_names ORDER BY reason = "conflict" DESC, last_seen DESC');
        $people = Ledger::list();
        foreach ($rows as &$r) {
            $r['candidates'] = self::candidates($r['name_key'], $people);
        }
        unset($r);
        View::page('氏名照合', 'names', ['rows' => $rows, 'people' => $people, 'linked' => Ledger::aliases()], 'people');
    }

    /** 照合を取り消す（誤って別の人に照合したとき） */
    public static function unlink(): void
    {
        try {
            $r = Ledger::unlinkAlias(Http::post('key'));
        } catch (\InvalidArgumentException $e) {
            throw new UserError($e->getMessage());
        }
        Http::flash('ok', '「' . $r['raw'] . '」の ' . $r['name'] . ' への照合を取り消しました。照合待ちの一覧から、正しい人を選び直してください');
        Http::back('/names');
    }

    /** 似た名前の候補（見せるだけ。勝手には結ばない） */
    public static function candidates(string $key, array $people): array
    {
        $out = [];
        foreach ($people as $p) {
            $pk = $p['name_key'];
            $kk = Ledger::key($p['kana']);
            $d = min(self::dist($key, $pk), $kk === '' ? 99 : self::dist($key, $kk), self::dist($key, Ledger::key(mb_convert_kana($p['kana'], 'c'))));
            if ($d <= max(1, intdiv(mb_strlen($key), 3)) || ($pk !== '' && (str_starts_with($pk, $key) || str_starts_with($key, $pk)) && mb_strlen($key) >= 2)) {
                $out[] = ['id' => (int) $p['id'], 'name' => $p['name'], 'd' => $d];
            }
        }
        usort($out, fn($a, $b) => $a['d'] <=> $b['d']);
        return array_slice($out, 0, 3);
    }

    private static function dist(string $a, string $b): int
    {
        $x = mb_str_split($a);
        $y = mb_str_split($b);
        $prev = range(0, count($y));
        foreach ($x as $i => $cx) {
            $cur = [$i + 1];
            foreach ($y as $j => $cy) {
                $cur[] = min($prev[$j + 1] + 1, $cur[$j] + 1, $prev[$j] + ($cx === $cy ? 0 : 1));
            }
            $prev = $cur;
        }
        return $prev[count($y)];
    }

    public static function link(): void
    {
        $raw = Http::post('raw');
        $id = Http::intPost('person_id');
        if ($id <= 0) {
            throw new UserError('照合する人を選択してください');
        }
        $p = Ledger::find($id) ?? throw new UserError('該当者が人財台帳に登録されていません');
        Ledger::linkAlias($id, $raw);
        Http::flash('ok', '「' . $raw . '」を ' . $p['name'] . ' に照合しました。以後は自動で照合します');
        Http::back('/names');
    }

    public static function addFromName(): void
    {
        $raw = Http::post('raw');
        if (Ledger::key($raw) === '') {
            throw new UserError('氏名が未入力です');
        }
        Ledger::addFromUnlinked($raw);
        Http::flash('ok', '「' . $raw . '」を新規の人として人財台帳に登録しました');
        Http::back('/names');
    }
}
