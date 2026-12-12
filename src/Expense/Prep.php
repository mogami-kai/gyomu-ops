<?php
declare(strict_types=1);

namespace App\Expense;

use App\Db;
use App\Output\Builder;

/**
 * 提出前整理：月の申請（人×店×週）と申請なしを、出すファイルごとにまとめる。
 * 判定は Claims のまま。hard＝不足（ファイルが止まる）、soft＝要確認（ファイルに「確かめること」で入る）。
 * 出したファイルに入った行は提出済。
 */
final class Prep
{
    public const WORD = ['ng' => '不備', 'chk' => '承認推奨', 'ok' => '承認済', 'done' => '提出済', 'unsub' => '未提出'];

    /** 本人には送らない（事務の側でやる）確認事項 */
    private const OFFICE = ['承認のあとに出し直し', '名前「', 'ホテルの名前と料金がまだ', '会社が', '店舗「', '首都圏の宿泊有りは1往復', '領収書の重複の疑い', '宿が二重', '有料道路・駐車場・車', '出勤した日数が分からない', '役割が分からない', '役割がシフトーク', '特急と有料道路の内訳', '実施報告が無い日', '移動時間がまだ'];

    /** 一覧の短い言い方 → 催促文での言い方 */
    private const ASK = [
        '金額相違：フォームとシフトーク' => 'フォームとシフトークの交通費が合わない（正しい方を教えてください）', '金額相違' => '片道の運賃と合計が合わない（正しい額を教えてください）', '起点か終点が空' => '起点・終点が空', '片道しか無い日' => '帰りの入力が無い', '申請が重複' => '同じ週の申請が2回ある（古い方を消す）',
        '月をまたいでいる' => '月をまたいでいる（月ごとに分けて出し直す）', '起点が前回と違う' => '起点が前回と違う（理由を教えてください）', '実施報告に名前が無い日' => '出勤した日の確認',
        '領収書が無い' => '領収書が届いていない', '領収書の額と違う' => '領収書と金額が合わない', '領収書の写真が小さい' => '領収書の写真が読めない（撮り直し）',
        '役割が空' => '役割', '移動時間が空' => '移動時間（片道）', '宿泊費が0' => '宿泊金額・泊数', '宿泊費がまだ' => '宿泊金額・泊数',
    ];

    /**
     * 催促に入れる中身（本人が直す物だけ）。交通費と宿泊費に分ける
     * @return array{travel:?string, hotel:?string}
     */
    public static function ask(array $e, ?array $hc): array
    {
        $where = Store::shutoken($e['store']);
        if ($e['kind'] === 'unsub') {
            if ($e['nofile'] !== null) {
                return ['travel' => null, 'hotel' => null];
            }
            $kan = $e['area'] === '関信越';
            return ['travel' => $where . '　' . Reminder::days($e['u']['days']) . '：' . ($kan ? 'シフトークの交通費が未入力' : '交通費・宿泊費の申請（Googleフォーム）が未入力'), 'hotel' => null];
        }
        $l = $e['line'];
        $mine = static fn(string $s): bool => !self::office($s);
        $say = static function (string $s): string {
            $w = self::short($s);
            if (preg_match('/^(\d+)日分不足/u', $s, $m)) {
                return $m[1] . '日分の申請が無い';
            }
            if (str_starts_with($s, '金額相違：フォームとシフトーク')) {
                return self::ASK['金額相違：フォームとシフトーク'];
            }
            return self::ASK[$w] ?? $w;
        };
        $dates = [];
        for ($x = $l['start']; $x <= $l['end'] && count($dates) < 40; $x = date('Y-m-d', strtotime($x . ' +1 day'))) {
            $dates[] = $x;
        }
        $span = Reminder::days($dates, 2);
        $out = ['travel' => null, 'hotel' => null];
        if (in_array($e['st'], ['ng', 'chk'], true) && ($l['mark']['state'] ?? '') !== 'returned') {
            $t = array_values(array_unique(array_map($say, array_filter(array_merge($l['hard'], $l['soft']), fn($s) => $mine($s) && !self::isStay($s)))));
            $out['travel'] = $t === [] ? null : $where . '　' . $span . '：' . implode('・', $t);
        }
        // 領収書が届いていれば、宿の名前と額は事務が領収書から入れる（本人には聞かない）
        if ($hc !== null && in_array($hc['st'], ['ng', 'chk'], true) && !self::hotelOffice($hc)) {
            $h = str_starts_with($hc['say'], '宿泊費がまだ') || str_starts_with($hc['say'], '宿がまだ') ? '宿泊金額・泊数とホテルの領収書'
                : (str_starts_with($hc['say'], '領収書が無い') || str_starts_with($hc['say'], '宿の名前と額') ? 'ホテルの領収書' : (str_starts_with($hc['say'], '領収書の額と違う') ? 'ホテルの領収書と申請額が合わない' : $say($hc['say'])));
            $out['hotel'] = $where . '　' . $span . '：' . $h;
        }
        return $out;
    }

