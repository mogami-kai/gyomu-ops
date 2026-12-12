<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Expense\Edit;
use App\Expense\Prep as P;
use App\Web\Http;
use App\Web\View;

/** 経費：月の申請を1件1行で一覧し、その場で編集・承認する。出力（3ファイル）もここから */
final class Prep
{
    /** 最初の画面は経費 */
    public static function home(): void
    {
        Http::redirect('/prep');
    }

    public static function index(): void
    {
        $f = ['area' => ''] + Flow::data();
        $book = (bool) \App\Output\Templates::state('kanshinetsu_report')['ok'];
        $all = \App\Output\Due::month($f['m'], $f['d']['entries'], $f['d']['weeks'], date('Y-m-d'), $book);
        View::page('経費', 'prep', $f + Files::data($f['m']) + [
            'std' => true,
            'out' => $all,
            'outOpen' => preg_match('/^(1|sep|book|hist|[a-z]{2}-[0-9a-f]{8})$/', Http::query('out')) ? Http::query('out') : '',
            'due' => array_values(array_filter($all, fn($x) => $x['kind'] !== 'ss')),
        ], 'prep');
    }

    /** 行の編集を保存して承認（完了） */
    public static function save(): void
    {
        self::json(fn() => Edit::save(Http::post('p'), Http::post('id'), $_POST, Http::post('approve', '1') === '1'));
    }

    /** 経費一覧の Excel（期間指定）。3ファイル以外の用途（社内の精算・集計など）に使う */
    public static function export(): void
    {
        [$from, $to] = [Http::query('from'), Http::query('to')];
        foreach ([$from, $to] as $x) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $x) || !checkdate((int) substr($x, 5, 2), (int) substr($x, 8, 2), (int) substr($x, 0, 4))) {
                throw new \App\Web\UserError('期間を日付で指定してください');
            }
        }
        if ($from > $to || strtotime($to) - strtotime($from) > 366 * 86400) {
            throw new \App\Web\UserError('期間は開始日から1年以内で指定してください');
        }
        $rows = P::exportRows($from, $to, date('Y-m-d'));
        $name = '経費一覧_' . str_replace('-', '', $from) . '-' . str_replace('-', '', $to) . '.xlsx';
        $tmp = tempnam(sys_get_temp_dir(), 'exp');
        \App\Util\XlsxWriter::write($tmp, '経費一覧', P::EXPORT_HEAD, $rows, [10, 14, 30, 8, 7, 7, 6, 9, 9, 9, 9, 6, 10, 12, 10, 9, 40, 30]);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($name));
        header('Content-Length: ' . filesize($tmp));
        readfile($tmp);
        @unlink($tmp);
    }

    /** 承認の取消（1行） */
    public static function undo(): void
    {
        self::json(function (): array {
            $name = Edit::unapprove(Http::post('p'), Http::post('id'));
            return ['ok' => true, 'msg' => $name === '' ? '取り消す承認がありません' : $name . 'の承認を取り消しました'];
        });
    }

    /** 選択した行の一括承認。undo=1 と list で一括承認の取消 */
    public static function ok(): void
    {
        self::json(function (): array {
            $items = Http::post('list') !== '' ? explode(',', Http::post('list')) : array_map('strval', (array) ($_POST['items'] ?? []));
            if (Http::post('undo') === '1') {
                return ['ok' => true, 'msg' => '一括承認した ' . P::unconfirmMany($items) . '件を承認前に戻しました'];
            }
            $r = P::confirmMany($items);
            if ($r['done'] === []) {
                return ['ok' => false, 'msg' => '一括で承認できる行がありません（不備・確認事項・未提出の行は、行を開いて承認）'];
            }
            return ['ok' => true, 'msg' => count($r['done']) . '件を承認しました' . ($r['skip'] > 0 ? '（' . $r['skip'] . '件は不備・確認事項があるため対象外。行を開いて承認）' : ''),
                'undo' => ['undo' => '1', 'list' => implode(',', array_map(fn($d) => $d['p'] . '|' . $d['id'], $r['done']))]];
        });
    }

    private static function json(callable $f): void
    {
        try {
            $r = $f();
        } catch (\InvalidArgumentException $e) {
            $r = ['ok' => false, 'msg' => $e->getMessage()];
        }
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($r, JSON_UNESCAPED_UNICODE);
    }
}
