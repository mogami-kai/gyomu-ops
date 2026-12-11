<?php
declare(strict_types=1);

namespace App\Expense;

use App\Db;
use App\Web\UserError;

/** 単発契約（代理店発注）の店：本体に入れず「【名前】首都圏交通費等内訳書」にする。事務が提出ファイルの画面で、月の店×週ごとに選ぶ */
final class Separate
{
    private static ?array $rules = null;

    public static function reset(): void
    {
        self::$rules = null;
    }

    /** @return list<array<string, mixed>> */
    private static function rules(): array
    {
        return self::$rules ??= Db::all('SELECT * FROM separate_stores ORDER BY id');
    }

    /** 別ファイルにする店なら、その【】の名前 */
    public static function label(string $store, string $date): ?string
    {
        $k = Store::key($store);
        foreach (self::rules() as $r) {
            if (str_contains($k, Store::key((string) $r['store'])) && $date >= $r['date_from'] && $date <= $r['date_to']) {
                return (string) $r['label'];
            }
        }
        return null;
    }

    public static function add(string $store, string $label, string $from, string $to): void
    {
        Db::exec('INSERT INTO separate_stores (store, label, date_from, date_to) VALUES (?, ?, ?, ?)', [$store, $label, $from, $to]);
        self::reset();
    }

    /** 前に同じ店で使った名前。無ければ内訳書の店名から末尾の「店」を外した形（「本店」は残す） */
    public static function guess(string $store): string
    {
        $k = Store::key($store);
        foreach (array_reverse(self::rules()) as $r) {
            if (str_contains($k, Store::key((string) $r['store']))) {
                return (string) $r['label'];
            }
        }
        return (string) preg_replace('/(?<!本)店$/u', '', Store::shutoken($store));
    }

    /**
     * その月のフォームの申請（シフトークの人は関信越のイベントなので入らない）を、店×週で1つにした物
     * @return list<array{id: string, store: string, name: string, from: string, to: string, people: int, label: ?string, guess: string}>
     */
    public static function groups(string $ym): array
    {
        $out = [];
        foreach (Week::partsOfMonth($ym) as $period) {
            foreach (Claims::week($period)['lines'] as $l) {
                if ($l['source'] !== 'form') {
                    continue;
                }
                $id = substr(md5(Store::key($l['store']) . '|' . $period), 0, 10);
                $g = $out[$id] ?? ['id' => $id, 'store' => $l['store'], 'name' => Store::shutoken($l['store']), 'from' => $l['start'], 'to' => $l['end'], 'people' => [], 'label' => null];
                $g['from'] = min($g['from'], $l['start']);
                $g['to'] = max($g['to'], $l['end']);
                $g['people'][$l['name']] = true;
                $g['label'] ??= $l['separate'];
                $out[$id] = $g;
            }
        }
        foreach ($out as &$g) {
            $g['people'] = count($g['people']);
            $g['guess'] = $g['label'] ?? self::guess($g['store']);
        }
        unset($g);
        usort($out, fn($a, $b) => [$a['from'], $a['name']] <=> [$b['from'], $b['name']]);
        return $out;
    }

    /**
     * 選んだとおりにする。$pick は groups の id → 【】の名前（別ファイルにしない店は入れない）。変えた数を返す
     * @param array<string, string> $pick
     */
    public static function save(string $ym, array $pick): int
    {
        $groups = self::groups($ym);
        $changed = [];
        foreach ($groups as $g) {
            $want = isset($pick[$g['id']]) ? trim($pick[$g['id']]) : null;
            if ($want !== null && ($want === '' || mb_strlen($want) > 30 || preg_match('/[\\\\\/:*?"<>|【】\x00-\x1f]/u', $want))) {
                throw new UserError('「' . $g['name'] . '」の【】に入れる名前が使えません（30字まで・\\ / : * ? " < > | 【】 は使えない）');
            }
            if ($want !== $g['label']) {
                $changed[] = $g;
            }
        }
        if ($changed === []) {
            return 0;
        }
        // 変える店×期間に重なる決まりを外してから、別ファイルにする店をすべて入れ直す（月まるごとの決まりを外しても、残す店は消えない）
        foreach ($changed as $g) {
            $k = Store::key($g['store']);
            foreach (self::rules() as $r) {
                if (str_contains($k, Store::key((string) $r['store'])) && $r['date_from'] <= $g['to'] && $r['date_to'] >= $g['from']) {
                    Db::exec('DELETE FROM separate_stores WHERE id = ?', [$r['id']]);
                }
            }
        }
        self::reset();
        foreach ($groups as $g) {
            $want = isset($pick[$g['id']]) ? trim($pick[$g['id']]) : null;
            if ($want !== null && self::label($g['store'], $g['from']) !== $want) {
                self::add($g['store'], $want, $g['from'], $g['to']);
            }
        }
        return count($changed);
    }
}