    /** 事務の側で直す確認事項か（本人には聞かない） */
    public static function office(string $s): bool
    {
        return (bool) array_filter(self::OFFICE, fn($o) => str_starts_with($s, $o)) || str_contains($s, '旧フォームに欄が無');
    }

    /** 宿の確認が事務の側か：会社・パートナーが払った宿、何人分かの領収書、領収書が届いていて名前と額を入れるだけ */
    public static function hotelOffice(?array $hc): bool
    {
        $say = (string) ($hc['say'] ?? '');
        return $hc !== null && (str_starts_with($say, '会社') || str_contains($say, '何人分') || (str_starts_with($say, '宿の名前と額') && ($hc['rc'] ?? []) !== []));
    }

    /** 誰が直すか：self＝本人に聞く／office＝事務が入れる／both／''（直すことが無い） */
    public static function by(string $st, bool $ask, bool $office): string
    {
        if (!in_array($st, ['ng', 'chk', 'unsub'], true)) {
            return '';
        }
        return $ask && $office ? 'both' : ($office ? 'office' : 'self');
    }

    /** 前に催促した時（人×週×交通費/宿泊費） @return array<string,string> 'who|period|kind' → 日時 */
    public static function reminded(array $periods): array
    {
        if ($periods === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($periods), '?'));
        $out = [];
        foreach (Db::all("SELECT who, period, kind, MAX(created_at) AS at, COUNT(*) AS n FROM reminders WHERE period IN ({$in}) GROUP BY who, period, kind", array_values($periods)) as $r) {
            $out[$r['who'] . '|' . $r['period'] . '|' . $r['kind']] = ['at' => (string) $r['at'], 'n' => (int) $r['n']];
        }
        return $out;
    }

    /** 申請なしを確かめた印は、店の欄の頭にこれを付けて残す（申請の行の印と混ざらない） */
    public const NOFILE = '申請なし｜';

    public static function id(string $period, string $key): string
    {
        return 'd' . substr(md5($period . '|' . $key), 0, 10);
    }

    /** 一括承認した印の理由（一括承認の取消で戻すのはこの印だけ） */
    public const BULK = '一括承認';

    /**
     * 選んだ行を一括承認。不備・未提出・承認済の行は対象外
     * @param list<string> $items 週|行の印（Prep::id）
     * @return array{done:list<array{p:string,id:string,name:string}>, skip:int}
     */
    public static function confirmMany(array $items): array
    {
        $done = [];
        $skip = 0;
        foreach (self::picked($items) as $p => $ids) {
            foreach (Claims::week($p)['lines'] as $l) {
                $id = self::id($p, $l['key']);
                if (!isset($ids[$id])) {
                    continue;
                }
                unset($ids[$id]);
                $m = $l['mark'];
                // 確認事項のある行は、中身を見てから行ごとに承認する（一括で通すと確認事項が消える）
                if ($l['person_id'] === null || $l['hard'] !== [] || $l['soft'] !== [] || ($m['state'] ?? '') === 'done') {
                    $skip++;
                    continue;
                }
                if ($m !== null) {
                    Db::exec("UPDATE expense_marks SET state = 'done', over_reason = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?", [self::BULK, (int) $m['id']]);
                } else {
                    Db::exec("INSERT INTO expense_marks (person_id, store, week_key, state, over_reason) VALUES (?, ?, ?, 'done', ?)", [(int) $l['person_id'], $l['store'], $p, self::BULK]);
                }
                ChangeLog::add((int) $l['person_id'], $l['store'], $p, '承認', $m === null ? '承認前' : '差し戻し', '承認済（' . self::BULK . '）');
                $done[] = ['p' => $p, 'id' => $id, 'name' => (string) $l['name']];
            }
            $skip += count($ids);
        }
        return ['done' => $done, 'skip' => $skip];
    }

    /** 一括承認を取り消す（一括承認の印だけ承認前に戻す） @param list<string> $items 週|行の印 */
    public static function unconfirmMany(array $items): int
    {
        $n = 0;
        foreach (self::picked($items) as $p => $ids) {
            foreach (Claims::week($p)['lines'] as $l) {
                if (!isset($ids[self::id($p, $l['key'])]) || ($l['mark']['state'] ?? '') !== 'done' || ($l['mark']['over_reason'] ?? '') !== self::BULK) {
                    continue;
                }
                Db::exec('DELETE FROM expense_marks WHERE id = ?', [(int) $l['mark']['id']]);
                ChangeLog::add((int) $l['person_id'], $l['store'], $p, '承認', '承認済（' . self::BULK . '）', '承認を取消');
                $n++;
            }
        }
        return $n;
    }

    /** @return array<string, array<string, true>> 週ごとの行の印 */
    private static function picked(array $items): array
    {
        $want = [];
        foreach ($items as $it) {
            [$p, $id] = array_pad(explode('|', (string) $it, 2), 2, '');
            if (preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p) && preg_match('/^d[0-9a-f]{10}$/', $id)) {
                $want[$p][$id] = true;
            }
        }
        return $want;
    }

    /** @return array{weeks:list<array>, later:?array, entries:list<array>, files:array, monthly:list<array>, people:list<array>, sum:array} */
    public static function month(string $ym, string $today): array
    {
        $weeks = [];
        $later = null;
        $entries = [];
        foreach (Week::partsOfMonth($ym) as $part) {
            [, , $from] = Week::part($part);
            if ($from > $today) {
                $later ??= ['label' => Week::partLabel($part), 'from' => $from];
                continue;
            }
            $c = Claims::week($part);
            if ($c['lines'] === [] && $c['unsubmitted'] === []) {
                continue;
            }
            $nofile = [];
            foreach (Db::all('SELECT * FROM expense_marks WHERE week_key = ? AND store LIKE ?', [$part, self::NOFILE . '%']) as $m) {
                $nofile[(int) $m['person_id']] = $m;
            }
            $label = Week::partLabel($part);
            $es = [];
            foreach ($c['lines'] as $l) {
                $es[] = self::fromLine($l, $part, $ym, $label);
            }
            foreach ($c['unsubmitted'] as $u) {
                $es[] = self::fromUnsub($u, $part, $ym, $label, $u['person_id'] !== null ? ($nofile[$u['person_id']] ?? null) : null);
            }
            $weeks[] = ['period' => $part, 'label' => $label, 'from' => $c['from'], 'to' => $c['to'], 'ended' => $c['to'] < $today, 'ids' => array_column($es, 'id')];
            array_push($entries, ...$es);
        }
        $submitted = [];
        foreach ($entries as &$e) {
            $k = implode('|', $e['file']);
            $submitted[$k] ??= self::state(...$e['file'])['state'] === 'submitted';
            if ($e['st'] === 'ok' && $e['kind'] === 'line' && $submitted[$k]) {
                $e['st'] = 'done';
            }
        }
        unset($e);
        $files = [];
        foreach ($weeks as $w) {
            $in = array_values(array_filter($entries, fn($e) => $e['period'] === $w['period']));
            foreach (self::groups($in) as $es) {
                $files[$w['period']][] = self::row($es[0]['file'][0] === 'kr' ? 'kr' : 'agg', $es, $es[0]['file'], $w['ended'], $w['to'], $today);
            }
        }
        $monthly = [];
        $end = date('Y-m-t', strtotime($ym . '-01'));
        $kan = array_values(array_filter($entries, fn($e) => $e['file'][0] === 'kr'));
        if ($kan !== []) {
            $monthly[] = self::row('km', $kan, ['km', $ym, null], $end < $today, $end, $today, $weeks);
        }
        foreach (self::groups(array_filter($entries, fn($e) => $e['file'][0] !== 'kr')) as $es) {
            $monthly[] = self::row($es[0]['file'][0], $es, $es[0]['file'], $end < $today, $end, $today);
        }
        $open = array_values(array_filter($entries, fn($e) => in_array($e['st'], ['ng', 'chk'], true)));
        $make = count(array_filter(array_merge(array_merge(...array_values($files ?: [[]])), $monthly), fn($r) => $r['can']));
        return [
            'weeks' => $weeks, 'later' => $later, 'entries' => $entries, 'files' => $files, 'monthly' => $monthly,
            'people' => self::people($entries),
            'sum' => [
                'open' => count($open), 'ng' => count(array_filter($open, fn($e) => $e['st'] === 'ng')), 'chk' => count(array_filter($open, fn($e) => $e['st'] === 'chk')),
                'closed' => count($entries) - count($open), 'total' => count($entries),
                'amount' => array_sum(array_column($entries, 'amount')), 'make' => $make,
            ],
        ];
    }

    /** 提出管理の見出しの数：対象者（人）・未提出（人）・不備（件） @return array{people:int, unsub:int, defect:int} */
    /**
     * 一覧の1行の状況：unsub 未提出／ng 不備／chk 承認推奨／ok 承認済／done 提出済。why は確認事項（承認済はメモ）
     * @return array{st:string, why:string, memo:string}
     */
    public static function status(array $e): array
    {
        $l = $e['line'];
        if ($e['kind'] === 'unsub') {
            $memo = $e['nofile'] !== null ? (string) $e['nofile']['over_reason'] : '';
            return $e['nofile'] !== null
                ? ['st' => 'ok', 'why' => '申請不要：' . $memo, 'memo' => $memo]
                : ['st' => 'unsub', 'why' => '申請なし（' . Reminder::days($e['u']['days']) . ' 出勤）', 'memo' => ''];
        }
        $memo = (string) ($l['fill']['memo'] ?? '');
        $done = ($l['mark']['state'] ?? '') === 'done';
        $st = $e['st'] === 'done' ? 'done' : ($done ? 'ok' : ($l['hard'] !== [] ? 'ng' : 'chk'));
        $why = in_array($st, ['ok', 'done'], true)
            ? ($memo !== '' ? $memo : (string) ($l['mark']['over_reason'] ?? ''))
            : implode('・', array_unique(array_map([self::class, 'short'], array_column($e['issues'], 1))));
        return ['st' => $st, 'why' => $why, 'memo' => $memo];
    }

    public const EXPORT_HEAD = ['週', '氏名', '店舗', '地域', '開始', '終了', '日数', '電車', 'バス', 'タクシー', '特急等', '泊数', '宿泊費',
        'うち会社・パートナー負担', '合計', '状況', '確認事項', 'メモ'];

    /** 期間に掛かる行（人×店×週）。月をまたいでもよい @return list<list<string|int|null>> */
    public static function exportRows(string $from, string $to, string $today): array
    {
        $word = ['unsub' => '未提出', 'ng' => '不備', 'chk' => '承認推奨', 'ok' => '承認済', 'done' => '提出済'];
        $out = [];
        for ($ym = substr($from, 0, 7); $ym <= substr($to, 0, 7); $ym = date('Y-m', strtotime($ym . '-01 +1 month'))) {
            foreach (self::month($ym, $today)['entries'] as $e) {
                $s = self::status($e);
                $l = $e['line'];
                if ($e['kind'] === 'unsub') {
                    $days = array_values(array_filter($e['u']['days'], fn($x) => $x >= $from && $x <= $to));
                    if ($days === []) {
                        continue;
                    }
                    $out[] = [$e['week'], $e['name'], (string) $e['store'], (string) $e['area'], min($days), max($days), count($days),
                        null, null, null, null, null, null, null, null, $word[$s['st']], $s['st'] === 'ok' ? '申請不要' : '申請なし', $s['memo']];
                    continue;
                }
                if ($l['end'] < $from || $l['start'] > $to) {
                    continue;
                }
                $own = (int) ($l['own_hotel'] ?? $l['hotel_amt']);
                $out[] = [$e['week'], $e['name'], (string) $e['store'], (string) $e['area'], (string) $l['start'], (string) $l['end'], (int) $l['days'],
                    (int) $l['rail'], (int) $l['bus'], (int) $l['taxi'], (int) $l['express'], (int) $l['nights'], (int) $l['hotel_amt'], (int) $l['hotel_amt'] - $own,
                    (int) $l['claim'], $word[$s['st']],
                    implode('・', array_unique(array_map([self::class, 'short'], array_column($e['issues'], 1)))), $s['memo'] !== '' ? $s['memo'] : (string) ($l['mark']['over_reason'] ?? '')];
            }
        }
        usort($out, fn($a, $b) => [$a[4], $a[1]] <=> [$b[4], $b[1]]);
        return $out;
    }

    public static function counts(array $entries, string $area = ''): array
    {
        $es = array_values(array_filter($entries, fn($e) => $area === '' || $e['area'] === $area));
        return [
            'people' => count(array_unique(array_column($es, 'who'))),
            'unsub' => count(array_unique(array_column(array_filter($es, fn($e) => $e['kind'] === 'unsub' && $e['nofile'] === null), 'who'))),
            'defect' => count(array_filter($es, fn($e) => $e['kind'] === 'line' && in_array($e['st'], ['ng', 'chk'], true))),
        ];
    }

    /**
     * 泊まった人の宿：宿泊費が集まったか・領収書があるか
     * @return array{st:string, say:string, amt:int, nights:int, inn:string, by:string, rc:list<array>, rc_sum:int}
     */
    /** 宿泊の表に出すか：フォームで「泊まった」、またはシフトーク（関信越）で宿が要りそうな人（片道だけの日・ホテルの領収書） */
    public static function stayed(array $l): bool
    {
        return $l['hotel'] || ($l['source'] === 'shiftalk' && (($l['st']['oneway_only'] ?? []) !== []
            || array_filter($l['receipts'], fn($r) => Receipts::field($r['kind']) === 'hotel_amt')));
    }

    public static function hotel(array $l): array
    {
        $rc = array_values(array_filter($l['receipts'], fn($r) => Receipts::field($r['kind']) === 'hotel_amt'));
        $sum = array_sum(array_map(fn($r) => (int) $r['amount'], $rc));
        $shared = (bool) array_filter($rc, fn($r) => $r['people'] > 1);
        $entered = $l['hotels'] !== [] || $l['co_hotels'] !== [];
        $amt = (int) $l['hotel_amt'];
        $by = $l['co_hotels'] !== [] || $l['co_hotel'] ? ($l['own_hotel'] > 0 ? '本人・会社' : '会社') : ($amt === 0 && !empty($l['old']) ? '' : '本人');
        $hint = ($l['st']['oneway_only'] ?? []) !== [] ? 'シフトークに片道だけの日 ' . implode('・', array_map(fn($d) => date('n/j', strtotime($d)), $l['st']['oneway_only'])) : 'ホテルの領収書あり';
        $more = array_merge(array_map(fn($s) => ['ng', $s], array_filter($l['hard'] ?? [], [self::class, 'isStay'])), array_map(fn($s) => ['chk', $s], array_filter($l['soft'] ?? [], [self::class, 'isStay'])));
        [$st, $say] = match (true) {
            !$l['hotel'] => ['ng', '宿がまだ（' . $hint . '）'],
            $amt === 0 => $l['co_hotel'] ? ['chk', '会社が取った宿の額がまだ'] : ['ng', !empty($l['old']) ? '宿がまだ（旧フォームに宿泊費の欄が無い。領収書から入れる）' : (!empty($l['hotel_shared']) ? '宿泊費がまだ（領収書が何人分かまとめた物。1人分の額を入れる）' : '宿泊費がまだ')],
            $rc === [] && !$entered => ['chk', '領収書が無い（「領収書の提出」か LINE の写真で）'],
            $rc === [] => ['ok', '領収書を見て事務が入力'],
            $shared => ['chk', '領収書が何人分かまとめた物'],
            $sum !== $amt => ['ng', '領収書の額と違う（領収書 ' . number_format($sum) . '円）'],
            default => ['ok', '宿泊費・領収書あり'],
        };
        // 宿にかかわる確認事項（移動時間・会社払いの宿の写真 など）は、上で見ていなくても宿泊の表に出す（交通費の表には出さない）
        if ($more !== []) {
            $worst = in_array('ng', array_column($more, 0), true) ? 'ng' : 'chk';
            if ($st === 'ok') {
                [$st, $say] = [$worst, self::short($more[0][1]) . (count($more) > 1 ? ' ほか' : '')];
            } elseif ($worst === 'ng') {
                $st = 'ng';
            }
        }
        return [
            'st' => $st, 'say' => $say, 'amt' => $amt, 'nights' => (int) $l['nights'],
            'inn' => implode('・', array_unique(array_column(array_merge($l['hotels'], $l['co_hotels']), 'hotel'))),
            'by' => $by, 'rc' => $rc, 'rc_sum' => $sum,
        ];
    }

    /** 宿にかかわる確認事項か（宿泊の表で見る）。宿泊有りの往復の数（1往復・途中で家に帰った回数）は交通費の欄なので交通費 */
    public static function isStay(string $s): bool
    {
        return !str_starts_with($s, '首都圏の宿泊有りは1往復') && !str_starts_with($s, '泊数（') && preg_match('/宿|ホテル|泊|移動時間|片道しか無い日/u', $s) === 1;
    }

    /** 交通費の欄だけで見た判定（宿の不足は宿泊の表に出す） @return array{0:string, 1:string} */
    public static function travel(array $e): array
    {
        if (in_array($e['st'], ['ok', 'done'], true)) {
            return [$e['st'], ''];
        }
        $mine = array_values(array_filter($e['issues'], fn($x) => !self::isStay($x[1])));
        if ($mine === []) {
            return ['ok', '宿は「宿泊」で確認'];
        }
        return [in_array('ng', array_column($mine, 0), true) ? 'ng' : 'chk', self::short($mine[0][1]) . (count($mine) > 1 ? ' ほか' : '')];
    }

    /** ファイル（種類・期間・単発の店）の今：none / draft（止まった所あり）/ made / submitted。出した版があればそれ */
    public static function state(string $kind, string $period, ?string $label): array
    {
        $vs = Builder::versions($kind, $period, $label);
        $o = array_values(array_filter($vs, fn($v) => $v['submitted_at'] !== null))[0] ?? ($vs[0] ?? null);
        return ['id' => $o['id'] ?? null, 'at' => $o['submitted_at'] ?? ($o['made_at'] ?? null),
            'state' => $o === null ? 'none' : ($o['submitted_at'] !== null ? 'submitted' : ((int) $o['blocked'] ? 'draft' : 'made'))];
    }

    private static function fromLine(array $l, string $part, string $ym, string $label): array
    {
        $file = $l['separate'] !== null ? ['ss', $ym, $l['separate']] : ($l['area'] === '関信越' ? ['kr', $part, null] : ['sm', $ym, null]);
        $issues = array_merge(array_map(fn($s) => ['ng', $s], $l['hard']), array_map(fn($s) => ['chk', $s], $l['soft']));
        $returned = ($l['mark']['state'] ?? '') === 'returned';
        if ($returned) {
            $issues[] = ['chk', '差し戻し中（本人の出し直し待ち）'];
        }
        $st = $l['hard'] !== [] ? 'ng' : ($l['soft'] !== [] || $returned ? 'chk' : 'ok');
        return [
            'id' => self::id($part, $l['key']), 'kind' => 'line', 'period' => $part, 'week' => $label, 'who' => $l['who'], 'pid' => $l['person_id'],
            'name' => $l['name'], 'store' => $l['store'], 'area' => $l['area'], 'sep' => $l['separate'], 'file' => $file,
            'st' => $st, 'issues' => $issues, 'short' => $issues !== [] ? self::short($issues[0][1]) : '', 'amount' => (int) $l['claim'],
            'role' => $l['role'], 'line' => $l, 'u' => null, 'nofile' => null,
        ];
    }

    private static function fromUnsub(array $u, string $part, string $ym, string $label, ?array $mark): array
    {
        $where = (string) ($u['store'] ?? ($u['cells'][0] ?? ''));
        $area = Store::area($where);
        $from = $u['from'] ?? ['シフト'];
        $issue = sprintf('申請が無い（%sでは %s に出勤）', $from === ['ネーム'] ? 'LINE のネーム' : ($from === ['シフト'] ? '総合シフト' : 'LINE のネームと総合シフト'), Reminder::days($u['days']));
        if ($u['person_id'] === null) {
            $issue .= '。名前が台帳の誰か決まっていない';
        }
        return [
            'id' => self::id($part, 'u:' . $u['who']), 'kind' => 'unsub', 'period' => $part, 'week' => $label, 'who' => $u['who'], 'pid' => $u['person_id'],
            'name' => $u['name'], 'store' => $where, 'area' => $area, 'sep' => null,
            'file' => $area === '関信越' ? ['kr', $part, null] : ['sm', $ym, null],
            'st' => $mark !== null ? 'ok' : 'ng', 'issues' => $mark !== null ? [] : [['ng', $issue]], 'short' => $mark !== null ? '' : '申請なし', 'amount' => 0,
            'role' => '', 'line' => null, 'u' => $u, 'nofile' => $mark,
        ];
    }

    /** @return array<string, list<array>> 同じファイルに入る物ごと（関信越 → 首都圏 → 単発の店） */
    private static function groups(array $entries): array
    {
        $out = [];
        foreach ($entries as $e) {
            $out[implode('|', $e['file'])][] = $e;
        }
        uksort($out, fn($a, $b) => [self::order($a), $a] <=> [self::order($b), $b]);
        return $out;
    }

    private static function order(string $k): int
    {
        return ['kr' => 0, 'km' => 0, 'sm' => 1, 'ss' => 2][explode('|', $k)[0]] ?? 3;
    }

    /**
     * 提出状況の1行。kind：kr（週の費用報告書）／agg（月のファイルに入る週の分）／km・sm・ss（月のファイル）。
     * 作れる＝期間が終わっていて、不足（ファイルが止まる物）が無く、まだ作っていないか止まった下書きだけ
     */
    private static function row(string $kind, array $es, array $file, bool $ended, string $end, string $today, array $weeks = []): array
    {
        $ng = count(array_filter($es, fn($e) => $e['st'] === 'ng' && $e['kind'] === 'line'));
        $miss = count(array_filter($es, fn($e) => $e['st'] === 'ng' && $e['kind'] === 'unsub'));
        $chk = count(array_filter($es, fn($e) => $e['st'] === 'chk'));
        $f = self::state(...$file);
        $name = match ($file[0]) {
            'kr' => '関信越 費用報告書',
            'km' => '関信越 実費明細r6',
            'sm' => '首都圏 交通費等内訳書',
            default => '【' . $file[2] . '】首都圏交通費等内訳書',
        };
        $why = '';
        if ($kind === 'agg') {
            $why = '月次で作成';
        } elseif ($f['state'] === 'submitted') {
            $why = '';
        } elseif (!$ended) {
            $why = ($kind === 'kr' ? '週末' : '月末') . '（' . date('n/j', strtotime($end)) . '）以降に作成可';
        } elseif ($ng > 0) {
            $why = '不足を直すと作成できる';
        } elseif ($kind === 'km') {
            // 費用報告書は先週分までを毎回入れて出す。月の最後の週の分を出していれば、r6 と合わせられる
            $last = null;
            foreach ($weeks as $w) {
                if (array_filter($es, fn($e) => $e['period'] === $w['period']) !== []) {
                    $last = $w;
                }
            }
            $why = $last !== null && self::state('kr', $last['period'], null)['state'] !== 'submitted' ? '費用報告書（' . $last['label'] . 'まで）の提出が先' : '';
        } elseif ($kind === 'ss') {
            $why = '首都圏と一緒に作成';
        }
        $can = $kind !== 'agg' && $kind !== 'ss' && $ended && $ng === 0 && $why === '' && in_array($f['state'], ['none', 'draft'], true);
        $sts = array_column($es, 'st');
        $st = in_array('ng', $sts, true) ? 'ng' : (in_array('chk', $sts, true) ? 'chk' : ($f['state'] === 'submitted' || ($kind === 'agg' && !array_diff($sts, ['done'])) ? 'done' : 'ok'));
        return [
            'kind' => $kind, 'file' => $file, 'name' => $name, 'cad' => match ($kind) { 'kr' => '週次', 'agg' => '月次へ集計', default => '月次' },
            'n' => count($es), 'amount' => array_sum(array_column($es, 'amount')), 'st' => $st, 'ng' => $ng, 'miss' => $miss, 'chk' => $chk,
            'area' => $es[0]['area'], 'sep' => $file[2], 'period' => $es[0]['period'], 'f' => $f, 'why' => $why, 'can' => $can,
        ];
    }

    /** 人別確認：人ごとに、月の行を週の順で。未処理のある人が先（不足のある人がいちばん先） */
    private static function people(array $entries): array
    {
        $out = [];
        foreach ($entries as $e) {
            $p = &$out[$e['who']];
            $p ??= ['who' => $e['who'], 'name' => $e['name'], 'pid' => $e['pid'], 'areas' => [], 'role' => '', 'entries' => [], 'amount' => 0];
            $p['areas'][$e['area']] = true;
            $p['role'] = $p['role'] !== '' ? $p['role'] : $e['role'];
            $p['entries'][] = $e;
            $p['amount'] += $e['amount'];
            unset($p);
        }
        foreach ($out as &$p) {
            $sts = array_column($p['entries'], 'st');
            $p['open'] = in_array('ng', $sts, true) ? 2 : (in_array('chk', $sts, true) ? 1 : 0);
            $p['co'] = Reminder::company($p['pid']);
            $p['area'] = implode('・', array_keys($p['areas']));
            $first = array_values(array_filter($p['entries'], fn($e) => in_array($e['st'], ['ng', 'chk'], true)))[0] ?? null;
            $p['first'] = $first['id'] ?? $p['entries'][0]['id'];
            $p['short'] = $first !== null ? $first['short'] . (count(array_filter($p['entries'], fn($e) => in_array($e['st'], ['ng', 'chk'], true))) > 1 ? ' ほか' : '') : '';
        }
        unset($p);
        $list = array_values($out);
        usort($list, fn($a, $b) => [-$a['open'], $a['name']] <=> [-$b['open'], $b['name']]);
        return $list;
    }

    /** 確認事項の中身（括弧の中の数・日付・額）。作業の指示の文は出さない */
    public static function detail(string $s): string
    {
        if (preg_match('/（(.+?)）/u', $s, $m)) {
            $t = $m[1];
        } elseif (preg_match('/：(.+)$/u', $s, $m)) {
            $t = $m[1];
        } else {
            return '';
        }
        $keep = array_filter(preg_split('/。/u', $t) ?: [], fn($x) => trim($x) !== '' && !preg_match('/(入れる|聞く|確かめる|選ぶ|送ってもらう|残す|消す|結ぶ|出し直|書き方|開いて|する）?$)/u', $x));
        return strtr(implode('。', $keep), [
            'フォームの額を使っている' => 'フォームの金額を採用', '旧フォームに欄が無く、シフト表にも無い' => '旧様式に該当欄がなく、シフト表にも記載なし',
            '旧フォームに欄が無い' => '旧様式に該当欄なし', 'ほとんどは会社が払った宿' => '多くは会社手配の宿', 'に要る' => 'に必要', '週の表の人数' => '週次報告の人数',
            'いちばん新しい物を使った' => '最新の申請を採用', '今は1往復で計算' => '現在は1往復で計算',
            'シフト表に名前があるだけでは出た証拠にならない' => 'シフト表の記載のみでは出勤の根拠にならない', '払った人が「領収書の提出」で出す' => '支払者が「領収書の提出」で提出',
            '入れた額' => '入力額', '決まるまでどのファイルにも入らない' => '確定まで出力対象外',
            '本人の宿泊費と、会社・パートナーが払った宿の両方があり、合わせて ' => '本人立替と会社・パートナー負担の宿泊が併存。計 ', '・出た日は ' => '・出勤 ',
        ]);
    }

    /** 一覧の「確認事項」に出す短い言い方 */
    public static function short(string $s): string
    {
        foreach ([
            '名前「' => '氏名未照合', '店舗「' => '地域未設定', '起点か終点が空' => '区間未入力', '月をまたいで' => '月跨ぎ', '終了日が開始日より前' => '期間誤り',
            '泊まったのに宿泊費が 0' => '宿泊費未入力', '宿泊費がまだ' => '宿泊費未入力', '会社が取った宿の額がまだ' => '会社手配宿泊費未入力', '出勤した日数が' => '出勤日数不明',
            '金額相違' => '金額相違', '首都圏の宿泊有りは1往復' => '宿泊時の往復超過', '役割が空' => '役割未入力', '役割が分からない' => '役割不明', '移動時間が読めない' => '移動時間未入力', '移動時間がまだ' => '移動時間未入力',
            'ホテルの名前と料金がまだ' => 'ホテル名・宿泊費未入力', '宿泊費が領収書の額と違う' => '宿泊費・領収書不一致', '領収書の写真が小さい' => '領収書画像不鮮明',
            '会社が払った宿の領収書の写真が無い' => '会社手配宿の領収書未提出', '会社が払った宿の額が領収書と違う' => '会社手配宿・領収書不一致',
            '領収書の写真が無い' => '領収書未提出', '起点が前の申請' => '起点変更', 'LINE の実施報告に名前が無い日' => '実施報告なし',
            '片道しか無い日' => '片道のみの日あり', '同じ週・同じ店の申請が' => '申請重複', '宿の領収書が何人分か' => '領収書複数人分', '差し戻し中' => '差戻し中',
            '申請が無い' => '申請なし',
            '領収書の重複の疑い' => '領収書重複の疑い', '有料道路・駐車場・車' => '有料道路・車両費', '二重請求の疑い' => '宿泊費二重請求の疑い', '宿が二重' => '宿泊重複の疑い',
            '泊数（' => '泊数・日数不一致', '特急と有料道路の内訳' => '特急・有料道路内訳不明', '役割がシフトーク' => '役割不一致', '実施報告が無い日' => '実施報告なし',
        ] as $head => $word) {
            if (str_starts_with($s, $head)) {
                return $word;
            }
        }
        if (preg_match('/^(\d+)日分不足/u', $s, $m)) {
            return $m[1] . '日分不足';
        }
        if (preg_match('/領収書（.+）があるのに/u', $s)) {
            return '領収書あり・申請額0';
        }
        if (str_contains($s, 'が領収書の額と違う')) {
            return '領収書不一致';
        }
        return mb_substr((string) preg_replace('/[（：].*$/u', '', $s), 0, 20);
    }
}
