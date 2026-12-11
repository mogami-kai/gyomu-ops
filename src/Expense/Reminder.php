<?php
declare(strict_types=1);

namespace App\Expense;

use App\Config;
use App\Db;

/**
 * 催促の文（送るのは人。アプリは文を作るだけ）。LINE で実際に使われている2つの型に合わせる。
 *  フォーム版：「🔥交通費　未入力者🔥」店ごとに人（姓　名（セイ　メイ））、最後に ※Googleフォーム未入力 ／ ※金額相違
 *  シフトーク版：「12月1w　交通費未入力(シフトーク)」地名ごとに @人 と足りない中身
 */
final class Reminder
{
    /** @return array{form:string, shiftalk:string, count_form:int, count_shiftalk:int} */
    public static function make(string $period): array
    {
        $c = Claims::week($period);
        $form = [];
        $st = [];
        $via = [];
        foreach ($c['unsubmitted'] as $u) {
            $where = $u['store'] ?? $u['cells'][0];
            $days = $u['days'];
            if (($co = self::company($u['person_id'])) !== null) {
                $via[$co][] = '・' . $u['name'] . 'さん　' . Store::shutoken($where) . '　' . self::days($days) . '：' . (Store::area($where) === '関信越' ? 'シフトークの交通費が未入力' : '交通費の申請（Googleフォーム）が未入力');
            } elseif (Store::area($where) === '関信越') {
                $st[self::place($where)][] = ['name' => $u['name'], 'pid' => $u['person_id'], 'lines' => []];
            } else {
                $title = $u['store'] !== null ? Store::shutoken($u['store']) : $where;
                $form[$title . '|未入力']['title'] = $title;
                $form[$title . '|未入力']['people'][] = ['name' => $u['name'], 'pid' => $u['person_id'], 'days' => $days, 'extra' => []];
                $form[$title . '|未入力']['days'] = array_merge($form[$title . '|未入力']['days'] ?? [], $days);
                $form[$title . '|未入力']['mark'] = 'Googleフォーム未入力';
            }
        }
        foreach ($c['lines'] as $l) {
            $diff = array_values(array_filter($l['soft'], fn($s) => str_starts_with($s, '金額相違')));
            $oneway = array_values(array_filter($l['soft'], fn($s) => str_starts_with($s, '片道しか無い')));
            $co = self::company($l['person_id']);
            if ($oneway !== [] && $l['source'] === 'shiftalk') {
                if ($co !== null) {
                    $via[$co][] = '・' . $l['name'] . 'さん　' . Store::shutoken($l['store']) . '：シフトークが片道しかない（' . self::days($l['st']['oneway_only']) . '）';
                } else {
                    $st[self::place($l['store'])][] = ['name' => $l['name'], 'pid' => $l['person_id'], 'lines' => ['片道しかない（' . self::days($l['st']['oneway_only']) . '）']];
                }
            }
            if ($diff === []) {
                continue;
            }
            if ($co !== null) {
                $via[$co][] = '・' . $l['name'] . 'さん　' . Store::shutoken($l['store']) . '　' . self::days([$l['start'], $l['end']]) . '：申請の金額が合わない';
                continue;
            }
            $store = $l['area'] === '首都圏' ? Store::shutoken($l['store']) : $l['store'];
            $key = $store . '|金額相違';
            $extra = [];
            if ($l['source'] === 'both') {
                $extra[] = '①フォーム＝' . number_format($l['rail'] + $l['bus']) . '円';
                $extra[] = '②シフトーク＝' . number_format($l['st']['rail'] + $l['st']['bus']) . '円';
            } elseif ($l['oneway'] !== null) {
                $extra[] = '①片道 ' . number_format($l['oneway']) . '円×往復×' . $l['days'] . '日＝' . number_format($l['oneway'] * 2 * $l['days']) . '円';
                $extra[] = '②電車＋バス＝' . number_format($l['rail'] + $l['bus']) . '円';
            }
            $form[$key]['title'] = $store;
            $form[$key]['people'][] = ['name' => $l['name'], 'pid' => $l['person_id'], 'days' => [], 'extra' => $extra];
            for ($d = $l['start']; $d <= $l['end']; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                $form[$key]['days'][] = $d;
            }
            $form[$key]['mark'] = '金額相違';
        }
        // 領収書（11/2「領収書がまだ集まってないので…請求できない」）：申請に宿・タクシー・特急があって写真が無い人
        $rc = [];
        foreach ($c['lines'] as $l) {
            $has = [];
            foreach ($l['receipts'] as $r) {
                $has[Receipts::field($r['kind']) ?? ''] = true;
            }
            $miss = [];
            // 会社が払った宿の領収書は、本人ではなく払った人が出す
            foreach (['own_hotel' => '宿泊費', 'taxi' => 'タクシー', 'express' => '特急など'] as $f => $label) {
                if ($l[$f] > 0 && empty($has[$f === 'own_hotel' ? 'hotel_amt' : $f])) {
                    $miss[] = $label . ' ' . number_format($l[$f]) . '円';
                }
            }
            if ($miss === [] || $l['source'] === 'shiftalk') {
                continue;
            }
            $store = $l['area'] === '首都圏' ? Store::shutoken($l['store']) : $l['store'];
            if (($co = self::company($l['person_id'])) !== null) {
                $via[$co][] = '・' . $l['name'] . 'さん　' . $store . '：領収書がまだ（' . implode('・', $miss) . '）';
                continue;
            }
            $rc[$store]['title'] = $store;
            $rc[$store]['people'][] = ['name' => $l['name'], 'pid' => $l['person_id'], 'days' => [], 'extra' => [implode('・', $miss)]];
            for ($d = $l['start']; $d <= $l['end']; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                $rc[$store]['days'][] = $d;
            }
            $rc[$store]['mark'] = '領収書未提出（「領収書の提出」のフォームで送ってください。宛名は「株式会社フロンチャー」）';
        }
        return [
            'form' => self::formText($form),
            'receipts' => self::formText($rc, '🔥領収書　未提出者🔥'),
            'count_receipts' => array_sum(array_map(fn($g) => count($g['people']), $rc)),
            'shiftalk' => self::shiftalkText($st, $c['week']),
            'count_form' => array_sum(array_map(fn($g) => count($g['people']), $form)),
            'count_shiftalk' => array_sum(array_map('count', $st)),
            'partner' => self::partnerText($period),
            'via' => array_map(fn($items) => self::viaText($items, $period), $via),
        ];
    }

