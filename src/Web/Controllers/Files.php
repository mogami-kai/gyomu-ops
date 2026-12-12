<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config;
use App\Db;
use App\Expense\Separate;
use App\Expense\Week;
use App\Output\Builder;
use App\Web\Http;
use App\Web\UserError;

/** 提出ファイル（経費の画面の「出力」）：作る・中身の確かめ・ダウンロード・出した印。版はすべて残す */
final class Files
{
    /** 提出ファイルの画面はやめた（経費の画面の「出力」から作る・落とす）。前のリンクは経費の出力へ */
    public static function index(): void
    {
        $m = Http::query('m');
        Http::redirect(self::back(preg_match('/^\d{4}-\d{2}$/', $m) ? $m : date('Y-m')));
    }

    /** 経費の画面で「出力」を開いた所へ戻る（key があればそのファイルの中身） */
    public static function back(string $ym, string $key = '1'): string
    {
        return '/prep?m=' . $ym . '&out=' . rawurlencode($key);
    }

    /** 経費の画面の「出力」に出す物：作ったファイル（前の版も）・単発契約の店・先方の費用報告書の表 */
    public static function data(string $ym): array
    {
        $book = \App\Output\Templates::state('kanshinetsu_report') + ['month' => \App\Output\Templates::month('kanshinetsu_report')];
        $outs = Db::all("SELECT * FROM outputs WHERE kind <> 'kw' ORDER BY id DESC LIMIT 60");
        foreach ($outs as &$o) {
            $o['report'] = json_decode((string) $o['report'], true) ?: [];
            $o['version'] = count(array_filter(Builder::versions($o['kind'], $o['period'], $o['report']['label'] ?? null), fn($v) => (int) $v['id'] <= (int) $o['id']));
            $o['label'] = ($o['kind'] === 'kr' ? ($o['report']['name'] ?? Week::partLabel($o['period'])) . 'まで' : (int) substr($o['period'], 5, 2) . '月') . (isset($o['report']['label']) ? ' ' . $o['report']['label'] : '');
        }
        unset($o);
        return ['outs' => $outs, 'groups' => Separate::groups($ym), 'book' => $book];
    }

    /** その月に出すファイル：終わった週の関信越 費用報告書（関信越の行がある週だけ）＋ 月の2つ。state は none / draft / made / submitted */
    public static function due(string $ym, string $today): array
    {
        $out = [];
        foreach (Week::partsOfMonth($ym) as $part) {
            $c = \App\Expense\Claims::week($part);
            if ($c['to'] >= $today || array_filter($c['lines'], fn($l) => $l['area'] === '関信越') === []) {
                continue;
            }
            $out[] = ['kr', $part, '関信越 費用報告書 ' . Week::partLabel($part) . 'まで'];
        }
        $m = (int) substr($ym, 5, 2);
        $out[] = ['km', $ym, "関信越 実費明細r6 {$m}月"];
        $out[] = ['sm', $ym, "首都圏 交通費等内訳書 {$m}月"];
        foreach (Builder::separateLabels($ym) as $s) {
            $out[] = ['ss', $ym, "【{$s}】首都圏交通費等内訳書 {$m}月", $s];
        }
        foreach ($out as &$d) {
            $vs = Builder::versions($d[0], $d[1], $d[3] ?? null);
            $o = array_values(array_filter($vs, fn($v) => $v['submitted_at'] !== null))[0] ?? ($vs[0] ?? null);
            $d = ['kind' => $d[0], 'period' => $d[1], 'label' => $d[2], 'sep' => $d[3] ?? null, 'id' => $o['id'] ?? null,
                'state' => $o === null ? 'none' : ($o['submitted_at'] !== null ? 'submitted' : ((int) $o['blocked'] ? 'draft' : 'made'))];
        }
        return $out;
    }

    /** 単発契約（代理店発注）の店を、月の店×週ごとに選ぶ */
    public static function separate(): void
    {
        $m = Http::post('m');
        if (!preg_match('/^\d{4}-\d{2}$/', $m)) {
            throw new UserError('対象月を判別できません');
        }
        $on = is_array($_POST['on'] ?? null) ? $_POST['on'] : [];
        $names = is_array($_POST['label'] ?? null) ? $_POST['label'] : [];
        $pick = [];
        foreach ($on as $id => $v) {
            if (is_string($id) && is_string($names[$id] ?? null)) {
                $pick[$id] = $names[$id];
            }
        }
        $n = Separate::save($m, $pick);
        Http::flash('ok', $n ? '別ファイルの店舗を確定しました。作成済のファイルは再作成してください' : '変更はありません');
        Http::redirect(self::back($m, 'sep'));
    }

