<?php
declare(strict_types=1);

namespace App\Util;

final class Text
{
    /** 前後の空白（全角も）を除く。trim() は字ではなくバイトで切るので、全角の空白には使わない */
    public static function trim(string $s): string
    {
        return (string) preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', $s);
    }

    /** 氏名・会社名・請求書番号を比べるための形にする(全角半角・空白・敬称・法人格の表記ゆれをそろえる) */
    public static function key(?string $s): string
    {
        if ($s === null) {
            return '';
        }
        $s = \Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s;
        $s = mb_strtolower($s);
        $s = preg_replace('/[\s\x{3000}・･,，.。\-‐－ー―]+/u', '', $s) ?? $s;
        $s = preg_replace('/(様|殿|御中|さん)$/u', '', $s) ?? $s;
        $s = str_replace(['(株)', '(有)', '(同)', '株式会社', '有限会社', '合同会社'], ['株式会社', '有限会社', '合同会社', '', '', ''], $s);
        return $s;
    }

    /** 2つの文字列の違う字数(足す・消す・置き換える。全角も1字) */
    public static function distance(string $a, string $b): int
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

    /** 請求書番号を比べる形(全角半角をそろえ、英数字だけ残す) */
    public static function numberKey(?string $s): string
    {
        if ($s === null) {
            return '';
        }
        $s = \Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s;
        return preg_replace('/[^0-9A-Z]/', '', strtoupper($s)) ?? '';
    }

    /** 金額を円の整数にする(カンマ・円記号・全角を許す)。読めなければ null */
    public static function amount(mixed $v): ?int
    {
        if (is_int($v)) {
            return abs($v) <= 2_000_000_000 ? $v : null;
        }
        if (is_float($v) && floor($v) === $v) {
            return (int) $v;
        }
        if (is_string($v)) {
            $s = preg_replace('/[,，円¥\\\\\s]/u', '', \Normalizer::normalize($v, \Normalizer::FORM_KC) ?: $v) ?? '';
            if (preg_match('/^-?\d{1,10}$/', $s)) {
                return (int) $s;
            }
        }
        return null;
    }

    public static function yen(?int $n): string
    {
        return $n === null ? '—' : number_format($n) . '円';
    }

    public static function signedYen(?int $n): string
    {
        if ($n === null) {
            return '—';
        }
        return ($n > 0 ? '+' : ($n < 0 ? '−' : '')) . number_format(abs($n)) . '円';
    }

    /** 修正・再送を示す言葉があるか */
    public static function hasRevisionWords(string ...$texts): bool
    {
        foreach ($texts as $t) {
            $t = \Normalizer::normalize($t, \Normalizer::FORM_KC) ?: $t;
            if (preg_match('/修正|訂正|再送|差し?替え?|差替|再発行|更新版|改訂/u', $t)) {
                return true;
            }
        }
        return false;
    }
}
