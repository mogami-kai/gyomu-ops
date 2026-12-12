<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Db;
use App\Expense\ChangeLog;
use App\Expense\Prep as P;
use App\Expense\Store;
use App\Expense\Week;
use App\Web\Auth;
use App\Web\Http;
use App\Web\UserError;
use App\Web\View;

/** 経費：月の申請を交通費と宿泊費に分けて1行ずつ見て、未提出・不備をその場で直す。出力（3つのファイル）もここから */
final class Prep
{
    public static function index(): void
    {
        $f = Flow::data();
        $periods = array_column($f['d']['weeks'], 'period');
        $book = (bool) \App\Output\Templates::state('kanshinetsu_report')['ok'];
        $all = \App\Output\Due::month($f['m'], $f['d']['entries'], $f['d']['weeks'], date('Y-m-d'), $book);
        View::page('経費', 'prep', $f + Files::data($f['m']) + [
            'std' => true,
            'out' => $all,
            'outOpen' => preg_match('/^(1|sep|book|hist|[a-z]{2}-[0-9a-f]{8})$/', Http::query('out')) ? Http::query('out') : '',
            'reminded' => P::reminded($periods),
            'log' => ChangeLog::forWeeks($periods),
            'view' => Http::query('v') === 'hotel' ? 'hotel' : 'travel',
            'due' => array_values(array_filter($all, fn($x) => $x['kind'] !== 'ss')),
        ], 'prep');
    }

    /** 催促文をコピーした記録（送るのは人）。items[] = who|period|kind|person_id */
    public static function remind(): void
    {
        $n = 0;
        foreach ((array) ($_POST['items'] ?? []) as $it) {
            $x = explode('|', (string) $it);
            if (count($x) !== 4 || !preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $x[1]) || !in_array($x[2], ['travel', 'hotel'], true)) {
                continue;
            }
            Db::exec('INSERT INTO reminders (who, person_id, period, kind, user_id) VALUES (?, ?, ?, ?, ?)', [mb_substr($x[0], 0, 140), (int) $x[3] ?: null, $x[1], $x[2], Auth::user()['id'] ?? null]);
            $n++;
        }
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['ok' => true, 'n' => $n, 'at' => date('n/j G:i')]);
    }

    /** 選んだ行をまとめて確認済に（確認待ちの行だけ）。元に戻すは undo=1 と list */
    public static function ok(): void
    {
        $items = Http::post('list') !== '' ? explode(',', Http::post('list')) : array_map('strval', (array) ($_POST['items'] ?? []));
        $p0 = explode('|', (string) ($items[0] ?? ''))[0];
        $back = '/prep?m=' . (preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p0) ? Week::part($p0)[1] : date('Y-m'))
            . (Http::post('view') === 'hotel' ? '&v=hotel' : '') . (in_array(Http::post('farea'), Flow::AREAS, true) ? '&area=' . rawurlencode(Http::post('farea')) : '');
        if (Http::post('undo') === '1') {
            Http::flash('ok', 'まとめて確定した ' . P::unconfirmMany($items) . '件を確認前に戻しました');
            Http::redirect($back);
        }
        $r = P::confirmMany($items);
        if ($r['done'] === []) {
            throw new UserError('確認済にできる行がありません。確認待ちの行だけです（不備・未提出は行を開いて直す）');
        }
        Http::flash('ok', count($r['done']) . '件を確認済にしました' . ($r['skip'] > 0 ? '（' . $r['skip'] . '件は確認待ちではないので、そのまま）' : ''),
            ['action' => '/prep/ok', 'undo' => '1', 'list' => implode(',', array_map(fn($d) => $d['p'] . '|' . $d['id'], $r['done'])), 'view' => Http::post('view'), 'farea' => Http::post('farea')]);
        Http::redirect($back);
    }

    /** 店の地域を選ぶ（頭の字）。店名からは決めつけない */
    public static function area(): void
    {
        $store = Http::post('store');
        $pref = Http::post('pref');
        $p = Http::post('p');
        if ($store === '' || ($pref !== '' && !isset(\App\Config::get('prefix')[$pref])) || !preg_match('/^\d{4}-\d{2}-\d(@\d{4}-\d{2})?$/', $p)) {
            throw new UserError('店と地域を選んでください');
        }
        $before = Store::area($store);
        Store::choose($store, $pref);
        ChangeLog::add(Http::intPost('person_id') ?: null, $store, $p, '店の地域', $before, $pref === '' ? '選び直す' : \App\Config::get('prefix')[$pref][0] . '（' . \App\Config::get('prefix')[$pref][1] . '）');
        Http::flash('ok', '「' . $store . '」を' . ($pref === '' ? '地域不明に戻しました' : \App\Config::get('prefix')[$pref][1] . '（' . \App\Config::get('prefix')[$pref][0] . '）にしました'));
        Http::redirect('/prep?m=' . Week::part($p)[1] . (Http::post('view') === 'hotel' ? '&v=hotel' : '') . (in_array(Http::post('farea'), Flow::AREAS, true) ? '&area=' . rawurlencode(Http::post('farea')) : '') . '#' . Http::post('id'));
    }
}
