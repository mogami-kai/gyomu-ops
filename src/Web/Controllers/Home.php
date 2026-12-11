<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Db;
use App\Expense\Attendance;
use App\Expense\Claims;
use App\Expense\Receipts;
use App\Expense\Week;
use App\Web\View;

/**
 * 今日やること。実際の回り方の順（LINE から）：
 *  月〜水 先週分を集める（取り込み → 結ぶ → 未提出に催促 → 不備を直す）→ 木曜の午前 関信越の週のファイル → 月末 関信越の月・首都圏の月
 */
final class Home
{
    public static function index(): void
    {
        $today = date('Y-m-d');
        $p = Expenses::defaultPeriod($today);
        $c = Claims::week($p);
        $todo = [];

        if (($ln = View::lineStale()) !== null) {
            $todo[] = ['取り込み', 'LINE が ' . $ln . ' から届いていない。Mac の30分おきの取り込み（every30）を動かす', '/imports?m=' . substr($today, 0, 7), '見る', 'bad'];
        }
        $st = Db::value("SELECT MAX(created_at) FROM imports WHERE kind LIKE 'shiftalk%'");
        if ($st === null || strtotime((string) $st) < strtotime('-1 day')) {
            $todo[] = ['取り込み', 'シフトークを取り込む' . ($st ? '（前は ' . date('n/j', strtotime((string) $st)) . '）' : ''), '/imports?m=' . substr($today, 0, 7), '取り込む', 'warn'];
        }
        $sh = Db::value("SELECT MAX(created_at) FROM imports WHERE kind = 'shift'");
        if ($sh === null || strtotime((string) $sh) < strtotime('-3 days')) {
            $todo[] = ['取り込み', '総合シフトを取り込む' . ($sh ? '（前は ' . date('n/j', strtotime((string) $sh)) . '）' : ''), '/imports?m=' . substr($today, 0, 7), '取り込む', 'info'];
        }
        $un = (int) Db::value('SELECT COUNT(*) FROM unlinked_names');
        if ($un > 0) {
            $todo[] = ['人', "結べない名前 {$un}件（結ぶまでファイルに出せない）", '/names', '結ぶ', 'bad'];
        }
        [, , $pf, $pt] = Week::part($p);
        $diff = Attendance::issues(Attendance::compare($pf, $pt));
        if ($diff > 0) {
            $todo[] = ['シフト', Week::partLabel($p) . '：シフトと実施報告の違い ' . $diff . '件', '/shift?w=' . rawurlencode(Week::part($p)[0]), '見る', 'warn'];
        }
        $day = (int) date('j', strtotime($today));
        if ($day <= 15) {
            $nym = date('Y-m', strtotime(date('Y-m-01', strtotime($today)) . ' +1 month'));
            $nm = (int) substr($nym, 5, 2) . '月';
            $left = count(Shift::notYet($nym));
            if ($day <= 10) {
                $todo[] = ['希望休', "{$nm}の希望休フォームを流す（10日まで）" . ($left ? "・まだ {$left}人" : ''), '/dayoff?m=' . $nym, '見る', 'info'];
            } elseif ($left > 0) {
                $todo[] = ['希望休', "{$nm}の希望休：まだ {$left}人。" . ($day <= 12 ? 'グループで催促（12日まで）' : '1人ずつ催促（15日まで）'), '/dayoff?m=' . $nym, '見る', $day >= 14 ? 'bad' : 'warn'];
            }
        }
        if ($c['unsubmitted'] !== []) {
            $todo[] = ['催促', Week::partLabel($p) . '：未提出 ' . count($c['unsubmitted']) . '人', '/expenses?p=' . rawurlencode($p) . '&t=unsub', '催促文', 'warn'];
        }
        $hard = array_filter($c['lines'], fn($l) => $l['hard'] !== []);
        $soft = array_filter($c['lines'], fn($l) => $l['hard'] === [] && $l['soft'] !== []);
        if ($hard !== []) {
            $todo[] = ['経費', Week::partLabel($p) . '：直すまで出せない行 ' . count($hard) . '件', '/expenses?p=' . rawurlencode($p), '見る', 'bad'];
        }
        if ($soft !== []) {
            $todo[] = ['経費', Week::partLabel($p) . '：確かめること ' . count($soft) . '件', '/expenses?p=' . rawurlencode($p), '見る', 'info'];
        }

        $todo = array_merge($todo, self::receipts($today), self::files($today));

        View::page('今日やること', 'home', [
            'todo' => $todo, 'p' => $p, 'c' => $c,
            'n' => [
                'lines' => count($c['lines']), 'unsub' => count($c['unsubmitted']), 'hard' => count($hard), 'soft' => count($soft),
                'filled' => count(array_filter($c['lines'], fn($l) => in_array('filled', $l['tags'], true))),
                'ready' => count(array_filter($c['lines'], fn($l) => $l['hard'] === [] && $l['soft'] === [])),
            ],
            'recent' => Db::all('SELECT form, COUNT(*) n, MAX(submitted_at) last FROM form_responses WHERE received_at >= ? GROUP BY form', [date('Y-m-d H:i:s', strtotime('-7 days'))]),
        ], 'home');
    }

