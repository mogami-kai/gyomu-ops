<?php
use App\Expense\ChangeLog;
use App\Expense\Claims;
use App\Expense\Prep;
use App\Expense\Receipts;
use App\Expense\Reminder;
use App\Expense\Store;
use App\Web\Auth;

$can = Auth::can('edit');
$mn = (int) substr($m, 5, 2);
$yen = static fn($n): string => '<small>¥</small>' . number_format((int) $n);
$pill = static fn(string $st, ?string $w = null): string => '<span class="pill ' . $st . '">' . h($w ?? Prep::WORD[$st]) . '</span>';
$md = static fn(?string $x): string => $x ? date('n/j', strtotime($x)) : '';
$wl = static fn(string $label): string => str_starts_with($label, $mn . '月') ? mb_substr($label, mb_strlen($mn . '月')) : (string) preg_replace('/\(.*\)$/u', '', $label);
$hidden = static fn(array $e, string $back = 'prep'): string => '<input type="hidden" name="person_id" value="' . (int) $e['pid'] . '"><input type="hidden" name="store" value="' . h($e['store']) . '"><input type="hidden" name="p" value="' . h($e['period']) . '"><input type="hidden" name="back" value="' . $back . '"><input type="hidden" name="view" value=""><input type="hidden" name="farea" value="">';
$open = static fn(string $st): bool => in_array($st, ['ng', 'chk', 'unsub'], true);
$areaOf = ['kr' => '関信越', 'km' => '関信越', 'sm' => '首都圏'];
$due = array_values(array_filter($due, fn($f) => $area === '' || $areaOf[$f['kind']] === $area));
$filesOf = static fn(array $e): string => implode(' ', array_column(array_filter($due, fn($f) => \App\Output\Due::entryIn($f['kind'], $f['period'], $f['label'], $e)
    || ($e['area'] === Store::UNKNOWN && $e['sep'] === null)), 'key'));

