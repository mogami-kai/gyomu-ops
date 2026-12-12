<?php
declare(strict_types=1);

namespace App\Expense;

use App\Config;
use App\Db;
use App\Forms\FormSpec as F;
use App\People\Ledger;

/**
 * 週の経費：人×店で1行。フォーム（交通費・宿泊費の申請）とシフトーク（関信越）を重ねる。
 *  両方ある → フォームを使う。額が違えば「金額相違」／フォームが無い → シフトークで埋める／どちらも無い → 未提出
 * 案件先がフロンチャーの物だけ。週は開始日のある週（Week）。月をまたぐ週は月で切った側ごと。
 */
final class Claims
{
    /** フォームの答え：会社（自社・協力会社）が取って払った宿。本人には払わず、先方へは事務が入れた額で出す */
    public const CO_HOTEL = '泊まった（会社が取った宿）';
    public const CO_HOTEL_NEW = '泊まった（会社・パートナーが取った）';
    /** 会社の「交通費集計」（旧フォーム）から取り込んだ申請の印（答えの「取得元」）。12月の2回目の提出まで（本人 12/11） */
    public const OLD = '旧様式';

    /**
     * 「新幹線・特急・有料道路など」の内訳。フォームが分けて聞いていればその額、無ければ領収書の種類で分ける。
     * 先方の r6 は 特急（K列・再掲）と 有料道路・駐車場（P列）・走行距離（O列）が別の列
     * @return array{express:int, toll:int, km:int}
     */
    public static function split(array $l): array
    {
        $all = (int) ($l['express'] ?? 0);
        $toll = isset($l['toll']) ? (int) $l['toll']
            : min($all, array_sum(array_map(fn(array $r): int => Receipts::toll((string) $r['kind']) ? (int) $r['amount'] : 0, $l['receipts'] ?? [])));
        return ['express' => $all - $toll, 'toll' => $toll, 'km' => (int) ($l['km'] ?? 0)];
    }