    /** 協力会社の人には直接聞かない（8/5 管理「パートナーは会社経由でしか聞いたらあかん」・9/24）。台帳の会社が TRENDLINKS 以外の人 */
    public static function company(?int $pid): ?string
    {
        $co = $pid !== null ? trim((string) Db::value('SELECT company FROM people WHERE id = ?', [$pid])) : '';
        return $co === '' || strcasecmp(str_replace([' ', '　'], '', $co), 'TRENDLINKS') === 0 ? null : $co;
    }

    private static function viaText(array $items, string $period): string
    {
        return "お世話になっております。TRENDLINKS です。\n" . Week::partLabel($period) . "の交通費で、まだの方がいます。\n"
            . implode("\n", $items) . "\nご本人へお伝えいただけますでしょうか。よろしくお願いいたします。";
    }

    /** 協力会社への宿の頼み方（LINE の決まり：上限の中で自社手配・宛名・稼働の翌週木曜まで・超えたら自社負担） */
    public static function partnerText(string $period): string
    {
        $thu = date('Y-m-d', strtotime(Week::part($period)[3] . ' next thursday'));
        $caps = [];
        foreach ((array) Config::get('caps') as $pref => $yen) {
            $caps[] = $pref . ' ' . number_format((int) $yen) . '円';
        }
        return "お世話になっております。\n" . Week::partLabel($period) . "の宿泊についてのお願いです。\n"
            . "・宿は、1日1人あたりの上限（交通費と宿代の合計）の中で、御社で手配をお願いします（" . implode('・', $caps) . "）。首都圏の宿は1泊 " . number_format((int) Config::get('shutoken_hotel_cap')) . "円までです。\n"
            . "・領収書の宛名は「株式会社フロンチャー」でお願いします。決済画面ではなく、領収書をお願いします。\n"
            . '・領収書は ' . date('n/j', strtotime($thu)) . '（木）までに「領収書の提出（パートナー会社）」のフォームで送ってください。' . "\n"
            . "・上限を超えた分は、御社の負担になります。\nよろしくお願いいたします。";
    }