// 一覧の行：交通費（申請と未提出の全部）と宿泊費（泊まった人だけ）
$rows = ['travel' => [], 'hotel' => []];
foreach ($d['entries'] as $e) {
    $l = $e['line'];
    $hc = $l !== null && Prep::stayed($l) ? Prep::hotel($l) : null;
    $ask = Prep::ask($e, $hc);
    $co = (string) Reminder::company($e['pid']);
    $base = ['e' => $e, 'co' => $co, 'files' => $filesOf($e)];
    if ($e['kind'] === 'unsub') {
        [$tst, $tsay] = $e['nofile'] !== null ? ['ok', '申請なしで確認済'] : ['unsub', $e['short']];
        $per = Reminder::days($e['u']['days']);
        $sub = implode('・', array_map(fn($f) => $f === 'ネーム' ? 'ネーム' : 'シフト表', $e['u']['from'] ?? ['シフト'])) . 'に名前あり';
        $rows['travel'][] = $base + ['k' => 'travel', 'st' => $tst, 'say' => $tsay, 'amt' => null, 'per' => $per, 'sub' => $sub, 'ask' => $ask['travel'], 'by' => Prep::by($tst, true, false), 'block' => $e['area'] === Store::UNKNOWN];
        continue;
    }
    [$tst, $tsay] = Prep::travel($e);
    $hng = $hc !== null && $hc['st'] === 'ng';
    $src = $l['source'] === 'shiftalk' ? 'シフトーク' : (!empty($l['old']) ? '旧フォーム' : ($l['source'] === 'both' ? 'フォーム＋シフトーク' : 'フォーム'));
    $per = $md($l['start']) . '〜' . $md($l['end']);
    $rows['travel'][] = $base + ['k' => 'travel', 'st' => $tst, 'say' => $tsay, 'amt' => $l['rail'] + $l['bus'] + $l['taxi'] + $l['express'], 'per' => $per,
        'sub' => ($l['days'] > 0 ? $l['days'] . '日・' : '') . $src, 'ask' => $ask['travel'], 'block' => $e['st'] === 'ng' && ($tst === 'ng' || !$hng),
        'by' => Prep::by($tst, $ask['travel'] !== null || ($l['mark']['state'] ?? '') === 'returned', (bool) array_filter(array_merge($l['hard'], $l['soft']), [Prep::class, 'office']))];
    if ($hc !== null) {
        $hst = $hc['st'] === 'ok' && $e['st'] === 'done' ? 'done' : $hc['st'];
        $rows['hotel'][] = $base + ['k' => 'hotel', 'st' => $hst, 'say' => $hst === 'ok' ? '' : $hc['say'], 'amt' => $hc['amt'] ?: null, 'per' => $per,
            'sub' => ($hc['nights'] > 0 ? $hc['nights'] . '泊・' : '') . ($hc['by'] !== '' ? $hc['by'] : '支払者まだ'), 'ask' => $ask['hotel'], 'hc' => $hc,
            'pay' => $l['pay'] ?? ['person' => $hc['amt'], 'company' => 0, 'partner' => 0], 'block' => $e['st'] === 'ng' && $hng, 'by' => Prep::by($hst, $ask['hotel'] !== null, Prep::hotelOffice($hc))];
    }
}
$cnt = static fn(array $rs): int => count(array_filter($rs, fn($r) => $open($r['st'])));
$weekOf = [];
foreach ($d['weeks'] as $w) {
    $weekOf[$w['period']] = $w;
}
$list = static function (string $k, array $rs) use ($weekOf, $yen, $pill, $md, $reminded, $can): string {
    $html = '';
    $by = [];
    foreach ($rs as $r) {
        $by[$r['e']['period']][] = $r;
    }
    foreach ($weekOf as $p => $w) {
        if (!isset($by[$p])) {
            continue;
        }
        usort($by[$p], fn($a, $b) => [['unsub' => 0, 'ng' => 1, 'chk' => 2][$a['st']] ?? 3, $a['e']['name']] <=> [['unsub' => 0, 'ng' => 1, 'chk' => 2][$b['st']] ?? 3, $b['e']['name']]);
        $html .= '<div class="gh" data-week="' . h($p) . '"><b>' . h($w['label']) . '</b><span>' . h($md($w['from']) . '〜' . $md($w['to'])) . '</span></div>';
        foreach ($by[$p] as $r) {
            $e = $r['e'];
            $rem = $reminded[$e['who'] . '|' . $e['period'] . '|' . $k] ?? null;
            $pay = $r['pay'] ?? null;
            $store = $e['store'] . ($r['co'] !== '' ? '・' . $r['co'] : '');
            $why = $r['say'] !== '' && $r['st'] !== 'ok' ? $r['say'] : '';
            $html .= '<div class="row l" data-id="' . h($e['id']) . '" data-st="' . $r['st'] . '" data-by="' . h($r['by']) . '" data-files="' . h($r['files']) . '"' . (!empty($r['block']) ? ' data-block="1"' : '') . ' data-area="' . h($e['area']) . '" data-week="' . h($e['period']) . '" data-who="' . h($e['who']) . '"'
                . ' data-q="' . h(mb_strtolower($e['name'] . ' ' . $e['store'] . ' ' . $r['co'])) . '"'
                . ($pay !== null ? ' data-pay="' . (int) $pay['person'] . ',' . (int) $pay['company'] . ',' . (int) $pay['partner'] . '"' : '') . '>'
                . '<label class="c-sel">' . ($r['ask'] !== null && $can ? '<input type="checkbox" class="pick" aria-label="' . h($e['name']) . 'を催促に入れる" data-ask="' . h($r['ask']) . '" data-name="' . h($e['name']) . '" data-co="' . h($r['co']) . '" data-pid="' . (int) $e['pid'] . '" data-period="' . h($e['period']) . '" data-plabel="' . h($e['week']) . '" data-kind="' . $k . '" data-who="' . h($e['who']) . '">' : '') . '</label>'
                . '<button type="button" class="nm c-name" data-open="' . h($e['id']) . '" aria-label="' . h($e['name'] . '　' . $e['store'] . 'を開く') . '" title="' . h($e['name']) . '">' . h($e['name']) . '</button>'
                . '<span class="c-store" title="' . h($store) . '">' . h($store) . '</span>'
                . '<span class="c-per">' . h($r['per']) . '</span>'
                . '<span class="c-src" title="' . h($r['sub']) . '">' . h($r['sub']) . '</span>'
                . '<span class="c-amt num">' . ($r['amt'] === null ? '<span class="dash">—</span>' : $yen($r['amt'])) . '</span>'
                . '<span class="c-st">' . $pill($r['st'], $r['st'] === 'ok' && $r['say'] !== '' && $k === 'travel' && $e['kind'] === 'line' ? '確認済' : null) . '</span>'
                . '<span class="c-by">' . ($r['by'] !== '' ? '<span class="by ' . $r['by'] . '">' . ['self' => '本人', 'office' => '事務', 'both' => '本人・事務'][$r['by']] . '</span>' : '') . '</span>'
                . '<span class="c-why" title="' . h($why) . '">' . h($why) . '</span>'
                . '<span class="c-rem rem">' . ($rem !== null ? h(date('n/j G:i', strtotime($rem['at']))) . ($rem['n'] > 1 ? '（' . $rem['n'] . '回）' : '') : '') . '</span>'
                . '</div>';
        }
    }
    return $html;
};
?>
<?= \App\Web\View::render('_flow', get_defined_vars()) ?>

