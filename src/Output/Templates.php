<?php
declare(strict_types=1);

namespace App\Output;

use App\Config;
use App\Web\UserError;

/**
 * 先方のひな形。管理者が「設定」で置いた物を先に使い、無ければ設定（TPL_*。手元は LINE の保存）の物を読む。
 * 費用報告書だけは月ごとに先方から届く表（全社の行が入っている）で、事務が「提出ファイル」で置き直す
 */
final class Templates
{
    public const LABELS = [
        'kanshinetsu_report' => '関信越 費用報告書（その月の表）',
        'kanshinetsu_week' => '関信越 イベント費用（週の計算）',
        'kanshinetsu_month' => '関信越 実費明細r6（月）',
        'shutoken_month' => '首都圏 交通費等内訳書（月）',
    ];
    public const MAX = 15_000_000;

    public static function path(string $key): string
    {
        $own = self::own($key);
        return is_file($own) ? $own : (string) (Config::get('templates')[$key] ?? '');
    }

    /** @return array{own:bool, ok:bool, at:?int} */
    public static function state(string $key): array
    {
        $own = is_file(self::own($key));
        $p = self::path($key);
        return ['own' => $own, 'ok' => $p !== '' && is_readable($p), 'at' => $own ? (int) filemtime(self::own($key)) : null];
    }

    /** 置いた費用報告書が何月の表か（シート名「費用報告 (11月)」）。分からなければ null */
    public static function month(string $key): ?int
    {
        $p = self::path($key);
        $z = new \ZipArchive();
        if ($p === '' || !is_file($p) || $z->open($p) !== true) {
            return null;
        }
        $wb = (string) $z->getFromName('xl/workbook.xml');
        $z->close();
        return preg_match('/<sheet\b[^>]*name="[^"]*?(\d{1,2})月/u', $wb, $m) ? (int) $m[1] : null;
    }

    public static function put(string $key, string $tmp): void
    {
        if (!isset(self::LABELS[$key])) {
            throw new UserError('ひな形の種類を判別できません');
        }
        $size = (int) @filesize($tmp);
        if ($size <= 0 || $size > self::MAX) {
            throw new UserError('ファイルが空か容量超過です（15MB まで）');
        }
        $z = new \ZipArchive();
        if ($z->open($tmp) !== true || $z->locateName('xl/workbook.xml') === false) {
            throw new UserError('Excel（.xlsx）のファイルではありません');
        }
        $z->close();
        $dir = self::dir();
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('ひな形の置き場を作れません: ' . $dir);
        }
        $to = self::own($key);
        if (!copy($tmp, $to . '.part') || !rename($to . '.part', $to)) {
            throw new \RuntimeException('ひな形を置けません');
        }
        chmod($to, 0600);
    }

    private static function own(string $key): string
    {
        return self::dir() . '/' . $key . '.xlsx';
    }

    private static function dir(): string
    {
        return (string) Config::get('template_dir');
    }
}
