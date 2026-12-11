<?php
declare(strict_types=1);

namespace App\Expense;

use App\Db;
use App\Forms\FormSpec as F;

/** データ取り込みの画面：取り込み元ごとの「いつ・この月に何件」。数えるだけ（直すのは提出前整理） */
final class Sources
{
    /** @return array{apply:list<array>, match:list<array>} */
    public static function month(string $ym): array
    {
        [$from, $to] = [$ym . '-01', date('Y-m-t', strtotime($ym . '-01'))];
        $inMonth = static fn(?string $d): bool => $d !== null && $d >= $from && $d <= $to;
        $forms = ['new' => [0, null, null], 'receipt' => [0, null, null], 'partner' => [0, null, null], 'old' => [0, null, null]];
        foreach (Db::all("SELECT form, response_id, answers, submitted_at, received_at FROM form_responses WHERE form IN ('travel', 'receipt', 'partner')") as $r) {
            $a = json_decode((string) $r['answers'], true) ?: [];
            $old = str_starts_with((string) $r['response_id'], 'old:');
            $k = $r['form'] === 'travel' ? ($old ? 'old' : 'new') : $r['form'];
            $day = $r['form'] === 'travel' ? F::date($a['稼働開始日'] ?? '') : (F::date($a['利用した日'] ?? '') ?? substr((string) $r['submitted_at'], 0, 10));
            if ($r['form'] === 'receipt' && str_starts_with((string) $r['response_id'], 'line:')) {
                continue;
            }
            if ($inMonth($day)) {
                $forms[$k][0]++;
            }
            if ($forms[$k][1] === null || $r['received_at'] > $forms[$k][1]) {
                [$forms[$k][1], $forms[$k][2]] = [$r['received_at'], self::via((string) $r['response_id'])];
            }
        }
        $last = static fn(string $like): ?string => Db::value('SELECT MAX(created_at) FROM imports WHERE kind LIKE ?', [$like]);
        $st = Db::one('SELECT COUNT(*) AS n, COUNT(DISTINCT name_key) AS p FROM shiftalk_rows WHERE current = 1 AND the_date BETWEEN ? AND ?', [$from, $to]);
        $sh = Db::one("SELECT COUNT(DISTINCT name_key) AS p, COUNT(DISTINCT store) AS s FROM shift_entries WHERE current = 1 AND status = 'ok' AND the_date BETWEEN ? AND ?", [$from, $to]);
        $parts = Week::partsOfMonth($ym);
        $in = implode(',', array_fill(0, count($parts), '?'));
        $hotels = ['person' => 0, 'company' => 0, 'partner' => 0];
        foreach (Db::all("SELECT paid_by, COUNT(*) AS n FROM hotels WHERE week_key IN ({$in}) GROUP BY paid_by", $parts) as $h) {
            $hotels[$h['paid_by']] = (int) $h['n'];
        }
        $old = $ym <= '2026-12';
        return [
            'apply' => [
                ['name' => 'シフトーク', 'how' => 'Excel・CSV を置く', 'at' => $last('shiftalk%'), 'n' => (int) $st['n'], 'unit' => '件', 'sub' => (int) $st['p'] . '名'],
                ['name' => '交通費・宿泊費の申請', 'how' => '自動（送信時）・回答の Excel', 'at' => $forms['new'][1], 'via' => $forms['new'][2], 'n' => $forms['new'][0], 'unit' => '件'],
                ['name' => '領収書の提出', 'how' => '自動（送信時）・回答の Excel', 'at' => $forms['receipt'][1], 'via' => $forms['receipt'][2], 'n' => $forms['receipt'][0], 'unit' => '件'],
                ['name' => '領収書の提出（パートナー会社）', 'how' => '自動（送信時）・回答の Excel', 'at' => $forms['partner'][1], 'via' => $forms['partner'][2], 'n' => $forms['partner'][0], 'unit' => '件'],
                ['name' => '旧フォーム（交通費集計）', 'how' => $old ? 'Excel・CSV を置く（12月の2回目まで）' : '使い終わり（前の月の見直しだけ）', 'at' => $last('old_travel'), 'n' => $forms['old'][0], 'unit' => '件', 'old' => true],
            ],
            'match' => [
                ['name' => '総合シフト', 'how' => 'CSV を置く', 'at' => $last('shift'), 'n' => (int) $sh['p'], 'unit' => '名', 'sub' => (int) $sh['s'] . '店舗'],
                ['name' => 'LINE 実施報告', 'how' => '自動（Mac から30分おき）', 'at' => Db::value('SELECT MAX(created_at) FROM line_reports'), 'n' => (int) Db::value('SELECT COUNT(*) FROM line_reports WHERE the_date BETWEEN ? AND ?', [$from, $to]), 'unit' => '件'],
                ['name' => 'LINE ネーム', 'how' => '自動（Mac から30分おき）', 'at' => Db::value('SELECT MAX(created_at) FROM line_names'), 'n' => (int) Db::value('SELECT COUNT(*) FROM line_names WHERE the_date BETWEEN ? AND ?', [$from, $to]), 'unit' => '件'],
                ['name' => '人財台帳', 'how' => 'スタッフ情報の Excel・画面で足す', 'at' => Db::value('SELECT MAX(updated_at) FROM people'), 'n' => (int) Db::value('SELECT COUNT(*) FROM people WHERE active = 1'), 'unit' => '名'],
                ['name' => '宿（会社手配・立替）', 'how' => '提出前整理で領収書から入れる', 'at' => Db::value("SELECT MAX(created_at) FROM hotels WHERE week_key IN ({$in})", $parts), 'n' => array_sum($hotels), 'unit' => '件',
                    'sub' => sprintf('会社 %d・パートナー %d・本人の立替 %d', $hotels['company'], $hotels['partner'], $hotels['person'])],
            ],
        ];
    }

    private static function via(string $rid): string
    {
        return match (true) {
            str_starts_with($rid, 'sheet:') => '回答の Excel',
            str_starts_with($rid, 'old:') => '旧フォームの Excel',
            str_starts_with($rid, 'line:') => 'LINE',
            default => '自動',
        };
    }
}
