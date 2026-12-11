<?php
declare(strict_types=1);

namespace App\Expense;

/**
 * 週：月曜〜日曜。名前は「その週の木曜が何月の何回目か」（12/3〜6 → 12月1週、10/30〜11/3 → 10月5週）。
 * 期間が週をまたぐときは、開始日のある週に入れる。鍵は 2026-12-1 の形
 * 月をまたぐ週は、月で切る（本物も 10月1週＝10/1〜10/4）。木曜の月の側が「2026-12-1」、もう一方の月の側が「2026-12-1@2026-11」
 */
final class Week
{
    public static function monday(string $date): string
    {
        $t = strtotime($date);
        return date('Y-m-d', strtotime('-' . ((int) date('N', $t) - 1) . ' days', $t));
    }

    public static function thursday(string $date): string
    {
        return date('Y-m-d', strtotime(self::monday($date) . ' +3 days'));
    }

    public static function key(string $date): string
    {
        $th = self::thursday($date);
        return date('Y-m', strtotime($th)) . '-' . intdiv((int) date('j', strtotime($th)) - 1, 7) + 1;
    }

    /** 2026-12-1 → 12月1週 */
    public static function label(string $key): string
    {
        [$y, $m, $n] = array_map('intval', explode('-', $key));
        return "{$m}月{$n}週";
    }

    /** 首都圏の内訳書の書き方：12月① */
    public static function circled(string $key): string
    {
        [, $m, $n] = array_map('intval', explode('-', $key));
        return $m . '月' . (['①', '②', '③', '④', '⑤', '⑥'][$n - 1] ?? (string) $n);
    }

    /** @return array{0:string,1:string} その週の月曜と日曜 */
    public static function range(string $key): array
    {
        [$y, $m, $n] = array_map('intval', explode('-', $key));
        $first = sprintf('%04d-%02d-01', $y, $m);
        $w = (int) date('N', strtotime($first));
        $firstThu = date('Y-m-d', strtotime($first . ' +' . ((4 - $w + 7) % 7) . ' days'));
        $thu = date('Y-m-d', strtotime($firstThu . ' +' . (7 * ($n - 1)) . ' days'));
        $mon = date('Y-m-d', strtotime($thu . ' -3 days'));
        return [$mon, date('Y-m-d', strtotime($mon . ' +6 days'))];
    }

    public static function shift(string $key, int $by): string
    {
        [$mon] = self::range($key);
        return self::key(date('Y-m-d', strtotime($mon . ' ' . ($by >= 0 ? '+' : '') . (7 * $by) . ' days')));
    }

    /** @return list<string> その月に木曜がある週 */
    public static function ofMonth(string $ym): array
    {
        $out = [];
        for ($d = strtotime($ym . '-01'); date('Y-m', $d) === $ym; $d = strtotime('+1 day', $d)) {
            if (date('N', $d) === '4') {
                $out[] = self::key(date('Y-m-d', $d));
            }
        }
        return $out;
    }

    /** 期間（2026-12-1 か 2026-12-1@2026-11）→ [週の鍵, 月, 始め, 終わり] */
    public static function part(string $period): array
    {
        [$key, $ym] = array_pad(explode('@', $period, 2), 2, null);
        [$mon, $sun] = self::range($key);
        $ym ??= date('Y-m', strtotime(self::thursday($mon)));
        $from = max($mon, $ym . '-01');
        $to = max($from, min($sun, date('Y-m-t', strtotime($ym . '-01'))));
        return [$key, $ym, $from, $to];
    }

    /** 日曜が月末（か月末の前の日）の週は、金〜月の行事の月曜・火曜が次の月に出る：その側の期間（2027-1-4@2027-02）。無ければ null */
    public static function carry(string $key): ?string
    {
        [, $sun] = self::range($key);
        $ym = date('Y-m', strtotime($sun . ' +2 days'));
        return !self::crosses($key) && $ym !== substr($sun, 0, 7) ? $key . '@' . $ym : null;
    }

    /** 月をまたぐ週か */
    public static function crosses(string $key): bool
    {
        [$mon, $sun] = self::range($key);
        return substr($mon, 0, 7) !== substr($sun, 0, 7);
    }