    /**
     * @param string $period 週の期間（2026-12-1 か、月をまたぐ週のもう一方の月の側 2026-12-1@2026-11）
     * @return array{lines:list<array>, unsubmitted:list<array>, week:string, period:string, from:string, to:string}
     */
    public static function week(string $period): array
    {
        [$wk, $ym, $from, $to] = Week::part($period);
        // 行事の週で拾う：金〜月の行事の月曜は前の週（Week::eventKeys）。店ごとに前後1週の稼働日から決める
        [$wf, $wt] = Week::around($period);
        $forms = self::forms($wf, $wt);
        $rows = self::shiftalkRows($wf, $wt);
        $days = [];
        foreach ($forms as $f) {
            for ($d = $f['start']; $d <= $f['end'] && $d <= $wt; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                $days[Store::key($f['store'])][] = $d;
            }
        }
        foreach ($rows as $r) {
            $days[Store::key($r['store'])][] = $r['the_date'];
        }
        $keys = array_map([Week::class, 'eventKeys'], $days);
        $in = fn(string $store, string $d): bool => substr($d, 0, 7) === $ym && ($keys[Store::key($store)][$d] ?? Week::key($d)) === $wk;
        $forms = array_values(array_filter($forms, fn($f) => $in($f['store'], $f['start'])));
        $rows = array_values(array_filter($rows, fn($r) => $in($r['store'], $r['the_date'])));
        foreach ($forms as $f) {
            for ($d = $f['start']; $d <= $f['end'] && $d <= $wt; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                if ($d > $to && $in($f['store'], $d)) {
                    $to = $d;
                }
            }
        }
        $to = max([$to, ...array_column($rows, 'the_date')]);
        $lines = [];
        $groups = [];
        foreach ($forms as $f) {
            $groups[$f['who'] . '|' . Store::key($f['store'])][] = $f;
        }
        $picks = [];
        foreach (Db::all('SELECT * FROM claim_picks WHERE week_key = ?', [$period]) as $r) {
            $picks['p' . $r['person_id'] . '|' . Store::key($r['store'])] = $r['response_id'];
        }
        foreach ($groups as $k => $fs) {
            // 同じ週・同じ店に何回か：新しいフォームを旧フォームより先に、その中で後に送った物
            $rank = fn(array $f): array => [self::fromForm($f)['old'] ? 0 : 1, $f['submitted_at']];
            $use = $fs[0];
            foreach ($fs as $f) {
                if ($rank($f) > $rank($use)) {
                    $use = $f;
                }
            }
            $picked = false;
            foreach ($fs as $f) {
                if (($picks[$k] ?? null) === $f['response_id']) {
                    $use = $f;
                    $picked = true;
                }
            }
            $cands = [];
            if (count($fs) > 1) {
                foreach ($fs as $f) {
                    $x = self::fromForm($f);
                    $cands[] = ['response_id' => $f['response_id'], 'submitted_at' => $f['submitted_at'], 'start' => $x['start'], 'end' => $x['end'], 'days' => $x['days'],
                        'hotel_amt' => $x['hotel_amt'], 'claim' => $x['rail'] + $x['bus'] + $x['taxi'] + $x['express'] + $x['hotel_amt'],
                        'used' => $f['response_id'] === $use['response_id'], 'old' => $x['old']];
                }
            }
            $lines[$k] = self::fromForm($use) + ['dups' => array_values(array_diff(array_column($fs, 'response_id'), [$use['response_id']])), 'picked' => $picked, 'cands' => $cands];
        }
        foreach (self::shiftalk($rows) as $k => $s) {
            if (isset($lines[$k])) {
                $lines[$k] = self::both($lines[$k], $s);
            } else {
                $lines[$k] = self::fromShiftalk($s);
            }
        }
        $marks = [];
        foreach (Db::all('SELECT * FROM expense_marks WHERE week_key = ?', [$period]) as $m) {
            $marks[$m['person_id'] . '|' . Store::key($m['store'])] = $m;
        }
        $fills = [];
        foreach (Db::all('SELECT * FROM claim_fills WHERE week_key = ?', [$period]) as $x) {
            $fills[$x['person_id'] . '|' . Store::key($x['store'])][$x['item']] = $x['value'];
        }
        $hotels = [];
        foreach (Db::all('SELECT * FROM hotels WHERE week_key = ? ORDER BY id', [$period]) as $h) {
            $hotels[$h['person_id'] . '|' . Store::key($h['store'])][] = $h;
        }
        $shiftDays = self::shiftDays($period);
        $named = self::named($wf, $wt, $wk, $ym);
        foreach ($lines as $k => &$l) {
            $l['old'] ??= false;
            $l['key'] = $k;
            $l['week'] = $wk;
            $l['period'] = $period;
            $l['mark'] = $l['person_id'] !== null ? ($marks[$l['person_id'] . '|' . Store::key($l['store'])] ?? null) : null;
            // 承認のあとに本人が出し直した：承認を外し、中身を見直してもらう
            $l['resubmitted'] = null;
            if (($l['mark']['state'] ?? '') === 'done' && ($l['form']['updated_at'] ?? '') > (string) $l['mark']['updated_at']) {
                $l['resubmitted'] = (string) $l['form']['updated_at'];
                $l['mark']['state'] = '';
            }
            $all = $l['person_id'] !== null ? ($hotels[$l['person_id'] . '|' . Store::key($l['store'])] ?? []) : [];
            // 払った人：person＝本人の立替（本人に払う）、company＝会社、partner＝パートナー会社（どちらも本人には払わない。先方へは出す）
            $l['hotels'] = array_values(array_filter($all, fn($h) => $h['paid_by'] === 'person'));
            $l['co_hotels'] = array_values(array_filter($all, fn($h) => $h['paid_by'] !== 'person'));
            $fill = $l['person_id'] !== null ? ($fills[$l['person_id'] . '|' . Store::key($l['store'])] ?? []) : [];
            $l['fill'] = $fill;
            if (($fill['toll'] ?? '') !== '' && empty($l['lean'])) {
                [$l['toll'], $l['toll_from']] = [min((int) $fill['toll'], (int) $l['express']), '事務入力'];
            }
            if ($l['old'] || !empty($l['lean'])) {
                $l = self::fillOld($l, $fill, $shiftDays[$l['who']]['dates'] ?? [], $named[$l['who']]['role'] ?? '');
            }
            if (!empty($l['lean'])) {
                $l = self::leanFare($l);
            }
            if (($l['source'] === 'shiftalk' || $l['old']) && $l['hotels'] !== []) {
                // 関信越はシフトークだけで宿が分からない：事務が領収書から入れた宿をこの行の宿にする（週の表にも 宿.csv で入る）。旧フォームも宿泊費の欄が無い
                $l['hotel'] = true;
                $l['nights'] = array_sum(array_column($l['hotels'], 'nights'));
                $l['hotel_amt'] = array_sum(array_map('intval', array_column($l['hotels'], 'amount')));
            }
            // 宿は本人が払うときも会社が払うときもある（12/11 本人）。先方へは両方を足して出し、本人に払うのは own_hotel だけ
            $l['own_hotel'] = $l['hotel_amt'];
            $l['co_amt'] = array_sum(array_map('intval', array_column($l['co_hotels'], 'amount')));
            $l['pay'] = ['person' => $l['own_hotel'], 'company' => 0, 'partner' => 0];
            foreach ($l['co_hotels'] as $h) {
                $l['pay'][$h['paid_by'] === 'partner' ? 'partner' : 'company'] += (int) $h['amount'];
            }
            $own = $l['hotels'] !== [] ? array_sum(array_column($l['hotels'], 'nights')) : ($l['own_hotel'] > 0 || $l['co_hotels'] === [] ? $l['nights'] : 0);
            if ($l['co_hotels'] !== []) {
                $l['hotel'] = true;
                $l['hotel_amt'] += $l['co_amt'];
            }
            $l['nights'] = $own + array_sum(array_column($l['co_hotels'], 'nights'));
            // 単発契約（代理店発注）の人はシフトークに入らない。シフトークにある人は関信越のイベント（11/21 先方。12/12〜13 の飯田は同じ日に両方ある）
            $l['separate'] = $l['source'] === 'form' ? Separate::label($l['store'], $l['start']) : null;
        }
        unset($l);
        // 関信越も写真をひも付ける：事務が宿を入れるときに見る。r6 の「領収書等貼付」に貼る（10月の本物）
        $receipts = Receipts::forLines($lines);
        $before = self::lastOrigins($from);
        $out = [];
        foreach ($lines as $l) {
            $l['receipts'] = [];
            $l['dup_files'] = [];
            $sha = [];
            foreach ($receipts[$l['key']] ?? [] as $r) {
                if ($r['sha'] !== '' && isset($sha[$r['sha']])) {
                    $l['dup_files'][] = $r;
                    continue;
                }
                $sha[$r['sha']] = true;
                $l['receipts'][] = $r;
            }
            if (!empty($l['hotel_rc']) && $l['hotels'] === []) {
                // 何人分かの1枚は1人分が分からない・同じ日と額の2枚は二重かもしれない：自動では入れない
                $one = [];
                foreach ($l['receipts'] as $r) {
                    if (Receipts::field($r['kind']) === 'hotel_amt' && in_array($r['paid'], ['person', ''], true)) {
                        $l['hotel_shared'] = !empty($l['hotel_shared']) || $r['people'] > 1;
                        if ($r['people'] === 1) {
                            $one[$r['date'] . '|' . $r['amount']] = (int) $r['amount'];
                        }
                    }
                }
                $sum = empty($l['hotel_shared']) ? array_sum($one) : 0;
                if ($sum > 0) {
                    $l['hotel_amt'] = $l['own_hotel'] = $sum;
                    $l['hotel_amt'] += $l['co_amt'];
                    $l['pay']['person'] = $sum;
                    $l['hotel_from'] = '領収書';
                }
            }
            if ($l['old']) {
                // 旧フォームにタクシー・特急の欄は無い：届いた領収書の額を使う
                foreach (['taxi', 'express'] as $f) {
                    $sum = array_sum(array_map(fn($r) => Receipts::field($r['kind']) === $f ? (int) $r['amount'] : 0, $l['receipts']));
                    if ($sum > 0) {
                        $l[$f] = $sum;
                        $l[$f . '_from'] = '領収書';
                    }
                }
            }
            $l['prev_origin'] = $l['person_id'] !== null ? ($before[$l['person_id']] ?? null) : null;
            $out[] = self::judge(self::override($l), $shiftDays[$l['who']] ?? []);
        }
        usort($out, fn($a, $b) => [$a['area'] === '関信越' ? 0 : 1, Store::key($a['store']), self::roleOrder($a['role']), $a['name']]
            <=> [$b['area'] === '関信越' ? 0 : 1, Store::key($b['store']), self::roleOrder($b['role']), $b['name']]);
        $have = array_flip(array_column($out, 'who'));
        // 総合シフトのマス（店の呼び名）→ 店名：同じ週にそのマスに入っていて、申請のある人の店から覚える
        $cellStore = [];
        foreach ($out as $l) {
            foreach (array_keys($shiftDays[$l['who']]['cells'] ?? []) as $cell) {
                $cellStore[$cell][$l['store']] = ($cellStore[$cell][$l['store']] ?? 0) + 1;
            }
        }
        $unsub = [];
        foreach ($shiftDays as $who => $days) {
            if (!isset($have[$who]) && $days['dates'] !== []) {
                $cells = array_keys($days['cells']);
                $store = null;
                if (isset($cellStore[$cells[0]])) {
                    arsort($cellStore[$cells[0]]);
                    $store = (string) array_key_first($cellStore[$cells[0]]);
                }
                $unsub[] = ['who' => $who, 'name' => $days['name'], 'person_id' => $days['person_id'], 'days' => $days['dates'], 'cells' => $cells, 'store' => $store, 'from' => ['シフト']];
            }
        }
        // フロンチャーのグループの最新のネーム：入っているのに申請が無い人
        $at = [];
        foreach ($unsub as $i => $u) {
            $at[$u['who']] = $i;
        }
        foreach ($named as $who => $n) {
            if (isset($have[$who])) {
                continue;
            }
            if (isset($at[$who])) {
                $unsub[$at[$who]]['from'][] = 'ネーム';
                $unsub[$at[$who]]['store'] = $n['store'];
                continue;
            }
            $unsub[] = ['who' => $who, 'name' => $n['name'], 'person_id' => $n['person_id'], 'days' => $n['dates'], 'cells' => [], 'store' => $n['store'], 'from' => ['ネーム']];
        }
        return ['lines' => $out, 'unsubmitted' => $unsub, 'week' => $wk, 'period' => $period, 'from' => $from, 'to' => $to, 'st_rows' => $rows];
    }