    public static function build(): void
    {
        $kind = Http::post('kind');
        $period = Http::post('period');
        if (!in_array($kind, ['kr', 'km', 'sm'], true)) {
            throw new UserError('作成するファイルの種類を判別できません');
        }
        $ok = $kind === 'kr' ? preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $period) : preg_match('/^\d{4}-\d{2}$/', $period);
        if (!$ok) {
            throw new UserError('期間を判別できません');
        }
        // 直していない不備・地域の分からない店があるうちは作らない（下書きも作らない）
        $ym = $kind === 'kr' ? Week::part($period)[1] : $period;
        $d = \App\Expense\Prep::month($ym, date('Y-m-d'));
        $open = [];
        $key = '1';
        foreach (\App\Output\Due::month($ym, $d['entries'], $d['weeks'], date('Y-m-d'), (bool) \App\Output\Templates::state('kanshinetsu_report')['ok']) as $x) {
            if ($x['kind'] === $kind && $x['period'] === $period) {
                $fix = array_filter($x['why'], fn($w) => in_array($w[1], ['ng', 'area', 'book'], true));
                if ($fix !== []) {
                    throw new UserError('作成できません：' . implode('・', array_column($fix, 0)) . '。一覧で修正してから作成してください');
                }
                $open = $x['open'];
                $key = $x['key'];
            }
        }
        $before = (int) Db::value('SELECT COALESCE(MAX(id), 0) FROM outputs');
        $id = Builder::build($kind, $period, (string) (\App\Web\Auth::user()['name'] ?? ''), $open);
        $o = Db::one('SELECT * FROM outputs WHERE id = ?', [$id]);
        $also = array_column(Db::all("SELECT file_name FROM outputs WHERE id > ? AND id <> ? AND kind = 'ss' ORDER BY id", [$before, $id]), 'file_name');
        $r = json_decode((string) $o['report'], true) ?: [];
        if ((int) $o['blocked'] === 1) {
            Http::flash('error', sprintf('「%s」を下書きとして作成しました。停止箇所が %d件あるため、提出できません', $o['file_name'], count($r['stops'] ?? [])));
        } else {
            Http::flash('ok', sprintf('「%s」を作成しました。確認事項 %d件', $o['file_name'], count($r['notes'] ?? []) + (int) ($r['checks'] ?? 0))
                . ($open !== [] ? '（未承認 ' . count($open) . '件を含む：' . implode('・', $open) . '）' : '')
                . ($also !== [] ? '。単発契約の店の別ファイル「' . implode('」「', $also) . '」も作りました' : ''));
        }
        Http::redirect(self::back($ym, $key));
    }

    /** 提出ファイルの期日を設定する（首都圏は先方が毎回決める）。空欄で既定に戻す */
    public static function setDue(): void
    {
        $kind = Http::post('kind');
        $period = Http::post('period');
        $label = Http::post('label');
        $date = Http::post('due');
        if (!in_array($kind, ['kr', 'km', 'sm', 'ss'], true)) {
            throw new UserError('ファイルの種類を判別できません');
        }
        $ok = $kind === 'kr' ? preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $period) : preg_match('/^\d{4}-\d{2}$/', $period);
        if (!$ok || ($kind === 'ss') === ($label === '') || mb_strlen($label) > 60) {
            throw new UserError('対象のファイルを判別できません');
        }
        if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)))) {
            throw new UserError('期日を日付で入力してください');
        }
        \App\Output\Due::setDue($kind, $period, $label === '' ? null : $label, $date === '' ? null : $date);
        $def = \App\Output\Due::dueDefault($kind, $period);
        Http::flash('ok', $date !== '' ? '期日を ' . date('n/j', strtotime($date)) . ' に設定しました' : ($def !== null ? '期日を既定（' . date('n/j', strtotime($def)) . '）に戻しました' : '期日を解除しました'));
        Http::redirect(self::back($kind === 'kr' ? Week::part($period)[1] : $period));
    }

    /** その月の先方の費用報告書を置く（月が替わると先方から届く。事務が置き直す） */
    public static function book(): void
    {
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            throw new UserError('費用報告書のファイルを選択してください');
        }
        \App\Output\Templates::put('kanshinetsu_report', (string) $f['tmp_name']);
        $m = \App\Output\Templates::month('kanshinetsu_report');
        Http::flash('ok', '費用報告書' . ($m !== null ? '（' . $m . '月分）' : '') . 'の様式を登録しました。次回の作成から使用します');
        Http::redirect(self::back(preg_match('/^\d{4}-\d{2}$/', Http::post('m')) ? Http::post('m') : date('Y-m')));
    }

    private static function find(string $id): array
    {
        return Db::one('SELECT * FROM outputs WHERE id = ?', [(int) $id]) ?? throw new UserError('該当するファイルがありません');
    }

    private static function abs(string $rel): string
    {
        $base = realpath((string) Config::get('out_dir')) ?: '';
        $abs = realpath($base . '/' . $rel) ?: '';
        if ($base === '' || $abs === '' || !str_starts_with($abs, $base . '/')) {
            Http::notFound();
        }
        return $abs;
    }

    public static function download(string $id): void
    {
        $o = self::find($id);
        $abs = self::abs($o['path']);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($o['file_name']));
        header('Content-Length: ' . filesize($abs));
        readfile($abs);
    }

    /** 道具が出した「確認」のページ（中の表と、確かめること） */
    public static function check(string $id): void
    {
        $o = self::find($id);
        $r = json_decode((string) $o['report'], true) ?: [];
        if (empty($r['html'])) {
            throw new UserError('このファイルには内容確認ページがありません');
        }
        $abs = self::abs($r['html']);
        header('Content-Type: text/html; charset=UTF-8');
        header("Content-Security-Policy: sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:");
        readfile($abs);
    }

    public static function submitted(string $id): void
    {
        $o = self::find($id);
        if ((int) $o['blocked'] === 1 && $o['submitted_at'] === null) {
            throw new UserError('停止箇所のある下書きは提出済にできません');
        }
        Db::exec('UPDATE outputs SET submitted_at = ? WHERE id = ?', [$o['submitted_at'] === null ? date('Y-m-d H:i:s') : null, (int) $id]);
        Http::flash('ok', $o['submitted_at'] === null ? '「' . $o['file_name'] . '」を提出済にしました' : '提出済を取り消しました');
        Http::redirect(self::back($o['kind'] === 'kr' ? Week::part($o['period'])[1] : $o['period']));
    }
}
