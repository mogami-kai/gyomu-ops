<?php
declare(strict_types=1);

namespace App\Import;

use App\Config;
use App\Db;
use App\Web\UserError;

/**
 * LINE「イベント実施報告」の朝の報告（○/○ 店舗名… スタッフ名→A、B、C）を読む。
 * 入口は2つ：LINE の「トーク履歴を保存」のテキスト／Mac の line-sync の保存（bin/line-import.php）。どちらも読むだけ。
 */
final class LineReports
{
    /**
     * 1つの発言から報告を読む。報告でなければ null。
     * 日付：朝の報告は送った日が正（書いた日付は前の日の写し間違いが多い）。昼より後に送った、1週間以内の前の日付は遅れて出した報告とみて書いた日付。違えば written に残す
     */
    public static function parse(string $text, string $postedDay, string $hhmm = '09:00'): ?array
    {
        $t = \Normalizer::normalize(str_replace("\r", '', $text), \Normalizer::FORM_KC) ?: $text;
        $at = mb_strpos($t, 'スタッフ名');
        if ($at === false) {
            return null;
        }
        $head = mb_substr($t, 0, $at);
        if (!preg_match('#(\d{1,2})\s*/\s*(\d{1,2})#u', $head, $d, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $after = substr($head, $d[0][1] + strlen($d[0][0]));
        $store = preg_match('/店舗名\s*[:→]?\s*([^\n]+)/u', $after, $m) ? $m[1] : strtok(ltrim($after), "\n");
        $store = trim((string) preg_replace('/^[\s:→]+|[\s\/]+$/u', '', (string) $store));
        $names = preg_match('/スタッフ名\s*[:→]*\s*([^\n]+)/u', mb_substr($t, $at), $m) ? $m[1] : '';
        $list = array_values(array_filter(array_map(
            fn(string $n): string => (string) preg_replace('/(さん|くん|ちゃん)$/u', '', trim($n)),
            preg_split('/[、,・\/\s]+/u', $names) ?: []
        ), fn(string $n): bool => $n !== '' && !preg_match('/^[\d:→]+$/u', $n)));
        if ($store === '' || $list === []) {
            return null;
        }
        $written = sprintf('%d/%d', (int) $d[1][0], (int) $d[2][0]);
        $day = $postedDay;
        $y = (int) substr($postedDay, 0, 4);
        $w = sprintf('%04d-%02d-%02d', (int) $d[1][0] > (int) substr($postedDay, 5, 2) ? $y - 1 : $y, (int) $d[1][0], (int) $d[2][0]);
        if ($hhmm >= '12:00' && checkdate((int) $d[1][0], (int) $d[2][0], (int) substr($w, 0, 4)) && $w < $postedDay && $w >= date('Y-m-d', strtotime($postedDay . ' -7 day'))) {
            $day = $w;
        }
        return [
            'the_date' => $day,
            'written' => $written === date('n/j', strtotime($postedDay)) ? '' : $written,
            'store' => mb_substr($store, 0, 160),
            'names' => $list,
        ];
    }

    /** LINE の「トーク履歴を保存」のテキストか */
    public static function looks(string $bytes): bool
    {
        $head = substr($bytes, 0, 4000);
        return (bool) preg_match('/^(\x{FEFF})?\[LINE\]/u', $head)
            || (preg_match('#^\d{4}[/.]\d{1,2}[/.]\d{1,2}#m', $head) && preg_match("/^\\d{1,2}:\\d{2}\t/m", $head));
    }

    /**
     * トーク履歴のテキスト → 発言の一覧（日・時刻・本文）。複数行の発言は " で囲まれている
     * @return list<array{day:string, hhmm:string, text:string}>
     */
    public static function messages(string $bytes): array
    {
        $lines = preg_split('/\r\n|\n|\r/', (string) preg_replace('/^\x{FEFF}/u', '', $bytes)) ?: [];
        $out = [];
        $day = null;
        $open = null;
        foreach ($lines as $line) {
            if ($open !== null) {
                if (str_ends_with($line, '"') && !str_ends_with($line, '""')) {
                    $out[$open]['text'] .= "\n" . substr($line, 0, -1);
                    $open = null;
                } else {
                    $out[$open]['text'] .= "\n" . $line;
                }
                continue;
            }
            if (preg_match('#^(\d{4})[/.](\d{1,2})[/.](\d{1,2})#', $line, $m) && !str_contains($line, "\t")) {
                $day = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
                continue;
            }
            if ($day !== null && preg_match("/^(\\d{1,2}:\\d{2})\t[^\t]*\t(.*)$/u", $line, $m)) {
                $text = $m[2];
                $i = count($out);
                if (str_starts_with($text, '"') && !(strlen($text) > 1 && str_ends_with($text, '"'))) {
                    $out[] = ['day' => $day, 'hhmm' => sprintf('%05s', $m[1]), 'text' => substr($text, 1)];
                    $open = $i;
                } else {
                    $out[] = ['day' => $day, 'hhmm' => sprintf('%05s', $m[1]), 'text' => trim($text, '"')];
                }
            }
        }
        foreach ($out as &$o) {
            $o['text'] = str_replace('""', '"', $o['text']);
        }
        return $out;
    }

    /** 発言の一覧から報告を入れる。同じ発言は2回入れない */
    public static function store(array $messages, ?int $importId): array
    {
        $new = 0;
        $seen = 0;
        $from = null;
        $to = null;
        foreach ($messages as $msg) {
            $r = self::parse($msg['text'], $msg['day'], $msg['hhmm']);
            if ($r === null) {
                continue;
            }
            $seen++;
            $key = sha1($msg['day'] . '|' . $msg['hhmm'] . '|' . trim((string) preg_replace('/\s+/u', ' ', $msg['text'])));
            $n = Db::exec(
                'INSERT IGNORE INTO line_reports (import_id, msg_key, posted_day, posted_at, the_date, written_date, store_raw, names_raw) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$importId, $key, $msg['day'], $msg['hhmm'], $r['the_date'], $r['written'], $r['store'], implode('、', $r['names'])]
            );
            $new += $n;
            $from = $from === null || $r['the_date'] < $from ? $r['the_date'] : $from;
            $to = $to === null || $r['the_date'] > $to ? $r['the_date'] : $to;
        }
        return ['rows' => $new, 'seen' => $seen, 'from' => $from, 'to' => $to];
    }

    /** Mac の line-sync の保存から、設定のトーク（line_report_talk）の発言を読む。読むだけ */
    public static function fromLineSync(string $dbPath, string $title, ?string $since = null): array
    {
        if (!is_file($dbPath)) {
            throw new UserError('LINE の保存が見つかりません：' . $dbPath);
        }
        $ro = class_exists(\Pdo\Sqlite::class) ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY] : [\PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY];
        $pdo = new \PDO('sqlite:' . $dbPath, null, null, $ro + [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $talk = $pdo->prepare('SELECT talk_id FROM talks WHERE title = ? OR actual_title = ?');
        $talk->execute([$title, $title]);
        $id = $talk->fetchColumn();
        if ($id === false) {
            throw new UserError('LINE の保存に「' . $title . '」のトークがありません');
        }
        $q = $pdo->prepare('SELECT day, hhmm, body FROM messages WHERE talk_id = ? AND day >= ? ORDER BY day, hhmm, seq');
        $q->execute([$id, $since ?? '2000-01-01']);
        return array_map(fn(array $r): array => ['day' => $r['day'], 'hhmm' => $r['hhmm'], 'text' => $r['body']], $q->fetchAll(\PDO::FETCH_ASSOC));
    }

    public static function talk(): string
    {
        return (string) Config::get('line_report_talk');
    }
}