    /** 店の中の並び：ディレクターが先 */
    public static function roleOrder(string $role): int
    {
        foreach (['ディレクター' => 0, 'クローザー' => 1, 'キャッチ' => 2] as $r => $i) {
            if (str_contains($role, $r)) {
                return $i;
            }
        }
        return 3;
    }

    private static function topRole(array $roles): string
    {
        if ($roles === []) {
            return '';
        }
        $c = array_count_values(array_values($roles));
        arsort($c);
        return (string) array_key_first($c);
    }

    /** ネームでこの期間に入っている人（店ごとの行事の週で決める） @return array<string, array{name:string, person_id:?int, dates:list<string>, store:string}> */
    private static function named(string $wf, string $wt, string $wk, string $ym): array
    {
        $rows = \App\Import\LineNames::between($wf, $wt, 'frontier');
        $byStore = [];
        foreach ($rows as $r) {
            $byStore[$r['store']][] = $r['the_date'];
        }
        $keys = array_map([Week::class, 'eventKeys'], $byStore);
        $out = [];
        foreach ($rows as $r) {
            $d = $r['the_date'];
            if (substr($d, 0, 7) !== $ym || ($keys[$r['store']][$d] ?? Week::key($d)) !== $wk) {
                continue;
            }
            $pid = $r['person_id'] ?? Ledger::byName($r['raw_name']);
            $who = self::who($pid, $r['raw_name']);
            $out[$who] ??= ['name' => $r['raw_name'], 'person_id' => $pid, 'dates' => [], 'store' => $r['store'], 'role' => ''];
            $out[$who]['dates'][] = $d;
            $out[$who]['role'] = ['DL' => 'ディレクター', 'CL' => 'クローザー'][$r['role']] ?? $out[$who]['role'];
        }
        foreach ($out as &$o) {
            $o['dates'] = array_values(array_unique($o['dates']));
            sort($o['dates']);
        }
        return $out;
    }

    private static function who(?int $pid, string $name): string
    {
        return $pid !== null ? 'p' . $pid : 'n:' . Ledger::key($name);
    }

    /** その期間に始まる交通費の申請（フロンチャーの物） */
    private static function forms(string $from, string $to): array
    {
        $out = [];
        foreach (Db::all("SELECT f.*, p.name AS pname FROM form_responses f LEFT JOIN people p ON p.id = f.person_id WHERE f.form = 'travel' ORDER BY f.submitted_at") as $r) {
            $a = json_decode((string) $r['answers'], true) ?: [];
            $start = F::date($a['稼働開始日'] ?? '');
            $client = F::text($a['案件先'] ?? '');
            if ($start === null || $start < $from || $start > $to || ($client !== '' && $client !== 'フロンチャー')) {
                continue;
            }
            $pid = $r['person_id'] === null ? null : (int) $r['person_id'];
            $out[] = ['response_id' => $r['response_id'], 'submitted_at' => $r['submitted_at'], 'person_id' => $pid, 'name' => $r['pname'] ?? $r['raw_name'],
                'who' => self::who($pid, $r['raw_name']), 'store' => F::storeOf($a), 'start' => $start, 'end' => F::date($a['稼働終了日'] ?? '') ?? $start, 'a' => $a, 'updated_at' => (string) $r['updated_at']];
        }
        return $out;
    }

    /** @return array<int, array{origin:string, start:string}> 人ごとに、この週より前の最後の申請の起点 */
    private static function lastOrigins(string $from): array
    {
        $out = [];
        foreach (Db::all("SELECT person_id, answers FROM form_responses WHERE form = 'travel' AND person_id IS NOT NULL ORDER BY submitted_at") as $r) {
            $a = json_decode((string) $r['answers'], true) ?: [];
            $start = F::date($a['稼働開始日'] ?? '');
            $origin = F::text($a['起点（自宅の最寄り駅）'] ?? '');
            if ($start !== null && $start < $from && $origin !== '' && $start >= ($out[(int) $r['person_id']]['start'] ?? '')) {
                $out[(int) $r['person_id']] = ['origin' => $origin, 'start' => $start];
            }
        }
        return $out;
    }

    private static function fromForm(array $f): array
    {
        $a = $f['a'];
        $choice = F::text($a['ホテルに泊まりましたか'] ?? '');
        $co = $choice === self::CO_HOTEL || $choice === self::CO_HOTEL_NEW;
        $hotel = str_starts_with($choice, '泊まった');
        // 新しいフォーム（1月分から）：電車とバスの片道を聞き、合計・日数・役割は聞かない（アプリが埋める）
        $lean = array_key_exists('電車の片道', $a) || array_key_exists('バスの片道', $a);
        $r1 = F::int($a['電車の片道'] ?? '');
        $b1 = F::int($a['バスの片道'] ?? '');
        $toll = F::int($a['有料道路・駐車場の合計'] ?? '') ?? 0;
        return [
            'who' => $f['who'], 'person_id' => $f['person_id'], 'name' => $f['name'], 'store' => $f['store'], 'source' => 'form', 'form' => $f, 'st' => null,
            'start' => $f['start'], 'end' => $f['end'], 'days' => $lean ? 0 : (F::int($a['出勤した日数'] ?? '') ?? 0),
            'origin' => F::text($a['起点（自宅の最寄り駅）'] ?? ''), 'dest' => F::text($a['終点（店の最寄り駅）'] ?? ''),
            'oneway' => $lean ? ($r1 === null && $b1 === null ? null : ($r1 ?? 0) + ($b1 ?? 0)) : F::int($a['片道の運賃（電車＋バス）'] ?? ''),
            'rail' => $lean ? 0 : (F::int($a['電車の合計'] ?? '') ?? 0), 'bus' => $lean ? 0 : (F::int($a['バスの合計'] ?? '') ?? 0),
            'taxi' => F::int($a['タクシーの合計'] ?? '') ?? 0,
            'express' => $lean ? (F::int($a['特急・新幹線の合計'] ?? '') ?? 0) + $toll : (F::int($a['新幹線・特急・有料道路などの合計'] ?? '') ?? 0),
            'lean' => $lean, 'oneway_rail' => $r1 ?? 0, 'oneway_bus' => $b1 ?? 0, 'hotel_fare' => F::int($a['ホテルと店の間の片道運賃'] ?? '') ?? 0,
            'toll' => $lean ? $toll : null, 'km' => $lean ? (F::int($a['車で走った距離（km）'] ?? '') ?? 0) : 0,
            'hotel' => $hotel, 'nights' => $hotel ? (F::int($a['泊数'] ?? '') ?? 0) : 0, 'hotel_amt' => $hotel && !$co ? (F::int($a['宿泊費の合計'] ?? '') ?? 0) : 0,
            'co_hotel' => $co, 'hotel_station' => F::text($a['ホテルの最寄り駅'] ?? ''), 'note' => F::text($a['備考'] ?? ''),
            'role' => F::text($a['役割'] ?? ''), 'move' => $hotel ? self::hours(F::text($a['自宅から店までの移動時間（片道）'] ?? '')) : '',
            'move_raw' => F::text($a['自宅から店までの移動時間（片道）'] ?? ''),
            // 3フォーム版（12/12）は宿泊費を聞かない：自分で払った宿は領収書の額を使う
            'hotel_rc' => $hotel && !$co && F::text($a['宿泊費の合計'] ?? '') === '',
            'old' => F::text($a['取得元'] ?? '') === self::OLD,
        ];
    }

