<?php
declare(strict_types=1);

use App\Util\Text;

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function yen(mixed $n): string
{
    return Text::yen($n === null ? null : (int) $n);
}

function syen(mixed $n): string
{
    return Text::signedYen($n === null ? null : (int) $n);
}

/** 2026-11-25 18:32:00 → 11/25 18:32 */
function dt(?string $s): string
{
    if ($s === null || $s === '') {
        return '—';
    }
    $t = strtotime($s);
    if ($t === false) {
        return h($s);
    }
    return date('Y', $t) === date('Y') ? date('n/j H:i', $t) : date('Y/n/j H:i', $t);
}

/** 何分前か。1時間を超えたら時間、1日を超えたら日で */
function ago(int $minutes): string
{
    return $minutes < 60 ? "{$minutes}分前" : ($minutes < 1440 ? intdiv($minutes, 60) . '時間前' : intdiv($minutes, 1440) . '日前');
}

/** 2026-12-31 → 2026/12/31 */
function d(?string $s): string
{
    return $s === null || $s === '' ? '—' : str_replace('-', '/', $s);
}

function csrf_field(): string
{
    return App\Web\View::csrf();
}

/** 差額の表示用のクラス(プラス = 請求が多い) */
function diff_class(mixed $n): string
{
    return $n === null ? '' : ((int) $n > 0 ? 'plus' : ((int) $n < 0 ? 'minus' : ''));
}
