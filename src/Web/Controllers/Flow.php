<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Expense\Prep as P;
use App\Web\Http;

/** 提出管理の3つのタブ（データ取り込み・提出前整理・提出ファイル）に共通：月・地域と、見出しの数 */
final class Flow
{
    public const AREAS = ['首都圏', '関信越'];

    /** @return array{m:string, months:list<string>, area:string, d:array, sum:array} */
    public static function data(): array
    {
        $months = [];
        for ($i = -1; $i <= 12; $i++) {
            $months[] = date('Y-m', strtotime(date('Y-m-01') . ' ' . ($i < 0 ? '+1' : '-' . $i) . ' month'));
        }
        $m = Http::query('m');
        $m = in_array($m, $months, true) ? $m : date('Y-m');
        $area = in_array(Http::query('area'), self::AREAS, true) ? Http::query('area') : '';
        $d = P::month($m, date('Y-m-d'));
        return ['m' => $m, 'months' => $months, 'area' => $area, 'd' => $d, 'sum' => P::counts($d['entries'], $area)];
    }

    /** タブ・月の切り替えで、月と地域を持ち回る */
    public static function url(string $path, string $m, string $area): string
    {
        return $path . '?m=' . rawurlencode($m) . ($area !== '' ? '&area=' . rawurlencode($area) : '');
    }
}
