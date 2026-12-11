<?php
declare(strict_types=1);

namespace App\Expense;

use App\Db;

/**
 * 出勤の確かめ：総合シフト（その日・その店に入る人）と、LINE の実施報告（その朝に来た人）を比べる。
 * 報告がある店と日は報告を正にする：シフトにいて報告に無い人＝来ていない、報告だけにいる人＝交代で入った。
 */
final class Attendance
{
    /** 名前の比べる形：全角半角・空白・よくある異体字をそろえる */
    public static function nk(string $s): string
    {
        $s = \Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s;
        $s = (string) preg_replace('/[\s\x{3000}]+|\(.*?\)/u', '', $s);
        return strtr($s, ['齋' => '斎', '齊' => '斎', '斉' => '斎', '髙' => '高', '﨑' => '崎', '邊' => '辺', '邉' => '辺', '濵' => '浜', '濱' => '浜']);
    }

    /** 報告の名前（ふつうは姓）が、シフトの人に当たるか */
    private static function match(string $n, array $e): bool
    {
        foreach ([$e['pname'] ?? '', $e['raw_name']] as $full) {
            $f = self::nk((string) $full);
            if ($n !== '' && $f !== '' && str_starts_with($f, $n)) {
                return true;
            }
        }
        return false;
    }

    /** 店の場所の字だけ（チェーンの名前を外す）：「コジマビックカメラ立川店」「ビック立川」→「立川」 */
    public static function place(string $name): string
    {
        $k = Store::key($name);
        $k = str_replace(['コジマビックカメラ', 'ビックカメラコジマ', 'コジマビック', 'コジビック', 'ビックカメラ', 'ビック', 'コジマ', 'ヤマダ電機', 'ヤマダデンキ', 'ヤマダ',
            'labi', 'tls', 'ジョーシン', 'エディオン', 'ケーズデンキ', 'ノジマ', 'イオンモール', 'イオン', 'jr', 'cotoe', 'coto'], '', $k);
        return (string) preg_replace('/(本店|店|駅前|駅)$/u', '', $k);
    }

    private static function storeMatch(string $raw, string $cell): bool
    {
        $k = self::place($raw);
        $c = self::place($cell);
        return mb_strlen($k) >= 2 && mb_strlen($c) >= 2 && (str_contains($k, $c) || str_contains($c, $k));
    }

    /** 報告だけにいる名前を、台帳の1人に当てる（同じ日にほかの店のシフトにいる人 → 台帳で頭が同じ人が1人だけ） */
    private static function person(string $n, string $date, array $byDate): ?array
    {
        $hits = [];
        foreach ($byDate[$date] ?? [] as $entries) {
            foreach ($entries as $e) {
                if ($e['person_id'] !== null && self::match($n, $e)) {
                    $hits[(int) $e['person_id']] = $e['pname'];
                }
            }
        }
        if (count($hits) === 1) {
            return ['id' => (int) array_key_first($hits), 'name' => (string) reset($hits)];
        }
        if ($hits === []) {
            foreach (Db::all('SELECT id, name FROM people WHERE active = 1') as $p) {
                if (str_starts_with(self::nk($p['name']), $n)) {
                    $hits[(int) $p['id']] = $p['name'];
                }
            }
            if (count($hits) === 1) {
                return ['id' => (int) array_key_first($hits), 'name' => (string) reset($hits)];
            }
        }
        return null;
    }

    /**
     * @return array{cells:array<string,array<string,array>>, absent:array<int,true>, extra:list<array>, nocell:list<array>, reports:int}
     *   cells[日][店のマス] = report・present（シフトの行 id）・absent（シフトの行）・extra（報告だけの人）
     */
    public static function compare(string $from, string $to): array
    {
        $none = ['cells' => [], 'absent' => [], 'extra' => [], 'nocell' => [], 'reports' => 0];
        $reports = Db::all('SELECT * FROM line_reports WHERE the_date BETWEEN ? AND ? ORDER BY the_date, posted_at, id', [$from, $to]);
        if ($reports === []) {
            return $none;
        }
        $by = [];
        foreach (Db::all('SELECT e.id, e.the_date, e.cell, e.store, e.raw_name, e.person_id, e.status, p.name AS pname FROM shift_entries e LEFT JOIN people p ON p.id = e.person_id WHERE e.current = 1 AND e.the_date BETWEEN ? AND ? ORDER BY e.id', [$from, $to]) as $e) {
            $by[$e['the_date']][$e['cell']][] = $e;
        }
        $pick = [];
        $nocell = [];
        foreach ($reports as $r) {
            $names = array_map([self::class, 'nk'], explode('、', $r['names_raw']));
            $best = null;
            $score = 0;
            foreach ($by[$r['the_date']] ?? [] as $cell => $entries) {
                $hit = 0;
                foreach ($entries as $e) {
                    foreach ($names as $n) {
                        if (self::match($n, $e)) {
                            $hit++;
                            break;
                        }
                    }
                }
                $s = $hit * 10 + (self::storeMatch($r['store_raw'], (string) $cell) ? 5 : 0);
                if ($s > $score) {
                    [$best, $score] = [(string) $cell, $s];
                }
            }
            if ($best === null) {
                $nocell[] = $r;
            } else {
                $pick[$r['the_date']][$best][] = $r;
            }
        }
        $out = $none;
        $out['nocell'] = $nocell;
        $out['reports'] = count($reports);
        foreach ($pick as $date => $list) {
            foreach ($list as $cell => $rs) {
                // 同じ店・同じ日の報告は合わせる（入店と朝礼の2回・遅れて来た人の別の報告）。同じ名前は1つの報告の中の数まで
                $count = [];
                foreach ($rs as $r) {
                    foreach (array_count_values(array_map([self::class, 'nk'], explode('、', $r['names_raw']))) as $n => $c) {
                        $count[$n] = max($count[$n] ?? 0, $c);
                    }
                }
                $names = [];
                foreach ($count as $n => $c) {
                    array_push($names, ...array_fill(0, $c, (string) $n));
                }
                $used = [];
                $res = ['report' => end($rs), 'reports' => $rs, 'present' => [], 'absent' => [], 'extra' => []];
                foreach ($by[$date][$cell] as $e) {
                    if ($e['status'] !== 'ok') {
                        continue;
                    }
                    $hit = null;
                    foreach ($names as $i => $n) {
                        if (!isset($used[$i]) && self::match($n, $e)) {
                            $hit = $i;
                            break;
                        }
                    }
                    if ($hit === null) {
                        $res['absent'][] = $e;
                        $out['absent'][(int) $e['id']] = true;
                    } else {
                        $used[$hit] = true;
                        $res['present'][] = (int) $e['id'];
                    }
                }
                foreach ($names as $i => $n) {
                    if (!isset($used[$i])) {
                        $p = self::person($n, $date, $by);
                        $x = ['date' => $date, 'cell' => $cell, 'name' => $n, 'person_id' => $p['id'] ?? null, 'pname' => $p['name'] ?? null];
                        $res['extra'][] = $x;
                        $out['extra'][] = $x;
                    }
                }
                $out['cells'][$date][$cell] = $res;
            }
        }
        return $out;
    }

    /** 違い（来ていない・交代で入った・店が分からない報告）の数 */
    public static function issues(array $c): int
    {
        return count($c['absent']) + count($c['extra']) + count($c['nocell']);
    }
}
