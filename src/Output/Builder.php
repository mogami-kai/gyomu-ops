<?php
declare(strict_types=1);

namespace App\Output;

use App\Config;
use App\Db;
use App\Expense\Claims;
use App\Expense\Receipts;
use App\Expense\Store;
use App\Expense\Week;
use App\Web\UserError;

/**
 * 提出ファイルを作る。中身の計算と形は tools/ の Python（本物で検査済み）に任せ、ここは材料を渡す。
 *  kr = 関信越 費用報告書（週に1回、その月の先方の表に先週分までを入れて出す）
 *  kw = 関信越 イベント費用（週の計算。11/20 までは出していた。今は kr と r6 の元で、出さない）
 *  km = 関信越 実費明細r6（月）／sm = 首都圏 交通費等内訳書（月）
 * 止まった所が1つでもあれば、出す用は作らず、名前が「（直してから）」で始まる下書きになる。
 */
final class Builder
{
    public const KINDS = ['kr' => '関信越 費用報告書', 'kw' => '関信越 週の計算', 'km' => '関信越 実費明細r6', 'sm' => '首都圏 交通費等内訳書', 'ss' => '単発の店 交通費等内訳書'];

    /** 作った人（出力の記録に残す） */
    private static string $by = '';

    /** 確認待ちのまま作った行の人（出力の記録に残す） */
    private static array $open = [];

    /** 首都圏の月は、単発契約の店の別ファイル（【店】首都圏交通費等内訳書）も一緒に作る。返すのは本体（無ければ最後に作った物） */
    public static function build(string $kind, string $period, string $by = '', array $open = []): int
    {
        self::$by = $by;
        self::$open = array_values($open);
        if ($kind !== 'sm') {
            return self::buildOne($kind, $period, null);
        }
        $ids = [];
        foreach (self::separateLabels($period) as $label) {
            $ids[] = self::buildOne('ss', $period, $label);
        }
        try {
            $ids[] = self::buildOne('sm', $period, null);
        } catch (UserError $e) {
            if ($ids === []) {
                throw $e;
            }
        }
        return $ids[count($ids) - 1];
    }

    /** @return list<string> その月の単発契約の店 */
    public static function separateLabels(string $ym): array
    {
        $out = [];
        foreach (Week::partsOfMonth($ym) as $period) {
            foreach (Claims::week($period)['lines'] as $l) {
                if ($l['separate'] !== null) {
                    $out[$l['separate']] = true;
                }
            }
        }
        return array_keys($out);
    }

    /** 同じ種類・期間（単発の店は店も同じ）の前の版。新しい順 */
    public static function versions(string $kind, string $period, ?string $label): array
    {
        return array_values(array_filter(
            Db::all('SELECT * FROM outputs WHERE kind = ? AND period = ? ORDER BY id DESC', [$kind, $period]),
            fn($o) => (json_decode((string) $o['report'], true)['label'] ?? null) === $label
        ));
    }

