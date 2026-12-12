<?php
declare(strict_types=1);

namespace App\Import;

use App\Db;
use App\People\Ledger;
use App\Web\UserError;

/**
 * 総合シフトの1タブを CSV にした物（Google の「ダウンロード → CSV」は開いているタブだけ）か、Excel にした物（タブごとに読む）。
 *  1行目：A「12月」・G〜 曜日／2行目：A「従業員名」・G〜 1〜31／その下：区分の行（A だけ）と人の行（A 名前・F フルネーム・日のマスに店の呼び名）
 * 色（希望休など）は CSV に出ないので読まない。「？」「埋めて」「調整」が入ったマスは調整中として、経費には使わない。
 * 新しい取り込みは、同じ月・同じタブの前の物を置き換える。
 */
final class ShiftSheet
{
    private const TBD = ['?', '？', '埋めて', '調整'];

    public static function looks(array $header, array $rows): bool
    {
        $a1 = \Normalizer::normalize(trim((string) ($header[0] ?? '')), \Normalizer::FORM_KC) ?: '';
        return preg_match('/^\d{1,2}月$/u', $a1) === 1 && isset($rows[0]) && trim((string) ($rows[0]['cells'][0] ?? '')) === '従業員名';
    }

    public static function import(int $importId, array $t, string $fileName, ?string $today = null): array
    {
        $month = (int) (\Normalizer::normalize(trim((string) $t['header'][0]), \Normalizer::FORM_KC) ?: '0');
        $year = self::year($month, $fileName, $today ?? date('Y-m-d'));
        $tab = self::tab($fileName, $month, (string) ($t['sheet'] ?? ''));
        $days = [];
        foreach ($t['rows'][0]['cells'] as $i => $v) {
            $v = trim((string) $v);
            // Excel で日付の書式にしたセルは「2026/12/01」で読まれる
            if ($i >= 5 && preg_match('#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})#', $v, $m) && (int) $m[2] === $month) {
                $year = (int) $m[1];
                $v = $m[3];
            }
            if ($i >= 5 && preg_match('/^\d{1,2}$/', $v) && checkdate($month, (int) $v, $year)) {
                $days[$i] = sprintf('%04d-%02d-%02d', $year, $month, (int) $v);
            }
        }
        if ($days === []) {
            throw new UserError('「' . $fileName . '」の2行目に日にち（1〜31）が見つからないため、取り込みませんでした（前のシフトはそのまま）');
        }
        $from = sprintf('%04d-%02d-01', $year, $month);
        $to = date('Y-m-t', strtotime($from));
        $old = [];
        foreach (Db::all('SELECT the_date, name_key, cell FROM shift_entries WHERE current = 1 AND tab = ? AND the_date BETWEEN ? AND ?', [$tab, $from, $to]) as $o) {
            $old[$o['the_date'] . '|' . $o['name_key']] = $o['cell'];
        }
        Db::exec('UPDATE shift_entries SET current = 0 WHERE current = 1 AND tab = ? AND the_date BETWEEN ? AND ?', [$tab, $from, $to]);
        $n = 0;
        $new = [];
        $unlinked = [];
        $notes = [];
        foreach (array_slice($t['rows'], 1) as $r) {
            $c = array_map(fn($x): string => \App\Util\Text::trim((string) $x), $r['cells']);
            $shown = $c[0] ?? '';
            $full = $c[5] ?? '';
            $hasDay = false;
            foreach ($days as $i => $_) {
                if (($c[$i] ?? '') !== '') {
                    $hasDay = true;
                    break;
                }
            }
            if ($shown === '' || !$hasDay || in_array($shown, ['従業員名', '役職'], true)) {
                continue;
            }
            $name = self::cleanName($full !== '' && !str_starts_with($full, 'http') ? $full : $shown);
            $res = Ledger::resolve($name, null, 'shift', $tab);
            if ($res['person_id'] === null) {
                $unlinked[Ledger::key($name)] = true;
            }
            foreach ($days as $i => $d) {
                $cell = (string) preg_replace('/\s+/u', ' ', $c[$i] ?? '');
                if ($cell === '') {
                    continue;
                }
                $tbd = false;
                foreach (self::TBD as $w) {
                    $tbd = $tbd || str_contains($cell, $w);
                }
                Db::exec(
                    'INSERT INTO shift_entries (import_id, store, cell, tab, the_date, raw_name, name_key, person_id, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$importId, mb_substr($cell, 0, 120), mb_substr($cell, 0, 120), $tab, $d, mb_substr($name, 0, 100), Ledger::key($name), $res['person_id'], $tbd ? 'tbd' : 'ok']
                );
                $new[$d . '|' . Ledger::key($name)] = $cell;
                $n++;
            }
        }
        $changed = count(array_diff_assoc($new, $old)) + count(array_diff_key($old, $new));
        return ['rows' => $n, 'changed' => $changed, 'unlinked' => count($unlinked), 'notes' => $notes, 'from' => $from, 'to' => $to];
    }

    /** 「姓(TL)」「姓（１６）」のかっこ書きを外す */
    public static function cleanName(string $s): string
    {
        $s = (string) preg_replace('/[(（][^)）]*[)）]/u', '', $s);
        return trim((string) preg_replace('/[\s\x{3000}]+/u', ' ', $s));
    }

    /** タブの名前：Excel はシートの名前、CSV はファイル名「総合シフト - 12月（帯）.csv」から。無ければ「12月」 */
    public static function tab(string $fileName, int $month, string $sheet = ''): string
    {
        $base = (string) preg_replace(['/\.csv$/i', '/\s*[\(（]\d+[\)）]$/u'], '', basename($fileName));
        $part = $sheet !== '' ? $sheet : (str_contains($base, ' - ') ? substr($base, strrpos($base, ' - ') + 3) : '');
        $part = \App\Util\Text::trim($part);
        $norm = \Normalizer::normalize($part, \Normalizer::FORM_KC) ?: $part;
        return $part !== '' && str_contains($norm, $month . '月') ? mb_substr($part, 0, 60) : $month . '月';
    }

    /** 表に年が無いので、ファイル名の年か、今日にいちばん近い年 */
    public static function year(int $month, string $fileName, string $today): int
    {
        if (preg_match('/(20\d{2})/', $fileName, $m)) {
            return (int) $m[1];
        }
        $y = (int) substr($today, 0, 4);
        $cur = (int) substr($today, 5, 2);
        return $month - $cur > 6 ? $y - 1 : ($cur - $month > 6 ? $y + 1 : $y);
    }
}
