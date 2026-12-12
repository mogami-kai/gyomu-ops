<?php
declare(strict_types=1);

namespace App\Import;

use App\Db;
use App\People\Ledger;

/** シフトークの交通費・経費の CSV。1行＝1人の1区間（経費は領収書1枚）。日はシフト日で決める */
final class Shiftalk
{
    public static function import(int $importId, string $kind, array $t): array
    {
        $col = array_flip($t['header']);
        $get = static fn(array $c, string $k): string => isset($col[$k]) ? \App\Util\Text::trim((string) ($c[$col[$k]] ?? '')) : '';
        $short = $kind === 'shiftalk_transport' ? '交通費' : '経費';
        $rows = [];
        $notes = [];
        foreach ($t['rows'] as $r) {
            $c = $r['cells'];
            $d = self::date($get($c, 'シフト日'));
            $name = $get($c, 'スタッフ名');
            if ($d === null || $name === '') {
                if (trim(implode('', $c)) !== '') {
                    $notes[] = $r['line'] . '行目：シフト日かスタッフ名が読めないので入れていない';
                }
                continue;
            }
            $data = [];
            foreach ($t['header'] as $i => $h) {
                if ($h !== '') {
                    $data[$h] = html_entity_decode((string) ($c[$i] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
            $amount = (int) preg_replace('/[^\d-]/', '', $get($c, '税込金額[円]'));
            $rows[] = [$d, $get($c, '店舗名'), $name, strtolower($get($c, 'スタッフコード')), $amount, $data];
        }
        if ($rows === []) {
            return ['rows' => 0, 'changed' => 0, 'unlinked' => 0, 'notes' => $notes ?: ['入れる行がありませんでした']];
        }
        $from = min(array_column($rows, 0));
        $to = max(array_column($rows, 0));
        // 置き換えるのは、このファイルにある店の、この期間の行だけ（店で絞って書き出したファイルでも、ほかの店の行は消さない）
        $stores = array_values(array_unique(array_column($rows, 1)));
        $in = implode(',', array_fill(0, count($stores), '?'));
        $old = Db::all("SELECT the_date, store, name_key, amount FROM shiftalk_rows WHERE current = 1 AND kind = ? AND the_date BETWEEN ? AND ? AND store IN ({$in})", [$short, $from, $to, ...$stores]);
        $oldSig = self::sig(array_map(fn($o) => [$o['the_date'], $o['store'], $o['name_key'], (int) $o['amount']], $old));
        Db::exec("UPDATE shiftalk_rows SET current = 0 WHERE current = 1 AND kind = ? AND the_date BETWEEN ? AND ? AND store IN ({$in})", [$short, $from, $to, ...$stores]);
        $kept = array_column(Db::all("SELECT DISTINCT store FROM shiftalk_rows WHERE current = 1 AND kind = ? AND the_date BETWEEN ? AND ?", [$short, $from, $to]), 'store');
        if ($kept !== []) {
            $notes[] = 'このファイルに無い店 ' . count($kept) . '店は、前の取り込みのまま残した（' . implode('・', $kept) . '）。シフトークで消した店なら、全店で書き出して入れ直す';
        }
        // 人で絞って書き出したファイルだと、同じ店・期間のほかの人が外れる：誰が外れたかを出す（全員分を入れ直せば戻る）
        $gone = array_diff(array_unique(array_column($old, 'name_key')), array_map(fn($r) => Ledger::key($r[2]), $rows));
        if ($gone !== []) {
            $names = array_values(array_unique(array_column(array_filter(Db::all("SELECT raw_name, name_key FROM shiftalk_rows WHERE current = 0 AND kind = ? AND the_date BETWEEN ? AND ? AND store IN ({$in})", [$short, $from, $to, ...$stores]), fn($o) => in_array($o['name_key'], $gone, true)), 'raw_name')));
            $notes[] = '前の取り込みにいた ' . count($gone) . '人がこのファイルに無いため、同じ店・期間のその人の行は外しました（' . implode('・', $names) . '）。人で絞って書き出したファイルなら、全員分で書き出して入れ直してください';
        }
        $unlinked = [];
        $seen = [];
        foreach ($rows as [$d, $store, $name, $code, $amount, $data]) {
            $k = $code . '|' . Ledger::key($name);
            if (!isset($seen[$k])) {
                $seen[$k] = $code !== ''
                    ? Ledger::resolveCode($code, $name, null, 'shiftalk', $store . ' ' . date('n/j', strtotime($d)))
                    : Ledger::resolve($name, null, 'shiftalk', $store . ' ' . date('n/j', strtotime($d)));
                if ($seen[$k]['person_id'] === null) {
                    $unlinked[$k] = true;
                }
            }
            Db::exec(
                'INSERT INTO shiftalk_rows (import_id, kind, the_date, store, raw_name, code, name_key, person_id, amount, data) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$importId, $short, $d, $store, $name, $code, Ledger::key($name), $seen[$k]['person_id'], $amount, json_encode($data, JSON_UNESCAPED_UNICODE)]
            );
        }
        $newSig = self::sig(array_map(fn($r) => [$r[0], $r[1], Ledger::key($r[2]), $r[4]], $rows));
        $changed = count(array_diff_assoc($newSig, $oldSig)) + count(array_diff_key($oldSig, $newSig));
        return ['rows' => count($rows), 'changed' => $changed, 'unlinked' => count($unlinked), 'notes' => $notes, 'from' => $from, 'to' => $to];
    }

    /** 人×店×日 → 額の合計（前の取り込みと比べて、変わった所を数えるため） */
    private static function sig(array $rows): array
    {
        $s = [];
        foreach ($rows as [$d, $store, $key, $amount]) {
            $k = "{$d}|{$store}|{$key}";
            $s[$k] = ($s[$k] ?? 0) + $amount;
        }
        return $s;
    }

    public static function date(string $s): ?string
    {
        $s = \Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s;
        if (preg_match('#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})#', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }
        return null;
    }
}