    private static function buildOne(string $kind, string $period, ?string $label): int
    {
        $prev = self::versions($kind, $period, $label);
        $dir = rtrim((string) Config::get('out_dir'), '/') . '/' . $kind . '-' . $period . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(2));
        @mkdir("{$dir}/in", 0700, true);
        @mkdir("{$dir}/out", 0700, true);
        [$args, $appStops, $env, $notes, $totals, $weeks] = array_pad(match ($kind) {
            'kr' => self::reportInput($period, "{$dir}/in"),
            'kw' => self::weekInput($period, "{$dir}/in"),
            'km' => self::monthInput($period, "{$dir}/in"),
            'sm', 'ss' => self::shutokenInput($period, "{$dir}/in", $label),
            default => throw new UserError('作成できないファイルの種類です'),
        }, 6, []);
        $script = ['kr' => 'make_report.py', 'kw' => 'make_week.py', 'km' => 'make_month.py', 'sm' => 'make_shutoken.py', 'ss' => 'make_shutoken.py'][$kind];
        $cmd = array_merge([(string) Config::get('python'), rtrim((string) Config::get('tools_dir'), '/') . '/' . $script], $args, ['--out', "{$dir}/out"]);
        [$code, $out] = self::run($cmd, $env);
        $stops = array_merge($appStops, $kind === 'ss' ? [] : self::unknownArea($kind, $period));
        $checks = 0;
        $checkList = [];
        foreach (preg_split('/\R/u', $out) ?: [] as $line) {
            if (str_starts_with($line, '止まった：')) {
                $stops[] = mb_substr($line, 5);
            }
            if (preg_match('/確かめること (\d+)件/u', $line, $m)) {
                $checks = (int) $m[1];
            }
            if (str_starts_with($line, '確かめる：')) {
                $checkList[] = mb_substr($line, 5);
            }
            if ($kind === 'kr' && preg_match('/^行：(.+)｜(-?\d+)$/u', $line, $m)) {
                $totals[$m[1]] = (int) $m[2];
            }
        }
        $xlsx = null;
        $html = null;
        foreach (glob("{$dir}/out/*") ?: [] as $f) {
            if (str_ends_with($f, '.xlsx') && $xlsx === null && !str_contains(basename($f), '領収書')) {
                $xlsx = $f;
            }
            if (str_ends_with($f, '.html') && str_starts_with(basename($f), '確認')) {
                $html = $f;
            }
        }
        if ($code !== 0 || $xlsx === null) {
            throw new UserError('ファイルを作成できませんでした：' . trim(mb_substr($out, -600)));
        }
        // 出したあとに作り直したら訂正版（LINE の実物：首都圏は「【訂正版】…」、r6 は「…（更新版）」）。比べるのは最後に出した版
        $sent = array_values(array_filter($prev, fn($o) => $o['submitted_at'] !== null));
        $base = $sent[0] ?? ($prev[0] ?? null);
        $corrected = $sent !== [];
        // 費用報告書は毎週同じ名前で出し直す（11/29 の実物）。名前に訂正の印は付けない
        if ($corrected && $kind !== 'kr') {
            $to = dirname($xlsx) . '/' . (in_array($kind, ['sm', 'ss'], true) ? '【訂正版】' . basename($xlsx) : preg_replace('/\.xlsx$/', '（更新版）.xlsx', basename($xlsx)));
            rename($xlsx, $to);
            $xlsx = $to;
        }
        if ($stops !== [] && !str_starts_with(basename($xlsx), '（直してから）')) {
            $to = dirname($xlsx) . '/（直してから）' . preg_replace('/^【[^】]*】\s*/u', '', basename($xlsx));
            rename($xlsx, $to);
            $xlsx = $to;
        }
        $rel = substr($xlsx, strlen(rtrim((string) Config::get('out_dir'), '/')) + 1);
        $cur = Due::lines($kind, $period, $label);
        return Db::insert(
            'INSERT INTO outputs (kind, period, file_name, path, sha256, blocked, report) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$kind, $period, basename($xlsx), $rel, hash_file('sha256', $xlsx), $stops === [] ? 0 : 1, json_encode([
                'stops' => array_values(array_unique($stops)), 'checks' => $kind === 'kr' ? 0 : $checks,
                'notes' => array_values(array_unique($kind === 'kr' ? array_merge($checkList, $notes) : $notes)), 'check_list' => $checkList, 'log' => mb_substr($out, -4000),
                'html' => $html === null ? null : substr($html, strlen(rtrim((string) Config::get('out_dir'), '/')) + 1),
                'label' => $label, 'by' => self::$by !== '' ? self::$by : null, 'totals' => $totals, 'corrected' => $corrected, 'sig' => Due::sig($cur), 'rows' => Due::snap($cur), 'open' => $kind === 'ss' ? [] : self::$open,
                'name' => $kind === 'kw' ? ($args[(int) array_search('--name', $args, true) + 1] ?? null) : ($kind === 'kr' ? Week::partLabel($period) : null),
                'weeks' => $kind === 'kr' ? $weeks : null,
                'base' => $base === null ? null : ['id' => (int) $base['id'], 'file_name' => $base['file_name'], 'submitted' => $base['submitted_at'] !== null],
                'diff' => $base === null ? [] : self::diff(json_decode((string) $base['report'], true)['totals'] ?? [], $totals),
            ], JSON_UNESCAPED_UNICODE)]
        );
    }

    /** 地域が分からない店の行（どのファイルにも入らないので、その期間のファイルを止める） @return list<string> */
    private static function unknownArea(string $kind, string $period): array
    {
        $parts = in_array($kind, ['kr', 'kw'], true) ? [$period] : Week::partsOfMonth($period);
        $out = [];
        foreach ($parts as $p) {
            foreach (Claims::week($p)['lines'] as $l) {
                if ($l['area'] === Store::UNKNOWN && $l['separate'] === null) {
                    $out[] = $l['name'] . ' ' . $l['store'] . '：店の地域が分からない（提出前整理で首都圏か関信越かを選ぶ）';
                }
            }
        }
        return $out;
    }

    /** @return list<string> 前の版から何が変わったか（人×店ごとの申請の額） */
    public static function diff(array $old, array $new): array
    {
        $out = [];
        foreach ($new as $k => $v) {
            if (!array_key_exists($k, $old)) {
                $out[] = '足した：' . $k . ' ' . number_format((int) $v) . '円';
            } elseif ((int) $old[$k] !== (int) $v) {
                $out[] = '額を直した：' . $k . ' ' . number_format((int) $old[$k]) . '円 → ' . number_format((int) $v) . '円';
            }
        }
        foreach ($old as $k => $v) {
            if (!array_key_exists($k, $new)) {
                $out[] = '外した：' . $k . ' ' . number_format((int) $v) . '円';
            }
        }
        return $out;
    }

    /** LINE に貼る提出の文（LINE の実物の型。@ は LINE で担当の方を選んで付ける） */
    public static function message(array $o): string
    {
        $r = json_decode((string) $o['report'], true) ?: [];
        $p = (string) $o['period'];
        $later = array_filter($r['notes'] ?? [], fn($n) => str_contains((string) $n, '領収書の写真が無い'));
        if ($o['kind'] === 'kr') {
            // 前の担当の実物（11/29）：「関信越、先週分までです。」＋「2w飯田の領収書は追って提出します。」
            $lines = [!empty($r['corrected']) && !empty($r['diff']) ? '関信越、先週分までを直したので、改めて送ります。' : '関信越、先週分までです。'];
            foreach (!empty($r['corrected']) ? $r['diff'] ?? [] : [] as $d) {
                $lines[] = '・' . $d;
            }
            foreach ($r['notes'] ?? [] as $n) {
                if (preg_match('/^表に行が無い：(.+?)（/u', (string) $n, $m)) {
                    $lines[] = $m[1] . 'は表に行が無いため、入れていません。行を足していただけますか。';
                }
            }
            if ($later !== []) {
                $lines[] = '領収書が届いていない分は、追って提出します。';
            }
            return implode("\n", $lines);
        }
        $what = match ($o['kind']) {
            'kw' => ($r['name'] ?? Week::partLabel($p)) . '分の関信越の交通費（イベント費用）',
            'km' => (int) substr($p, 5, 2) . '月期の関信越の実費明細',
            'sm' => (int) substr($p, 5, 2) . '月分の首都圏の交通費等内訳書',
            'ss' => ($r['label'] ?? '') . 'の交通費等内訳書（' . (int) substr($p, 5, 2) . '月分）',
            default => '',
        };
        $lines = ['お世話になっております。'];
        if (!empty($r['corrected'])) {
            $lines[] = $what . 'を直したので、改めて送ります。';
            foreach ($r['diff'] ?? [] as $d) {
                $lines[] = '・' . $d;
            }
            if ($later !== []) {
                $lines[] = '領収書が届いていない分は、追って提出します。';
            }
            $lines[] = 'お手数ですが、改めてご確認よろしくお願いいたします。';
        } else {
            $lines[] = $what . 'を送ります。';
            if ($later !== []) {
                $lines[] = '領収書が届いていない分は、追って提出します。';
            }
            $lines[] = 'ご確認よろしくお願いいたします。';
        }
        return implode("\n", $lines);
    }

    /** @return array{0:int, 1:string} */
    private static function run(array $cmd, array $env): array
    {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, rtrim((string) Config::get('tools_dir'), '/'), $env + ['PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME'), 'PYTHONIOENCODING' => 'utf-8', 'LANG' => 'ja_JP.UTF-8']);
        if (!is_resource($p)) {
            throw new UserError('変換ツール（Python）を実行できませんでした');
        }
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($p), (string) $out];
    }

    private static function env(): array
    {
        return ['TPL_KANSHINETSU_WEEK' => Templates::path('kanshinetsu_week'), 'TPL_KANSHINETSU_MONTH' => Templates::path('kanshinetsu_month'), 'TPL_SHUTOKEN_MONTH' => Templates::path('shutoken_month')];
    }

    private static function csv(string $path, array $header, array $rows): void
    {
        $f = fopen($path, 'w');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, $header, ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($f, array_map(fn($k) => (string) ($r[$k] ?? ''), $header), ',', '"', '');
        }
        fclose($f);
    }

    /** 関信越の週：シフトークの今の行 ＋ フォームの直し ＋ 稼働日 ＋ 宿 ＋ 読み */
    private static function weekInput(string $period, string $in): array
    {
        [$wk, , $from] = Week::part($period);
        $c = Claims::week($period);
        $to = $c['to'];
        $lines = array_values(array_filter($c['lines'], fn($l) => $l['area'] === '関信越' && $l['separate'] === null));
        $separate = array_values(array_unique(array_filter(array_column($c['lines'], 'separate'))));
        if ($lines === []) {
            throw new UserError(Week::partLabel($period) . 'の関信越の行がありません（シフトークの取り込みかフォームが要ります）');
        }
        // シフトークの行は Claims と同じ行事の週で拾ったもの（金〜月の月曜も入る）。並びは取り込んだ順
        $stRows = $c['st_rows'];
        usort($stRows, fn($a, $b) => (int) $a['id'] <=> (int) $b['id']);
        foreach (['交通費' => 'transport', '経費' => 'expense'] as $kind => $name) {
            $rows = array_values(array_filter(
                $stRows,
                fn($r) => $r['kind'] === $kind
            ));
            if ($rows === []) {
                continue;
            }
            $data = array_map(fn($r) => json_decode((string) $r['data'], true) ?: [], $rows);
            $header = array_keys(array_merge(...$data));
            foreach ($data as &$d) {
                if (isset($d['スタッフ名'])) {
                    $d['スタッフ名'] = self::nameFor($d);
                }
            }
            unset($d);
            self::csv("{$in}/shiftalk_{$name}.csv", $header, $data);
        }
        $fix = [];
        $days = [];
        $stops = [];
        $notes = array_map(fn($s) => '単発契約の店（' . $s . '）は入れていない（別の内訳書にする）', $separate);
        $formTaxi = [];
        $totals = [];
        foreach ($lines as $l) {
            $store = self::official($l['store']);
            $name = $l['name'];
            $totals[$name . ' ' . $store] = $l['claim'];
            foreach ($l['hard'] as $s) {
                $stops[] = $name . ' ' . $store . '：' . $s;
            }
            foreach ($l['soft'] as $s) {
                $notes[] = $name . ' ' . $store . '：' . $s;
            }
            if ($l['source'] === 'shiftalk') {
                // 一覧で事務が直した運賃・タクシーは、シフトークの額の代わりに使う
                $f = $l['fill'] ?? [];
                if (array_intersect_key($f, ['rail' => 1, 'bus' => 1, 'express' => 1]) !== []) {
                    $sp = Claims::split($l);
                    $fix[] = ['店舗' => $store, '氏名' => $name, '項目' => '往復料金', '値' => (string) ($l['rail'] + $l['bus'] + $sp['express'])];
                    if ($sp['toll'] > 0) {
                        $fix[] = ['店舗' => $store, '氏名' => $name, '項目' => 'その他', '値' => (string) $sp['toll']];
                    }
                }
                if (($f['taxi'] ?? '') !== '') {
                    $formTaxi[$store] = ($formTaxi[$store] ?? 0) + (int) $l['taxi'] - (int) ($l['st']['taxi'] ?? 0);
                }
                continue;
            }
            $fix[] = ['店舗' => $store, '氏名' => $name, '項目' => '区間', '値' => $l['origin'] . '～' . $l['dest']];
            $sp = Claims::split($l);
            $fix[] = ['店舗' => $store, '氏名' => $name, '項目' => '往復料金', '値' => (string) ($l['rail'] + $l['bus'] + $sp['express'])];
            if ($sp['toll'] + $sp['km'] > 0) {
                $fix[] = ['店舗' => $store, '氏名' => $name, '項目' => 'その他', '値' => (string) ($sp['toll'] + $sp['km'] * 18)];
            }
            if ($l['taxi'] > 0) {
                $formTaxi[$store] = ($formTaxi[$store] ?? 0) + $l['taxi'];
            }
            if ($l['source'] === 'form') {
                $n = 0;
                for ($d = $l['start']; $d <= $l['end'] && $n < max(1, $l['days']); $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
                    $days[] = ['氏名' => $name, '店舗' => $store, '日付' => $d, '職種' => $l['role']];
                    $n++;
                }
            }
        }
        foreach ($formTaxi as $store => $amt) {
            $st = 0;
            foreach ($stRows as $r) {
                $d = json_decode((string) $r['data'], true) ?: [];
                if ($r['store'] === $store && (($r['kind'] === '交通費' && ($d['交通手段'] ?? '') === 'タクシー') || ($r['kind'] === '経費' && str_contains((string) ($d['摘要(説明)'] ?? ''), 'タクシー')))) {
                    $st += (int) $r['amount'];
                }
            }
            $fix[] = ['店舗' => $store, '氏名' => '', '項目' => 'タクシー', '値' => (string) ($st + $amt)];
        }
        foreach (Db::all('SELECT f.* FROM fixes f WHERE f.week_key = ?', [$period]) as $f) {
            $fix[] = ['店舗' => $f['store'], '氏名' => $f['person_name'], '項目' => $f['item'], '値' => $f['value']];
        }
        if ($fix !== []) {
            self::csv("{$in}/直し.csv", ['店舗', '氏名', '項目', '値'], $fix);
        }
        if ($days !== []) {
            self::csv("{$in}/稼働日.csv", ['氏名', '店舗', '日付', '職種'], $days);
        }
        $hotels = [];
        foreach (Db::all('SELECT h.*, p.name FROM hotels h JOIN people p ON p.id = h.person_id WHERE h.week_key = ?', [$period]) as $h) {
            $hotels[] = ['氏名' => $h['name'], '店舗' => self::official($h['store']), 'ホテル名' => $h['hotel'], '金額' => (string) $h['amount']];
        }
        if ($hotels !== []) {
            self::csv("{$in}/宿.csv", ['氏名', '店舗', 'ホテル名', '金額'], $hotels);
        }
        $kana = [];
        foreach (Db::all("SELECT name, kana FROM people WHERE kana <> ''") as $p) {
            $kana[] = ['氏名' => $p['name'], '読み' => $p['kana']];
        }
        @mkdir(dirname($in) . '/kana', 0700, true);
        self::csv(dirname($in) . '/kana/読み.csv', ['氏名', '読み'], $kana);
        $end = min($to, max(array_column($lines, 'end')));
        $start = max($from, min(array_column($lines, 'start')));
        return [['--name', Week::partLabel($period, $end), '--start', $start, '--end', $end, '--in', $in, '--kana', dirname($in) . '/kana/読み.csv'], $stops, self::env(), $notes, $totals];
    }

    /** シフトークの名前を台帳の名前にそろえる（結んである人だけ） */
    private static function nameFor(array $d): string
    {
        $code = strtolower((string) ($d['スタッフコード'] ?? ''));
        if ($code !== '') {
            $n = Db::value('SELECT p.name FROM person_codes c JOIN people p ON p.id = c.person_id WHERE c.code = ?', [$code]);
            if ($n !== null) {
                return (string) $n;
            }
        }
        return (string) $d['スタッフ名'];
    }

    /** 頭の字つきの店名（シフトークの店名があればそれ。無ければ頭の字を足す） */
    public static function official(string $store): string
    {
        foreach (Db::all('SELECT DISTINCT store FROM shiftalk_rows') as $r) {
            if (Store::key($r['store']) === Store::key($store)) {
                return (string) $r['store'];
            }
        }
        $p = Store::pref($store);
        return $p !== null && !preg_match('/^\S\s*[)）]/u', $store) ? $p . '）' . $store : $store;
    }

    /**
     * 関信越の費用報告書（週）：その月の先方の表に、月の初めからこの週までの「フロンチャー」の行を入れる。
     * 元は週の計算（kw）。この週は毎回作り直し、前の週は無ければ作る。前の担当 11/29「関信越、先週分までです。」
     */
    private static function reportInput(string $period, string $in): array
    {
        [, $ym, $from] = Week::part($period);
        $book = Templates::path('kanshinetsu_report');
        if ($book === '' || !is_file($book)) {
            throw new UserError('費用報告書の様式（' . (int) substr($ym, 5) . '月分）が未登録です。フロンチャーからその月の表を受け取り、出力の「様式を登録」から登録してください');
        }
        $until = min(Claims::week($period)['to'], date('Y-m-t', strtotime($ym . '-01')));
        $stops = [];
        $weeks = [];
        $checks = [];
        $base = rtrim((string) Config::get('out_dir'), '/') . '/';
        $i = 0;
        foreach (Week::partsOfMonth($ym) as $p) {
            if (Week::part($p)[2] > $from) {
                break;
            }
            if (!array_filter(Claims::week($p)['lines'], fn($l) => $l['area'] === '関信越' && $l['separate'] === null)) {
                continue;
            }
            $o = Db::one("SELECT * FROM outputs WHERE kind = 'kw' AND period = ? ORDER BY id DESC LIMIT 1", [$p]);
            if ($p === $period || $o === null || self::stale($o, $p)) {
                try {
                    $o = Db::one('SELECT * FROM outputs WHERE id = ?', [self::buildOne('kw', $p, null)]);
                } catch (UserError $e) {
                    $stops[] = Week::partLabel($p) . '：' . $e->getMessage();
                    continue;
                }
            }
            $r = json_decode((string) $o['report'], true) ?: [];
            foreach ($r['stops'] ?? [] as $s) {
                $stops[] = Week::partLabel($p) . '：' . $s;
            }
            if ($p === $period) {
                foreach (array_merge($r['notes'] ?? [], $r['check_list'] ?? []) as $s) {
                    $checks[] = Week::partLabel($p) . '：' . $s;
                }
            }
            $weeks[$p] = (int) $o['id'];
            foreach (glob(dirname($base . $o['path']) . '/日ごと_*.csv') ?: [] as $d) {
                copy($d, sprintf('%s/%02d_%s', $in, ++$i, basename($d)));
            }
        }
        if ($weeks === [] && $stops === []) {
            throw new UserError(Week::partLabel($period) . 'までに関信越の申請がありません');
        }
        file_put_contents("{$in}/週の確かめること.txt", implode("\n", $checks) . "\n");
        return [['--book', $book, '--month', $ym, '--until', $until, '--in', $in], $stops, self::env(), $checks, [], $weeks];
    }

    /** 週の計算を作ったあとに、その週の申請が変わったか */
    private static function stale(array $kw, string $period): bool
    {
        return (json_decode((string) $kw['report'], true)['sig'] ?? '') !== Due::sig(Due::lines('kw', $period, null));
    }

    /** 関信越の月：その月の週の、いちばん新しい出す用（止まっていない）を集める */
    private static function monthInput(string $ym, string $in): array
    {
        $stops = [];
        $totals = [];
        $photos = [];
        $fix = [];
        $base = rtrim((string) Config::get('out_dir'), '/') . '/';
        $sent = [];
        $parts = Week::partsOfMonth($ym);
        foreach (Db::all("SELECT * FROM outputs WHERE kind = 'kr' AND submitted_at IS NOT NULL ORDER BY submitted_at, id") as $kr) {
            if (in_array($kr['period'], $parts, true)) {
                $sent = array_replace($sent, json_decode((string) $kr['report'], true)['weeks'] ?? []);
            }
        }
        foreach ($parts as $period) {
            [, , $from, $to] = Week::part($period);
            // 先方の r6 は宿の領収書を「領収書等貼付」に貼って出している（10月の本物）。明細の行には make_month.py が名前・店・期間で合わせる
            foreach (Claims::week($period)['lines'] as $l) {
                if ($l['area'] === '関信越' && $l['separate'] === null) {
                    foreach ($l['receipts'] as $f) {
                        $photos[$f['id']] ??= ['氏名' => $l['name'], '店舗' => self::official($l['store']), '開始日' => $l['start'], '終了日' => $l['end'],
                            '種類' => $f['kind'], 'ファイル' => rtrim((string) Config::get('storage_dir'), '/') . '/' . $f['path']];
                    }
                    $sp = Claims::split($l);
                    foreach (['特急' => $sp['express'], '有料道路' => $sp['toll'], '走行距離' => $sp['km']] as $item => $v) {
                        if ($v > 0) {
                            $fix[] = ['店舗' => self::official($l['store']), '氏名' => $l['name'], '週の開始日' => $l['start'], '項目' => $item, '値' => (string) $v];
                        }
                    }
                    // 宿のある行は、週の表だけだと店の期間・泊数＝日数になる。本人の日付と泊数（宿を入れたならその泊数）を渡す
                    if ($l['hotel'] && $l['hotel_amt'] > 0) {
                        $who = ['店舗' => self::official($l['store']), '氏名' => $l['name'], '週の開始日' => $l['start']];
                        $nights = $l['nights'];
                        $fix[] = $who + ['項目' => '開始日', '値' => $l['start']];
                        $fix[] = $who + ['項目' => '終了日', '値' => $l['end']];
                        if ($nights > 0) {
                            $fix[] = $who + ['項目' => '泊数', '値' => (string) $nights];
                        }
                    }
                }
            }
            $o = Db::one("SELECT * FROM outputs WHERE kind = 'kw' AND period = ? ORDER BY id DESC LIMIT 1", [$period]);
            if ($o === null) {
                $has = count(array_filter(Claims::week($period)['lines'], fn($l) => $l['area'] === '関信越' && $l['separate'] === null));
                if ($has > 0) {
                    $stops[] = Week::partLabel($period) . 'の費用報告書をまだ作っていない（先に作る）';
                }
                continue;
            }
            if ((int) $o['blocked'] === 1) {
                $stops[] = Week::partLabel($period) . 'の週のファイルが「直してから」のまま';
            }
            if (self::stale($o, $period)) {
                $stops[] = Week::partLabel($period) . 'の申請が費用報告書を作ったあとに変わった（先に費用報告書を作り直して出す。週と月の合計を合わせるため）';
            }
            // 先方は週と月を1円まで合わせる（10/8）：出した費用報告書のあとに週の計算を作り直したなら、先に費用報告書を出し直す
            if (isset($sent[$period]) && $sent[$period] !== (int) $o['id']) {
                $stops[] = Week::partLabel($period) . 'の計算を作り直したあと、費用報告書を出し直していない（先に作って出す。週と月の合計を合わせるため）';
            }
            foreach (json_decode((string) $o['report'], true)['totals'] ?? [] as $k => $v) {
                $totals[Week::partLabel($period) . ' ' . $k] = $v;
            }
            copy($base . $o['path'], "{$in}/" . $o['file_name']);
            foreach (glob(dirname($base . $o['path']) . '/人ごとの日_*.csv') ?: [] as $d) {
                copy($d, "{$in}/" . basename($d));
            }
        }
        if (array_filter(glob("{$in}/*.xlsx") ?: [], fn($f) => !str_starts_with(basename($f), '（直してから）')) === []) {
            throw new UserError((int) substr($ym, 5) . '月の週の計算がまだ1つもありません。先に上の「関信越 費用報告書（週）」で作ってください');
        }
        if ($fix !== []) {
            self::csv("{$in}/月.csv", ['店舗', '氏名', '週の開始日', '項目', '値'], $fix);
        }
        $args = ['--month', $ym, '--in', $in];
        if ($photos !== []) {
            self::csv("{$in}/領収書.csv", ['氏名', '店舗', '開始日', '終了日', '種類', 'ファイル'], array_values($photos));
            $args = array_merge($args, ['--receipts', "{$in}/領収書.csv"]);
        }
        return [$args, $stops, self::env(), [], $totals];
    }

    /**
     * 首都圏の月：週×人で1行（9月 訂正版の形）。並びは 週 → 店 → ディレクターが先。
     * C/D はフォームの開始日・終了日。同じ店・同じ週で期間が分かれたら「確かめること」に出す（ラインが別ならそのまま）
     */
    private static function shutokenInput(string $ym, string $in, ?string $label = null): array
    {
        $rows = [];
        $stops = [];
        $notes = [];
        $photos = [];
        $totals = [];
        $skipped = [];
        $newNames = [];
        $unsub = [];
        foreach (Week::partsOfMonth($ym) as $period) {
            $wk = Week::part($period)[0];
            $spans = [];
            $lines = [];
            $c = Claims::week($period);
            foreach ($c['unsubmitted'] as $u) {
                if ($label === null && $u['store'] !== null && Store::area((string) $u['store']) === '首都圏') {
                    $unsub[] = Week::circled($wk) . ' ' . $u['name'];
                }
            }
            foreach ($c['lines'] as $l) {
                if ($label !== null ? $l['separate'] === $label : ($l['area'] === '首都圏' && $l['separate'] === null)) {
                    $lines[] = $l;
                } elseif ($label === null && $l['separate'] !== null) {
                    $skipped[$l['separate']] = '単発契約の店（' . $l['separate'] . '）は入れていない（【' . $l['separate'] . '】の別ファイルにした）';
                }
            }
            foreach ($lines as $l) {
                $store = Store::shutoken($l['store']);
                $totals[Week::circled($wk) . ' ' . $l['name'] . ' ' . $store] = $l['rail'] + $l['bus'] + $l['taxi'] + $l['express'] + $l['hotel_amt'];
                $express = [];
                foreach ($l['receipts'] as $f) {
                    $photos[$f['id']] ??= ['週' => Week::circled($wk), '週番号' => substr($wk, 0, 7) === $ym ? substr($wk, 8) : '', '店舗' => $store,
                        'ファイル' => rtrim((string) Config::get('storage_dir'), '/') . '/' . $f['path']];
                    if (Receipts::field($f['kind']) === 'express' && (int) $f['amount'] > 0) {
                        $express[] = (int) $f['amount'];
                    }
                }
                // 特急は領収書1枚ずつの額を足す式にする（9月 訂正版：=3706+1020+1020）。合わなければ合計1つ
                $express = array_sum($express) === $l['express'] ? $express : ($l['express'] > 0 ? [$l['express']] : []);
                foreach ($l['hard'] as $s) {
                    $stops[] = $l['name'] . ' ' . $store . ' ' . Week::circled($wk) . '：' . $s;
                }
                foreach ($l['soft'] as $s) {
                    $notes[] = $l['name'] . ' ' . $store . ' ' . Week::circled($wk) . '：' . $s;
                }
                if (!Store::knownShutoken($store)) {
                    $newNames[$store] = true;
                }
                $c = (int) substr($l['start'], 8, 2);
                $d = (int) substr($l['end'], 8, 2);
                $spans[$store]["{$c}〜{$d}"] = true;
                $rows[] = [
                    '週' => Week::circled($wk), '開始日' => (string) $c, '終了日' => (string) $d,
                    '屋号' => Store::yago($l['store']), '店舗' => $store, '起点' => $l['origin'], '終点' => $l['dest'],
                    '鉄道運賃' => $express !== [] ? '=' . implode('+', array_merge([$l['rail']], $express)) : (string) $l['rail'],
                    'バス運賃' => (string) $l['bus'], 'タクシー' => $l['taxi'] ? (string) $l['taxi'] : '', '宿泊費' => $l['hotel_amt'] ? (string) $l['hotel_amt'] : '',
                    'スタッフ名' => str_replace([' ', '　'], '', $l['name']), '移動時間' => $l['hotel'] ? $l['move'] : '', '宿泊有無' => $l['hotel'] ? '有り' : '無し',
                ];
            }
            foreach ($spans as $store => $set) {
                if (count($set) > 1) {
                    $notes[] = Week::circled($wk) . ' ' . $store . '：期間が ' . implode('・', array_keys($set)) . ' に分かれている（ラインが別ならこのまま。同じラインなら本人の開始日・終了日をそろえる）';
                }
            }
        }
        if ($rows === []) {
            throw new UserError($ym . ($label === null ? 'の首都圏の申請がありません' : 'の' . $label . 'の申請がありません'));
        }
        if ($newNames !== []) {
            $notes[] = '9月の内訳書に無い店名 ' . count($newNames) . '店（先方の書き方か確かめる）：' . implode('・', array_keys($newNames));
        }
        if ($unsub !== []) {
            $notes[] = '総合シフトに入っていて申請が無い人 ' . count($unsub) . '人（' . implode('・', $unsub) . '）。出してもらってから作り直す';
        }
        self::csv("{$in}/首都圏.csv", ['週', '開始日', '終了日', '屋号', '店舗', '起点', '終点', '鉄道運賃', 'バス運賃', 'タクシー', '宿泊費', 'スタッフ名', '移動時間', '宿泊有無'], $rows);
        // 本物の名前は月が全角（10月・11月とも、こちらも先方も「（イベント１１月）」で出している）。r6 と週は半角のまま
        $args = ['--month', mb_convert_kana((int) substr($ym, 5, 2) . '月', 'N'), '--csv', "{$in}/首都圏.csv"];
        if ($label !== null) {
            $args = array_merge($args, ['--prefix', '【' . $label . '】']);
        }
        if ($photos !== []) {
            self::csv("{$in}/領収書.csv", ['週', '週番号', '店舗', 'ファイル'], array_values($photos));
            $args = array_merge($args, ['--receipts', "{$in}/領収書.csv"]);
        }
        return [$args, $stops, self::env(), array_merge(array_values($skipped), array_values($notes)), $totals];
    }
}
