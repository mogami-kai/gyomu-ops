<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Db;
use App\Expense\ChangeLog;
use App\Expense\Claims;
use App\Expense\Prep;
use App\Expense\Reminder;
use App\Expense\Store;
use App\Expense\Week;
use App\Web\Http;
use App\Web\UserError;
use App\Web\View;

/** 経費：週（月で切った側）ごとに、人×店の行。札・理由・催促文 */
final class Expenses
{
    /** 回収する週：先週（月曜〜水曜に集めて、木曜の午前に出す） */
    public static function defaultPeriod(?string $today = null): string
    {
        $today ??= date('Y-m-d');
        $parts = Week::parts(Week::key(date('Y-m-d', strtotime($today . ' -7 days'))));
        return $parts[count($parts) - 1];
    }

    /** @return list<string> 選べる期間（新しい順・12週） */
    public static function periods(?string $today = null, int $weeks = 12): array
    {
        $today ??= date('Y-m-d');
        $out = [];
        for ($i = -1; $i <= $weeks; $i++) {
            $k = Week::key(date('Y-m-d', strtotime($today . ' -' . (7 * $i) . ' days')));
            $c = Week::carry($k);
            if ($c !== null && Claims::week($c)['lines'] !== []) {
                $out[$c] = true;
            }
            foreach (array_reverse(Week::parts($k)) as $p) {
                $out[$p] = true;
            }
        }
        return array_keys($out);
    }

