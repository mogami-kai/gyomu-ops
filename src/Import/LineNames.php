<?php
declare(strict_types=1);

namespace App\Import;

use App\Config;
use App\Db;
use App\Expense\Week;
use App\People\Ledger;
use App\Web\UserError;

/**
 * フロンチャーとネクセルのグループの「ネーム」（店と日・DL/CL/GL・名前（カナ））を読む。読むだけ。
 * 同じ枠が何度も出たら、後に送った発言を使う（修正版・確定版・差し替え）。
 * 枠：フロンチャーは店×日（店ごとに送る）、ネクセルは日×役割（その週の全員をまとめて送り直す。店の無い提案もある）
 */
final class LineNames
{
    public const CLIENTS = ['frontier' => 'フロンチャー', 'nexcel' => 'ネクセル'];

    private const HEAD = '/^(.*?)[\s]*(\d{1,2})日?(?:[\s]*([\-〜~～、,.・])[\s]*(\d{1,2}))?日$/u';
    private const NAME = '/(?:(\d{1,2}(?:[\s]*[\-〜~～、,.・][\s]*\d{1,2})*)\s*日?\s*(?:のみ)?)?[\s]*([^\s:→、,.\d()★☆]+(?:[\s]+[^\s:→、,.\d()★☆]+)?)[\s]*\([\s]*([ァ-ヶー・\s]+)\)/u';

    /**
     * 1つの発言から店ごとの割り振りを読む。ネームでなければ []。
     * @return list<array{store:string, dates:list<string>, people:list<array{name:string, kana:string, role:string, dates:list<string>}>}>
     */
    public static function parse(string $text, string $postedDay, string $client = 'frontier'): array
    {
        return $client === 'nexcel' ? self::parseNexcel($text, $postedDay) : self::parseFrontier($text, $postedDay);
    }