    /**
     * 旧フォーム（会社の「交通費集計」）と新しいフォーム（1月分から）で聞いていない項目を補う。
     *  出勤日数：事務入力 → シフト表（LINE の実施報告で休み・交代を直した日。申請の期間に入っている日）→ シフトーク → 運賃から逆算（旧フォームで、片道×往復で割り切れるとき）
     *  役割：シフトーク → LINE のネーム（DL/CL）→ 事務入力。新しいフォームは事務入力を一番に
     *  移動時間：事務入力。宿：事務が領収書から入れた物（ほとんどは会社が払った宿）
     */
    private static function fillOld(array $l, array $fill, array $shiftDates, string $namedRole = ''): array
    {
        $in = array_values(array_filter($shiftDates, fn($d) => $d >= $l['start'] && $d <= $l['end']));
        $fare = $l['rail'] + $l['bus'];
        if ((int) ($fill['days'] ?? 0) > 0) {
            [$l['days'], $l['days_from']] = [(int) $fill['days'], '事務入力'];
        } elseif ($in !== []) {
            [$l['days'], $l['days_from']] = [count($in), 'シフト表'];
        } elseif ($l['st'] !== null && $l['st']['dates'] !== []) {
            [$l['days'], $l['days_from']] = [count($l['st']['dates']), 'シフトーク'];
        } elseif (!$l['hotel'] && $l['oneway'] > 0 && $fare > 0 && $fare % ($l['oneway'] * 2) === 0) {
            [$l['days'], $l['days_from']] = [intdiv($fare, $l['oneway'] * 2), '運賃から逆算'];
        }
        if ($l['role'] !== '' && $l['source'] === 'both') {
            $l['role_from'] = 'シフトーク';
            if ($namedRole !== '' && $namedRole !== $l['role'] && ($fill['role'] ?? '') === '') {
                $l['role_conflict'] = $namedRole;
            }
        }
        if ((int) ($fill['trips'] ?? 0) > 0) {
            [$l['trips'], $l['trips_from']] = [(int) $fill['trips'], '事務入力'];
        }
        if (($fill['role'] ?? '') !== '' && ($l['role'] === '' || !empty($l['lean']))) {
            [$l['role'], $l['role_from']] = [$fill['role'], '事務入力'];
        } elseif ($l['role'] === '' && $namedRole !== '') {
            [$l['role'], $l['role_from']] = [$namedRole, 'ネーム'];
        }
        if (($fill['move'] ?? '') !== '') {
            [$l['move'], $l['move_raw'], $l['move_from']] = [self::hours($fill['move']), $fill['move'], '事務入力'];
        }
        return $l;
    }

    /**
     * 新しいフォームの電車・バス：片道から出す。日帰りは片道×往復×日数。
     * 宿泊有りは1往復（首都圏の決まり。関信越はホテル⇄店の往復を泊数ぶん足す。首都圏は内訳書の別の欄）
     */
    private static function leanFare(array $l): array
    {
        $trips = $l['hotel'] ? (int) ($l['trips'] ?? 1) : $l['days'];
        $l['rail'] = $l['oneway_rail'] * 2 * $trips;
        $l['bus'] = $l['oneway_bus'] * 2 * $trips;
        if ($l['hotel'] && Store::area($l['store']) !== '首都圏') {
            $l['rail'] += $l['hotel_fare'] * 2 * ($l['nights'] > 0 ? $l['nights'] : max(0, $l['days'] - 1));
        }
        $l['fare_from'] = '片道から計算';
        if ($l['source'] === 'both') {
            $l['form_fare'] = $l['rail'] + $l['bus'];
            $l['form_days'] = $l['days'];
        }
        return $l;
    }

    /** 一覧の編集で事務が入れた数（日数・運賃・宿）。申請の値より先に使う */
    public const EDIT = ['days' => '出勤日数', 'rail' => '電車', 'bus' => 'バス', 'taxi' => 'タクシー', 'express' => '特急・有料道路', 'nights' => '泊数', 'hotel_amt' => '宿泊費'];

    private static function override(array $l): array
    {
        $f = $l['fill'] ?? [];
        foreach (['days', 'rail', 'bus', 'taxi', 'express'] as $k) {
            if (($f[$k] ?? '') !== '' && ($k !== 'days' || $l['source'] !== 'shiftalk')) {
                [$l[$k], $l[$k . '_from']] = [(int) $f[$k], '事務入力'];
            }
        }
        if (isset($l['toll']) && $l['toll'] !== null) {
            $l['toll'] = min((int) $l['toll'], (int) $l['express']);
        }
        foreach (['origin', 'dest'] as $k) {
            if (($f[$k] ?? '') !== '') {
                $l[$k] = (string) $f[$k];
            }
        }
        if (($f['nights'] ?? '') !== '') {
            $l['nights'] = (int) $f['nights'];
        }
        if (($f['hotel_amt'] ?? '') !== '') {
            $total = (int) $f['hotel_amt'];
            $l['hotel_amt'] = $total;
            $l['own_hotel'] = max(0, $total - (int) $l['co_amt']);
            $l['pay']['person'] = $l['own_hotel'];
            $l['hotel'] = $l['hotel'] || $total > 0;
            $l['hotel_from'] = '事務入力';
        }
        return $l;
    }

    /** 事務が前に入れた値（役割など）。同じ人の次の週に先に出す */
    public static function lastFill(int $pid, string $item): string
    {
        return (string) (Db::value('SELECT value FROM claim_fills WHERE person_id = ? AND item = ? ORDER BY updated_at DESC LIMIT 1', [$pid, $item]) ?? '');
    }

    /** 移動時間を内訳書の書き方（1.5h）に。読めなければ空 */
    public static function hours(string $s): string
    {
        $s = \Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s;
        $s = str_replace([' ', '　'], '', $s);
        if (preg_match('/^(\d+(?:\.\d+)?)(?:h|時間)?$/u', $s, $m)) {
            $h = (float) $m[1];
        } elseif ($s !== '' && preg_match('/^(?:(\d+)時間)?(?:(\d+)分)?$/u', $s, $m)) {
            $h = (int) ($m[1] ?? 0) + (int) ($m[2] ?? 0) / 60;
        } else {
            return '';
        }
        $h = round($h * 4) / 4;
        return ($h == floor($h) ? (string) (int) $h : rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.')) . 'h';
    }

    private static function shiftalkRows(string $from, string $to): array
    {
        return Db::all("SELECT s.*, p.name AS pname FROM shiftalk_rows s LEFT JOIN people p ON p.id = s.person_id WHERE s.current = 1 AND s.the_date BETWEEN ? AND ? ORDER BY s.the_date, s.id", [$from, $to]);
    }

    /** シフトークの今の行を、人×店にまとめる（関信越だけ） */
    private static function shiftalk(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (Store::area($r['store']) === '首都圏') {
                continue;
            }
            $pid = $r['person_id'] === null ? null : (int) $r['person_id'];
            $k = self::who($pid, $r['raw_name']) . '|' . Store::key($r['store']);
            $d = json_decode((string) $r['data'], true) ?: [];
            $s = $out[$k] ?? ['who' => self::who($pid, $r['raw_name']), 'person_id' => $pid, 'name' => $r['pname'] ?? $r['raw_name'], 'store' => $r['store'],
                'dates' => [], 'roles' => [], 'rail' => 0, 'bus' => 0, 'taxi' => 0, 'express' => 0, 'other' => 0, 'legs' => [], 'notes' => []];
            $s['dates'][$r['the_date']] = true;
            if (($d['職種名'] ?? '') !== '') {
                $s['roles'][$r['the_date']] = $d['職種名'];
            }
            $amt = (int) $r['amount'];
            if ($r['kind'] === '交通費') {
                $how = $d['交通手段'] ?? '';
                $s[self::mode($how)] += $amt;
                $s['legs'][] = [$r['the_date'], $how, $d['出発駅'] ?? '', $d['到着駅'] ?? '', $d['往復/片道'] ?? '', $amt];
            } else {
                $desc = trim(($d['経費種別'] ?? '') . ' ' . ($d['摘要(説明)'] ?? ''));
                str_contains($desc, 'タクシー') ? $s['taxi'] += $amt : $s['other'] += $amt;
                $s['notes'][] = date('n/j', strtotime($r['the_date'])) . ' ' . $desc . ' ' . number_format($amt);
            }
            $out[$k] = $s;
        }
        foreach ($out as &$s) {
            $by = [];
            foreach ($s['legs'] as $leg) {
                if ($leg[1] !== 'タクシー') {
                    $by[$leg[0]][] = $leg[4];
                }
            }
            $s['oneway_only'] = array_keys(array_filter($by, fn(array $w) => count($w) === 1 && $w[0] === '片道'));
        }
        unset($s);
        return $out;
    }

