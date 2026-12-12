<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Db;
use App\Expense\ChangeLog;
use App\Expense\Prep;
use App\Expense\Store;
use App\Expense\Week;
use App\Web\Http;
use App\Web\UserError;

/** 経費：旧画面のリンクの受け口と、LINE 受領分の領収書の追加 */
final class Expenses
{
    /** 回収する週：先週（月曜〜水曜に集めて、木曜の午前に出す） */
    public static function defaultPeriod(?string $today = null): string
    {
        $today ??= date('Y-m-d');
        $parts = Week::parts(Week::key(date('Y-m-d', strtotime($today . ' -7 days'))));
        return $parts[count($parts) - 1];
    }

    /** 経費の一覧は提出前整理にまとめた。前の画面のリンク（週・地域・未提出）は、同じ月の提出前整理へ送る */
    public static function index(): void
    {
        $p = Http::query('p') ?: self::defaultPeriod();
        $m = preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p) ? Week::part($p)[1] : date('Y-m');
        $area = in_array(Http::query('area'), ['関信越', '首都圏'], true) ? '&area=' . rawurlencode(Http::query('area')) : '';
        Http::redirect('/prep?m=' . $m . $area . (Http::query('t') === 'unsub' ? '&st=unsub' : ''));
    }

    /** LINE で届いた領収書の写真を、フォームの「領収書の提出」と同じ形で足す（行に自動で付く）。delete で消す（足した物だけ） */
    public static function receipt(): void
    {
        if (Http::post('js') === '1') {
            try {
                $r = ['ok' => true, 'msg' => self::addReceipt(true)];
            } catch (UserError $e) {
                $r = ['ok' => false, 'msg' => $e->getMessage()];
            }
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode($r, JSON_UNESCAPED_UNICODE);
            return;
        }
        self::addReceipt(false);
    }

    private static function addReceipt(bool $js): string
    {
        $pid = Http::intPost('person_id');
        $store = Http::post('store');
        $p = Http::post('p');
        $key = 'p' . $pid . '|' . Store::key($store);
        $fallback = '/expenses?p=' . rawurlencode($p) . '#l' . $pid;
        if (Http::post('delete') !== '') {
            $r = Db::one("SELECT r.id FROM form_files ff JOIN form_responses r ON r.id = ff.response_pk WHERE ff.id = ? AND r.form = 'receipt' AND r.response_id LIKE 'line:%'", [Http::intPost('delete')]);
            if ($r === null) {
                throw new UserError('削除できるのは LINE 受領分として追加した領収書のみです');
            }
            ChangeLog::add($pid, $store, $p, '領収書', 'LINE 受領分の領収書', '削除');
            Db::tx(function () use ($r): void {
                Db::exec('DELETE FROM form_files WHERE response_pk = ?', [$r['id']]);
                Db::exec('DELETE FROM form_responses WHERE id = ?', [$r['id']]);
            });
            if ($js) {
                return '領収書を削除しました';
            }
            Http::flash('ok', '領収書を削除しました');
            self::back($p, $key, $fallback);
        }
        $name = (string) Db::value('SELECT name FROM people WHERE id = ?', [$pid]);
        $kind = Http::post('kind');
        $date = \App\Forms\FormSpec::date(Http::post('date'));
        $amount = \App\Forms\FormSpec::int(Http::post('amount'));
        $f = $_FILES['file'] ?? null;
        if ($name === '' || $store === '' || !preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p)) {
            throw new UserError('対象の行を特定できません');
        }
        if (!in_array($kind, ['ホテル', 'タクシー', '新幹線・特急', '有料道路', 'その他'], true) || $date === null || $amount === null || $amount <= 0) {
            throw new UserError('種類・利用日・金額（領収書の記載どおり）を入力してください');
        }
        if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name']) || (int) $f['size'] > \App\Forms\FormInbox::MAX_FILE) {
            throw new UserError('ファイルを受け付けられませんでした（20MB まで）');
        }
        $bytes = (string) file_get_contents((string) $f['tmp_name']);
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf'], true)) {
            throw new UserError('画像（JPEG・PNG など）または PDF を選択してください');
        }
        $sha = hash('sha256', $bytes);
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'image/heif' => 'heif', 'application/pdf' => 'pdf'][$mime];
        $res = \App\Forms\FormInbox::accept(['form' => 'receipt', 'response_id' => 'line:' . substr(hash('sha256', $sha . '|' . $pid . '|' . $kind . '|' . $date), 0, 32), 'email' => null,
            'submitted_at' => date('Y-m-d H:i:s'), 'answers' => ['誰の分か（名前）' => $name, '案件先' => 'フロンチャー', '稼働店舗' => $store, '種類' => $kind, '利用した日' => $date,
                '金額（税込）' => (string) $amount, '取得元' => 'LINE'],
            'files' => [['file_id' => $sha, 'name' => 'LINE領収書_' . $date . '.' . $ext, 'mime' => $mime, 'data' => base64_encode($bytes), 'question' => '領収書の写真']]]);
        Db::exec('UPDATE form_responses SET person_id = ?, updated_at = updated_at WHERE id = ?', [$pid, $res['id']]);
        ChangeLog::add($pid, $store, $p, '領収書', '', sprintf('LINE 受領分 %s %s円（%s）を追加', $kind, number_format($amount), $date));
        if ($js) {
            return sprintf('領収書（%s %s円）を追加しました', $kind, number_format($amount));
        }
        Http::flash('ok', sprintf('領収書（%s %s円）を追加しました', $kind, number_format($amount)));
        self::back($p, $key, $fallback);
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
