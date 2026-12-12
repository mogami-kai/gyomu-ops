<?php
declare(strict_types=1);

namespace App\Forms;

use App\Config;
use App\Db;
use App\People\Ledger;

/**
 * 回答の表の Apps Script（apps-script/sync.gs）から届いた答えを受け取る。
 * 合言葉（HMAC-SHA256）と時刻（前後10分まで）を確かめる。同じ答えは何度届いても1件で、直した答えは新しいほうで上書きする。
 */
final class FormInbox
{
    public const MAX_SKEW = 600;
    public const MAX_FILE = 20_000_000;

    public static function sign(string $secret, string $ts, string $body): string
    {
        return hash_hmac('sha256', $ts . '.' . $body, $secret);
    }

    /** @throws FormRejected */
    public static function verify(string $ts, string $sig, string $body, ?int $now = null, ?string $secret = null): void
    {
        $secret ??= (string) Config::get('form_secret');
        if (strlen($secret) < 16) {
            throw new FormRejected(503, '受け口の合言葉が設定されていません');
        }
        if (!preg_match('/^\d{9,11}$/', $ts) || abs(($now ?? time()) - (int) $ts) > self::MAX_SKEW) {
            throw new FormRejected(401, '時刻がずれています');
        }
        if (!hash_equals(self::sign($secret, $ts, $body), strtolower($sig))) {
            throw new FormRejected(401, '合言葉が違います');
        }
    }

    /**
     * @param array{form:string, response_id:string, email?:string, submitted_at:string, answers:array, files?:list<array>} $p
     * @return array{id:int, created:bool, changed:bool, person_id:?int, reason:string}
     */
    public static function accept(array $p): array
    {
        $form = (string) ($p['form'] ?? '');
        $rid = (string) ($p['response_id'] ?? '');
        if (!FormSpec::valid($form) || $rid === '' || strlen($rid) > 200 || !is_array($p['answers'] ?? null)) {
            throw new FormRejected(400, '中身が足りません');
        }
        $at = strtotime((string) ($p['submitted_at'] ?? ''));
        if ($at === false) {
            throw new FormRejected(400, '送った時刻が読めません');
        }
        $answers = $p['answers'];
        $email = Ledger::email((string) ($p['email'] ?? ''));
        $raw = FormSpec::nameOf($form, $answers);
        $json = json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return Db::tx(function () use ($form, $rid, $at, $answers, $email, $raw, $json, $p): array {
            $old = Db::one('SELECT id, submitted_at, answers, email FROM form_responses WHERE form = ? AND response_id = ? FOR UPDATE', [$form, $rid]);
            $when = date('Y-m-d H:i:s', $at);
            if ($raw !== '') {
                // 同じ答えが別の道で届く（sync.gs と、回答のシートを書き出した物）：送った時刻と名前が同じなら同じ答え。旧フォームの行は旧フォームの行とだけ比べる
                $like = str_starts_with($rid, 'old:') ? "response_id LIKE 'old:%'" : (self::fromSheet($rid) ? "response_id NOT LIKE 'old:%'" : "response_id LIKE 'sheet:%'");
                // Excel の書き出しは秒を四捨五入し、sync.gs は切り捨てる：1秒の差は同じ時刻と見る
                $twin = Db::one("SELECT id, response_id, submitted_at, answers, email FROM form_responses WHERE form = ? AND name_key = ? AND submitted_at BETWEEN ? AND ? AND response_id <> ? AND {$like} ORDER BY ABS(TIMESTAMPDIFF(SECOND, submitted_at, ?)), id LIMIT 1 FOR UPDATE",
                    [$form, Ledger::key($raw), date('Y-m-d H:i:s', $at - 1), date('Y-m-d H:i:s', $at + 1), $rid, $when]);
                if ($twin !== null && $old === null && self::fromSheet($rid)) {
                    return ['id' => (int) $twin['id'], 'created' => false, 'changed' => false, 'person_id' => null, 'reason' => 'same'];
                }
                if ($twin !== null && $old !== null && self::fromSheet($rid) && !self::fromSheet((string) $twin['response_id'])) {
                    // シートの行の編集が sync.gs で先に届いていた：シートの方を消して sync.gs の答えにまとめる
                    Db::exec('DELETE FROM form_responses WHERE id = ?', [$old['id']]);
                    return ['id' => (int) $twin['id'], 'created' => false, 'changed' => true, 'person_id' => null, 'reason' => 'same'];
                }
                if ($twin !== null && $old === null) {
                    // シートから先に入れた答えに sync.gs の ID を付け、写真をここへ足していく
                    Db::exec('UPDATE form_responses SET response_id = ?, updated_at = updated_at WHERE id = ?', [$rid, $twin['id']]);
                    $old = $twin;
                } elseif ($twin !== null && !self::fromSheet($rid)) {
                    // 編集した答えがシートから先に入っていた：sync.gs の方へまとめる
                    Db::exec('DELETE FROM form_responses WHERE id = ?', [$twin['id']]);
                }
            }
            if ($old !== null && strtotime((string) $old['submitted_at']) > $at) {
                // 古い答えが後から届いた：新しいほうを残す
                return ['id' => (int) $old['id'], 'created' => false, 'changed' => false, 'person_id' => null, 'reason' => 'older'];
            }
            $changed = $old === null || json_decode((string) $old['answers'], true) != $answers || $old['email'] !== $email;
            // 領収書は代表や事務が代わりに出す（README・宿のトーク 11/27）：出した人のメールでは結ばない（結ぶとメールが別の人に付く）
            $sample = FormSpec::label($form) . ' ' . date('n/j', strtotime($when));
            $group = $form === 'receipt' ? FormSpec::names($raw) : [];
            if (count($group) > 1) {
                // 何部屋か入った1枚の領収書（代表がまとめて出す）：1人には結ばず、名前ごとに行へ付ける（Receipts::forLines）
                foreach ($group as $n) {
                    Ledger::resolve($n, null, 'form:' . $form, $sample);
                }
                $r = ['person_id' => null, 'reason' => 'group'];
            } else {
                $r = $raw === '' ? ['person_id' => null, 'reason' => 'none'] : Ledger::resolve($raw, $form === 'receipt' ? null : $email, 'form:' . $form, $sample);
            }
            if ($form === 'roster') {
                $r = self::roster($raw, $email, $answers, $r);
            }
            if ($old === null) {
                $id = Db::insert(
                    'INSERT INTO form_responses (form, response_id, email, raw_name, name_key, submitted_at, answers, person_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$form, $rid, $email, mb_substr($raw, 0, 100), Ledger::key($raw), $when, $json, $r['person_id']]
                );
            } else {
                $id = (int) $old['id'];
                // 更新の時刻は答えが変わったときだけ進める（承認のあとの出し直しを見分ける）
                Db::exec(
                    'UPDATE form_responses SET email = ?, raw_name = ?, name_key = ?, submitted_at = ?, answers = ?, person_id = ?'
                    . (json_decode((string) $old['answers'], true) == $answers ? ', updated_at = updated_at' : '') . ' WHERE id = ?',
                    [$email, mb_substr($raw, 0, 100), Ledger::key($raw), $when, $json, $r['person_id'], $id]
                );
            }
            foreach ((array) ($p['files'] ?? []) as $f) {
                if (is_array($f)) {
                    self::file($id, $f);
                }
            }
            return ['id' => $id, 'created' => $old === null, 'changed' => $changed, 'person_id' => $r['person_id'], 'reason' => $r['reason']];
        });
    }