    public static function index(): void
    {
        $periods = self::periods();
        $p = Http::query('p') ?: self::defaultPeriod();
        if (!preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p)) {
            throw new UserError('週の指定が読めません');
        }
        $area = in_array(Http::query('area'), ['関信越', '首都圏'], true) ? Http::query('area') : '';
        $tab = Http::query('area') === 'unsub' ? 'unsub' : (in_array(Http::query('t'), ['unsub', 'todo', 'done', 'returned'], true) ? Http::query('t') : 'todo');
        $c = Claims::week($p);
        $inArea = array_values(array_filter($c['lines'], fn($l) => $area === '' || $l['area'] === $area));
        $state = static fn(array $l): string => $l['mark']['state'] ?? 'todo';
        $lines = array_values(array_filter($inArea, fn($l) => $state($l) === $tab));
        $withCap = array_filter($inArea, fn($l) => $l['expect'] !== null);
        $count = static fn(string $t): int => count(array_filter($inArea, fn($l) => in_array($t, $l['tags'], true)));
        View::page('経費', 'expenses', [
            'p' => $p, 'periods' => $periods, 'area' => $area, 'view' => $tab, 'c' => $c, 'lines' => $lines,
            'n' => [
                'lines' => count($inArea),
                'unsub' => count($c['unsubmitted']),
                'defect' => $count('defect'),
                'over' => $count('over'),
                'short' => $count('short'),
                'filled' => $count('filled'),
                'cap' => array_sum(array_column($withCap, 'expect')),
                'claim' => array_sum(array_column($withCap, 'claim')),
                'nocap' => count($inArea) - count($withCap),
            ],
            'remind' => Reminder::make($p),
            'files' => self::files($c['lines']),
        ], 'expenses');
    }

    /** 行に出す領収書の写真（本人の領収書のフォームと、パートナー会社の領収書：同じ人・店・期間の物） */
    private static function files(array $lines): array
    {
        return \App\Expense\Receipts::forLines($lines);
    }

    public static function mark(): void
    {
        $pid = Http::intPost('person_id');
        $store = Http::post('store');
        $p = Http::post('p');
        $state = Http::post('state');
        if ($pid <= 0 || $store === '' || !preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p)) {
            throw new UserError('どの行か分かりません');
        }
        $was = Db::one('SELECT state, over_reason FROM expense_marks WHERE person_id = ? AND store = ? AND week_key = ?', [$pid, $store, $p]);
        $word = ['done' => '確認済', 'returned' => '差し戻し'];
        $before = $was === null ? '確認前' : ($word[$was['state']] ?? $was['state']) . ($was['over_reason'] !== '' ? '（' . $was['over_reason'] . '）' : '');
        if ($state === 'clear') {
            ChangeLog::add($pid, $store, $p, '確認の印', $before, '確認前に戻した');
            Db::exec('DELETE FROM expense_marks WHERE person_id = ? AND store = ? AND week_key = ?', [$pid, $store, $p]);
            Http::flash('ok', '確認前に戻しました');
        } elseif (in_array($state, ['done', 'returned'], true)) {
            Db::exec(
                'INSERT INTO expense_marks (person_id, store, week_key, state, over_reason) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE state = VALUES(state), over_reason = VALUES(over_reason)',
                [$pid, $store, $p, $state, mb_substr(Http::post('note'), 0, 200)]
            );
            ChangeLog::add($pid, $store, $p, '確認の印', $before, $word[$state] . (Http::post('note') !== '' ? '（' . Http::post('note') . '）' : ''));
            Http::flash('ok', $state === 'done' ? '確認済みにしました' : '差し戻しにしました', ['action' => '/expenses/mark', 'person_id' => $pid, 'store' => $store, 'p' => $p, 'state' => 'clear', 'back' => Http::post('back')]);
        } else {
            throw new UserError('印の種類が分かりません');
        }
        self::back($p, 'p' . $pid . '|' . Store::key($store), '/expenses?p=' . rawurlencode($p) . '&area=' . rawurlencode(Http::post('area')) . '&t=' . rawurlencode(Http::post('t')) . '#l' . $pid, $state === 'done');
    }

    /** 同じ人・店・週の申請が2回以上あるとき、使う物を選ぶ */
    public static function pick(): void
    {
        $pid = Http::intPost('person_id');
        $store = Http::post('store');
        $p = Http::post('p');
        $rid = Http::post('response_id');
        if ($pid <= 0 || $store === '' || $rid === '' || !preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p)) {
            throw new UserError('どの申請か分かりません');
        }
        $at = Db::value("SELECT submitted_at FROM form_responses WHERE form = 'travel' AND response_id = ? AND person_id = ?", [$rid, $pid]);
        if ($at === null) {
            throw new UserError('その申請が見つかりません');
        }
        $was = Db::value('SELECT r.submitted_at FROM claim_picks c JOIN form_responses r ON r.form = \'travel\' AND r.response_id = c.response_id WHERE c.person_id = ? AND c.store = ? AND c.week_key = ?', [$pid, $store, $p]);
        Db::exec(
            'INSERT INTO claim_picks (person_id, store, week_key, response_id) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE response_id = VALUES(response_id)',
            [$pid, $store, $p, $rid]
        );
        ChangeLog::add($pid, $store, $p, '使う申請', $was === null ? 'いちばん新しい物' : date('n/j G:i', strtotime((string) $was)) . ' 送信', date('n/j G:i', strtotime((string) $at)) . ' 送信' . (Http::post('note') !== '' ? '（' . Http::post('note') . '）' : ''));
        Http::flash('ok', date('n/j G:i', strtotime((string) $at)) . ' 送信の申請を使います');
        self::back($p, 'p' . $pid . '|' . Store::key($store), '/expenses?p=' . rawurlencode($p) . '&area=' . rawurlencode(Http::post('area')) . '&t=' . rawurlencode(Http::post('t')) . '#l' . $pid);
    }

    /** 宿：領収書を見て、ホテル名・泊数・額を入れる。払った人は本人（関信越）か会社（両方の地域） */
    public static function hotel(): void
    {
        $p = Http::post('p');
        $back = '/expenses?p=' . rawurlencode($p) . '&area=' . rawurlencode(Http::post('area')) . '&t=' . rawurlencode(Http::post('t'));
        $payer = ['person' => '個人立替', 'company' => '会社負担', 'partner' => 'パートナー負担'];
        if (Http::post('delete') !== '') {
            $h = Db::one('SELECT * FROM hotels WHERE id = ?', [Http::intPost('delete')]);
            if ($h !== null) {
                ChangeLog::add((int) $h['person_id'], (string) $h['store'], (string) $h['week_key'], '宿', sprintf('%s %s %d泊 %s円', $payer[$h['paid_by']] ?? $h['paid_by'], $h['hotel'], $h['nights'], number_format((int) $h['amount'])), '消した');
            }
            Db::exec('DELETE FROM hotels WHERE id = ?', [Http::intPost('delete')]);
            Http::flash('ok', '宿の入力を消しました');
            self::back($p, 'p' . Http::intPost('person_id') . '|' . Store::key(Http::post('store')), $back . '#l' . Http::intPost('person_id'));
        }
        $pid = Http::intPost('person_id');
        $hotel = Http::post('hotel');
        $amount = (int) preg_replace('/[^\d]/', '', \Normalizer::normalize(Http::post('amount'), \Normalizer::FORM_KC) ?: '');
        $nights = max(1, Http::intPost('nights'));
        $by = in_array(Http::post('paid_by'), ['company', 'partner'], true) ? Http::post('paid_by') : 'person';
        if ($pid <= 0 || $hotel === '' || $amount <= 0) {
            throw new UserError('ホテル名と額（領収書のとおり）を入れてください');
        }
        Db::exec(
            'INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount, paid_by, receipt_file) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$pid, Http::post('store'), $p, mb_substr($hotel, 0, 120), $nights, $amount, $by, Http::intPost('receipt_file') ?: null]
        );
        ChangeLog::add($pid, Http::post('store'), $p, '宿', '', sprintf('%s %s %d泊 %s円', $payer[$by], $hotel, $nights, number_format($amount)));
        Http::flash('ok', sprintf('宿（%s）%s %d泊 %s円 を入れました', $payer[$by], $hotel, $nights, number_format($amount)));
        self::back($p, 'p' . $pid . '|' . Store::key(Http::post('store')), $back . '#l' . $pid);
    }

    /** LINE で届いた領収書の写真を、フォームの「領収書の提出」と同じ形で足す（行に自動で付く）。delete で消す（足した物だけ） */
    public static function receipt(): void
    {
        $pid = Http::intPost('person_id');
        $store = Http::post('store');
        $p = Http::post('p');
        $key = 'p' . $pid . '|' . Store::key($store);
        $fallback = '/expenses?p=' . rawurlencode($p) . '#l' . $pid;
        if (Http::post('delete') !== '') {
            $r = Db::one("SELECT r.id FROM form_files ff JOIN form_responses r ON r.id = ff.response_pk WHERE ff.id = ? AND r.form = 'receipt' AND r.response_id LIKE 'line:%'", [Http::intPost('delete')]);
            if ($r === null) {
                throw new UserError('消せるのは、ここで足した領収書だけです');
            }
            ChangeLog::add($pid, $store, $p, '領収書', 'LINE から足した領収書', '消した');
            Db::tx(function () use ($r): void {
                Db::exec('DELETE FROM form_files WHERE response_pk = ?', [$r['id']]);
                Db::exec('DELETE FROM form_responses WHERE id = ?', [$r['id']]);
            });
            Http::flash('ok', '足した領収書を消しました');
            self::back($p, $key, $fallback);
        }
        $name = (string) Db::value('SELECT name FROM people WHERE id = ?', [$pid]);
        $kind = Http::post('kind');
        $date = \App\Forms\FormSpec::date(Http::post('date'));
        $amount = \App\Forms\FormSpec::int(Http::post('amount'));
        $f = $_FILES['file'] ?? null;
        if ($name === '' || $store === '' || !preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p)) {
            throw new UserError('どの行か分かりません');
        }
        if (!in_array($kind, ['ホテル', 'タクシー', '新幹線・特急', '有料道路', 'その他'], true) || $date === null || $amount === null || $amount <= 0) {
            throw new UserError('種類・利用した日・額（領収書のとおり）を入れてください');
        }
        if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name']) || (int) $f['size'] > \App\Forms\FormInbox::MAX_FILE) {
            throw new UserError('写真を受け取れませんでした（20MB まで）');
        }
        $bytes = (string) file_get_contents((string) $f['tmp_name']);
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf'], true)) {
            throw new UserError('写真（JPEG・PNG など）か PDF を選んでください');
        }
        $sha = hash('sha256', $bytes);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'image/heif' => 'heif', 'application/pdf' => 'pdf'][$mime];
        $res = \App\Forms\FormInbox::accept(['form' => 'receipt', 'response_id' => 'line:' . substr(hash('sha256', $sha . '|' . $pid . '|' . $kind . '|' . $date), 0, 32), 'email' => null,
            'submitted_at' => date('Y-m-d H:i:s'), 'answers' => ['誰の分か（名前）' => $name, '案件先' => 'フロンチャー', '稼働店舗' => $store, '種類' => $kind, '利用した日' => $date,
                '金額（税込）' => (string) $amount, '取得元' => 'LINE'],
            'files' => [['file_id' => $sha, 'name' => 'LINE領収書_' . $date . '.' . $ext, 'mime' => $mime, 'data' => base64_encode($bytes), 'question' => '領収書の写真']]]);
        Db::exec('UPDATE form_responses SET person_id = ? WHERE id = ?', [$pid, $res['id']]);
        ChangeLog::add($pid, $store, $p, '領収書', '', sprintf('LINE の%s %s円（%s）を足した', $kind, number_format($amount), $date));
        Http::flash('ok', sprintf('領収書（%s %s円）を足しました', $kind, number_format($amount)));
        self::back($p, $key, $fallback);
    }

    /** フォームに欄が無い項目（出勤日数・役割・移動時間・家との往復・有料道路の額）を事務が入れる。空にすると消す */
    public static function fill(): void
    {
        $pid = Http::intPost('person_id');
        $store = Http::post('store');
        $p = Http::post('p');
        if ($pid <= 0 || $store === '' || !preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p)) {
            throw new UserError('どの行か分かりません');
        }
        $done = [];
        foreach (['days' => '出勤日数', 'role' => '役割', 'move' => '移動時間', 'trips' => '家との往復', 'toll' => '有料道路・駐車場'] as $item => $label) {
            if (!isset($_POST[$item])) {
                continue;
            }
            $v = mb_substr(Http::post($item), 0, 100);
            $v = in_array($item, ['days', 'trips', 'toll'], true) ? str_replace([',', '円'], '', (string) (\Normalizer::normalize($v, \Normalizer::FORM_KC) ?: $v)) : $v;
            if (in_array($item, ['days', 'trips'], true) && $v !== '' && (!ctype_digit($v) || (int) $v < 1 || (int) $v > 31)) {
                throw new UserError($label . 'は 1〜31 の数で入れてください');
            }
            if ($item === 'toll' && $v !== '' && (!ctype_digit($v) || (int) $v > 1000000)) {
                throw new UserError('有料道路・駐車場の額は円の数で入れてください');
            }
            if ($item === 'move' && $v !== '' && \App\Expense\Claims::hours($v) === '') {
                throw new UserError('移動時間が読めません（例：2.5h、2時間30分）');
            }
            $was = (string) Db::value('SELECT value FROM claim_fills WHERE person_id = ? AND store = ? AND week_key = ? AND item = ?', [$pid, $store, $p, $item]);
            if ($was !== $v) {
                ChangeLog::add($pid, $store, $p, $label, $was, $v === '' ? '消した' : $v);
            }
            if ($v === '') {
                Db::exec('DELETE FROM claim_fills WHERE person_id = ? AND store = ? AND week_key = ? AND item = ?', [$pid, $store, $p, $item]);
                continue;
            }
            Db::exec('INSERT INTO claim_fills (person_id, store, week_key, item, value) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$pid, $store, $p, $item, $v]);
            $done[] = $label . ' ' . $v;
        }
        Http::flash('ok', $done === [] ? '入れた値を消しました' : implode('・', $done) . ' を入れました');
        self::back($p, 'p' . $pid . '|' . Store::key($store), '/expenses?p=' . rawurlencode($p) . '#l' . $pid);
    }

    /** シフトでは出勤なのに申請が無い人：申請が要らないと確かめた印（理由を残す）。行の印とは別の欄に残す */
    public static function nofile(): void
    {
        $pid = Http::intPost('person_id');
        $store = Http::post('store');
        $p = Http::post('p');
        if ($pid <= 0 || !preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p)) {
            throw new UserError('どの人か分かりません');
        }
        if (Http::post('state') === 'clear') {
            ChangeLog::add($pid, $store, $p, '申請なし', '申請なしで確認済', '外した');
            Db::exec('DELETE FROM expense_marks WHERE person_id = ? AND week_key = ? AND store LIKE ?', [$pid, $p, Prep::NOFILE . '%']);
            Http::flash('ok', '申請なしの確認を外しました');
        } else {
            $note = mb_substr(Http::post('note'), 0, 200);
            if ($note === '') {
                throw new UserError('申請が要らない理由を入れてください');
            }
            Db::exec(
                "INSERT INTO expense_marks (person_id, store, week_key, state, over_reason) VALUES (?, ?, ?, 'done', ?) ON DUPLICATE KEY UPDATE over_reason = VALUES(over_reason)",
                [$pid, Prep::NOFILE . mb_substr($store, 0, 100), $p, $note]
            );
            ChangeLog::add($pid, $store, $p, '申請なし', '未提出', '申請なしで確認済（' . $note . '）');
            Http::flash('ok', '申請なしで確認済にしました（' . $note . '）', ['action' => '/expenses/nofile', 'person_id' => $pid, 'store' => $store, 'p' => $p, 'state' => 'clear']);
        }
        Http::redirect('/prep?m=' . Week::part($p)[1] . '#' . (Http::post('state') === 'clear' ? '' : 'next-') . Prep::id($p, 'u:p' . $pid));
    }

    /** 提出前整理から来たら、その人の明細を開いた形で戻す */
    private static function back(string $p, string $key, string $fallback, bool $next = false): never
    {
        if (Http::post('back') === 'prep') {
            $q = (Http::post('view') === 'hotel' ? '&v=hotel' : '') . (in_array(Http::post('farea'), Flow::AREAS, true) ? '&area=' . rawurlencode(Http::post('farea')) : '');
            Http::redirect('/prep?m=' . Week::part($p)[1] . $q . '#' . ($next ? 'next-' : '') . Prep::id($p, $key));
        }
        Http::redirect($fallback);
    }
}