<?php
$todo = array_values(array_filter($due, fn($f) => $f['st'] !== 'sent'));
$sent = count($due) - count($todo);
$stops = static fn(array $f): int => count(array_filter(array_merge($rows['travel'], $rows['hotel']), fn($r) => !empty($r['block']) && in_array($f['key'], explode(' ', $r['files']), true)));
?>
<?php if ($due !== []): ?>
<div class="ostrip" aria-label="出すファイル">
  <?php foreach ($todo as $f): $wait = array_values(array_filter($f['why'], fn($w) => !in_array($w[1], ['ng', 'area'], true))); ?>
  <div class="oi" data-st="<?= h($f['st']) ?>">
    <span class="on"><?= h(['kr' => '関信越 費用報告書', 'km' => '関信越 r6', 'sm' => '首都圏 内訳書'][$f['kind']]) ?><span class="sub"><?= h($f['sub']) ?></span></span>
    <span class="oa">
      <?php if ($f['st'] === 'made'): ?><a class="ok" href="<?= h(\App\Web\Controllers\Flow::url('/files', $m, $area) . '#' . $f['key']) ?>">作成済・未提出</a>
      <?php elseif (in_array($f['st'], ['can', 'redo'], true)): ?><span class="<?= $f['st'] === 'redo' ? 'chg' : 'ok' ?>"><?= $f['st'] === 'redo' ? '作った後に変わった' : '出せる' ?></span>
        <?php if ($can && $f['can']): ?><form method="post" action="/files/build" class="inl"<?= $f['open'] !== [] ? ' data-confirm="' . h('確認待ちが ' . count($f['open']) . '件あります（' . implode('・', $f['open']) . '）。このまま作ると、ファイルの「確かめること」に入り、確認待ちのまま作った記録が残ります。作りますか？') . '"' : '' ?>><?= csrf_field() ?><input type="hidden" name="kind" value="<?= h($f['kind']) ?>"><input type="hidden" name="period" value="<?= h($f['period']) ?>"><button class="sbtn pri"><?= $f['st'] === 'redo' ? '作り直す' : '作る' ?></button></form><?php endif; ?>
      <?php else: ?>
        <?php if ($f['stop'] > 0): ?><button type="button" class="ostop" data-file="<?= h($f['key']) ?>" aria-pressed="false">止まっている <?= max($stops($f), 1) ?>件</button><?php endif; ?>
        <?php if ($wait !== []): ?><span class="sub"><?= h(preg_replace('/の後に作成$/u', 'から', $wait[0][0])) ?></span><?php endif; ?>
      <?php endif; ?>
    </span>
  </div>
  <?php endforeach; ?>
  <?php if ($sent > 0): ?><a class="osent" href="<?= h(\App\Web\Controllers\Flow::url('/files', $m, $area)) ?>">提出済 <?= $sent ?></a><?php endif; ?>
</div>
<?php endif; ?>

<div class="work" id="prep" data-view="<?= h($view) ?>" data-m="<?= h($m) ?>" data-area="<?= h($area) ?>">
  <div class="wbar">
    <div class="seg" role="tablist" aria-label="経費の種類">
      <button type="button" role="tab" data-view="travel" aria-selected="<?= $view === 'travel' ? 'true' : 'false' ?>">交通費<span class="cnt" data-cnt="travel"><?= $cnt($rows['travel']) ?: '' ?></span></button>
      <button type="button" role="tab" data-view="hotel" aria-selected="<?= $view === 'hotel' ? 'true' : 'false' ?>">宿泊費<span class="cnt" data-cnt="hotel"><?= $cnt($rows['hotel']) ?: '' ?></span></button>
    </div>
    <p class="wstat" id="wstat"></p>
  </div>
  <div class="tools">
    <div class="chips" role="group" aria-label="状況">
      <?php foreach (['open' => '要対応', 'unsub' => '未提出', 'ok' => '確認済', 'all' => 'すべて'] as $k => $w): ?>
      <button type="button" data-st="<?= $k ?>" aria-pressed="<?= $k === 'open' ? 'true' : 'false' ?>"><?= $w ?></button>
      <?php endforeach; ?>
    </div>
    <div class="fbox">
      <input id="q" type="search" placeholder="氏名・店舗・会社で検索" aria-label="検索">
      <select id="fArea" aria-label="地域"><option value="">全地域</option><?php foreach (\App\Web\Controllers\Flow::AREAS as $a): ?><option<?= $a === $area ? ' selected' : '' ?>><?= h($a) ?></option><?php endforeach; ?></select>
      <select id="fWeek" aria-label="提出回"><option value="all">全週</option><?php foreach ($d['weeks'] as $w): ?><option value="<?= h($w['period']) ?>"><?= h($w['label']) ?></option><?php endforeach; ?></select>
    </div>
  </div>
  <div id="payer" hidden>
  <div class="payer">
    <div><span class="lb">宿泊費</span><b data-pay="all"></b></div>
    <div><span class="lb">会社手配・会社負担</span><b data-pay="1"></b></div>
    <div><span class="lb">個人立替</span><b data-pay="0"></b></div>
    <div><span class="lb">パートナー負担</span><b data-pay="2"></b></div>
  </div>
  <?php if ($d['weeks'] !== []): $pw = $d['weeks'][count($d['weeks']) - 1]; ?>
  <div class="ptext"><textarea id="ptext" hidden readonly><?= h(\App\Expense\Reminder::partnerText($pw['period'])) ?></textarea><button type="button" class="sbtn sm" data-copy="ptext">協力会社への宿の頼み方をコピー（<?= h($pw['label']) ?>）</button></div>
  <?php endif; ?>
  </div>
  <div class="sheet">
  <div class="lh l"><span class="c-sel"></span><span class="c-name">氏名</span><span>店舗</span><span>期間</span><span>内訳</span><span class="num">金額</span><span>状況</span><span>担当</span><span>理由</span><span>催促</span></div>
  <div class="list" id="lTravel"<?= $view === 'travel' ? '' : ' hidden' ?>><?= $list('travel', $rows['travel']) ?></div>
  <div class="list" id="lHotel"<?= $view === 'hotel' ? '' : ' hidden' ?>><?= $list('hotel', $rows['hotel']) ?></div>
  </div>
  <?php if ($d['later'] !== null): ?><p class="gnote"><?= h($d['later']['label']) ?>（<?= h($md($d['later']['from'])) ?>〜）以降は、実績を取り込んだあとに出ます。</p><?php endif; ?>
  <p class="sempty" id="empty" hidden></p>
  <p class="tnote">未提出＝LINE のネーム<?= $names_at ? '（' . h(date('n/j G:i', strtotime($names_at))) . ' の発言まで）' : '' ?>か総合シフトに名前があり、申請が無い人。宿泊費は「泊まった」と答えた人と、シフトークで宿が要りそうな人。</p>
