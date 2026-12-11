<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Db;
use App\Expense\Attendance;
use App\Expense\Week;
use App\Web\Http;
use App\Web\View;

/** シフト（総合シフト × LINE の実施報告・週ごと）と希望休（シフト提出フォーム・月ごと） */
final class Shift
{
    public static function index(): void
    {
        $today = date('Y-m-d');
        $w = (string) Http::query('w');
        if (!preg_match('/^\d{4}-\d{2}-\d$/', $w)) {
            $w = Week::key($today);
        }
        [$from, $to] = Week::range($w);
        $days = [];
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $days[] = $d;
        }
        $entries = Db::all('SELECT e.id, e.tab, e.cell, e.the_date, e.raw_name, e.name_key, e.status, p.name AS pname FROM shift_entries e LEFT JOIN people p ON p.id = e.person_id WHERE e.current = 1 AND e.the_date BETWEEN ? AND ? ORDER BY e.cell, e.id', [$from, $to]);
        // 1つ前の取り込み（同じタブ）と比べる
        $prev = [];
        $hasPrev = false;
        foreach (array_unique(array_column($entries, 'tab')) as $tab) {
            $cur = (int) Db::value('SELECT MAX(import_id) FROM shift_entries WHERE current = 1 AND tab = ?', [$tab]);
            $pid = Db::value('SELECT MAX(import_id) FROM shift_entries WHERE current = 0 AND tab = ? AND import_id < ?', [$tab, $cur]);
            if ($pid !== null) {
                $hasPrev = true;
                foreach (Db::all('SELECT e.the_date, e.name_key, e.cell, e.raw_name, p.name AS pname FROM shift_entries e LEFT JOIN people p ON p.id = e.person_id WHERE e.import_id = ? AND e.the_date BETWEEN ? AND ?', [$pid, $from, $to]) as $o) {
                    $prev[$o['the_date'] . '|' . $o['name_key']] = $o;
                }
            }
        }
        $att = Attendance::compare($from, $to);
        $grid = [];
        $flat = [];
        $now = [];
        $n = ['all' => 0, 'ok' => 0, 'absent' => 0, 'extra' => count($att['extra']), 'wait' => 0];
        foreach ($entries as $e) {
            $k = $e['the_date'] . '|' . $e['name_key'];
            $now[$k] = true;
            $reported = isset($att['cells'][$e['the_date']][$e['cell']]);
            $state = $e['status'] !== 'ok' ? 'tbd' : (isset($att['absent'][(int) $e['id']]) ? 'absent' : ($reported ? 'ok' : ''));
            if ($e['status'] === 'ok') {
                $n['all']++;
                $n[$state === '' ? 'wait' : $state] += $state === '' && $e['the_date'] > $today ? 0 : 1;
            }
            $was = $prev[$k] ?? null;
            $flat[] = ['name' => $e['pname'] ?? $e['raw_name'], 'date' => $e['the_date'], 'cell' => (string) $e['cell'], 'state' => $state];
            $grid[$e['cell']][$e['the_date']][] = [
                'name' => $e['pname'] ?? $e['raw_name'], 'state' => $state,
                'changed' => $hasPrev && ($was === null || $was['cell'] !== $e['cell']),
                'was' => $was !== null && $was['cell'] !== $e['cell'] ? '前は ' . $was['cell'] : ($hasPrev && $was === null ? '新しく入った' : ''),
            ];
        }
        foreach ($att['extra'] as $x) {
            $flat[] = ['name' => $x['pname'] ?? $x['name'] . '（台帳に無い）', 'date' => $x['date'], 'cell' => (string) $x['cell'], 'state' => 'extra'];
            $grid[$x['cell']][$x['date']][] = ['name' => $x['pname'] ?? $x['name'] . '（台帳に無い）', 'state' => 'extra', 'changed' => false, 'was' => '報告だけにいる'];
        }
        ksort($grid);
        [$people, $perDay] = self::people($flat, $days);
        $gone = [];
        foreach ($prev as $k => $o) {
            if (!isset($now[$k])) {
                $gone[] = $o;
            }
        }
        $weeks = [];
        for ($i = -6; $i <= 3; $i++) {
            $weeks[] = Week::key(date('Y-m-d', strtotime($today . ' ' . ($i >= 0 ? '+' : '') . (7 * $i) . ' days')));
        }
        View::page('シフト', 'shift', [
            'v' => Http::query('v') === 'person' ? 'person' : 'store', 'people' => $people, 'perDay' => $perDay,
            'w' => $w, 'weeks' => array_reverse(array_unique($weeks)), 'days' => $days, 'grid' => $grid, 'n' => $n,
            'nocell' => $att['nocell'], 'gone' => $gone, 'today' => $today, 'reports' => $att['reports'],
        ], 'shift');
    }

    /** 人 × 日：名前 → 日 → [店（短く）, 状態]。最初に出る日の順。日ごとのシフトの人数（交代で入った人は数えない） */
    public static function people(array $rows, array $days): array
    {
        $people = [];
        $perDay = array_fill_keys($days, 0);
        foreach ($rows as $r) {
            $people[$r['name']][$r['date']][] = ['store' => preg_match('/埋めて|調整|[？?]/u', $r['cell']) ? '店が未定' : self::short($r['cell']), 'cell' => $r['cell'], 'state' => $r['state']];
            if ($r['state'] !== 'extra' && isset($perDay[$r['date']])) {
                $perDay[$r['date']]++;
            }
        }
        $first = array_map(fn(array $d): string => min(array_keys($d)), $people);
        uksort($people, fn($a, $b): int => [$first[$a], (string) $a] <=> [$first[$b], (string) $b]);
        return [$people, $perDay];
    }

    /** 「群）ジョーシン太田イオンモール店」→「ジョーシン太田イオンモール」 */
    public static function short(string $cell): string
    {
        return preg_replace(['/^[^）)\s]{1,3}[）)]\s*/u', '/店$/u'], '', trim($cell)) ?? $cell;
    }

    public static function dayoff(): void
    {
        $ym = (string) Http::query('m');
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = date('Y-m', strtotime(date('Y-m-01') . ' +1 month'));
        }
        [$y, $m] = array_map('intval', explode('-', $ym));
        $label = $y . '年' . $m . '月';
        $last = (int) date('t', strtotime($ym . '-01'));
        $rows = [];
        foreach (Db::all("SELECT r.person_id, r.raw_name, r.answers, r.submitted_at, p.name AS pname FROM form_responses r LEFT JOIN people p ON p.id = r.person_id WHERE r.form = 'shift' ORDER BY r.submitted_at", []) as $r) {
            $a = json_decode((string) $r['answers'], true) ?: [];
            if (($a['対象の月'] ?? '') !== $label) {
                continue;
            }
            $full = str_starts_with((string) ($a['働き方'] ?? ''), 'フル');
            $picked = $full ? ($a['休みたい日（あてはまる日を全部）'] ?? []) : ($a['出られる日（あてはまる日を全部）'] ?? []);
            $set = [];
            foreach ((array) $picked as $v) {
                if (preg_match('#^(\d{1,2})/(\d{1,2})#u', (string) $v, $mm) && (int) $mm[1] === $m) {
                    $set[(int) $mm[2]] = true;
                }
            }
            $who = $r['person_id'] !== null ? 'p' . $r['person_id'] : 'n:' . $r['raw_name'];
            $rows[$who] = ['name' => $r['pname'] ?? $r['raw_name'], 'full' => $full, 'days' => $set, 'note' => (string) ($a['その他・補足'] ?? ''), 'at' => $r['submitted_at']];
        }
        uasort($rows, fn($a, $b) => [$a['full'] ? 0 : 1, $a['name']] <=> [$b['full'] ? 0 : 1, $b['name']]);
        $off = array_fill(1, $last, 0);
        $on = array_fill(1, $last, 0);
        foreach ($rows as $r) {
            foreach (array_keys($r['days']) as $d) {
                $r['full'] ? $off[$d]++ : $on[$d]++;
            }
        }
        $months = [];
        for ($i = 1; $i >= -2; $i--) {
            $months[] = date('Y-m', strtotime(date('Y-m-01') . " {$i} month"));
        }
        View::page('希望休', 'dayoff', ['ym' => $ym, 'm' => $m, 'y' => $y, 'last' => $last, 'rows' => $rows, 'off' => $off, 'on' => $on, 'months' => $months,
            'missing' => self::notYet($ym)], 'dayoff');
    }

    /** 希望休をまだ出していない人：前の月のシフトに入っている人のうち、その月のシフト提出フォームが無い人 */
    public static function notYet(string $ym): array
    {
        [$y, $m] = array_map('intval', explode('-', $ym));
        $label = $y . '年' . $m . '月';
        $prev = date('Y-m', strtotime($ym . '-01 -1 month'));
        $done = [];
        foreach (Db::all("SELECT person_id, answers FROM form_responses WHERE form = 'shift' AND person_id IS NOT NULL") as $r) {
            if ((json_decode((string) $r['answers'], true)['対象の月'] ?? '') === $label) {
                $done[(int) $r['person_id']] = true;
            }
        }
        $out = [];
        foreach (Db::all('SELECT DISTINCT e.person_id, p.name, p.kana FROM shift_entries e JOIN people p ON p.id = e.person_id WHERE e.current = 1 AND e.the_date BETWEEN ? AND ? AND p.active = 1 ORDER BY p.kana, p.name', [$prev . '-01', date('Y-m-t', strtotime($prev . '-01'))]) as $r) {
            if (!isset($done[(int) $r['person_id']])) {
                $out[] = $r['name'];
            }
        }
        return $out;
    }
}
