<?php
declare(strict_types=1);

namespace App\Output;

use App\Expense\Claims;
use App\Expense\Prep;
use App\Expense\Store;
use App\Expense\Week;

/**
 * 提出ファイルの状況：作成可能／作成不可（理由）／出力済／提出済／要再作成。
 * 作った時の中身の印（sig）を版に残し、いまの中身と違えば「変更あり・再作成が必要」
 */
final class Due
{
    public const NAME = ['kr' => '関信越 費用報告書', 'km' => '関信越 実費明細r6', 'sm' => '首都圏 交通費等内訳書'];

    /** そのファイルに入る申請の行（Builder と同じ線引き） @return list<array> */
    public static function lines(string $kind, string $period, ?string $label, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $ym = $kind === 'kr' || $kind === 'kw' ? Week::part($period)[1] : $period;
        $from = $kind === 'kr' || $kind === 'kw' ? Week::part($period)[2] : null;
        $out = [];
        foreach (Week::partsOfMonth($ym) as $p) {
            $pf = Week::part($p)[2];
            if ($pf > $today || ($kind === 'kw' && $p !== $period) || ($kind === 'kr' && $pf > $from)) {
                continue;
            }
            foreach (Claims::week($p)['lines'] as $l) {
                if (self::belongs($kind, $label, $l)) {
                    $out[] = $l + ['_period' => $p];
                }
            }
        }
        return $out;
    }

    private static function belongs(string $kind, ?string $label, array $l): bool
    {
        return match ($kind) {
            'kr', 'kw', 'km' => $l['area'] === '関信越' && $l['separate'] === null,
            'sm' => $l['area'] === '首都圏' && $l['separate'] === null,
            'ss' => $l['separate'] === $label,
            default => false,
        };
    }