</div>

<div class="rbar" id="rbar" hidden>
  <span id="rcount"></span>
  <button type="button" class="sbtn pri" id="remBtn">催促文を作る</button>
  <button type="button" class="sbtn ghost" id="remClr">選択を外す</button>
</div>

<div class="bd" id="bd" hidden></div>
<aside class="dr" id="dr" role="dialog" aria-modal="true" aria-labelledby="drName" hidden></aside>

<template id="t-remind">
  <div class="dh"><div class="tt"><h2 id="drName">催促文</h2><button type="button" class="x" data-close aria-label="閉じる">×</button></div>
    <div class="sub">コピーして LINE に貼る。送ったら「LINE に送った」を押す（押したときだけ催促の記録が残る。送るのは人）</div></div>
  <div class="db" id="remBody"></div>
  <div class="dfoot"><button type="button" class="sbtn" data-close>閉じる</button></div>
</template>

<?php foreach ($d['entries'] as $e):
  $l = $e['line'];
  $id = $e['id'];
  $isOpen = in_array($e['st'], ['ng', 'chk'], true);
  $src = $l === null ? '' : ($l['source'] === 'shiftalk' ? 'シフトーク' : (!empty($l['old']) ? '旧フォーム' : 'フォーム'));
  $logs = $log[ChangeLog::key($e['pid'], $e['store'], $e['period'])] ?? [];