    /** 差し戻しの文：1行の「止まった所」を本人向けの言い方にして、LINE に貼れる形にする */
    public static function returnText(array $l, string $period): string
    {
        $items = [];
        foreach ($l['stop'] as $s) {
            // 事務の側でやること（台帳で結ぶ・領収書を見て宿を入れる・店の地域を選ぶ・日数や役割を入れる など）は本人に送らない
            if (Prep::office($s)) {
                continue;
            }
            $s = (string) preg_replace(
                ['/^LINE の実施報告に名前が無い日がある（(.+)。休んだか交代か確かめる）$/u', '/^片道しか無い日がある（(.+)。帰りの入力漏れか確かめる）$/u',
                 '/^同じ週・同じ店の申請が (\d+)回ある（.*）$/u', '/^月をまたいでいる（.*）$/u', '/^起点か終点が空$/u',
                 '/^泊数（(\d+)泊）が出た日（(\d+)日）より少ない。.*$/u', '/^二重請求の疑い：宿の領収書は(.+)が払った物なのに、本人も宿泊費 (.+)円を出している（.*）$/u',
                 '/^起点が前の申請（(.+?)〜：(.+?)）と違う（.*$/u'],
                ['$1 は出勤でしたか（実施報告に名前がありません）', '$1 の帰りの入力がありません', '同じ週・同じ店の申請が $1回あります。古い方を消してください',
                 '月をまたいでいます。月ごとに分けて出し直してください', '起点か終点が空です',
                 '$2日出て、泊まったのは $1泊です。途中で家に帰った日があれば、その日を教えてください',
                 'このホテルは$1が払った領収書が届いています。ご自分で払っていなければ、宿泊費を 0 にしてください',
                 '起点が前回（$1〜の $2）と違います。変えた理由を教えてください'],
                $s
            );
            $items[] = '・' . $s;
        }
        if ($items === []) {
            return '';
        }
        $ask = array_filter($items, fn($x) => !str_ends_with($x, '教えてください'));
        $fix = $ask === [] ? 'この LINE に返してください。' : ($l['source'] === 'shiftalk' ? 'シフトークの入力を直してください。' : (!empty($l['old']) ? '新しいフォーム「交通費・宿泊費の申請」で出し直してください（前の分は新しい方に置き換わります）。' : '「交通費・宿泊費の申請」の「回答を編集」から直してください。'));
        if (self::company($l['person_id'] ?? null) !== null) {
            return "お世話になっております。TRENDLINKS です。\n" . $l['name'] . 'さんの ' . Week::partLabel($period) . ' ' . $l['store'] . " の交通費で確認です。\n"
                . implode("\n", $items) . "\n" . $fix . "\nご本人へお伝えいただけますでしょうか。よろしくお願いいたします。";
        }
        return '@' . str_replace([' ', '　'], '', $l['name']) . " \n"
            . Week::partLabel($period) . ' ' . $l['store'] . " の交通費で確認です。\n"
            . implode("\n", $items) . "\n" . $fix . "\nよろしくお願いします。";
    }

