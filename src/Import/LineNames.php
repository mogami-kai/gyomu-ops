<?php
declare(strict_types=1);

namespace App\Import;

use App\Config;
use App\Db;
use App\People\Ledger;
use App\Web\UserError;

/**
 * フロンチャーのグループの「ネーム」（店と日・DL/CL・名前（カナ））を読む。読むだけ。
 * 同じ店・同じ日が何度も出たら、後に送った発言を使う（修正版・確定版・差し替え）。
 */
final class LineNames
{
    private const HEAD = '/^(.*?)[\s]*(\d{1,2})日?(?:[\s]*([\-〜~～、,.・])[\s]*(\d{1,2}))?日$/u';
    private const NAME = '/(?:(\d{1,2}(?:[\s]*[\-〜~～、,.・][\s]*\d{1,2})*)日?)?[\s]*([^\s:→、,.\d()★☆]+(?:[\s]+[^\s:→、,.\d()★☆]+)?)[\s]*\([\s]*([ァ-ヶー・\s]+)\)/u';

    /**
     * 1つの発言から店ごとの割り振りを読む。ネームでなければ []。
     * @return list<array{store:string, dates:list<string>, people:list<array{name:string, kana:string, role:string, dates:list<string>}>}>
     */
    public static function parse(string $text, string $postedDay): array
    {
        $t = \Normalizer::normalize(str_replace("\r", '', $text), \Normalizer::FORM_KC) ?: $text;
        if (!preg_match('/(DL|CL)\s*:/u', $t)) {
            return [];
        }
        $out = [];
        $cur = null;
        $role = '';
        foreach (explode("\n", $t) as $line) {
            $line = trim((string) preg_replace('/[\s]+/u', ' ', $line));
            if ($line === '') {
                continue;
            }
            if (!str_contains($line, '(') && !str_contains($line, ':') && preg_match(self::HEAD, $line, $h)) {
                $store = trim((string) preg_replace('/^(@\S+\s*)+|^.*?\s(?=\S*(電機|デンキ|カメラ|ジョーシン|エディオン|ケーズ|コジ|ヨドバシ|ノジマ|ドコモ|au))/u', '', $h[1]));
                $dates = self::dates($h[2] . (($h[3] ?? '') !== '' ? $h[3] . $h[4] : ''), $postedDay);
                if ($dates === []) {
                    continue;
                }
                if ($store === '' && $cur !== null) {
                    $store = $cur['store'];
                }
                if ($store === '' || mb_strlen($store) > 40) {
                    continue;
                }
                if ($cur !== null && $cur['people'] !== []) {
                    $out[] = $cur;
                }
                $cur = ['store' => $store, 'dates' => $dates, 'people' => []];
                $role = '';
                continue;
            }
            if ($cur === null) {
                continue;
            }
            if (preg_match('/^(DL|CL)\s*:/u', $line, $r)) {
                $role = $r[1];
                $line = (string) preg_replace('/^(DL|CL)\s*:\s*/u', '', $line);
            }
            if (!preg_match_all(self::NAME, $line, $ms, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($ms as $m) {
                $name = trim((string) preg_replace('/^(→|-)+/u', '', $m[2]));
                if ($name === '' || str_contains($name, '調整') || str_contains($name, '駅')) {
                    continue;
                }
                $days = ($m[1] ?? '') !== '' ? array_values(array_intersect(self::dates($m[1], $postedDay, $cur['dates']), $cur['dates'])) : $cur['dates'];
                $cur['people'][] = ['name' => $name, 'kana' => trim((string) preg_replace('/\s+/u', ' ', $m[3])), 'role' => $role, 'dates' => $days ?: $cur['dates']];
            }
        }
        if ($cur !== null && $cur['people'] !== []) {
            $out[] = $cur;
        }
        return $out;
    }

    /** 「17-20」「10、11」「27.30」「12日〜15」を日付に。月は送った日から（送った日より10日以上前の日なら翌月） @return list<string> */
    private static function dates(string $s, string $postedDay, array $within = []): array
    {
        $s = str_replace('日', '', $s);
        $nums = [];
        foreach (preg_split('/[\s]*[、,.・][\s]*/u', $s) ?: [] as $part) {
            if (preg_match('/^(\d{1,2})[\s]*[\-〜~～][\s]*(\d{1,2})$/u', $part, $m)) {
                $a = (int) $m[1];
                $b = (int) $m[2];
                if ($b < $a && 31 - $a + $b <= 14) {
                    array_push($nums, ...range($a, 31), ...range(1, $b));
                } elseif ($b >= $a && $b - $a <= 14) {
                    array_push($nums, ...range($a, $b));
                }
            } elseif (preg_match('/^\d{1,2}$/', $part)) {
                $nums[] = (int) $part;
            }
        }
        $pd = (int) substr($postedDay, 8, 2);
        $base = substr($postedDay, 0, 7) . '-01';
        $out = [];
        foreach ($nums as $n) {
            if ($n < 1 || $n > 31) {
                continue;
            }
            $ym = $n < $pd - 10 ? date('Y-m', strtotime($base . ' +1 month')) : substr($base, 0, 7);
            if ($within !== []) {
                $hit = array_values(array_filter($within, fn($d) => (int) substr($d, 8, 2) === $n));
                if ($hit !== []) {
                    $out[] = $hit[0];
                    continue;
                }
            }
            if (checkdate((int) substr($ym, 5, 2), $n, (int) substr($ym, 0, 4))) {
                $out[] = sprintf('%s-%02d', $ym, $n);
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    /** 発言の一覧から入れる。同じ発言は2回入れない @return array{rows:int, seen:int} */
    public static function store(array $messages): array
    {
        $rows = 0;
        $seen = 0;
        foreach ($messages as $msg) {
            $blocks = self::parse($msg['text'], $msg['day']);
            if ($blocks === []) {
                continue;
            }
            $seen++;
            $key = sha1($msg['day'] . '|' . $msg['hhmm'] . '|' . trim((string) preg_replace('/\s+/u', ' ', $msg['text'])));
            foreach ($blocks as $b) {
                $sk = self::storeKey($b['store']);
                foreach ($b['people'] as $p) {
                    $pid = Ledger::byName($p['name']);
                    foreach ($p['dates'] as $d) {
                        $rows += Db::exec(
                            'INSERT IGNORE INTO line_names (msg_key, posted_day, posted_at, store, store_key, the_date, raw_name, kana, role, person_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                            [$key, $msg['day'], $msg['hhmm'], mb_substr($b['store'], 0, 160), mb_substr($sk, 0, 160), $d, mb_substr($p['name'], 0, 80), mb_substr($p['kana'], 0, 80), $p['role'], $pid]
                        );
                    }
                }
            }
        }
        return ['rows' => $rows, 'seen' => $seen];
    }

    /** 店の呼び名の違い（コジビック／コジマ×ビックカメラ、ヤマダ電機／ヤマダデンキTLS、〇〇イオンモール店）をそろえた鍵 */
    public static function storeKey(string $store): string
    {
        $s = \App\Expense\Store::key($store);
        $chain = '';
        foreach (['コジマビックカメラ' => 'kb', 'コジビック' => 'kb', 'ヤマダ電機' => 'ym', 'ヤマダデンキ' => 'ym', 'ヤマダ' => 'ym', 'ビックカメラ' => 'bc', 'コジマ' => 'kj',
            'ジョーシン' => 'js', 'エディオン' => 'ed', 'ケーズデンキ' => 'ks', 'ケーズ' => 'ks', 'ノジマ' => 'nj', 'ヨドバシカメラ' => 'yd', 'ヨドバシ' => 'yd'] as $head => $c) {
            if (str_starts_with($s, $head)) {
                [$chain, $s] = [$c, substr($s, strlen($head))];
                break;
            }
        }
        $s = (string) preg_replace('/^(tls|tl|new|jr)+/u', '', $s);
        $s = (string) preg_replace('/(イオンモール|イオン|インター|駅前|駅|店)+$/u', '', $s);
        return $s !== '' ? $chain . $s : \App\Expense\Store::key($store);
    }

    /** Mac の line-sync の保存から、設定のトーク（line_names_talk）を読んで入れる。保存が無ければ何もしない */
    public static function refresh(): ?array
    {
        $db = (string) Config::get('line_sync_db');
        if (!is_file($db)) {
            return null;
        }
        $last = Db::value('SELECT MAX(posted_day) FROM line_names');
        $since = $last ? date('Y-m-d', strtotime($last . ' -3 day')) : date('Y-m-d', strtotime('-120 day'));
        try {
            $msgs = LineReports::fromLineSync($db, self::talk(), $since);
        } catch (UserError) {
            return null;
        }
        return self::store($msgs);
    }

    /**
     * 期間に入る人（店・日ごとに一番新しい発言の分だけ）。台帳の誰か決まらない名前は person_id = null
     * @return list<array{store:string, the_date:string, raw_name:string, kana:string, role:string, person_id:?int, posted:string}>
     */
    public static function between(string $from, string $to): array
    {
        $rows = Db::all(
            'SELECT n.* FROM line_names n JOIN (SELECT store_key, the_date, MAX(CONCAT(posted_day, " ", posted_at)) AS at FROM line_names WHERE the_date BETWEEN ? AND ? GROUP BY store_key, the_date) x
               ON x.store_key = n.store_key AND x.the_date = n.the_date AND x.at = CONCAT(n.posted_day, " ", n.posted_at) ORDER BY n.the_date, n.store_key, n.id',
            [$from, $to]
        );
        return array_map(fn(array $r): array => [
            'store' => $r['store'], 'the_date' => $r['the_date'], 'raw_name' => $r['raw_name'], 'kana' => $r['kana'], 'role' => $r['role'],
            'person_id' => $r['person_id'] === null ? null : (int) $r['person_id'], 'posted' => $r['posted_day'] . ' ' . $r['posted_at'],
        ], $rows);
    }

    /** いちばん新しいネームの発言の日時 */
    public static function latest(): ?string
    {
        $v = Db::value('SELECT MAX(CONCAT(posted_day, " ", posted_at)) FROM line_names');
        return $v === null ? null : (string) $v;
    }

    public static function talk(): string
    {
        return (string) Config::get('line_names_talk');
    }
}