    /**
     * 画面とファイル名の呼び方：12月1週（本物の 10月1週 と同じ）／もう一方の月の側だけ 12月1週(11月30日)。
     * $end：行事が日曜の次の月曜・火曜まで続いたときの本当の終わり（10/30〜11/3 の行事 → 10月5週(11月1日～3日)）
     */
    public static function partLabel(string $period, ?string $end = null): string
    {
        [$key, $ym, $from, $to] = self::part($period);
        if (!str_contains($period, '@')) {
            return self::label($key);
        }
        if ($end !== null && $end > $to && substr($end, 0, 7) === $ym) {
            $to = $end;
        }
        $f = (int) substr($from, 8, 2);
        $t = (int) substr($to, 8, 2);
        return self::label($key) . '(' . (int) substr($ym, 5, 2) . '月' . ($f === $t ? "{$f}日" : "{$f}日～{$t}日") . ')';
    }

    /** @return list<string> その月の日がある週の期間（月をまたぐ週は、その月の側） */
    public static function partsOfMonth(string $ym): array
    {
        $out = [];
        $carry = self::carry(self::key(date('Y-m-d', strtotime($ym . '-01 -2 days'))));
        if ($carry !== null && str_ends_with($carry, '@' . $ym)) {
            $out[] = $carry;
        }
        $head = self::key($ym . '-01');
        if (!in_array($head, self::ofMonth($ym), true)) {
            $out[] = $head . '@' . $ym;
        }
        foreach (self::ofMonth($ym) as $k) {
            $out[] = $k;
        }
        $tail = self::key(date('Y-m-t', strtotime($ym . '-01')));
        if (!in_array($tail, self::ofMonth($ym), true)) {
            $out[] = $tail . '@' . $ym;
        }
        return $out;
    }

    /**
     * 行事の週：店の稼働日の続き（行事）が日曜から続いて月曜か火曜で終わるなら、その月曜・火曜は前の週（金〜月・土〜火の祝日）。
     * 本物の「イベント費用（10月2週分）」は 10/9〜10/12。先方のイベントラインの 10〜12月 450日で確かめた
     * @param list<string> $dates その店の稼働日 @return array<string,string> 日 → 週の鍵
     */
    public static function eventKeys(array $dates): array
    {
        $dates = array_values(array_unique($dates));
        sort($dates);
        $runs = [];
        foreach ($dates as $d) {
            $n = count($runs) - 1;
            if ($n >= 0 && date('Y-m-d', strtotime(end($runs[$n]) . ' +1 day')) === $d) {
                $runs[$n][] = $d;
            } else {
                $runs[] = [$d];
            }
        }
        $out = [];
        foreach ($runs as $run) {
            foreach ($run as $d) {
                $out[$d] = self::key($d);
            }
            $last = (string) end($run);
            $dow = (int) date('N', strtotime($last));
            $sun = date('Y-m-d', strtotime($last . ' -' . $dow . ' days'));
            if ($dow <= 2 && in_array($sun, $run, true)) {
                foreach ($run as $d) {
                    if ($d > $sun) {
                        $out[$d] = self::key($sun);
                    }
                }
            }
        }
        return $out;
    }

    /** 行事の週を決めるために読む日の幅（期間の前後1週） @return array{0:string,1:string} */
    public static function around(string $period): array
    {
        [, , $from, $to] = self::part($period);
        return [date('Y-m-d', strtotime($from . ' -7 days')), date('Y-m-d', strtotime($to . ' +7 days'))];
    }

    /** @return list<string> 週の期間（月をまたげば2つ） */
    public static function parts(string $key): array
    {
        if (!self::crosses($key)) {
            return [$key];
        }
        [$mon, $sun] = self::range($key);
        $thuYm = date('Y-m', strtotime(self::thursday($mon)));
        $other = substr($mon, 0, 7) === $thuYm ? substr($sun, 0, 7) : substr($mon, 0, 7);
        return $other < $thuYm ? [$key . '@' . $other, $key] : [$key, $key . '@' . $other];
    }
}