    /** 申請なしの人への催促（1人分）。協力会社の人は会社あて */
    public static function missingText(array $u, string $period): string
    {
        $where = (string) ($u['store'] ?? ($u['cells'][0] ?? ''));
        $kan = Store::area($where) === '関信越';
        $what = Week::partLabel($period) . ' ' . Store::shutoken($where) . '（' . self::days($u['days']) . '）の交通費';
        $how = $kan ? 'シフトークの交通費を入力してください。' : '「交通費・宿泊費の申請」のフォームから送ってください。';
        if (self::company($u['person_id'] ?? null) !== null) {
            return "お世話になっております。TRENDLINKS です。\n" . $u['name'] . 'さんの ' . $what . "がまだです。\n" . $how . "\nご本人へお伝えいただけますでしょうか。よろしくお願いいたします。";
        }
        return '@' . str_replace([' ', '　'], '', $u['name']) . " \n" . $what . "の申請がまだです。\n" . $how . "\nよろしくお願いします。";
    }

    private static function formText(array $groups, string $head = '🔥交通費　未入力者🔥'): string
    {
        if ($groups === []) {
            return '';
        }
        $out = ['@All ', $head, ''];
        foreach ($groups as $key => $g) {
            $title = $g['title'] ?? explode('|', (string) $key)[0];
            $out[] = '■' . $title . ($g['days'] ? '　' . self::days($g['days'], 2) : '');
            foreach ($g['people'] as $p) {
                $mine = $p['days'] !== [] && count(array_unique($p['days'])) !== count(array_unique($g['days'])) ? self::days($p['days']) : '';
                $out[] = $mine . self::who($p['name'], $p['pid']);
                foreach ($p['extra'] as $x) {
                    $out[] = $x;
                }
            }
            $out[] = '※' . $g['mark'];
            $out[] = '';
        }
        return rtrim(implode("\n", $out));
    }

    private static function shiftalkText(array $places, string $wk): string
    {
        if ($places === []) {
            return '';
        }
        [, $m, $n] = array_map('intval', explode('-', $wk));
        $out = ["{$m}月{$n}w　交通費未入力(シフトーク)"];
        foreach ($places as $place => $people) {
            $out[] = '■' . $place;
            $circ = ['①', '②', '③', '④', '⑤', '⑥', '⑦', '⑧', '⑨', '⑩'];
            foreach (array_values($people) as $i => $p) {
                $out[] = '@' . str_replace([' ', '　'], '', $p['name']) . ' ';
                $out[] = ($circ[$i] ?? ($i + 1) . '.') . $p['name'];
                foreach ($p['lines'] as $x) {
                    $out[] = $x;
                }
                $out[] = '';
            }
        }
        return rtrim(implode("\n", $out));
    }

    /** 姓　名（セイ　メイ） */
    private static function who(string $name, ?int $pid): string
    {
        $kana = $pid !== null ? (string) Db::value('SELECT kana FROM people WHERE id = ?', [$pid]) : '';
        $n = (string) preg_replace('/[ 　]+/u', '　', trim($name));
        return $n . ($kana !== '' ? '（' . preg_replace('/[ 　]+/u', '　', trim($kana)) . '）' : '');
    }

    /** 日にちの書き方：1〜3日 ／ 2、3日 ／ 5日（店の見出しは 2日続きでも 7〜8日） */
    public static function days(array $dates, int $minRange = 3): string
    {
        $d = array_values(array_unique(array_map(fn($x) => (int) substr((string) $x, 8, 2), array_filter($dates))));
        sort($d);
        if ($d === []) {
            return '';
        }
        if (count($d) >= $minRange && $d[count($d) - 1] - $d[0] === count($d) - 1) {
            return $d[0] . '〜' . $d[count($d) - 1] . '日';
        }
        return implode('、', $d) . '日';
    }

    /** 地名：店名に含む地名（設定 store_pref の字）。無ければ店名 */
    private static function place(string $store): string
    {
        foreach (array_keys((array) Config::get('store_pref')) as $w) {
            if (str_contains(\Normalizer::normalize($store, \Normalizer::FORM_KC) ?: $store, (string) $w)) {
                return (string) $w;
            }
        }
        return Store::shutoken($store);
    }
}