    /** 中身の印：人・店・期間・額・宿・領収書。確認の印は入れない（ファイルの中身は変わらないので） */
    public static function sig(array $lines): string
    {
        $rows = array_map(function (array $l): array {
            $row = [
                $l['_period'] ?? '', $l['key'] ?? $l['who'], $l['start'], $l['end'], (int) $l['claim'], $l['rail'], $l['bus'], $l['taxi'], $l['express'],
                (int) $l['hotel_amt'], (int) ($l['own_hotel'] ?? 0), (int) $l['days'], (int) $l['nights'], (string) $l['role'], (string) ($l['move'] ?? ''),
                array_column($l['receipts'], 'id'),
            ];
            // 有料道路・車の距離は r6 で列が分かれる。どちらも無い行は前と同じ印のまま（作ったファイルを作り直し扱いにしない）
            if ((int) ($l['toll'] ?? 0) + (int) ($l['km'] ?? 0) > 0) {
                $row[] = [(int) ($l['toll'] ?? 0), (int) ($l['km'] ?? 0)];
            }
            return $row;
        }, $lines);
        sort($rows);
        return substr(sha1(json_encode($rows, JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /** 作った時の行（人・店・額・中身の印）。作った後に何が変わったかを見せる元 @return array<string,array{0:string,1:string,2:int,3:string}> */
    public static function snap(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $out[($l['_period'] ?? '') . '|' . ($l['key'] ?? $l['who'])] = [(string) $l['name'], (string) $l['store'], (int) $l['claim'], self::sig([$l])];
        }
        return $out;
    }

    /** 作った時と今の違い（行ごと） @return list<string> */
    public static function changes(array $was, array $now): array
    {
        $yen = fn(int $v): string => number_format($v) . '円';
        $out = [];
        foreach ($now as $k => [$n, $s, $c, $h]) {
            if (!isset($was[$k])) {
                $out[] = "増えた：{$n}（{$s}）{$yen($c)}";
            } elseif ((int) $was[$k][2] !== $c) {
                $out[] = "{$n}（{$s}）：{$yen((int) $was[$k][2])} → {$yen($c)}";
            } elseif ($was[$k][3] !== $h) {
                $out[] = "{$n}（{$s}）：額は同じ。内訳・日数・領収書などが変わった";
            }
        }
        foreach ($was as $k => [$n, $s, $c]) {
            if (!isset($now[$k])) {
                $out[] = "抜けた：{$n}（{$s}）{$yen((int) $c)}";
            }
        }
        return $out;
    }

    /** 1行ずつ税抜（四捨五入）にして足す。返すのは対象スタッフ・店・交通費・宿泊費・税込・税抜 */
    public static function totals(array $lines): array
    {
        $fare = $hotel = $own = $gross = $net = 0;
        foreach ($lines as $l) {
            $fare += (int) $l['claim'] - (int) $l['hotel_amt'];
            $hotel += (int) $l['hotel_amt'];
            $own += (int) ($l['own_hotel'] ?? $l['hotel_amt']);
            $gross += (int) $l['claim'];
            $net += (int) floor((int) $l['claim'] / 1.1 + 0.5);
        }
        return [
            'people' => count(array_unique(array_column($lines, 'who'))), 'stores' => count(array_unique(array_map(fn($l) => Store::key($l['store']), $lines))),
            'fare' => $fare, 'hotel' => $hotel, 'own' => $own, 'company' => $hotel - $own, 'gross' => $gross, 'net' => $net,
        ];
    }

    /**
     * その月のファイルの一覧。entries は Prep::month の entries
     * @return list<array{key:string, kind:string, period:string, label:?string, name:string, sub:string, cad:string, st:string, why:list<array>, checks:list<array>, tot:array, v:?array, sent:?array, can:bool, ended:bool}>
     */
    public static function month(string $ym, array $entries, array $weeks, string $today, bool $book): array
    {
        $files = [];
        $kanWeeks = [];
        foreach ($weeks as $w) {
            if (array_filter($entries, fn($e) => $e['period'] === $w['period'] && $e['area'] === '関信越' && $e['sep'] === null)) {
                $kanWeeks[] = $w;
                $files[] = ['kr', $w['period'], null, $w['label'] . 'まで', $w['to']];
            }
        }
        $end = date('Y-m-t', strtotime($ym . '-01'));
        if ($kanWeeks !== []) {
            $files[] = ['km', $ym, null, (int) substr($ym, 5) . '月', $end];
        }
        if (array_filter($entries, fn($e) => $e['area'] === '首都圏' && $e['sep'] === null) || $kanWeeks === []) {
            $files[] = ['sm', $ym, null, (int) substr($ym, 5) . '月', $end];
        }
        foreach (array_unique(array_filter(array_column($entries, 'sep'))) as $s) {
            $files[] = ['ss', $ym, $s, (int) substr($ym, 5) . '月', $end];
        }
        $unknown = array_values(array_filter($entries, fn($e) => $e['area'] === Store::UNKNOWN && $e['sep'] === null));
        $out = [];
        foreach ($files as [$kind, $period, $label, $sub, $to]) {
            $lines = self::lines($kind, $period, $label, $today);
            $in = array_values(array_filter($entries, fn($e) => self::entryIn($kind, $period, $label, $e)));
            $vs = Builder::versions($kind, $period, $label);
            $v = $vs[0] ?? null;
            $vr = $v !== null ? (json_decode((string) $v['report'], true) ?: []) : [];
            $sent = array_values(array_filter($vs, fn($x) => $x['submitted_at'] !== null))[0] ?? null;
            $ng = array_values(array_filter($in, fn($e) => $e['kind'] === 'line' && $e['st'] === 'ng'));
            $chk = array_values(array_filter($in, fn($e) => $e['kind'] === 'line' && $e['st'] === 'chk'));
            $unsub = array_values(array_filter($in, fn($e) => $e['kind'] === 'unsub' && $e['nofile'] === null));
            $dups = count(array_filter($lines, fn($l) => $l['cands'] !== [] && !$l['picked']));
            // 先方へ出す宿（会社・パートナー払いも）とタクシー・特急は、領収書を付けて出す
            $noRc = count(array_filter($lines, function (array $l): bool {
                $kinds = array_map(fn($r) => \App\Expense\Receipts::field($r['kind']), $l['receipts']);
                return ((int) $l['hotel_amt'] > 0 && !in_array('hotel_amt', $kinds, true))
                    || ((int) $l['taxi'] + (int) $l['express'] > 0 && array_diff($kinds, ['hotel_amt']) === []);
            }));
            $ended = $to < $today;
            // 作成不可の理由（直す所への行き先つき）
            $why = [];
            if ($ng !== []) {
                $why[] = ['不備 ' . count($ng) . '件', 'ng'];
            }
            if ($kind !== 'ss' && $unknown !== []) {
                $why[] = ['地域が分からない店 ' . count($unknown) . '件', 'area'];
            }
            if ($kind === 'kr' && !$book) {
                $why[] = ['先方の費用報告書の表がまだ無い', 'book'];
            }
            if ($kind === 'km' && $ended) {
                $last = end($kanWeeks);
                if ($last && Prep::state('kr', $last['period'], null)['state'] !== 'submitted') {
                    $why[] = ['費用報告書（' . $last['label'] . 'まで）を先に出す', 'kr'];
                }
            }
            if (!$ended) {
                $why[] = [($kind === 'kr' ? '週の終わり' : '月末') . '（' . date('n/j', strtotime($to)) . '）の後に作成', 'wait'];
            }
            if ($lines === [] && $kind !== 'ss') {
                $why[] = ['入る申請がまだ無い', 'wait'];
            }
            $sig = self::sig($lines);
            $made = $v !== null && !(int) $v['blocked'];
            $changed = $made && isset($vr['sig']) && $vr['sig'] !== $sig;
            $st = match (true) {
                $changed => 'redo',
                $made && $v['submitted_at'] !== null => 'sent',
                $made => 'made',
                $why !== [] => 'no',
                default => 'can',
            };
            $out[] = [
                'key' => $kind . '-' . substr(md5($period . '|' . $label), 0, 8), 'kind' => $kind, 'period' => $period, 'label' => $label,
                'name' => $kind === 'ss' ? '【' . $label . '】首都圏交通費等内訳書' : self::NAME[$kind], 'sub' => $sub,
                'cad' => $kind === 'kr' ? '週次' : '月次', 'st' => $st, 'why' => $why, 'ended' => $ended,
                'can' => $why === [] && $kind !== 'ss', 'tot' => self::totals($lines), 'n' => count($lines),
                'stop' => count($ng) + ($kind !== 'ss' ? count($unknown) : 0),
                'checks' => [
                    ['未解決の不備', $ng === [] ? 'ok' : 'ng', $ng === [] ? 'なし' : count($ng) . '件（直すまで作れない）'],
                    ['確認待ち', $chk === [] ? 'ok' : 'chk', $chk === [] ? 'なし' : count($chk) . '件（ファイルの「確かめること」に入る）'],
                    ['領収書', $noRc === 0 ? 'ok' : 'chk', $noRc === 0 ? '要る物は届いている' : $noRc . '件まだ（宿・タクシー・特急）'],
                    ['重複計上', $dups === 0 ? 'ok' : 'chk', $dups === 0 ? 'なし（同じ人・週・店は1行）' : '使う申請を選んでいない ' . $dups . '件'],
                    ['未提出', $unsub === [] ? 'ok' : 'chk', $unsub === [] ? 'なし' : count(array_unique(array_column($unsub, 'who'))) . '名（入れずに作る。出たら作り直す）'],
                ],
                'v' => $v === null ? null : $v + ['r' => $vr], 'sent' => $sent, 'versions' => count($vs),
                'changes' => $changed && isset($vr['rows']) ? self::changes($vr['rows'], self::snap($lines)) : [],
                'open' => array_values(array_unique(array_column($chk, 'name'))),
            ];
        }
        return $out;
    }

    public static function entryIn(string $kind, string $period, ?string $label, array $e): bool
    {
        return match ($kind) {
            'kr' => $e['area'] === '関信越' && $e['sep'] === null && Week::part($e['period'])[2] <= Week::part($period)[2],
            'km' => $e['area'] === '関信越' && $e['sep'] === null,
            'sm' => $e['area'] === '首都圏' && $e['sep'] === null,
            'ss' => $e['sep'] === $label,
            default => false,
        };
    }
}
