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
                return ['ok' => false, 'msg' => '承認できる行がありません（不備・未提出の行は編集から）'];
            }
            return ['ok' => true, 'msg' => count($r['done']) . '件を承認しました' . ($r['skip'] > 0 ? '（' . $r['skip'] . '件は対象外）' : ''),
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
