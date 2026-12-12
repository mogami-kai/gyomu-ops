<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Db;
use App\Expense\Week;
use App\Import\LineNames;
use App\Web\Http;
use App\Web\View;

/** シフト：フロンチャーとネクセルのグループのネームを、月ごとに 週 → 現場（店・日）→ 人 で並べる。ネームが届くたびに変わる */
final class Shift
{
    private const ROLES = ['DL' => 0, 'CL' => 1, 'GL' => 2, 'CH' => 3, '' => 4];

    public static function index(): void
    {
        LineNames::enroll();
        $m = (string) Http::query('m');
        $ym = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m) ? $m : date('Y-m');
        $c = (string) Http::query('c');
        $client = isset(LineNames::CLIENTS[$c]) ? $c : null;
        View::page('シフト', 'shift', [
            'ym' => $ym, 'client' => $client, 'weeks' => self::month($ym, $client), 'today' => date('Y-m-d'),
            'latest' => LineNames::latest(),
        ], 'shift');
    }

    /**
     * その月のネームを 週 → 現場 に分ける。現場は 取引先・店・週 で1枚。人は役割の順、日が現場の日と違う人だけ日を付ける
     * @return list<array{key:string, label:string, from:string, to:string, sites:list<array{client:string, store:string, dates:list<string>, people:list<array{name:string, role:string, days:list<string>}>}>}>
     */
    public static function month(string $ym, ?string $client = null): array
    {
        $rows = LineNames::between($ym . '-01', date('Y-m-t', strtotime($ym . '-01')), $client);
        $names = [];
        $ids = array_values(array_unique(array_filter(array_column($rows, 'person_id'))));
        if ($ids !== []) {
            $names = array_column(Db::all('SELECT id, name FROM people WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids), 'name', 'id');
        }
        $sites = [];
        foreach ($rows as $r) {
            $wk = Week::key($r['the_date']);
            $k = $wk . '|' . $r['client'] . '|' . $r['store_key'];
            $sites[$k] ??= ['week' => $wk, 'client' => $r['client'], 'store' => $r['store'], 'dates' => [], 'people' => []];
            $sites[$k]['dates'][$r['the_date']] = true;
            $name = $r['person_id'] !== null ? (string) ($names[$r['person_id']] ?? $r['raw_name']) : (string) $r['raw_name'];
            $pk = $r['role'] . '|' . $name;
            $sites[$k]['people'][$pk] ??= ['name' => $name, 'role' => $r['role'], 'days' => []];
            $sites[$k]['people'][$pk]['days'][$r['the_date']] = true;
        }
        $weeks = [];
        foreach ($sites as $s) {
            $dates = array_keys($s['dates']);
            sort($dates);
            $people = array_values(array_map(function (array $p): array {
                $d = array_keys($p['days']);
                sort($d);
                return ['name' => $p['name'], 'role' => $p['role'], 'days' => $d];
            }, $s['people']));
            usort($people, fn($a, $b) => [self::ROLES[$a['role']] ?? 9, $a['days'][0]] <=> [self::ROLES[$b['role']] ?? 9, $b['days'][0]]);
            $weeks[$s['week']] ??= ['key' => $s['week'], 'label' => Week::label($s['week']), 'from' => Week::range($s['week'])[0], 'to' => Week::range($s['week'])[1], 'sites' => []];
            $weeks[$s['week']]['sites'][] = ['client' => $s['client'], 'store' => $s['store'], 'dates' => $dates, 'people' => $people];
        }
        ksort($weeks);
        foreach ($weeks as &$w) {
            usort($w['sites'], fn($a, $b) => [$a['client'] === 'frontier' ? 0 : 1, $a['store'] === '' ? 1 : 0, $a['dates'][0], $a['store']] <=> [$b['client'] === 'frontier' ? 0 : 1, $b['store'] === '' ? 1 : 0, $b['dates'][0], $b['store']]);
        }
        unset($w);
        return array_values($weeks);
    }

    /** 日の書き方：3〜6日・5・6日・10/31〜11/1 */
    public static function days(array $dates): string
    {
        if ($dates === []) {
            return '';
        }
        sort($dates);
        $runs = [];
        foreach ($dates as $d) {
            $last = count($runs) - 1;
            if ($last >= 0 && date('Y-m-d', strtotime(end($runs[$last]) . ' +1 day')) === $d) {
                $runs[$last][] = $d;
            } else {
                $runs[] = [$d];
            }
        }
        $cross = substr($dates[0], 0, 7) !== substr(end($dates), 0, 7);
        $f = fn(string $d): string => $cross ? date('n/j', strtotime($d)) : (string) (int) substr($d, 8, 2);
        $parts = array_map(fn(array $r): string => count($r) >= 3 ? $f($r[0]) . '〜' . $f(end($r)) : implode('・', array_map($f, $r)), $runs);
        return implode('・', $parts) . ($cross ? '' : '日');
    }
}