    private static function parseFrontier(string $text, string $postedDay): array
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
            // GL・CH の行も役割の切り替え（前の DL・CL のままにしない）
            if (preg_match('/^(DL|CL|GL|CH)\s*:/u', $line, $r)) {
                $role = $r[1];
                $line = (string) preg_replace('/^(DL|CL|GL|CH)\s*:\s*/u', '', $line);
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
        // [日, 折り返したか]：「30-2」「30、31、1、2」の 1・2 は、前の日の翌月
        $nums = [];
        $wrap = false;
        $last = 0;
        $add = function (int $n) use (&$nums, &$wrap, &$last): void {
            $wrap = $wrap || ($last > 0 && $n < $last && $last - $n >= 14);
            $nums[] = [$n, $wrap];
            $last = $n;
        };
        foreach (preg_split('/[\s]*[、,.・][\s]*/u', $s) ?: [] as $part) {
            if (preg_match('/^(\d{1,2})[\s]*[\-〜~～][\s]*(\d{1,2})$/u', $part, $m)) {
                $a = (int) $m[1];
                $b = (int) $m[2];
                if ($b < $a && 31 - $a + $b <= 14) {
                    array_map($add, [...range($a, 31), ...range(1, $b)]);
                } elseif ($b >= $a && $b - $a <= 14) {
                    array_map($add, range($a, $b));
                }
            } elseif (preg_match('/^\d{1,2}$/', $part)) {
                $add((int) $part);
            }
        }
        $pd = (int) substr($postedDay, 8, 2);
        $base = substr($postedDay, 0, 7) . '-01';
        $first = $nums[0][0] ?? 0;
        $start = $first > 0 && $first < $pd - 10 ? date('Y-m', strtotime($base . ' +1 month')) : substr($base, 0, 7);
        $out = [];
        foreach ($nums as [$n, $wrapped]) {
            if ($n < 1 || $n > 31) {
                continue;
            }
            $ym = $wrapped ? date('Y-m', strtotime($start . '-01 +1 month')) : ($n < $pd - 10 ? date('Y-m', strtotime($base . ' +1 month')) : substr($base, 0, 7));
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

    private const ROLE = '/^(DL|CL|GL|CH)\s*[:;]\s*(.*)$/u';
    private const KANA = '\(([ァ-ヶー・\s]+)\)';
    private const DAYS = '\d{1,2}(?:\s*日?\s*[\-〜~、,.・]\s*\d{1,2})*';
    private const CHAINS = '/ヨドバシ|ビック|ヤマダ|ケーズ|ノジマ|エディオン|ジョーシン|コジマ|コジビック|ドコモ|docomo/u';

    /**
     * ネクセルのグループのネーム。見出し（12月1w・19、20日・〇ヨドバシ池袋・・イベント(19〜23)）の下に「CL：名前」と次の行の「(カナ)」。
     * 店の書いていない提案は店を空（未定）にする。日の分からない人は読まない（$undated のときだけ日を空で返す）
     */
    private static function parseNexcel(string $text, string $postedDay, bool $undated = false): array
    {
        $t = \Normalizer::normalize(str_replace("\r", '', $text), \Normalizer::FORM_KC) ?: $text;
        if (!preg_match('/(DL|CL|GL)\s*[:;]/u', $t)) {
            return [];
        }
        $lines = [];
        foreach (explode("\n", $t) as $i => $line) {
            $line = trim((string) preg_replace('/\s+/u', ' ', $line));
            if ($i === 0) {
                $line = self::dropSender($line, $postedDay);
            }
            $line = trim((string) preg_replace(['/\s*[★☆※].*$/u', '/@\S+/u'], '', $line));
            if ($line === '') {
                continue;
            }
            if ($lines !== [] && preg_match('/^' . self::KANA . '$/u', $line)) {
                $lines[count($lines) - 1] .= ' ' . $line;
                continue;
            }
            $lines[] = $line;
        }
        $isRole = fn(int $i): bool => isset($lines[$i]) && (bool) preg_match(self::ROLE, $lines[$i]);
        $out = [];
        $base = '';
        $store = '';
        $dates = [];
        $role = '';
        $pending = null;
        foreach ($lines as $i => $line) {
            if (preg_match(self::ROLE, $line, $m)) {
                $role = $m[1];
                $line = $m[2];
                $pending = null;
                if (!preg_match('/' . self::KANA . '/u', $line)) {
                    if (preg_match('/^' . self::DAYS . '\s*日?$/u', $line)) {
                        $pending = $line;
                    }
                    continue;
                }
            } elseif (!preg_match('/' . self::KANA . '/u', $line)) {
                if ($role !== '' && !$isRole($i + 1) && preg_match('/^' . self::DAYS . '\s*日?$/u', $line) && preg_match('/' . self::KANA . '/u', $lines[$i + 1] ?? '')) {
                    $pending = $line;
                    continue;
                }
                $h = self::head($line, $postedDay);
                if ($h === null || ($h['bare'] && !$isRole($i + 1))) {
                    continue;
                }
                if ($h['reset']) {
                    $base = $store = '';
                    continue;
                }
                if ($h['week']) {
                    $base = $store = '';
                }
                if ($h['store'] !== null) {
                    $base = $store = $h['store'];
                }
                if ($h['slot'] !== null) {
                    $store = trim($base . ' ' . $h['slot']);
                }
                if ($h['dates'] !== []) {
                    $dates = $h['dates'];
                }
                continue;
            }
            if (!preg_match_all('/(?:(' . self::DAYS . ')\s*日?\s*(?:のみ)?[\s、,]*)?([^\s:→、,.\d()]+(?:\s+[^\s:→、,.\d()]+)?)\s*(?:(' . self::DAYS . ')\s*日?\s*)?(?:\((' . self::DAYS . ')\)\s*)?' . self::KANA . '/u', $line, $ms, PREG_SET_ORDER)) {
                continue;
            }
            foreach ($ms as $m) {
                $days = ($m[1] ?? '') !== '' ? $m[1] : (($m[3] ?? '') !== '' ? $m[3] : (($m[4] ?? '') !== '' ? $m[4] : $pending));
                $pending = null;
                $ds = $days !== null ? self::dates($days, $postedDay, $dates) : $dates;
                if ($ds === [] && !$undated) {
                    continue;
                }
                $out[$store] ??= ['store' => $store, 'dates' => [], 'people' => []];
                $out[$store]['people'][] = ['name' => trim($m[2]), 'kana' => trim((string) preg_replace('/\s+/u', ' ', $m[5])), 'role' => $role, 'dates' => $ds];
                $out[$store]['dates'] = array_values(array_unique(array_merge($out[$store]['dates'], $ds)));
                sort($out[$store]['dates']);
            }
        }
        return array_values($out);
    }

    /** 1行目の先頭は送った人の名前（「齋藤朝日 12月1w」）。見出しや役割が後ろにあればそこから、無ければ読まない */
    private static function dropSender(string $line, string $postedDay): string
    {
        $w = explode(' ', $line);
        for ($k = 1; $k <= 2 && $k < count($w); $k++) {
            $rest = implode(' ', array_slice($w, $k));
            if (preg_match(self::ROLE, $rest) || (($h = self::head((string) preg_replace('/@\S+/u', '', $rest), $postedDay)) !== null && !$h['bare'])) {
                return $rest;
            }
        }
        return '';
    }

    /**
     * 見出しの行：週（12月1w・3週目・最終週）、日（19、20日・12月12、13日・11/7、8・(18〜23)）、店（〇池袋・ヨドバシ錦糸町・23日 川崎）、枠（・イベント(19日〜23日)）。
     * 文章の行は null。「↑」の行は前の組の注記で、後ろは店の決まっていない別の組
     * @return array{dates:list<string>, week:bool, store:?string, slot:?string, bare:bool, reset:bool}|null
     */
    private static function head(string $line, string $postedDay): ?array
    {
        $h = ['dates' => [], 'week' => false, 'store' => null, 'slot' => null, 'bare' => false, 'reset' => false];
        if (str_starts_with($line, '↑')) {
            return ['reset' => true] + $h;
        }
        $mark = (bool) preg_match('/^[〇◯○■□●]/u', $line);
        if (preg_match('/^・\s*([^(]+?)\s*\((.+)\)$/u', $line, $m)) {
            $h['slot'] = trim($m[1]);
            $line = $m[2];
        }
        $s = (string) preg_replace('/^[〇◯○■□●・]\s*/u', '', $line);
        [$py, $pm] = [(int) substr($postedDay, 0, 4), (int) substr($postedDay, 5, 2)];
        $ym = function (?string $mon) use ($py, $pm): string {
            $mo = $mon === null || $mon === '' ? $pm : (int) $mon;
            $y = $mo < $pm - 6 ? $py + 1 : ($mo > $pm + 6 ? $py - 1 : $py);
            return sprintf('%04d-%02d', $y, $mo);
        };
        $weekDates = [];
        if (preg_match('/(?:(\d{1,2})月\s*)?(\d)\s*(?:[wW]|週目?)(?!目|以降)/u', $s, $m)) {
            [$mon] = Week::range($ym($m[1]) . '-' . (int) $m[2]);
            $weekDates = [date('Y-m-d', strtotime($mon . ' +5 days')), date('Y-m-d', strtotime($mon . ' +6 days'))];
            $s = str_replace($m[0], ' ', $s);
            $h['week'] = true;
        } elseif (preg_match('/(?:(\d{1,2})月\s*)?最終週/u', $s, $m)) {
            $y = $ym($m[1] ?? null);
            for ($n = 6; $n >= 1; $n--) {
                [$mon] = Week::range($y . '-' . $n);
                if (substr(date('Y-m-d', strtotime($mon . ' +3 days')), 0, 7) === $y) {
                    $weekDates = [date('Y-m-d', strtotime($mon . ' +5 days')), date('Y-m-d', strtotime($mon . ' +6 days'))];
                    break;
                }
            }
            $s = str_replace($m[0], ' ', $s);
            $h['week'] = true;
        }
        if (preg_match('#(\d{1,2})/(\d{1,2})((?:\s*[、,]\s*\d{1,2})*)#u', $s, $m)) {
            $h['dates'] = self::dates($m[2] . $m[3], $ym($m[1]) . '-01');
            $s = str_replace($m[0], ' ', $s);
        } elseif (preg_match('/(?:(\d{1,2})月\s*)?(\d{1,2}(?:\s*日)?(?:\s*[\-〜~、,・]?\s*\d{1,2}(?:\s*日)?)*)/u', $s, $m)
            && ($h['slot'] !== null || str_contains($m[2], '日') || preg_match('/[\-〜~、,・]/u', $m[2]))) {
            $d = (string) preg_replace(['/日\s*(?=\d)/u', '/日/u'], ['、', ''], $m[2]);
            $h['dates'] = ($m[1] ?? '') !== '' ? self::dates($d, $ym($m[1]) . '-01') : self::dates($d, $postedDay);
            $s = str_replace($m[0], ' ', $s);
        }
        if ($h['dates'] === []) {
            $h['dates'] = $weekDates;
        }
        $rest = trim((string) preg_replace(['/こちら|の人材のご提案です|ご提案人材です|のご提案です|ご提案です|人材|です|の/u', '/[\s、,。!?()]+/u'], ['', ' '], $s));
        if ($rest === '') {
            if ($mark) {
                $h['store'] = '';
            }
            return $h['dates'] !== [] || $h['week'] || $mark ? $h : null;
        }
        $rest = (string) preg_replace('/\s+/u', '', $rest);
        $chain = (bool) preg_match(self::CHAINS, $rest);
        if (!$mark && !$chain && (!preg_match('/^[\p{Han}\p{Katakana}ー]{2,10}$/u', $rest) || preg_match('/確定|追加|変更|提案|未定|候補|以上|ガール|クローザー|ディレクター|イベント|増員/u', $rest))) {
            return null;
        }
        if ($chain && !$mark && preg_match('/^(.*?)(ヨドバシ.*)$/u', $rest, $m)) {
            $rest = $m[2];
        }
        $rest = (string) preg_replace(['/希望$/u', '/^ヨドバシカメラ/u', '/店$/u'], ['', 'ヨドバシ', ''], $rest);
        $h['store'] = $chain ? $rest : 'ヨドバシ' . $rest;
        $h['bare'] = !$mark && !$chain;
        return $h;
    }

    /** 発言の一覧から入れる。同じ発言は2回入れない（rows は増えた行）。入れた名前は人財台帳にも載せる @return array{rows:int, seen:int} */
    public static function store(array $messages): array
    {
        $rows = 0;
        $seen = 0;
        foreach ($messages as $msg) {
            $client = isset(self::CLIENTS[$msg['client'] ?? '']) ? $msg['client'] : 'frontier';
            $key = sha1(($client === 'frontier' ? '' : $client . '|') . $msg['day'] . '|' . $msg['hhmm'] . '|' . trim((string) preg_replace('/\s+/u', ' ', $msg['text'])));
            $blocks = self::parse($msg['text'], $msg['day'], $client);
            if ($blocks === []) {
                if ($client === 'nexcel' && preg_match('/差し替え|差替|代わり|交代/u', $msg['text'])) {
                    $n = self::swap($key, $msg);
                    $rows += $n;
                    $seen += $n > 0 ? 1 : 0;
                }
                continue;
            }
            $seen++;
            // 同じ発言が届き直したら、読み直した分に入れ替える（読み方を直した後の送り直しで古い読みを残さない）
            $had = (int) Db::value('SELECT COUNT(*) FROM line_names WHERE msg_key = ?', [$key]);
            $was = array_column(Db::all('SELECT DISTINCT raw_name, person_id FROM line_names WHERE msg_key = ? AND person_id IS NOT NULL', [$key]), 'person_id', 'raw_name');
            Db::exec('DELETE FROM line_names WHERE msg_key = ?', [$key]);
            $put = 0;
            foreach ($blocks as $b) {
                $sk = self::storeKey($b['store']);
                foreach ($b['people'] as $p) {
                    foreach ($p['dates'] as $d) {
                        $put += self::put($key, $client, $msg, $b['store'], $sk, $d, $p['name'], $p['kana'], $p['role'], isset($was[$p['name']]) ? (int) $was[$p['name']] : null);
                    }
                }
            }
            $rows += max(0, $put - $had);
        }
        self::enroll();
        return ['rows' => $rows, 'seen' => $seen];
    }

    private static function put(string $key, string $client, array $msg, string $store, string $sk, string $date, string $name, string $kana, string $role, ?int $pid): int
    {
        return Db::exec(
            'INSERT IGNORE INTO line_names (msg_key, client, posted_day, posted_at, store, store_key, the_date, raw_name, kana, role, person_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$key, $client, $msg['day'], $msg['hhmm'], mb_substr($store, 0, 160), mb_substr($sk, 0, 160), $date, mb_substr($name, 0, 80), mb_substr($kana, 0, 80), $role, $pid]
        );
    }

    /**
     * ネクセルの文章の差し替え（「ヨドバシ千葉にご提案させている岡ですが…CL：西田　翔（ニシダ　ショウ）に差し替え」）。
     * これから先の枠に名字が出てくる人が1人だけなら、その人の日・役割の枠を新しい人に替えて、この発言の分として入れ直す
     */
    private static function swap(string $key, array $msg): int
    {
        $new = null;
        foreach (self::parseNexcel($msg['text'], $msg['day'], true) as $b) {
            $new ??= $b['people'][0] ?? null;
        }
        if ($new === null) {
            return 0;
        }
        $text = \Normalizer::normalize($msg['text'], \Normalizer::FORM_KC) ?: $msg['text'];
        $newSur = explode(' ', $new['name'])[0];
        $cur = self::between($msg['day'], date('Y-m-d', strtotime($msg['day'] . ' +31 day')), 'nexcel');
        $old = [];
        foreach ($cur as $r) {
            $sur = explode(' ', (string) $r['raw_name'])[0];
            if ($sur !== '' && $sur !== $newSur && str_contains($text, $sur)) {
                $old[$r['raw_name']] = true;
            }
        }
        if (count($old) !== 1) {
            return 0;
        }
        $old = (string) array_key_first($old);
        $hit = [];
        foreach ($cur as $r) {
            if ($r['raw_name'] === $old) {
                $hit[$r['the_date'] . '|' . $r['role']] = true;
            }
        }
        // 「来週のヨドバシ千葉にご提案させている〜」：店の決まっていなかった人は、書いてある店にする
        $at = preg_match('/(ヨドバシ(?:カメラ)?[\p{Han}\p{Katakana}ー]+?)店?(?:に|の|で|へ)/u', $text, $m) ? (string) preg_replace('/^ヨドバシカメラ/u', 'ヨドバシ', $m[1]) : '';
        $n = 0;
        foreach ($cur as $r) {
            if (isset($hit[$r['the_date'] . '|' . $r['role']])) {
                $was = $r['raw_name'] === $old;
                $store = $was && $r['store'] === '' && $at !== '' ? $at : $r['store'];
                $n += self::put($key, 'nexcel', $msg, $store, $store === $r['store'] ? $r['store_key'] : self::storeKey($store), $r['the_date'], $was ? $new['name'] : $r['raw_name'], $was ? $new['kana'] : $r['kana'], $r['role'], $was ? null : $r['person_id']);
            }
        }
        return $n;
    }

    /**
     * ネームの名前を人財台帳に載せる。台帳に同じ名前があればその人、読み（カナ）が同じで名字か名前の字が同じ人が1人いれば同じ人の別表記（美空／未空・齋藤／齊藤）、
     * どちらも無ければ新しく足す。同じ名前の人が台帳に2人いるときは決めない。@return int 新しく足した人数
     */
    public static function enroll(): int
    {
        $n = 0;
        foreach (Db::all('SELECT raw_name, MAX(kana) AS kana FROM line_names WHERE person_id IS NULL GROUP BY raw_name') as $r) {
            $name = (string) $r['raw_name'];
            $pid = Ledger::byName($name);
            if ($pid === null && Db::value("SELECT 1 FROM unlinked_names WHERE name_key = ? AND reason = 'undone'", [Ledger::key($name)]) !== null) {
                continue;
            }
            if ($pid === null) {
                if ((int) Db::value('SELECT COUNT(*) FROM people WHERE name_key = ? AND active = 1', [Ledger::key($name)]) > 1) {
                    continue;
                }
                $pid = self::sameReading($name, (string) $r['kana']);
                if ($pid !== null) {
                    Ledger::linkAlias($pid, $name, 'line');
                } else {
                    $pid = Ledger::add($name, ['kana' => (string) $r['kana']]);
                    $n++;
                }
            }
            Db::exec('UPDATE line_names SET person_id = ? WHERE raw_name = ? AND person_id IS NULL', [$pid, $name]);
        }
        return $n;
    }

    private static function sameReading(string $name, string $kana): ?int
    {
        $k = Ledger::key($kana);
        if ($k === '') {
            return null;
        }
        $w = array_map([Ledger::class, 'key'], explode(' ', trim($name), 2)) + [1 => ''];
        $ids = [];
        foreach (Db::all("SELECT id, name, kana FROM people WHERE active = 1 AND kana <> ''") as $p) {
            $v = array_map([Ledger::class, 'key'], explode(' ', trim((string) $p['name']), 2)) + [1 => ''];
            if (Ledger::key((string) $p['kana']) === $k && ($v[0] === $w[0] || ($v[1] !== '' && $v[1] === $w[1]))) {
                $ids[] = (int) $p['id'];
            }
        }
        return count($ids) === 1 ? $ids[0] : null;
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

    /** Mac の line-sync の保存から、フロンチャーとネクセルのトークを読んで入れる。保存が無ければ何もしない */
    public static function refresh(): ?array
    {
        $db = (string) Config::get('line_sync_db');
        if (!is_file($db)) {
            return null;
        }
        $out = ['rows' => 0, 'seen' => 0];
        foreach (self::talks() as $client => $talk) {
            $last = Db::value('SELECT MAX(posted_day) FROM line_names WHERE client = ?', [$client]);
            $since = $last ? date('Y-m-d', strtotime($last . ' -3 day')) : date('Y-m-d', strtotime('-120 day'));
            try {
                $msgs = LineReports::fromLineSync($db, $talk, $since);
            } catch (UserError) {
                continue;
            }
            $r = self::store(array_map(fn(array $m): array => $m + ['client' => $client], $msgs));
            $out['rows'] += $r['rows'];
            $out['seen'] += $r['seen'];
        }
        return $out;
    }

    /**
     * 期間に入る人（枠ごとに一番新しい発言の分だけ）。台帳の誰か決まらない名前は person_id = null
     * @return list<array{client:string, store:string, store_key:string, the_date:string, raw_name:string, kana:string, role:string, person_id:?int, posted:string}>
     */
    public static function between(string $from, string $to, ?string $client = null): array
    {
        $rows = Db::all(
            'SELECT * FROM line_names WHERE the_date BETWEEN ? AND ?' . ($client !== null ? ' AND client = ?' : '') . ' ORDER BY the_date, store_key, id',
            $client !== null ? [$from, $to, $client] : [$from, $to]
        );
        $slot = fn(array $r): string => $r['client'] === 'nexcel' ? 'n|' . $r['the_date'] . '|' . $r['role'] : 'f|' . $r['store_key'] . '|' . $r['the_date'];
        $at = [];
        foreach ($rows as $r) {
            $k = $slot($r);
            $at[$k] = max($at[$k] ?? '', $r['posted_day'] . ' ' . $r['posted_at']);
        }
        $who = [];
        $out = [];
        foreach ($rows as $r) {
            if ($at[$slot($r)] !== $r['posted_day'] . ' ' . $r['posted_at']) {
                continue;
            }
            $pid = $r['person_id'];
            if ($pid === null) {
                $who[$r['raw_name']] ??= Ledger::byName((string) $r['raw_name']) ?? 0;
                $pid = $who[$r['raw_name']] ?: null;
            }
            $out[] = [
                'client' => $r['client'], 'store' => $r['store'], 'store_key' => $r['store_key'], 'the_date' => $r['the_date'], 'raw_name' => $r['raw_name'], 'kana' => $r['kana'],
                'role' => $r['role'], 'person_id' => $pid === null ? null : (int) $pid, 'posted' => $r['posted_day'] . ' ' . $r['posted_at'],
            ];
        }
        return $out;
    }

    /** いちばん新しいネームの発言の日時 */
    public static function latest(?string $client = null): ?string
    {
        $v = Db::value('SELECT MAX(CONCAT(posted_day, " ", posted_at)) FROM line_names' . ($client !== null ? ' WHERE client = ?' : ''), $client !== null ? [$client] : []);
        return $v === null ? null : (string) $v;
    }

    /** フロンチャーのトーク（設定の line_names_talk） */
    public static function talk(): string
    {
        return (string) Config::get('line_names_talk');
    }

    /** @return array<string, string> 取引先 → トーク名 */
    public static function talks(): array
    {
        return array_filter(['frontier' => self::talk(), 'nexcel' => (string) Config::get('line_names_nexcel_talk')]);
    }
}
