<?php
declare(strict_types=1);

namespace App\Expense;

use App\Config;

/** 店名：比べる形・エリア・県・屋号・首都圏の内訳書の書き方 */
final class Store
{
    /** 頭の字「群）」を外し、全角半角・空白・×・「Tecc LIFE SELECT」と「TLS」・ヶとが をそろえた形（末尾の「店」も外す） */
    public static function key(string $name): string
    {
        $s = \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
        $s = (string) preg_replace('/^\s*\S\s*\)\s*/u', '', $s);
        $s = mb_strtolower((string) preg_replace('/[\s\x{3000}×]+/u', '', $s));
        $s = str_replace(['tecclifeselect', 'ヶ', 'ケ丘'], ['tls', 'が', 'が丘'], $s);
        return (string) preg_replace('/店$/u', '', $s);
    }

    /** @var array<string,string>|null 事務が選んだ店の地域（表 store_areas：比べる形 → 頭の字） */
    private static ?array $chosen = null;

    /** 頭の字（群・長…）。無ければ事務が選んだ物、それも無ければ店名の字から（設定 store_pref） */
    public static function pref(string $name): ?string
    {
        $s = \Normalizer::normalize(trim($name), \Normalizer::FORM_KC) ?: $name;
        if (preg_match('/^(\S)\s*\)/u', $s, $m) && isset(Config::get('prefix')[$m[1]])) {
            return $m[1];
        }
        if (self::$chosen === null) {
            try {
                self::$chosen = array_column(\App\Db::all('SELECT store_key, pref FROM store_areas'), 'pref', 'store_key');
            } catch (\Throwable) {
                self::$chosen = [];
            }
        }
        if (isset(self::$chosen[self::key($name)])) {
            return self::$chosen[self::key($name)];
        }
        foreach ((array) Config::get('store_pref') as $word => $p) {
            if (str_contains($s, (string) $word)) {
                return (string) $p;
            }
        }
        return null;
    }

    public const UNKNOWN = '地域不明';

    /** 関信越 / 首都圏 / 地域不明（決めつけて首都圏にしない） */
    public static function area(string $name): string
    {
        $p = self::pref($name);
        return $p !== null ? (string) Config::get('prefix')[$p][0] : self::UNKNOWN;
    }

    /** 事務が店の地域を選ぶ（頭の字）。空なら選んだ物を消す */
    public static function choose(string $name, string $pref): void
    {
        if ($pref === '') {
            \App\Db::exec('DELETE FROM store_areas WHERE store_key = ?', [self::key($name)]);
        } else {
            \App\Db::exec('INSERT INTO store_areas (store_key, store, pref) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE store = VALUES(store), pref = VALUES(pref)', [self::key($name), $name, $pref]);
        }
        self::$chosen = null;
    }

    /** 次に読むとき表を読み直す（テスト・取り込みのあと） */
    public static function forget(): void
    {
        self::$chosen = null;
    }

    /** 1日1人あたりの上限（関信越だけ。首都圏は null） */
    public static function cap(string $name): ?int
    {
        $p = self::pref($name);
        if ($p === null || Config::get('prefix')[$p][0] !== '関信越') {
            return null;
        }
        return (int) (Config::get('caps')[Config::get('prefix')[$p][1]] ?? 0) ?: null;
    }

    public static function yago(string $name): string
    {
        $s = \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
        $best = '';
        $pos = PHP_INT_MAX;
        foreach ((array) Config::get('yago') as $y) {
            $i = mb_strpos($s, (string) $y);
            if ($i !== false && $i < $pos) {
                [$best, $pos] = [(string) $y, $i];
            }
        }
        return $best;
    }

    /**
     * 首都圏の内訳書の店名（9月 訂正版の書き方）：空白と×を詰め、Tecc LIFE SELECT は TLS、ヶ は が、最後は「店」。
     * 書き方が決まっている店は設定 shutoken_store_names で上書き
     */
    public static function shutoken(string $name): string
    {
        $map = (array) Config::get('shutoken_store_names');
        if (isset($map[self::key($name)])) {
            return (string) $map[self::key($name)];
        }
        $s = \Normalizer::normalize($name, \Normalizer::FORM_KC) ?: $name;
        $s = (string) preg_replace('/^\s*\S\s*\)\s*/u', '', $s);
        $s = (string) preg_replace('/[\s\x{3000}×]+/u', '', $s);
        $s = str_replace(['TeccLIFESELECT', 'ヶ'], ['TLS', 'が'], $s);
        return str_ends_with($s, '店') ? $s : $s . '店';
    }

    /** 前の内訳書に出てきた書き方か（設定 shutoken_known） */
    public static function knownShutoken(string $name): bool
    {
        return in_array($name, (array) Config::get('shutoken_known'), true);
    }
}
