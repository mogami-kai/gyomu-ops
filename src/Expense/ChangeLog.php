<?php
declare(strict_types=1);

namespace App\Expense;

use App\Db;
use App\Web\Auth;

/** 変更の記録：誰が・いつ・どの申請（人×店×週）の何を、前 → 後。明細の下に出す */
final class ChangeLog
{
    public static function add(?int $pid, string $store, string $week, string $what, string $before, string $after): void
    {
        $me = Auth::user();
        Db::exec(
            'INSERT INTO change_log (user_id, user_name, person_id, store, week_key, what, before_value, after_value) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$me['id'] ?? null, (string) ($me['name'] ?? ''), $pid, mb_substr($store, 0, 120), $week, mb_substr($what, 0, 60), mb_substr($before, 0, 500), mb_substr($after, 0, 500)]
        );
    }

    /** @return array<string, list<array>> 人×店×週（'p{id}|{店の比べる形}|{週}'）ごとの記録（新しい順） */
    public static function forWeeks(array $weeks): array
    {
        if ($weeks === []) {
            return [];
        }
        $out = [];
        $in = implode(',', array_fill(0, count($weeks), '?'));
        foreach (Db::all("SELECT * FROM change_log WHERE week_key IN ({$in}) ORDER BY id DESC", array_values($weeks)) as $r) {
            $out[self::key($r['person_id'] === null ? null : (int) $r['person_id'], (string) $r['store'], (string) $r['week_key'])][] = $r;
        }
        return $out;
    }

    public static function key(?int $pid, string $store, string $week): string
    {
        return 'p' . (int) $pid . '|' . Store::key(str_starts_with($store, Prep::NOFILE) ? mb_substr($store, mb_strlen(Prep::NOFILE)) : $store) . '|' . $week;
    }
}
