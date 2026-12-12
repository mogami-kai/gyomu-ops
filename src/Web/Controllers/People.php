<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Db;
use App\People\Ledger;
use App\Web\Http;
use App\Web\UserError;
use App\Web\View;

/** 人財台帳と氏名照合 */
final class People
{
    public static function index(): void
    {
        $q = Http::query('q');
        $tab = in_array(Http::query('t'), ['miss', 'own', 'partner', 'off'], true) ? Http::query('t') : 'miss';
        $ym = date('Y-m');
        [$from, $to] = [$ym . '-01', date('Y-m-t')];

        $roster = array_flip(array_map('intval', array_column(Db::all("SELECT DISTINCT person_id FROM form_responses WHERE form = 'roster' AND person_id IS NOT NULL"), 'person_id')));
        $month = [];
        foreach (Db::all('SELECT person_id, raw_name, name_key, store, the_date FROM shift_entries WHERE current = 1 AND the_date BETWEEN ? AND ? ORDER BY the_date', [$from, $to]) as $r) {
            $k = $r['person_id'] !== null ? 'p' . $r['person_id'] : 'k' . $r['name_key'];
            $month[$k] ??= ['pid' => $r['person_id'] !== null ? (int) $r['person_id'] : null, 'name' => $r['raw_name'], 'stores' => []];
            $month[$k]['stores'][$r['store']][] = (int) substr($r['the_date'], 8, 2);
        }
        $missing = array_values(array_filter($month, fn($m) => $m['pid'] === null || !isset($roster[$m['pid']])));

        $all = Ledger::list(true);
        $all = array_values(array_filter($all, fn(array $p): bool => match ($tab) {
            'own' => (bool) $p['active'] && $p['company'] === 'TRENDLINKS',
            'partner' => (bool) $p['active'] && $p['company'] !== 'TRENDLINKS',
            'off' => !$p['active'],
            default => true,
        }));
        if ($q !== '') {
            $k = Ledger::key($q);
            $all = array_values(array_filter($all, fn(array $p): bool => str_contains($p['name_key'], $k) || str_contains(Ledger::key($p['kana']), $k) || str_contains((string) $p['emails'], mb_strtolower($q)) || str_contains(Ledger::key((string) $p['aliases']), $k)));
        }

        $forms = [];
        $lastOrigin = [];
        $next = date('Y', strtotime($from . ' +1 month')) . '年' . (int) date('n', strtotime($from . ' +1 month')) . '月';
        foreach (Db::all('SELECT person_id, form, answers, submitted_at FROM form_responses WHERE person_id IS NOT NULL ORDER BY submitted_at') as $r) {
            $pid = (int) $r['person_id'];
            $a = json_decode((string) $r['answers'], true) ?: [];
            if ($r['form'] === 'travel') {
                $lastOrigin[$pid] = (string) ($a['起点（自宅の最寄り駅）'] ?? '');
            }
            if ($r['form'] === 'shift' && ($a['対象の月'] ?? '') === $next) {
                $forms[$pid]['dayoff'] = true;
            }
            if (substr((string) $r['submitted_at'], 0, 7) === $ym) {
                $forms[$pid][$r['form']] = ($forms[$pid][$r['form']] ?? 0) + 1;
            }
        }
        View::page('人財台帳', 'people', [
            'people' => $all, 'q' => $q, 'view' => $tab, 'month' => $month, 'missing' => $missing, 'roster' => $roster,
            'forms' => $forms, 'lastOrigin' => $lastOrigin, 'next' => $next,
            'mx' => self::matrix($month, $roster, array_column(Db::all('SELECT id, company FROM people'), 'company', 'id')),
            'unlinked' => (int) Db::value('SELECT COUNT(*) FROM unlinked_names'),
        ], 'people');
    }

    public static function add(): void
    {
        $name = Http::post('name');
        if (Ledger::key($name) === '') {
            throw new UserError('氏名を入力してください');
        }
        $id = Ledger::add($name, ['kana' => Http::post('kana'), 'company' => Http::post('company') ?: 'TRENDLINKS', 'origin_station' => Http::post('origin_station')]);
        if (Http::post('email') !== '' && !Ledger::linkEmail($id, Http::post('email'), 'manual')) {
            Http::flash('error', 'このメールアドレスは別の人に登録済のため、登録しませんでした');
        }
        Http::flash('ok', $name . ' を人財台帳に登録しました');
        Http::redirect('/people');
    }

    public static function edit(string $id): void
    {
        $p = Ledger::find((int) $id) ?? throw new UserError('該当者が人財台帳に登録されていません');
        $name = Http::post('name', $p['name']);
        if (Ledger::key($name) === '') {
            throw new UserError('氏名は空欄にできません');
        }
        Db::exec(
            'UPDATE people SET name = ?, name_key = ?, kana = ?, company = ?, origin_station = ?, active = ? WHERE id = ?',
            [$name, Ledger::key($name), Http::post('kana'), Http::post('company') ?: 'TRENDLINKS', Http::post('origin_station'), Http::post('active', '1') === '1' ? 1 : 0, (int) $id]
        );
        if (Ledger::key($name) !== $p['name_key']) {
            Ledger::relink(Ledger::key($name), (int) $id);
        }
        if (Http::post('email') !== '' && !Ledger::linkEmail((int) $id, Http::post('email'), 'manual')) {
            Http::flash('error', 'このメールアドレスは別の人に登録済のため、登録しませんでした');
        }
        Http::flash('ok', $name . ' を更新しました');
        Http::redirect('/people?q=' . rawurlencode(Http::query('q')));
    }

    /** 今月稼働する人を 所属（自社・パートナー・台帳に結べない）× 名簿のあり・なし で数える。値は [人, 名簿あり] */
    public static function matrix(array $month, array $roster, array $company): array
    {
        $mx = ['own' => [0, 0], 'partner' => [0, 0], 'none' => [0, 0]];
        foreach ($month as $m) {
            $row = $m['pid'] === null ? 'none' : (($company[$m['pid']] ?? '') === 'TRENDLINKS' ? 'own' : 'partner');
            $mx[$row][0]++;
            $mx[$row][1] += $m['pid'] !== null && isset($roster[$m['pid']]) ? 1 : 0;
        }
        return $mx;
    }

    public static function names(): void
    {
        $rows = Db::all('SELECT * FROM unlinked_names ORDER BY reason = "conflict" DESC, last_seen DESC');
        $people = Ledger::list();
        foreach ($rows as &$r) {
            $r['candidates'] = self::candidates($r['name_key'], $people);
        }
        unset($r);
        View::page('氏名照合', 'names', ['rows' => $rows, 'people' => $people], 'names');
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