?>
<template id="t-<?= h($id) ?>" data-st="<?= $e['kind'] === 'unsub' && $e['nofile'] === null ? 'unsub' : $e['st'] ?>">
  <div class="dh">
    <div class="tt"><h2 id="drName"><?= h($e['name']) ?></h2><?= $pill($e['kind'] === 'unsub' && $e['nofile'] === null ? 'unsub' : $e['st']) ?><button type="button" class="x" data-close aria-label="閉じる">×</button></div>
    <div class="sub"><?= h($e['area']) ?>・<?= h($e['store']) ?>・<?= h($e['week']) ?>（<?= h($l !== null ? $md($l['start']) . '〜' . $md($l['end']) : implode('・', array_map($md, $e['u']['days']))) ?>）</div>
  </div>
  <div class="db">
    <section class="sec"><h3>確認事項</h3>
      <?php if ($e['issues'] !== []): ?>
        <ul class="iss"><?php foreach ($e['issues'] as [$k, $s]): ?><li class="<?= $k ?>"><b><?= $e['kind'] === 'unsub' ? '未提出' : Prep::WORD[$k] ?></b><?= h($s) ?></li><?php endforeach; ?></ul>
      <?php elseif ($e['nofile'] !== null): ?>
        <p class="it-t ok">申請なしで確認済</p><p><?= h($e['nofile']['over_reason']) ?></p>
      <?php elseif ($l !== null && ($l['mark']['state'] ?? '') === 'done'): ?>
        <p class="it-t ok">確認済</p><?php if (($l['mark']['over_reason'] ?? '') !== ''): ?><p><?= h($l['mark']['over_reason']) ?></p><?php endif; ?>
        <?php $was = preg_grep('/^確かめ済み：/u', $l['why']); if ($was): ?><ul class="iss"><?php foreach ($was as $s): ?><li class="ok"><b>確認</b><?= h(mb_substr($s, 6)) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php else: ?>
        <p class="sub">確認事項なし</p>
      <?php endif; ?>
      <?php $memo = $l === null ? [] : array_values(array_filter($l['why'], fn($s) => !str_starts_with($s, '確かめ済み：'))); if ($memo !== []): ?>
        <details class="memo"><summary>判定のメモ <?= count($memo) ?>件</summary><ul><?php foreach ($memo as $s): ?><li><?= h($s) ?></li><?php endforeach; ?></ul></details>
      <?php endif; ?>
    </section>
    <?php if ($l !== null):
      $items = [
        ['期間', $md($l['start']) . '〜' . $md($l['end']), '', $src],
        ['出勤日数', $l['days'] > 0 ? $l['days'] . '日' : null, '', $l['days_from'] ?? $src],
        ['区間', ($l['origin'] ?: '—') . ' → ' . ($l['dest'] ?: '—'), $l['oneway'] !== null ? '片道 ' . number_format($l['oneway']) . '円' : '', $src],
        ['電車', number_format($l['rail']) . '円', '', $l['fare_from'] ?? $src],
        ['バス', number_format($l['bus']) . '円', '', $l['fare_from'] ?? $src],
      ];
      if ($l['taxi'] || $l['express']) {
          $items[] = ['タクシー', number_format($l['taxi']) . '円', '', $l['taxi_from'] ?? $src];
          $items[] = ['特急・有料道路', number_format($l['express']) . '円', !empty($l['toll']) ? 'うち有料道路・駐車場 ' . number_format($l['toll']) . '円' : '', $l['express_from'] ?? $src];
      }
      if (!empty($l['km'])) {
          $items[] = ['車', number_format($l['km'] * 18) . '円', $l['km'] . 'km × 18円', $src];
      }
      $items[] = ['役割', $l['role'] !== '' ? $l['role'] : ($l['area'] === '関信越' ? null : '—'), '', $l['role_from'] ?? ($l['source'] === 'both' && !empty($l['old']) ? 'シフトーク' : $src)];
      if ($l['note'] !== '') {
          $items[] = ['備考', $l['note'], '', $src];
      }
      $stay = [['宿泊', $l['hotel'] ? '有り' : '無し', $l['co_hotel'] ? '会社が取った宿' : '', $src]];
      if ($l['hotel']) {
          $byHand = $l['hotels'] !== [] || $l['co_hotels'] !== [];
          $pay = $l['pay'] ?? ['person' => $l['own_hotel'], 'company' => 0, 'partner' => 0];
          $payer = implode('・', array_filter([$pay['company'] ? '会社負担 ' . number_format($pay['company']) . '円' : '', $pay['partner'] ? 'パートナー負担 ' . number_format($pay['partner']) . '円' : '', $pay['person'] ? '個人立替 ' . number_format($pay['person']) . '円' : '']));
          $stay[] = ['泊数', $l['nights'] > 0 ? $l['nights'] . '泊' : null, '', $byHand ? '事務入力（領収書）' : $src];
          $stay[] = ['宿泊費', $l['hotel_amt'] > 0 ? number_format($l['hotel_amt']) . '円' : null, '', $byHand ? '事務入力（領収書）' : $src];
          $stay[] = ['支払区分', $payer !== '' ? $payer : null, $pay['person'] ? '本人に払うのは立替の分だけ' : '', $byHand ? '事務入力' : $src];
          if ($l['area'] === '首都圏') {
              $stay[] = ['移動時間（片道）', $l['move'] !== '' ? $l['move'] : null, $l['move'] === '' && $l['move_raw'] !== '' ? '申請：' . $l['move_raw'] : '', $l['move_from'] ?? $src];
          }
      }
      $itRow = static fn(array $rows): string => implode('', array_map(fn($x) => '<tr' . ($x[1] === null ? ' class="miss"' : '') . '><th>' . h($x[0]) . '</th><td>' . ($x[1] === null ? '未確定' : h($x[1])) . ($x[2] !== '' ? '<span class="sub">' . h($x[2]) . '</span>' : '') . '</td><td class="src">' . h($x[3]) . '</td></tr>', $rows));
    ?>
    <section class="sec"><h3>申請内容</h3>
      <div class="amt"><span class="sub">申請額</span><b><?= $yen($l['claim']) ?></b><?= $l['expect'] !== null ? '<span class="sub">見込み ' . number_format($l['expect']) . '円</span>' : '' ?></div>
      <h4 class="ith">交通費 <?= number_format($l['rail'] + $l['bus'] + $l['taxi'] + $l['express']) ?>円</h4>
      <table class="it"><tbody><?= $itRow($items) ?></tbody></table>
      <h4 class="ith">宿泊<?= $l['hotel'] ? ' ' . number_format($l['hotel_amt']) . '円' : '' ?></h4>
      <table class="it"><tbody><?= $itRow($stay) ?></tbody></table>
      <?php if ($l['st'] !== null && $l['st']['legs'] !== []): ?>
        <details class="memo"><summary>シフトークの入力 <?= count($l['st']['legs']) ?>件</summary><ul><?php foreach ($l['st']['legs'] as $g): ?><li><?= h(date('n/j', strtotime($g[0])) . ' ' . $g[1] . ' ' . $g[2] . '→' . $g[3] . ' ' . $g[4] . ' ' . number_format($g[5]) . '円') ?></li><?php endforeach; ?></ul></details>
      <?php endif; ?>
    </section>
    <section class="sec"><h3>領収書</h3>
      <?php if ($l['receipts'] === []): ?>
        <p class="sub"><?= $l['taxi'] + $l['express'] + $l['hotel_amt'] > 0 || $l['hotel'] ? 'まだ届いていない' : '要らない申請' ?></p>
      <?php else: ?>
        <div class="rcpt"><?php foreach ($l['receipts'] as $f): $img = preg_match('/\.(jpe?g|png|webp|gif)$/i', $f['name']); ?>
          <a href="/forms/files/<?= (int) $f['id'] ?>" target="_blank" rel="noopener"><?php if ($img): ?><img src="/forms/files/<?= (int) $f['id'] ?>" alt="領収書" loading="lazy"><?php endif; ?><span><?= h($f['kind'] . ' ' . ($f['amount'] !== null ? number_format($f['amount']) . '円' : '')) ?><?= $f['partner'] ? '（パートナー）' : ($f['line'] ? '（LINE）' : '') ?></span></a>
        <?php endforeach; ?></div>
        <?php foreach (array_filter($l['receipts'], fn($f) => $f['line']) as $f): if ($e['pid'] === null || !$can) break; ?>
          <form method="post" action="/expenses/receipt" class="inl" data-confirm="LINE から足した領収書（<?= h($f['kind']) ?>）を消しますか"><?= csrf_field() ?><?= $hidden($e) ?><button class="sbtn sm" name="delete" value="<?= (int) $f['id'] ?>">LINE の <?= h($f['kind']) ?> を消す</button></form>
        <?php endforeach; ?>
      <?php endif; ?>
      <?php if ($e['pid'] !== null && $can): ?>
      <details class="memo"><summary>LINE で届いた領収書を足す</summary>
        <form method="post" action="/expenses/receipt" enctype="multipart/form-data" class="blk">
          <?= csrf_field() ?><?= $hidden($e) ?>
          <div class="frm">
            <label>種類<select name="kind"><?php foreach (['ホテル', 'タクシー', '新幹線・特急', '有料道路', 'その他'] as $k): ?><option><?= h($k) ?></option><?php endforeach; ?></select></label>
            <label>利用した日<input type="date" name="date" required value="<?= h($l['start']) ?>"></label>
            <label>額<input name="amount" inputmode="numeric" required>円</label>
            <label class="full">写真<input type="file" name="file" accept="image/*,application/pdf" required></label>
          </div>
          <div class="btns"><button class="sbtn sm">領収書を足す</button></div>
        </form>
      </details>
      <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($logs !== []): ?>
    <section class="sec"><details class="memo"><summary>変更の記録 <?= count($logs) ?>件</summary><ul class="log"><?php foreach ($logs as $g): ?><li><span class="sub"><?= h(date('n/j G:i', strtotime($g['created_at'])) . ' ' . $g['user_name']) ?></span><?= h($g['what']) ?>：<?= h($g['before_value'] !== '' ? $g['before_value'] . ' → ' : '') ?><?= h($g['after_value']) ?></li><?php endforeach; ?></ul></details></section>
    <?php endif; ?>
  <?php if ($can): ?>
  <div class="df">
    <h3>対応</h3>
    <?php
    $pri = false;
    $btn = static function (string $label, string $extra = '') use (&$pri): string {
        $cls = $pri ? 'sbtn' : 'sbtn pri';
        $pri = true;
        return '<button class="' . $cls . '"' . $extra . '>' . h($label) . '</button>';
    };
    if ($e['pid'] === null): ?>
      <p class="sub">名前が人財台帳の誰か決まっていません。</p>
      <div class="btns"><a class="sbtn pri" href="/names">結べない名前で結ぶ</a></div>
    <?php $pri = true; endif; ?>
    <?php if ($e['area'] === Store::UNKNOWN): ?>
      <form method="post" action="/prep/area" class="blk">
        <?= csrf_field() ?><?= $hidden($e) ?><input type="hidden" name="id" value="<?= h($id) ?>">
        <span class="lbl">「<?= h($e['store']) ?>」の地域</span>
        <div class="frm"><label><select name="pref" required><option value="">選ぶ</option><?php foreach (\App\Config::get('prefix') as $k => [$ar, $pf]): if ($k === '多') continue; ?><option value="<?= h($k) ?>"><?= h($ar . '・' . $pf) ?></option><?php endforeach; ?></select></label></div>
        <div class="btns"><?= $btn('地域を決める') ?></div>
      </form>
    <?php endif; ?>

    <?php if ($e['kind'] === 'unsub'): $mt = Reminder::missingText($e['u'], $e['period']); ?>
      <?php if ($e['nofile'] === null): ?>
      <div class="blk"><span class="lbl">催促文（コピーして LINE へ）</span><textarea id="m-<?= h($id) ?>" rows="5" readonly><?= h($mt) ?></textarea><div class="btns"><?= $btn('催促文をコピー', ' type="button" data-copy="m-' . h($id) . '" data-remind="' . h($e['who'] . '|' . $e['period'] . '|travel|' . (int) $e['pid']) . '"') ?></div></div>
      <?php endif; ?>
      <?php if ($e['nofile'] === null && $e['pid'] !== null): ?>
      <form method="post" action="/expenses/nofile" class="blk">
        <?= csrf_field() ?><?= $hidden($e) ?>
        <label class="full">申請が要らない理由<input name="note" required maxlength="200" placeholder="例：休んだ（本人に確認）"></label>
        <div class="btns"><?= $btn('申請なしで確定') ?></div>
      </form>
      <?php elseif ($e['nofile'] !== null): ?>
      <form method="post" action="/expenses/nofile" class="blk"><?= csrf_field() ?><?= $hidden($e) ?><input type="hidden" name="state" value="clear"><div class="btns"><button class="sbtn sm">確認前に戻す</button></div></form>
      <?php endif; ?>
    <?php elseif ($l !== null && $e['pid'] !== null):
      $kan = $l['area'] === '関信越';
      $needHotel = (bool) array_filter(array_column($e['issues'], 1), fn($s) => (bool) preg_match('/^(ホテルの名前と料金がまだ|会社が取った宿の額がまだ|宿泊費がまだ|片道しか無い日|宿泊費が領収書の額と違う)/u', $s))
          || (!empty($l['old']) && $l['hotel'] && $l['hotel_amt'] === 0);
      $rh = array_sum(array_map(fn($r) => Receipts::field($r['kind']) === 'hotel_amt' ? (int) $r['amount'] : 0, $l['receipts']));
      $dup = $l['cands'] !== [] && !$l['picked'];
      $soft = $l['soft'] !== [] && $l['hard'] === [] && ($l['mark']['state'] ?? '') !== 'done';
      $rt = Reminder::returnText($l, $e['period']);
      $hr = array_values(array_filter($l['receipts'], fn($r) => Receipts::field($r['kind']) === 'hotel_amt'))[0] ?? null;
      $defPay = ($hr['paid'] ?? '') !== '' ? $hr['paid']
          : ($l['source'] !== 'shiftalk' && empty($l['old']) && !$l['co_hotel'] && $l['own_hotel'] > 0 ? 'person' : (Reminder::company($e['pid']) !== null ? 'partner' : 'company'));
      $hotelForm = '<form method="post" action="/expenses/hotel" class="blk">' . csrf_field() . $hidden($e)
        . '<span class="lbl">宿（領収書のとおり）</span><div class="frm">'
        . '<label class="full">ホテル名<input name="hotel" required maxlength="120" value="' . h($hr['hotel'] ?? '') . '"></label>'
        . '<label>泊数<input name="nights" type="number" min="1" inputmode="numeric" value="' . max(1, (int) $l['nights']) . '">泊</label>'
        . '<label>額<input name="amount" inputmode="numeric" required value="' . ($rh > 0 && $l['hotels'] === [] && $l['co_hotels'] === [] ? $rh : '') . '">円</label>'
        . '<label>支払区分<select name="paid_by">' . implode('', array_map(fn($v, $w) => '<option value="' . $v . '"' . ($v === $defPay ? ' selected' : '') . '>' . $w . '</option>', ['company', 'partner', 'person'], ['会社手配・会社負担', 'パートナー負担', '個人立替'])) . '</select></label>'
        . '</div><div class="btns">%s</div></form>';
    ?>
      <?php if ($needHotel): ?><?= sprintf($hotelForm, $btn('宿を入れる')) ?><?php endif; ?>
      <?php
        $askToll = (bool) preg_grep('/^特急と有料道路の内訳/u', $l['stop']) || ($l['toll_from'] ?? '') === '事務入力';
        if (!empty($l['old']) || !empty($l['lean']) || $askToll):
        $needFill = (bool) preg_grep('/^(出勤した日数が分からない|役割が空|役割が分からない|役割がシフトーク|移動時間がまだ|泊数（|特急と有料道路の内訳|実施報告が無い日)/u', $l['stop']);
        $gap = !empty($l['old']) ? '旧フォームに無い項目' : 'フォームで聞いていない項目';
        $askDays = !empty($l['old']) || !empty($l['lean']);
        $askRole = $askDays && $kan && ($l['role'] === '' || isset($l['role_conflict']) || ($l['role_from'] ?? '') === '事務入力');
        $askMove = $askDays && $l['hotel'] && !$kan;
        $askTrips = !empty($l['lean']) && $l['hotel'];
        $fillForm = '<form method="post" action="/expenses/fill" class="blk">' . csrf_field() . $hidden($e)
          . ($needFill ? '<span class="lbl">' . $gap . '</span>' : '') . '<div class="frm">'
          . ($askDays ? '<label>出勤日数<input name="days" inputmode="numeric" value="' . (($l['days_from'] ?? '') === '事務入力' ? (int) $l['days'] : '') . '" placeholder="' . ($l['days'] > 0 ? (int) $l['days'] : '') . '">日</label>' : '')
          . ($askTrips ? '<label>家との往復<input name="trips" inputmode="numeric" value="' . (($l['trips_from'] ?? '') === '事務入力' ? (int) $l['trips'] : '') . '" placeholder="1">回</label>' : '')
          . ($askToll ? '<label>うち有料道路・駐車場<input name="toll" inputmode="numeric" value="' . (($l['toll_from'] ?? '') === '事務入力' ? (int) $l['toll'] : '') . '" placeholder="0">円</label>' : '')
          . ($askRole ? '<label>役割<input name="role" list="roles-' . h($id) . '" maxlength="100" value="' . h($l['role'] !== '' ? $l['role'] : Claims::lastFill((int) $e['pid'], 'role')) . '"></label><datalist id="roles-' . h($id) . '"><option value="ディレクター"><option value="クローザー"><option value="キャッチ"></datalist>' : '')
          . ($askMove ? '<label>移動時間（片道）<input name="move" maxlength="20" placeholder="例：2.5h" value="' . h(($l['move_from'] ?? '') === '事務入力' ? $l['move_raw'] : '') . '"></label>' : '')
          . '</div><div class="btns">' . ($needFill ? $btn('入れる') : '<button class="sbtn sm">入れる</button>') . '</div></form>';
      ?>
        <?php if ($needFill): ?><?= $fillForm ?><?php else: ?><details class="memo"><summary><?= h($gap) ?>を直す（<?= h(implode('・', array_keys(array_filter(['出勤日数' => $askDays, '役割' => $askRole, '移動時間' => $askMove, '往復の回数' => $askTrips, '有料道路' => $askToll])))) ?>）</summary><?= $fillForm ?></details><?php endif; ?>
      <?php endif; ?>
      <?php foreach (array_merge($l['hotels'], $l['co_hotels']) as $hh): ?>
      <form method="post" action="/expenses/hotel" class="blk inl" data-confirm="この宿の入力を消しますか">
        <?= csrf_field() ?><?= $hidden($e) ?>
        <span class="sub"><?= h(['company' => '会社負担', 'partner' => 'パートナー負担', 'person' => '個人立替'][$hh['paid_by']] ?? '') ?>・<?= h($hh['hotel']) ?> <?= (int) $hh['nights'] ?>泊 <?= number_format((int) $hh['amount']) ?>円</span>
        <button class="sbtn sm" name="delete" value="<?= (int) $hh['id'] ?>">消す</button>
      </form>
      <?php endforeach; ?>
      <?php if (!$needHotel && $l['hotel']): ?><details class="memo"><summary>宿をもう1件入れる（会社手配・パートナー・立替）</summary><?= sprintf($hotelForm, '<button class="sbtn sm">宿を入れる</button>') ?></details><?php endif; ?>
      <?php if ($dup): ?>
      <form method="post" action="/expenses/pick" class="blk">
        <?= csrf_field() ?><?= $hidden($e) ?>
        <span class="lbl">使う申請を選ぶ</span>
        <div class="rad"><?php foreach ($l['cands'] as $cd): ?><label><input type="radio" name="response_id" value="<?= h($cd['response_id']) ?>"<?= $cd['used'] ? ' checked' : '' ?>> <?= h(date('n/j G:i', strtotime($cd['submitted_at']))) ?> 送信<?= $cd['old'] ? '（旧フォーム）' : '' ?>・<?= h($md($cd['start']) . '〜' . $md($cd['end'])) ?> <?= (int) $cd['days'] ?>日・<?= number_format($cd['claim']) ?>円<?= $cd['used'] ? '（いま使っている）' : '' ?></label><?php endforeach; ?></div>
        <label class="full">選んだ理由<input name="note" maxlength="200" placeholder="例：後で出し直した方が正しい（本人に確認）"></label>
        <div class="btns"><?= $btn('この申請を使う') ?></div>
      </form>
      <?php endif; ?>
      <?php if ($soft): ?>
      <form method="post" action="/expenses/mark" class="blk">
        <?= csrf_field() ?><?= $hidden($e) ?><input type="hidden" name="state" value="done">
        <label class="full">確かめた内容<input name="note" maxlength="200" placeholder="<?= preg_grep('/^起点が前の申請/u', $l['soft']) ? '例：転居のため（本人に確認）' : '例：本人に確認した' ?>"></label>
        <div class="btns"><?= $btn('確認して確定') ?></div>
      </form>
      <?php endif; ?>
      <?php if ($rt !== '' && $isOpen): ?>
      <div class="blk"><span class="lbl">差し戻しの文（コピーして LINE へ）</span><textarea id="m-<?= h($id) ?>" rows="<?= min(8, substr_count($rt, "\n") + 2) ?>" readonly><?= h($rt) ?></textarea>
        <div class="btns"><button type="button" class="sbtn sm" data-copy="m-<?= h($id) ?>" data-remind="<?= h($e['who'] . '|' . $e['period'] . '|travel|' . (int) $e['pid']) ?>">コピー</button>
        <?php if (($l['mark']['state'] ?? '') !== 'returned'): ?><form method="post" action="/expenses/mark" class="inl"><?= csrf_field() ?><?= $hidden($e) ?><input type="hidden" name="state" value="returned"><button class="sbtn sm">差し戻しにする</button></form><?php endif; ?></div>
      </div>
      <?php endif; ?>
      <?php if ($l['mark'] !== null): ?>
      <form method="post" action="/expenses/mark" class="blk"><?= csrf_field() ?><?= $hidden($e) ?><input type="hidden" name="state" value="clear"><div class="btns"><button class="sbtn sm">確認前に戻す</button></div></form>
      <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  </div>
  <div class="dfoot"><button type="button" class="sbtn ghost" data-next>次の要対応</button><button type="button" class="sbtn" data-close>閉じる</button></div>
</template>
<?php endforeach; ?>