    /**
     * まだ出していないファイル。遅れても消さない（本物は週のファイルが1週以上遅れることがある）。
     * 先月と今月だけ見る。アプリを使い始めた日より前が期限だった物は数えない
     */
    public static function files(string $today): array
    {
        $since = substr((string) (Db::value('SELECT MIN(created_at) FROM imports') ?? $today), 0, 10);
        $ym = substr($today, 0, 7);
        $prevYm = date('Y-m', strtotime($ym . '-01 -1 month'));
        $nearEnd = (strtotime(date('Y-m-t', strtotime($today))) - strtotime($today)) / 86400 <= 4;
        $todo = [];
        foreach ([$prevYm, $ym] as $m) {
            $areas = null;
            foreach (Files::due($m, $today) as $d) {
                if ($d['state'] === 'submitted') {
                    $r = json_decode((string) Db::value('SELECT report FROM outputs WHERE id = ?', [$d['id']]), true) ?: [];
                    if (isset($r['sig']) && $r['sig'] !== \App\Output\Due::sig(\App\Output\Due::lines($d['kind'], $d['period'], $d['sep'], $today))) {
                        $todo[] = ['ファイル', '出したあとに申請が変わった：' . $d['label'] . '（作り直して出し直す）', '/files?m=' . $m . '#hist', '見る', 'bad'];
                    }
                    continue;
                }
                if ($d['kind'] === 'kr') {
                    $dl = date('Y-m-d', strtotime(Week::range(Week::part($d['period'])[0])[1] . ' +4 days'));
                    $when = date('n/j', strtotime($dl)) . '（木）午前まで';
                    $name = '関信越 費用報告書（' . Week::partLabel($d['period']) . 'まで）';
                } else {
                    if ($m === $ym && !$nearEnd) {
                        continue;
                    }
                    $areas ??= self::areas($m);
                    if ($d['kind'] !== 'ss' && !isset($areas[$d['kind'] === 'km' ? '関信越' : '首都圏'])) {
                        continue;
                    }
                    $dl = date('Y-m-d', strtotime($m . '-01 +1 month'));
                    $when = '月末まで';
                    $name = $d['label'];
                }
                if ($dl < $since) {
                    continue;
                }
                $late = $today > $dl;
                $text = $name . ['none' => 'を作る', 'draft' => 'が下書きのまま', 'made' => '：出したら印をつける'][$d['state']]
                    . '（' . ($late ? '遅れ・' : '') . $when . '）';
                $todo[] = ['ファイル', $text, '/files?m=' . $m . ($d['id'] ? '#o' . $d['id'] : ''), $d['state'] === 'none' ? '作る' : '見る',
                    $d['state'] === 'made' ? 'ok' : ($today >= $dl || $d['state'] === 'draft' ? 'bad' : 'warn')];
            }
        }
        return $todo;
    }

    /**
     * 宿・タクシー・特急の領収書の写真がまだの行。LINE で届いた写真は保存期間が切れて見られなくなる（11/30 の実例）。
     * 月のファイル（r6・内訳書）は月末に領収書が要る。今月と、7日までは先月（月のファイルを出していなければ）
     */
    public static function receipts(string $today): array
    {
        $since = substr((string) (Db::value('SELECT MIN(created_at) FROM imports') ?? $today), 0, 10);
        $ym = substr($today, 0, 7);
        $prevYm = date('Y-m', strtotime($ym . '-01 -1 month'));
        $months = [$ym];
        if ((int) substr($today, 8, 2) <= 7 && date('Y-m-t', strtotime($prevYm . '-01')) >= $since
            && array_filter(Files::due($prevYm, $today), fn($d) => $d['kind'] !== 'kr' && $d['state'] !== 'submitted') !== []) {
            array_unshift($months, $prevYm);
        }
        $n = 0;
        $first = null;
        foreach ($months as $m) {
            foreach (Week::partsOfMonth($m) as $part) {
                [, , $from] = Week::part($part);
                if ($from > $today) {
                    continue;
                }
                $lines = Claims::week($part)['lines'];
                $files = Receipts::forLines($lines);
                foreach ($lines as $l) {
                    if ($l['taxi'] + $l['express'] + $l['hotel_amt'] > 0 && empty($files[$l['key']])) {
                        $n++;
                        $first ??= $part;
                    }
                }
            }
        }
        if ($n === 0) {
            return [];
        }
        $nearEnd = (strtotime(date('Y-m-t', strtotime($today))) - strtotime($today)) / 86400 <= 4;
        return [['経費', "領収書の写真がまだ {$n}件（領収書のフォームで出してもらう。LINE の写真は期限が切れる。月末に要る）", '/expenses?p=' . rawurlencode((string) $first),
            '見る', $nearEnd || count($months) > 1 ? 'bad' : 'warn']];
    }

    /** その月に申請がある地域 */
    private static function areas(string $ym): array
    {
        $out = [];
        foreach (Week::partsOfMonth($ym) as $part) {
            foreach (Claims::week($part)['lines'] as $l) {
                $out[$l['area']] = true;
            }
        }
        return $out;
    }
}