    /**
     * 同じ人・週・店にフォームとシフトーク（関信越）：フォームを使い、重なる日だけ置き換える。
     *  フォームに交通費が無い（宿だけ）→ 交通費はシフトーク
     *  フォームの期間に無い日 → その日のシフトークの交通費を足す
     * 金額相違と日数はフォームの期間の中だけで比べる（judge）
     */
    private static function both(array $l, array $s): array
    {
        $l['st'] = $s;
        $l['source'] = 'both';
        $l['store'] = $s['store'];
        if ($l['role'] === '') {
            $l['role'] = self::topRole($s['roles']);
        }
        [$from, $to] = [$l['start'], $l['end']];
        $in = fn(string $d): bool => $d >= $from && $d <= $to;
        $part = ['in' => ['rail' => 0, 'bus' => 0, 'taxi' => 0, 'express' => 0], 'out' => ['rail' => 0, 'bus' => 0, 'taxi' => 0, 'express' => 0]];
        foreach ($s['legs'] as $g) {
            $part[$in($g[0]) ? 'in' : 'out'][self::mode($g[1])] += (int) $g[5];
        }
        $dates = array_keys($s['dates']);
        $l['form_fare'] = $l['rail'] + $l['bus'];
        $l['form_days'] = $l['days'];
        $l['st_in'] = $part['in'];
        $l['st_in_days'] = count(array_filter($dates, $in));
        if (empty($l['lean']) && $l['rail'] + $l['bus'] + $l['taxi'] + $l['express'] === 0 && $s['rail'] + $s['bus'] + $s['taxi'] + $s['express'] > 0) {
            [$l['rail'], $l['bus'], $l['taxi'], $l['express']] = [$s['rail'], $s['bus'], $s['taxi'], $s['express']];
            $l['toll'] ??= 0;
            $l['days'] = max($l['days'], count($dates));
            [$l['start'], $l['end']] = [min($from, min($dates)), max($to, max($dates))];
            if ($l['origin'] === '' && ($s['legs'][0] ?? null) !== null) {
                [$l['origin'], $l['dest']] = [$s['legs'][0][2], $s['legs'][0][3]];
            }
            $l['fare_from'] = 'シフトーク';
            $l['merge'] = 'フォームは宿泊費だけ。交通費はシフトークの分を使った';
            return $l;
        }
        $out = array_values(array_filter($dates, fn($d) => !$in($d)));
        if ($out !== []) {
            if ($l['express'] === 0 && $part['out']['express'] > 0) {
                $l['toll'] ??= 0;
            }
            foreach ($part['out'] as $f => $v) {
                $l[$f] += $v;
            }
            $l['days'] += count($out);
            [$l['start'], $l['end']] = [min($from, min($out)), max($to, max($out))];
            $l['merge'] = sprintf('フォームの期間に無い日（%s）は、シフトークの交通費 %s円を足した', implode('・', array_map(fn($d) => date('n/j', strtotime($d)), $out)), number_format(array_sum($part['out'])));
        }
        return $l;
    }

    /** シフトークの交通手段 → 申請の欄（「新幹線／特急」は特急等。r6 の K列・再掲に出すため） */
    private static function mode(string $how): string
    {
        return match (true) {
            $how === 'バス' => 'bus',
            $how === 'タクシー' => 'taxi',
            str_contains($how, '新幹線') || str_contains($how, '特急') => 'express',
            default => 'rail',
        };
    }

    private static function fromShiftalk(array $s): array
    {
        $dates = array_keys($s['dates']);
        $first = $s['legs'][0] ?? null;
        return [
            'who' => $s['who'], 'person_id' => $s['person_id'], 'name' => $s['name'], 'store' => $s['store'], 'source' => 'shiftalk', 'form' => null, 'st' => $s,
            'start' => min($dates), 'end' => max($dates), 'days' => count($dates), 'origin' => $first[2] ?? '', 'dest' => $first[3] ?? '', 'oneway' => null,
            'rail' => $s['rail'], 'bus' => $s['bus'], 'taxi' => $s['taxi'], 'express' => $s['express'], 'toll' => 0, 'hotel' => false, 'nights' => 0, 'hotel_amt' => 0,
            'co_hotel' => false, 'hotel_station' => '', 'note' => implode('／', $s['notes']), 'dups' => [], 'picked' => false, 'cands' => [],
            'role' => self::topRole($s['roles']), 'move' => '', 'move_raw' => '',
        ];
    }

    /** 総合シフトで、その期間に店に入っている人（調整中は除く）。週は申請と同じ行事の週（マスごと） */
    private static function shiftDays(string $period): array
    {
        [$wk, $ym] = Week::part($period);
        [$wf, $wt] = Week::around($period);
        $out = [];
        $att = Attendance::compare($wf, $wt);
        $rows = Db::all("SELECT e.*, p.name AS pname FROM shift_entries e LEFT JOIN people p ON p.id = e.person_id WHERE e.current = 1 AND e.status = 'ok' AND e.the_date BETWEEN ? AND ? ORDER BY e.the_date", [$wf, $wt]);
        $days = [];
        foreach ($rows as $r) {
            $days[(string) $r['cell']][] = $r['the_date'];
        }
        $keys = array_map([Week::class, 'eventKeys'], $days);
        $in = fn(string $cell, string $d): bool => substr($d, 0, 7) === $ym && ($keys[$cell][$d] ?? Week::key($d)) === $wk;
        foreach ($rows as $r) {
            if (!$in((string) $r['cell'], $r['the_date'])) {
                continue;
            }
            $pid = $r['person_id'] === null ? null : (int) $r['person_id'];
            $who = self::who($pid, $r['raw_name']);
            $out[$who] ??= ['name' => $r['pname'] ?? $r['raw_name'], 'person_id' => $pid, 'dates' => [], 'cells' => [], 'absent' => [], 'swapped_in' => [], 'unreported' => []];
            if (isset($att['absent'][(int) $r['id']])) {
                $out[$who]['absent'][] = $r['the_date'];
                continue;
            }
            if (!isset($att['cells'][$r['the_date']][$r['cell']])) {
                $out[$who]['unreported'][] = $r['the_date'];
            }
            $out[$who]['dates'][] = $r['the_date'];
            $out[$who]['cells'][$r['cell']] = true;
        }
        foreach ($att['extra'] as $x) {
            if ($x['person_id'] === null || !$in((string) $x['cell'], $x['date'])) {
                continue;
            }
            $who = self::who($x['person_id'], (string) $x['pname']);
            $out[$who] ??= ['name' => $x['pname'], 'person_id' => $x['person_id'], 'dates' => [], 'cells' => [], 'absent' => [], 'swapped_in' => [], 'unreported' => []];
            if (!in_array($x['date'], $out[$who]['dates'], true)) {
                $out[$who]['dates'][] = $x['date'];
                $out[$who]['swapped_in'][] = $x['date'];
            }
            $out[$who]['cells'][$x['cell']] = true;
        }
        foreach ($out as $who => $d) {
            sort($out[$who]['dates']);
        }
        return $out;
    }

