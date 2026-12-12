<?php
declare(strict_types=1);

namespace App\Expense;

use App\Config;
use App\Db;

/**
 * 経費一覧の行の編集と承認。数（日数・運賃・宿）は申請の値の上に事務入力として残し、不備が無ければ承認済にする。
 * 承認＝確認の印（expense_marks の done）。未提出の行は「申請不要」の印（理由つき）。
 */
final class Edit
{
    public const PAY = ['person' => '個人立替', 'company' => '会社負担', 'partner' => 'パートナー負担'];

    /** @return array{0:string, 1:?array, 2:?array} 週・申請の行・未提出の行 */
    public static function find(string $p, string $id): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p) || !preg_match('/^d[0-9a-f]{10}$/', $id)) {
            throw new \InvalidArgumentException('対象の行を特定できません');
        }
        $w = Claims::week($p);
        foreach ($w['lines'] as $l) {
            if (Prep::id($p, $l['key']) === $id) {
                return [$p, $l, null];
            }
        }
        foreach ($w['unsubmitted'] as $u) {
            if (Prep::id($p, 'u:' . $u['who']) === $id) {
                return [$p, null, $u];
            }
        }
        throw new \InvalidArgumentException('対象の行が見つかりません（申請が更新された可能性があります。画面を更新してください）');
    }

    /** 行の今の数（編集欄の初期値） @return array<string,int> */
    public static function values(array $l): array
    {
        return ['days' => (int) $l['days'], 'rail' => (int) $l['rail'], 'bus' => (int) $l['bus'], 'taxi' => (int) $l['taxi'],
            'express' => (int) $l['express'], 'nights' => (int) $l['nights'], 'hotel_amt' => (int) $l['hotel_amt']];
    }

    /** 宿の名前と支払区分（編集欄の初期値） @return array{inn:string, paid_by:string} */
    public static function inn(array $l): array
    {
        $all = array_merge($l['hotels'], $l['co_hotels']);
        $by = $l['co_hotels'] !== [] && (int) $l['own_hotel'] === 0 ? (string) $l['co_hotels'][0]['paid_by'] : ($l['co_hotel'] && (int) $l['own_hotel'] === 0 ? 'company' : 'person');
        return ['inn' => implode('・', array_unique(array_filter(array_column($all, 'hotel')))), 'paid_by' => isset(self::PAY[$by]) ? $by : 'person'];
    }

    /** 編集欄を開いた時の行の中身の印。保存の時に違えば、ほかの人が先に直している */
    public static function version(array $l): string
    {
        return substr(sha1(json_encode([self::values($l), self::inn($l), $l['fill'] ?? [], $l['mark']['state'] ?? '', $l['form']['response_id'] ?? '', (string) $l['role']], JSON_UNESCAPED_UNICODE)), 0, 12);
    }

    /**
     * 行を保存し、approve なら承認する（途中で断ったら何も残さない）
     * @return array{ok:bool, approved:bool, msg:string, undo?:array}
     */
    public static function save(string $p, string $id, array $in, bool $approve = true): array
    {
        return Db::tx(fn(): array => self::apply($p, $id, $in, $approve));
    }

    private static function apply(string $p, string $id, array $in, bool $approve): array
    {
        [, $l, $u] = self::find($p, $id);
        if ($u !== null) {
            return self::nofile($p, $id, $u, trim((string) ($in['note'] ?? '')));
        }
        if (($in['v'] ?? '') !== '' && $in['v'] !== self::version($l)) {
            throw new \InvalidArgumentException('この行は、編集欄を開いたあとにほかの人が直しています。保存していません。画面を更新して今の値を確かめてから、もう一度直してください');
        }
        $pid = $l['person_id'];
        $store = (string) $l['store'];
        $changed = [];
        if (isset($in['pref']) && $in['pref'] !== '' && $l['area'] === Store::UNKNOWN) {
            $pref = (string) $in['pref'];
            if (!isset(Config::get('prefix')[$pref])) {
                throw new \InvalidArgumentException('地域を選択してください');
            }
            Store::choose($store, $pref);
            ChangeLog::add($pid, $store, $p, '店の地域', Store::UNKNOWN, Config::get('prefix')[$pref][0] . '（' . Config::get('prefix')[$pref][1] . '）');
            $changed[] = '地域';
        }
        if ($pid === null) {
            return ['ok' => true, 'approved' => false, 'msg' => ($changed !== [] ? '地域を保存しました。' : '') . '氏名が人財台帳と照合されていないため、編集・承認できません（人員管理 › 氏名照合）'];
        }
        // 申請を選び直したとき、編集欄に残っている前の申請の数・宿・役割は事務の入力として扱わない（選んだ申請の値を使う）
        $shown = null;
        if (($in['response_id'] ?? '') !== '' && $l['cands'] !== [] && in_array($in['response_id'], array_column($l['cands'], 'response_id'), true) && $in['response_id'] !== $l['form']['response_id']) {
            $shown = self::values($l) + self::inn($l) + ['role' => (string) $l['role'], 'move' => (string) $l['move_raw']];
            $at = (string) Db::value("SELECT submitted_at FROM form_responses WHERE form = 'travel' AND response_id = ?", [$in['response_id']]);
            Db::exec('INSERT INTO claim_picks (person_id, store, week_key, response_id) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE response_id = VALUES(response_id)', [$pid, $store, $p, $in['response_id']]);
            ChangeLog::add($pid, $store, $p, '使う申請', date('n/j G:i', strtotime((string) $l['form']['submitted_at'])) . ' 送信', date('n/j G:i', strtotime($at)) . ' 送信');
            $changed[] = '使用する申請';
            [, $l] = self::find($p, $id);
        }
        $asShown = fn(string $k, mixed $v): bool => $shown !== null && $v === $shown[$k] && ($k === 'inn' || $k === 'paid_by' || (string) ($l['fill'][$k] ?? '') === '');
        $now = self::values($l);
        $num = [];
        foreach (Claims::EDIT as $k => $label) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $v = self::int((string) $in[$k], $label, in_array($k, ['days', 'nights'], true) ? 31 : 10000000);
            if ($asShown($k, $v)) {
                continue;
            }
            $num[$k] = $v;
        }
        // 宿：名前・支払区分・額・泊数を1件にまとめて入れ直す（関信越は費用報告書の宿の欄に名前が要る）
        $was = self::inn($l);
        $inn = array_key_exists('inn', $in) && !$asShown('inn', mb_substr(trim((string) $in['inn']), 0, 120)) ? mb_substr(trim((string) $in['inn']), 0, 120) : $was['inn'];
        $by = isset(self::PAY[$in['paid_by'] ?? '']) && !$asShown('paid_by', (string) $in['paid_by']) ? (string) $in['paid_by'] : $was['paid_by'];
        $total = $num['hotel_amt'] ?? $now['hotel_amt'];
        $nights = $num['nights'] ?? $now['nights'];
        $hotelChanged = $total !== $now['hotel_amt'] || $nights !== $now['nights'] || $inn !== $was['inn'] || $by !== $was['paid_by'];
        if ($hotelChanged && $total > 0 && $l['area'] === '関信越' && $inn === '') {
            throw new \InvalidArgumentException('ホテル名を入力してください（関信越は費用報告書に記載します）');
        }
        if ($hotelChanged && ($inn !== '' || $by !== 'person' || $l['area'] === '関信越' || array_merge($l['hotels'], $l['co_hotels']) !== [])) {
            foreach (Db::all('SELECT id, store FROM hotels WHERE person_id = ? AND week_key = ?', [$pid, $p]) as $h) {
                if (Store::key((string) $h['store']) === Store::key($store)) {
                    Db::exec('DELETE FROM hotels WHERE id = ?', [(int) $h['id']]);
                }
            }
            if ($total > 0) {
                Db::exec('INSERT INTO hotels (person_id, store, week_key, hotel, nights, amount, paid_by) VALUES (?, ?, ?, ?, ?, ?, ?)', [$pid, $store, $p, $inn, max(1, $nights), $total, $by]);
            }
            ChangeLog::add($pid, $store, $p, '宿', $was['inn'] . ' ' . self::PAY[$was['paid_by']] . ' ' . $now['nights'] . '泊 ' . number_format($now['hotel_amt']) . '円',
                $inn . ' ' . self::PAY[$by] . ' ' . $nights . '泊 ' . number_format($total) . '円');
            $changed[] = '宿泊情報';
        }
        foreach ($num as $k => $v) {
            $had = (string) ($l['fill'][$k] ?? '');
            if ($v === null) {
                if ($had !== '') {
                    self::fill($pid, $store, $p, $k, '');
                    ChangeLog::add($pid, $store, $p, Claims::EDIT[$k], $had, '申請の値に戻す');
                    $changed[] = Claims::EDIT[$k];
                }
                continue;
            }
            // 会社・パートナーが払った宿は申請の額に足されるので、合計を事務入力で固定する
            $force = $k === 'hotel_amt' && $hotelChanged && $by !== 'person';
            if ($v !== $now[$k] || $had !== '' || $force) {
                if ($had !== (string) $v) {
                    self::fill($pid, $store, $p, $k, (string) $v);
                    ChangeLog::add($pid, $store, $p, Claims::EDIT[$k], (string) $now[$k], (string) $v);
                    $changed[] = Claims::EDIT[$k];
                }
            }
        }
        foreach (['origin' => '起点', 'dest' => '終点', 'role' => '役割', 'move' => '移動時間', 'trips' => '家との往復', 'toll' => '有料道路・駐車場', 'memo' => 'メモ'] as $k => $label) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $v = mb_substr(trim((string) $in[$k]), 0, 100);
            if (in_array($k, ['trips', 'toll'], true) && $v !== '') {
                $v = (string) self::int($v, $label, $k === 'trips' ? 31 : 1000000);
                if ($k === 'trips' && (int) $v < 1) {
                    throw new \InvalidArgumentException('家との往復は 1〜31 の数で入力してください');
                }
            }
            if ($k === 'move' && $v !== '' && Claims::hours($v) === '') {
                throw new \InvalidArgumentException('移動時間を読み取れません（例：2.5h、2時間30分）');
            }
            $had = (string) Db::value('SELECT value FROM claim_fills WHERE person_id = ? AND store = ? AND week_key = ? AND item = ?', [$pid, $store, $p, $k]);
            $cur = match ($k) {
                'role', 'origin', 'dest' => (string) $l[$k],
                'move' => (string) $l['move_raw'],
                default => '',
            };
            if ($v === $had || ($had === '' && ($v === $cur || (isset($shown[$k]) && $v === $shown[$k])))) {
                continue;
            }
            self::fill($pid, $store, $p, $k, $v);
            ChangeLog::add($pid, $store, $p, $label, $had, $v === '' ? '削除' : $v);
            $changed[] = $label;
        }
        if (!$approve) {
            return ['ok' => true, 'approved' => false, 'msg' => $changed === [] ? '変更はありません' : implode('・', array_unique($changed)) . 'を保存しました'];
        }
        [, $l] = self::find($p, $id);
        $saved = $changed === [] ? '' : implode('・', array_unique($changed)) . 'を保存しました。';
        if ($l['hard'] !== []) {
            return ['ok' => true, 'approved' => false, 'msg' => $saved . '不備が残っているため承認していません：' . implode('・', array_unique(array_map([Prep::class, 'short'], $l['hard'])))];
        }
        $m = $l['mark'];
        if (($m['state'] ?? '') !== 'done') {
            Db::exec(
                "INSERT INTO expense_marks (person_id, store, week_key, state, over_reason) VALUES (?, ?, ?, 'done', '') ON DUPLICATE KEY UPDATE state = 'done', over_reason = '', updated_at = CURRENT_TIMESTAMP",
                [$pid, $store, $p]
            );
            ChangeLog::add($pid, $store, $p, '承認', $m === null ? '承認前' : '差し戻し', '承認済');
        }
        return ['ok' => true, 'approved' => true, 'msg' => $saved . $l['name'] . '（' . $store . '）を承認しました', 'undo' => ['p' => $p, 'id' => $id]];
    }

    /** 未提出の行：申請が不要と確かめて承認（理由を残す） */
    private static function nofile(string $p, string $id, array $u, string $note): array
    {
        if ($u['person_id'] === null) {
            return ['ok' => true, 'approved' => false, 'msg' => '氏名が人財台帳と照合されていないため、承認できません（人員管理 › 氏名照合）'];
        }
        if ($note === '') {
            throw new \InvalidArgumentException('申請が不要な理由を入力してください（例：欠勤のため）');
        }
        $note = mb_substr($note, 0, 200);
        $store = (string) ($u['store'] ?? ($u['cells'][0] ?? ''));
        Db::exec(
            "INSERT INTO expense_marks (person_id, store, week_key, state, over_reason) VALUES (?, ?, ?, 'done', ?) ON DUPLICATE KEY UPDATE over_reason = VALUES(over_reason)",
            [(int) $u['person_id'], Prep::NOFILE . mb_substr($store, 0, 100), $p, $note]
        );
        ChangeLog::add((int) $u['person_id'], $store, $p, '申請不要', '未提出', '承認済（' . $note . '）');
        return ['ok' => true, 'approved' => true, 'msg' => $u['name'] . 'を申請不要として承認しました（' . $note . '）', 'undo' => ['p' => $p, 'id' => $id]];
    }

    /** 承認を取り消す（入力した数はそのまま） */
    public static function unapprove(string $p, string $id): string
    {
        [, $l, $u] = self::find($p, $id);
        if ($u !== null) {
            if ($u['person_id'] === null) {
                return '';
            }
            Db::exec('DELETE FROM expense_marks WHERE person_id = ? AND week_key = ? AND store LIKE ?', [(int) $u['person_id'], $p, Prep::NOFILE . '%']);
            ChangeLog::add((int) $u['person_id'], (string) ($u['store'] ?? ''), $p, '申請不要', '承認済', '承認を取消');
            return (string) $u['name'];
        }
        if (($l['mark']['state'] ?? '') !== 'done') {
            return '';
        }
        Db::exec('DELETE FROM expense_marks WHERE id = ?', [(int) $l['mark']['id']]);
        ChangeLog::add((int) $l['person_id'], (string) $l['store'], $p, '承認', '承認済', '承認を取消');
        return (string) $l['name'];
    }

    private static function fill(int $pid, string $store, string $p, string $item, string $v): void
    {
        if ($v === '') {
            Db::exec('DELETE FROM claim_fills WHERE person_id = ? AND store = ? AND week_key = ? AND item = ?', [$pid, $store, $p, $item]);
            return;
        }
        Db::exec('INSERT INTO claim_fills (person_id, store, week_key, item, value) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [$pid, $store, $p, $item, $v]);
    }

    /** 数の欄：全角・カンマ・円を外す。空は null（申請の値に戻す） */
    private static function int(string $v, string $label, int $max): ?int
    {
        $v = str_replace([',', '円', '¥', ' ', '　', '日', '泊'], '', (string) (\Normalizer::normalize($v, \Normalizer::FORM_KC) ?: $v));
        if ($v === '') {
            return null;
        }
        if (!ctype_digit($v) || (int) $v > $max) {
            throw new \InvalidArgumentException($label . 'は 0〜' . number_format($max) . ' の数で入力してください');
        }
        return (int) $v;
    }
}