    /** 書き出したシートから入れた答え（sync.gs のような答えの ID が無い） */
    private static function fromSheet(string $rid): bool
    {
        return str_starts_with($rid, 'sheet:') || str_starts_with($rid, 'old:');
    }

    /** 名簿の登録：台帳に無い人は足し、ある人は答えで情報を新しくする（メールと名前が別の人を指すときは触らない） */
    private static function roster(string $raw, string $email, array $a, array $r): array
    {
        if ($r['reason'] === 'conflict' || $r['reason'] === 'many' || Ledger::key($raw) === '') {
            return $r;
        }
        $more = [
            'kana' => FormSpec::text($a['フリガナ'] ?? ''),
            'company' => FormSpec::text($a['所属'] ?? '') ?: 'TRENDLINKS',
            'origin_station' => FormSpec::text($a['最寄駅'] ?? ''),
            'phone' => FormSpec::text($a['携帯番号'] ?? ''),
        ];
        if ($r['person_id'] === null) {
            $id = Ledger::addFromUnlinked($raw, $more);
            if ($email !== '') {
                Ledger::linkEmail($id, $email, 'form:roster');
            }
            return ['person_id' => $id, 'reason' => 'new'];
        }
        Db::exec(
            'UPDATE people SET kana = IF(? = "", kana, ?), company = ?, origin_station = IF(? = "", origin_station, ?), phone = IF(? = "", phone, ?) WHERE id = ?',
            [$more['kana'], $more['kana'], $more['company'], $more['origin_station'], $more['origin_station'], $more['phone'], $more['phone'], $r['person_id']]
        );
        return $r;
    }

    private static function file(int $responseId, array $f): void
    {
        $fileId = (string) ($f['file_id'] ?? '');
        $data = base64_decode((string) ($f['data'] ?? ''), true);
        if ($fileId === '' || $data === false || $data === '' || strlen($data) > self::MAX_FILE) {
            return;
        }
        if (Db::value('SELECT 1 FROM form_files WHERE response_pk = ? AND file_id = ?', [$responseId, $fileId]) !== null) {
            return;
        }
        $sha = hash('sha256', $data);
        $name = (string) preg_replace('/[\x00-\x1f\/\\\\]/', '_', mb_substr((string) ($f['name'] ?? 'file'), 0, 200));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $ext = preg_match('/^[a-z0-9]{1,5}$/', $ext) ? '.' . $ext : '';
        $rel = substr($sha, 0, 2) . '/' . $sha . $ext;
        $abs = rtrim((string) Config::get('storage_dir'), '/') . '/' . $rel;
        if (!is_file($abs)) {
            @mkdir(dirname($abs), 0700, true);
            file_put_contents($abs, $data);
        }
        Db::exec(
            'INSERT INTO form_files (response_pk, question, file_id, name, mime, bytes, sha256, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$responseId, mb_substr((string) ($f['question'] ?? ''), 0, 200), $fileId, $name, mb_substr((string) ($f['mime'] ?? ''), 0, 100), strlen($data), $sha, $rel]
        );
    }
}