    /**
     * 札と理由をつける。
     *  hard … 直すまでファイルを出さない（台帳の誰か決まらない・起点終点が空・月またぎ・宿の領収書の額が違う など）
     *  soft … 人が見て「確かめた」にすれば通す（金額相違・重複・役割や移動時間の空 など）
     *  stop … hard と soft を合わせた物（ファイルを作るときに止まる理由）
     */
    private static function judge(array $l, array $shift): array
    {
        $l['area'] = Store::area($l['store']);
        $l['cap_day'] = Store::cap($l['store']);
        $l['claim'] = $l['rail'] + $l['bus'] + $l['taxi'] + $l['express'] + (int) ($l['km'] ?? 0) * 18 + $l['hotel_amt'] + ($l['source'] === 'shiftalk' ? (int) ($l['st']['other'] ?? 0) : 0);
        $l['limit'] = $l['cap_day'] !== null ? $l['cap_day'] * max(1, $l['days']) : null;
        $tags = [];
        $why = [];
        $hard = [];
        $soft = [];
        if ($l['person_id'] === null) {
            $hard[] = '名前「' . $l['name'] . '」が台帳の誰か決まっていない（氏名照合で照合する）';
        }
        if ($l['area'] === Store::UNKNOWN) {
            $hard[] = '店舗「' . $l['store'] . '」の地域が分からない（首都圏か関信越かを選ぶ。決まるまでどのファイルにも入らない）';
        }
        if ($l['source'] === 'shiftalk') {
            $tags[] = 'filled';
            $why[] = 'フォームが無いので、シフトークの入力で埋めた';
        }
        if ($l['source'] === 'both' && ($l['fare_from'] ?? '') === 'シフトーク') {
            $why[] = $l['merge'];
        } elseif ($l['source'] === 'both') {
            $a = $l['form_fare'];
            $b = $l['st_in']['rail'] + $l['st_in']['bus'];
            if ($a !== $b) {
                $soft[] = sprintf('金額相違：フォームとシフトークで電車＋バスが違う（フォーム %s ／ シフトーク %s・差 %s円。フォームの額を使っている）', number_format($a), number_format($b), number_format(abs($a - $b)));
            } else {
                $why[] = 'フォームとシフトークの両方にあり、フォームを使った（額は同じ）';
            }
            if (isset($l['merge'])) {
                $why[] = $l['merge'];
            }
            if ($l['st_in_days'] > $l['form_days']) {
                $tags[] = 'short';
                $soft[] = sprintf('%d日分不足（シフトークでは %d日、申請は %d日。足りない日を本人に確かめる）', $l['st_in_days'] - $l['form_days'], $l['st_in_days'], $l['form_days']);
            }
        }
        if ($l['source'] === 'shiftalk' && ($l['st']['oneway_only'] ?? []) !== [] && $l['hotels'] === []) {
            $soft[] = '片道しか無い日がある（' . implode('・', array_map(fn($d) => date('n/j', strtotime($d)), $l['st']['oneway_only'])) . '。帰りの入力漏れか確かめる。泊まったなら、行を開いて宿を入れる）';
        }
        if ($l['dups'] !== [] && $l['picked']) {
            $why[] = sprintf('同じ週・同じ店の申請が %d回。選んだ %s 送信の物を使う', count($l['dups']) + 1, date('n/j G:i', strtotime($l['form']['submitted_at'])));
        } elseif ($l['dups'] !== [] && !$l['old'] && array_filter($l['cands'], fn($c) => !$c['used'] && !$c['old']) === []) {
            $why[] = '旧フォームでも出している（新しいフォームの方を使う）';
        } elseif ($l['dups'] !== []) {
            $soft[] = '同じ週・同じ店の申請が ' . (count($l['dups']) + 1) . '回ある（いちばん新しい物を使った。下の一覧で使う物を選ぶ）';
        }
        if ($l['source'] !== 'shiftalk') {
            if ($l['origin'] === '' || $l['dest'] === '') {
                $hard[] = '起点か終点が空';
            }
            if (substr($l['start'], 0, 7) !== substr($l['end'], 0, 7) && $l['area'] === '首都圏' && $l['separate'] === null) {
                // 10/31 先方「首都圏は一括(領収書の日付が10/31以前)でOK」。関信越は分ける
                $why[] = '月をまたぐが、首都圏は始めの月に一括（宿の領収書の日付が月末より後なら翌月に回す）';
            } elseif (substr($l['start'], 0, 7) !== substr($l['end'], 0, 7)) {
                $hard[] = '月をまたいでいる（月ごとに分けて出し直してもらう）';
            }
            if ($l['end'] < $l['start']) {
                $hard[] = '終了日が開始日より前';
            }
            if ($l['hotel'] && !$l['hotel_amt'] && !$l['co_hotel']) {
                $hard[] = $l['old'] ? '宿泊費がまだ（旧フォームに欄が無い。宿の領収書を見て、行を開いて入れる。ほとんどは会社が払った宿）'
                    : (!empty($l['hotel_shared']) ? '宿泊費がまだ（宿の領収書が何人分かまとめた1枚。1人分の額を、行を開いて入れる）'
                    : (!empty($l['hotel_rc']) ? '宿泊費がまだ（フォームでは聞かない。宿の領収書が届けばその額が入る）' : '泊まったのに宿泊費が 0（会社が取った宿なら「' . self::CO_HOTEL . '」を選ぶ）'));
            }
            if ($l['co_hotel'] && $l['co_hotels'] === []) {
                $soft[] = sprintf('会社が取った宿の額がまだ（%d泊。領収書を見て、行を開いて入れる。ほかの人の行にまとめたなら確認済みにする）', $l['nights']);
            }
            if ($l['days'] < 1) {
                $hard[] = $l['old'] ? '出勤した日数が分からない（旧フォームに欄が無く、シフト表にも無い。行を開いて入れる）'
                    : (!empty($l['lean']) ? '出勤した日数が分からない（シフト表・実施報告・シフトークに無い。行を開いて入れる）' : '出勤した日数が 0');
            }
            $fare = $l['rail'] + $l['bus'];
            if ($l['oneway'] !== null && $l['days'] > 0 && empty($l['lean'])) {
                if (!$l['hotel'] && $fare !== $l['oneway'] * 2 * $l['days']) {
                    $soft[] = sprintf('金額相違：片道 %s×往復×%d日＝%s と、電車＋バスの合計 %s が違う', number_format($l['oneway']), $l['days'], number_format($l['oneway'] * 2 * $l['days']), number_format($fare));
                }
                if ($l['hotel'] && $l['area'] === '首都圏' && $fare !== $l['oneway'] * 2) {
                    $soft[] = sprintf('首都圏の宿泊有りは1往復だけ（片道 %s×2＝%s）。申請の電車＋バスは %s', number_format($l['oneway']), number_format($l['oneway'] * 2), number_format($fare));
                }
            }
            if ($l['role'] === '' && $l['area'] === '関信越') {
                $soft[] = $l['old'] ? '役割が空（旧フォームに欄が無い。週の表の人数に要る。行を開いて入れる）'
                    : (!empty($l['lean']) ? '役割が分からない（ネーム・シフトークに無い。週の表の人数に要る。行を開いて入れる）' : '役割が空（週の表の人数に要る）');
            }
            if ($l['hotel'] && $l['area'] === '首都圏' && $l['move'] === '') {
                $soft[] = $l['old'] || $l['move_raw'] === '' ? '移動時間がまだ（フォームに欄が無い。内訳書の Q 列に要る。行を開いて入れる）' : '移動時間が読めない（「' . $l['move_raw'] . '」。内訳書の Q 列に要る）';
            }
            if ($l['hotel'] && $l['move'] !== '' && (float) $l['move'] < 2) {
                $why[] = '移動時間 ' . $l['move'] . ' で宿泊有り（2時間以上が決まり。9月も 1.5h で通っている）';
            }
        }
        if (!empty($l['lean']) && $l['hotel'] && !isset($l['trips']) && $l['nights'] > 0 && $l['days'] - 1 > $l['nights']) {
            $soft[] = sprintf('泊数（%d泊）が出た日（%d日）より少ない。途中で家に帰った日があるか聞く（今は1往復で計算。帰った日があれば、行を開いて往復の回数を入れる）', $l['nights'], $l['days']);
        }
        if ($l['area'] === '関信越' && $l['source'] !== 'shiftalk' && empty($l['lean']) && !$l['old'] && (int) $l['express'] > 0 && !isset($l['toll'])) {
            $rc = array_sum(array_map(fn($r) => Receipts::field($r['kind']) === 'express' ? (int) $r['amount'] : 0, $l['receipts']));
            if ($rc !== (int) $l['express']) {
                $soft[] = sprintf('特急と有料道路の内訳が分からない（申請の合計 %s円・領収書 %s円。r6 の K・P 列に要る。行を開いて有料道路・駐車場の額を入れる）', number_format((int) $l['express']), number_format($rc));
            }
        }
        if (isset($l['role_conflict']) && $l['area'] === '関信越') {
            $soft[] = sprintf('役割がシフトーク（%s）とネーム（%s）で違う。週の表の人数に要るので確かめる（行を開いて入れる）', $l['role'], $l['role_conflict']);
        }
        if (($l['days_from'] ?? '') === 'シフト表') {
            $un = array_values(array_filter($shift['unreported'] ?? [], fn($d) => $d >= $l['start'] && $d <= $l['end']));
            if ($un !== []) {
                $soft[] = '実施報告が無い日がある（' . implode('・', array_map(fn($d) => date('n/j', strtotime($d)), $un)) . '。シフト表に名前があるだけでは出た証拠にならない。LINE で出勤を確かめる）';
            } else {
                $l['days_from'] = 'シフト表・実施報告';
            }
        }
        if ($l['hotel'] && $l['area'] === '関信越' && $l['hotels'] === [] && $l['own_hotel'] > 0) {
            $hard[] = sprintf('ホテルの名前と料金がまだ（%d泊・申請 %s円。領収書を見て入れる）', $l['nights'], number_format($l['own_hotel']));
        }
        foreach ($l['hotels'] as $h) {
            $why[] = sprintf('ホテル %s %d泊 %s円（領収書から入力済み）', $h['hotel'], $h['nights'], number_format((int) $h['amount']));
        }
        foreach ($l['co_hotels'] as $h) {
            $why[] = sprintf('ホテル %s %d泊 %s円は会社が払った（本人には払わない。先方へは出す）', $h['hotel'], $h['nights'], number_format((int) $h['amount']));
        }
        if ($l['hotels'] !== [] && $l['hotel'] && array_sum(array_column($l['hotels'], 'amount')) !== $l['own_hotel']) {
            $hard[] = sprintf('宿泊費が領収書の額と違う（申請 %s ／ 領収書 %s）', number_format($l['own_hotel']), number_format(array_sum(array_column($l['hotels'], 'amount'))));
        }
        // 同じ写真（中身が同じファイル）は1枚として数えた。別の写真で同じ日・同じ額・同じホテルは、撮り直しの二重かもしれないので確かめる
        foreach ($l['dup_files'] as $r) {
            $why[] = sprintf('同じ写真が2回届いた（%s %s円。1枚として数えた）', $r['kind'], $r['amount'] === null ? '?' : number_format($r['amount']));
        }
        $seen = [];
        foreach ($l['receipts'] as $r) {
            if ($r['kind'] !== 'ホテル' || $r['amount'] === null) {
                continue;
            }
            $k = $r['date'] . '|' . $r['amount'];
            foreach ($seen[$k] ?? [] as $o) {
                if ($o['hotel'] === '' || $r['hotel'] === '' || $o['hotel'] === $r['hotel']) {
                    $soft[] = sprintf('領収書の重複の疑い（%s %s %s円が2枚。写真を見て、同じ物なら片方を消す。別の部屋・別の人の分なら確認済みにする）', date('n/j', strtotime($r['date'])), $r['hotel'] !== '' ? $r['hotel'] : 'ホテル', number_format($r['amount']));
                    break;
                }
            }
            $seen[$k][] = $r;
        }
        // 宿の二重：領収書は会社・パートナーが払った物なのに、本人も宿泊費を出している
        $paidBy = array_unique(array_column(array_filter($l['receipts'], fn($r) => $r['kind'] === 'ホテル' && in_array($r['paid'], ['company', 'partner'], true)), 'paid'));
        $selfRc = array_filter($l['receipts'], fn($r) => $r['kind'] === 'ホテル' && $r['paid'] === 'person');
        if ($paidBy !== [] && $selfRc === [] && $l['own_hotel'] > 0) {
            $hard[] = sprintf('二重請求の疑い：宿の領収書は%sが払った物なのに、本人も宿泊費 %s円を出している（本人が払った宿か聞く）', implode('・', array_map(fn($p) => $p === 'partner' ? 'パートナー会社' : '会社', $paidBy)), number_format($l['own_hotel']));
        }
        if ($l['co_hotels'] !== [] && $l['own_hotel'] > 0 && $l['nights'] > max(1, $l['days'])) {
            $hard[] = sprintf('宿が二重かもしれない（本人の宿泊費と、会社・パートナーが払った宿の両方があり、合わせて %d泊・出た日は %d日。同じ宿なら会社の側を消す）', $l['nights'], $l['days']);
        }
        if ($l['area'] === '首都圏' && $l['source'] !== 'shiftalk') {
            $sp = self::split($l);
            if ($sp['toll'] + $sp['km'] > 0) {
                $soft[] = sprintf('有料道路・駐車場・車 %s円：首都圏の内訳書に欄が無いので鉄道運賃に入れている（先方に書き方を確かめる）', number_format($sp['toll'] + $sp['km'] * 18));
            }
        }
        if (($l['area'] === '首都圏' || $l['separate'] !== null) && $l['source'] !== 'shiftalk') {
            // 先方は領収書と内訳書を突き合わせる（9月：「領収書ありだが金額記載なし」で差し戻し）
            $sum = ['hotel_amt' => 0, 'taxi' => 0, 'express' => 0];
            $has = [];
            $shared = false;
            foreach ($l['receipts'] as $r) {
                $f = Receipts::field($r['kind']);
                if ($f !== null) {
                    $has[$f] = true;
                    $sum[$f] += (int) $r['amount'];
                    $shared = $shared || ($f === 'hotel_amt' && $r['people'] > 1);
                }
                if ($r['small']) {
                    $soft[] = '領収書の写真が小さい（' . $r['name'] . '。字が読めるか確かめる）';
                }
            }
            // 会社だけが払った宿は、領収書も事務の側（払った人が出す）。本人には聞かない
            $coOnly = $l['co_amt'] > 0 && $l['own_hotel'] === 0;
            foreach (['hotel_amt' => '宿泊費', 'taxi' => 'タクシー', 'express' => '新幹線・特急など'] as $f => $label) {
                if ($f === 'hotel_amt' && $coOnly && empty($has[$f])) {
                    $soft[] = sprintf('会社が払った宿の領収書の写真が無い（%s円。払った人が「領収書の提出」で出す）', number_format($l[$f]));
                } elseif ($f === 'hotel_amt' && $coOnly && $sum[$f] !== $l[$f] && !$shared) {
                    $hard[] = sprintf('会社が払った宿の額が領収書と違う（入れた額 %s ／ 領収書 %s）', number_format($l[$f]), number_format($sum[$f]));
                } elseif ($f === 'hotel_amt' && ($l['co_hotel'] || $l['old']) && !$l[$f]) {
                    continue;
                } elseif (!empty($has[$f]) && !$l[$f]) {
                    $hard[] = sprintf('%sの領収書（%s円）があるのに、申請の%sが 0', $label, number_format($sum[$f]), $label);
                } elseif (!empty($has[$f]) && $sum[$f] !== $l[$f] && !($f === 'hotel_amt' && $shared)) {
                    $hard[] = sprintf('%sが領収書の額と違う（申請 %s ／ 領収書 %s）', $label, number_format($l[$f]), number_format($sum[$f]));
                } elseif (!empty($has[$f]) && $f === 'hotel_amt' && $shared) {
                    $soft[] = '宿の領収書が何人分かまとめた物（額は人ごとに分けて確かめる）';
                } elseif (empty($has[$f]) && $l[$f]) {
                    $soft[] = sprintf('領収書の写真が無い（%s %s円）。「領収書の提出」で送ってもらう', $label, number_format($l[$f]));
                }
            }
        }
        if ($l['source'] !== 'shiftalk' && $l['prev_origin'] !== null && $l['origin'] !== '' && Store::key($l['prev_origin']['origin']) !== Store::key($l['origin'])) {
            $soft[] = sprintf('起点が前の申請（%s〜：%s）と違う（%s）。変えた理由を本人に聞いて残す', date('n/j', strtotime($l['prev_origin']['start'])), $l['prev_origin']['origin'], $l['note'] !== '' ? '備考：' . $l['note'] : '備考なし');
        }
        if ($l['separate'] !== null) {
            $tags[] = 'separate';
            $why[] = '単発契約の店（' . $l['separate'] . '）なので、本体とは別のファイル「【' . $l['separate'] . '】首都圏交通費等内訳書」に入れる';
        }
        if ($l['area'] === '首都圏' && $l['hotel'] && $l['nights'] > 0 && $l['hotel_amt'] > Config::get('shutoken_hotel_cap') * $l['nights']) {
            $tags[] = 'over';
            $why[] = sprintf('宿 1泊 %s円で、上限 %s円を超える', number_format(intdiv($l['hotel_amt'], $l['nights'])), number_format((int) Config::get('shutoken_hotel_cap')));
        }
        if ($l['limit'] !== null && $l['claim'] > $l['limit']) {
            $tags[] = 'over';
            $why[] = sprintf('%s の上限 %s円×%d日＝%s円 を %s円 超えている', Config::get('prefix')[Store::pref($l['store'])][1], number_format($l['cap_day']), $l['days'], number_format($l['limit']), number_format($l['claim'] - $l['limit']));
        }
        if ($l['limit'] !== null) {
            $l['can_fare'] = $l['limit'] - $l['hotel_amt'];
            $l['expect'] = $l['limit'];
            $l['expect_how'] = sprintf('上限 %s円 × %d日', number_format($l['cap_day']), max(1, $l['days']));
        } elseif ($l['area'] === '首都圏' && $l['oneway'] !== null) {
            // 宿泊有りは1往復だけ（上の決まりと同じ）
            $trips = $l['hotel'] ? 1 : max(1, $l['days']);
            $l['expect'] = $l['oneway'] * 2 * $trips + $l['hotel_amt'] + $l['taxi'] + $l['express'];
            $l['expect_how'] = sprintf('片道 %s円 × 往復 × %s', number_format($l['oneway']), $l['hotel'] ? '1回（宿泊有り）' : $trips . '日')
                . ($l['hotel_amt'] ? ' ＋ 宿' : '') . ($l['taxi'] + $l['express'] ? ' ＋ タクシー・特急（領収書の額）' : '');
        } else {
            $l['expect'] = null;
            $l['expect_how'] = '';
        }
        $off = array_filter($shift['absent'] ?? [], fn($d) => $d >= $l['start'] && $d <= $l['end']);
        if ($off !== []) {
            $soft[] = 'LINE の実施報告に名前が無い日がある（' . implode('・', array_map(fn($d) => date('n/j', strtotime($d)), $off)) . '。休んだか交代か確かめる）';
        }
        if ($shift !== [] && $l['source'] === 'form') {
            $in = array_filter($shift['dates'], fn($d) => $d >= $l['start'] && $d <= $l['end']);
            if (count($in) > $l['days']) {
                $tags[] = 'short';
                $soft[] = sprintf('%d日分不足（総合シフトでは %d日、申請は %d日。足りない日を本人に確かめる）', count($in) - $l['days'], count($in), $l['days']);
            }
        }
        if (!empty($l['resubmitted'])) {
            $soft[] = '承認のあとに出し直しがあった（' . date('n/j H:i', strtotime($l['resubmitted'])) . '。中身を見て、もう一度承認する）';
        }
        if ($l['mark'] !== null && $l['mark']['state'] === 'done') {
            foreach ($soft as $x) {
                $why[] = '確かめ済み：' . $x;
            }
            $soft = [];
            $tags[] = 'done';
        } elseif ($l['mark'] !== null && $l['mark']['state'] === 'returned') {
            $tags[] = 'returned';
        }
        if ($hard !== [] || $soft !== []) {
            $tags[] = 'defect';
        }
        if (!array_intersect($tags, ['defect', 'over', 'short', 'returned', 'done'])) {
            $tags[] = 'ok';
        }
        $l['tags'] = array_values(array_unique($tags));
        $l['why'] = $why;
        $l['hard'] = $hard;
        $l['soft'] = $soft;
        $l['stop'] = array_merge($hard, $soft);
        return $l;
    }
}
