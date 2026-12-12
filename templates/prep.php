<?php
use App\Expense\Edit;
use App\Expense\Prep;
use App\Expense\Receipts;
use App\Expense\Reminder;
use App\Expense\Store;
use App\Web\Auth;

$can = Auth::can('edit');
$md = static fn(?string $x): string => $x ? date('n/j', strtotime($x)) : '';
$num = static fn(?int $v): string => $v ? number_format($v) : '';
$PILL = ['unsub' => ['unsub', '未提出'], 'ng' => ['ng', '不備'], 'chk' => ['rec', '承認推奨'], 'ok' => ['appr', '承認済'], 'done' => ['sub', '提出済']];
$filesOf = static fn(array $e): string => implode(' ', array_column(array_filter($due, fn($f) => \App\Output\Due::entryIn($f['kind'], $f['period'], $f['label'], $e)
    || ($e['area'] === Store::UNKNOWN && $e['sep'] === null)), 'key'));
$hidden = static fn(array $e): string => '<input type="hidden" name="p" value="' . h($e['period']) . '"><input type="hidden" name="id" value="' . h($e['id']) . '">';

// 1件1行（人×店×週）。承認前＝未提出・不備・承認推奨／承認済＝承認した行・提出済のファイルに入った行
$rows = [];
foreach ($d['entries'] as $e) {
    $l = $e['line'];
    $s = Prep::status($e);
    $rows[] = $e['kind'] === 'unsub'
        ? $s + ['e' => $e, 'per' => Reminder::days($e['u']['days']), 'v' => null, 'sum' => null]
        : $s + ['e' => $e, 'per' => $md($l['start']) . '〜' . $md($l['end']), 'v' => Edit::values($l), 'sum' => (int) $l['claim']];
}
$ORD = ['unsub' => 0, 'ng' => 1, 'chk' => 2, 'ok' => 3, 'done' => 4];
usort($rows, fn($a, $b) => [$a['e']['period'], $ORD[$a['st']], $a['e']['name']] <=> [$b['e']['period'], $ORD[$b['st']], $b['e']['name']]);
$weekOf = array_column($d['weeks'], null, 'period');
$stopOf = [];
foreach ($out as $f) {
    $stopOf[$f['key']] = count(array_filter($rows, fn($r) => in_array($r['st'], ['ng', 'unsub'], true) && in_array($f['key'], explode(' ', $filesOf($r['e'])), true)));
}
$todo = count(array_filter($out, fn($f) => in_array($f['st'], ['can', 'redo', 'made'], true)));
$fh = static fn(string $w, string $k): string => '<button type="button" class="fh" data-k="' . $k . '" aria-haspopup="dialog" aria-expanded="false" title="' . $w . 'で並べ替え・絞り込み">' . $w . '<svg class="fi" viewBox="0 0 12 12" aria-hidden="true"><path d="M1.5 2h9L7 6.3V10l-2 1V6.3z"/></svg></button>';
$F = ['days' => '日数', 'rail' => '電車', 'bus' => 'バス', 'taxi' => 'タクシー', 'express' => '特急等', 'nights' => '泊数', 'hotel_amt' => '宿泊費'];
?>
<div id="pg">
<div class="work" id="prep" data-m="<?= h($m) ?>">
  <div class="wbar">
    <label class="month"><span class="vh">対象月</span><select id="month" data-month="/prep" autocomplete="off"><?php foreach ($months as $x): ?><option value="<?= h($x) ?>"<?= $x === $m ? ' selected' : '' ?>><?= h(date('Y年n月', strtotime($x . '-01'))) ?></option><?php endforeach; ?></select></label>
    <div class="seg" role="tablist" aria-label="承認">
      <button type="button" role="tab" data-tab="open" aria-selected="true">承認前<span class="cnt" data-cnt="open"></span></button>
      <button type="button" role="tab" data-tab="done" aria-selected="false">承認済<span class="cnt" data-cnt="done"></span></button>
    </div>
    <div class="fbox">
      <input id="q" type="search" placeholder="氏名で検索" aria-label="氏名で検索">
    </div>
    <button type="button" class="fclr" id="fclr" hidden>絞り込みを解除</button>
    <button type="button" class="sbtn obtn" data-tpl="t-out" aria-label="出力（3ファイル）">出力<?= $todo ? '<span class="cnt">' . $todo . '</span>' : '' ?></button>
  </div>
  <div class="sheet">
  <div class="lhw" id="lhw"><div class="lh l"><span class="c-sel"><?php if ($can): ?><input type="checkbox" id="pickAll" aria-label="表示中の承認推奨をすべて選択"><?php endif; ?></span><span class="c-name"><?= $fh('氏名', 'text') ?></span><span><?= $fh('店舗', 'store') ?></span><span><?= $fh('期間', 'week') ?></span><?php foreach ($F as $w): ?><span class="num"><?= $fh($w, 'num') ?></span><?php endforeach; ?><span class="num"><?= $fh('合計', 'num') ?></span><span><?= $fh('状況', 'st') ?></span><span></span></div></div>
  <div class="sbody" id="sbody">
  <div class="list" id="list">
  <?php $wk = null; foreach ($rows as $r): $e = $r['e']; $l = $e['line'];
    if ($wk !== $e['period']): $wk = $e['period']; $w = $weekOf[$wk] ?? null; ?>
    <div class="gh" data-week="<?= h($wk) ?>"><b><?= h($e['week']) ?></b><?php if ($w): ?><span><?= h($md($w['from']) . '〜' . $md($w['to'])) ?></span><?php endif; ?></div>
  <?php endif;
    $tab = in_array($r['st'], ['ok', 'done'], true) ? 'done' : 'open';
    $pick = $can && $r['st'] === 'chk' && $e['pid'] !== null;
    [$pc, $pw] = $PILL[$r['st']]; ?>
    <div class="row l" id="<?= h($e['id']) ?>" data-id="<?= h($e['id']) ?>" data-p="<?= h($e['period']) ?>" data-st="<?= $r['st'] ?>" data-tab="<?= $tab ?>" data-week="<?= h($e['period']) ?>" data-store="<?= h($e['store']) ?>" data-area="<?= h($e['area']) ?>" data-q="<?= h(mb_strtolower($e['name'])) ?>" data-files="<?= h($filesOf($e)) ?>"<?= $e['pid'] === null ? ' data-nopid="1"' : '' ?>>
      <label class="c-sel"><?php if ($pick): ?><input type="checkbox" class="pick" aria-label="<?= h($e['name']) ?>を選択" data-ok="<?= h($e['period'] . '|' . $e['id']) ?>"><?php endif; ?></label>
      <span class="c-name" title="<?= h($e['name']) ?>"><?= h($e['name']) ?></span>
      <span class="c-store" title="<?= h($e['store']) ?>"><?= h($e['store']) ?></span>
      <span class="c-per"><?= h($r['per']) ?></span>
      <?php foreach (array_keys($F) as $k): $v = $r['v'][$k] ?? null; $ed = $r['v'] !== null && !($k === 'days' && $l['source'] === 'shiftalk'); ?>
      <span class="c-n<?= $ed && ($l['fill'][$k] ?? '') !== '' ? ' fx' : '' ?>"<?= $ed ? ' data-f="' . $k . '" data-v="' . (int) $v . '"' : '' ?>><?= $k === 'days' && $r['v'] === null ? count($e['u']['days']) : $num($v) ?></span>
      <?php endforeach; ?>
      <span class="c-n c-sum"><?= $r['sum'] === null ? '' : number_format($r['sum']) ?></span>
      <span class="c-st"><span class="pill <?= $pc ?>"<?= $r['why'] !== '' ? ' title="' . h($r['why']) . '"' : '' ?>><?= $pw ?></span></span>
      <span class="c-op"><?php if ($can): ?><button type="button" class="lk" data-edit="<?= h($e['id']) ?>">編集</button><?php if ($tab === 'done' && $r['st'] === 'ok'): ?><button type="button" class="lk" data-undo="<?= h($e['period'] . '|' . $e['id']) ?>">取消</button><?php endif; ?><?php endif; ?></span>
    </div>
  <?php endforeach; ?>
  </div>
  </div>
  </div>
  <?php if ($d['later'] !== null): ?><p class="gnote"><?= h($d['later']['label']) ?>（<?= h($md($d['later']['from'])) ?>〜）以降は、実績の取込後に表示されます。</p><?php endif; ?>
  <p class="sempty" id="empty" hidden></p>
</div>

<div class="rbar" id="rbar" hidden>
  <span id="rcount"></span>
  <button type="button" class="sbtn pri" id="okBtn">承認<span class="cnt"></span></button>
  <button type="button" class="sbtn ghost" id="selClr">選択解除</button>
</div>

<div class="bd" id="bd" hidden></div>
<aside class="dr" id="dr" role="dialog" aria-modal="true" aria-labelledby="drName" hidden></aside>

<?= \App\Web\View::render('_out', ['due' => $out, 'groups' => $groups, 'book' => $book, 'outs' => $outs, 'm' => $m, 'area' => '', 'stopOf' => $stopOf]) ?>

<?php if ($can): foreach ($rows as $r): $e = $r['e']; $l = $e['line']; ?>
<template id="e-<?= h($e['id']) ?>">
  <div class="ed" data-for="<?= h($e['id']) ?>">
    <div class="ed-g">
    <div class="ed-box ed-input">
      <h4>入力</h4>
      <form class="ed-in"><?= $hidden($e) ?><?php if ($l !== null): ?><input type="hidden" name="v" value="<?= Edit::version($l) ?>"><?php endif; ?>
      <?php if ($e['kind'] === 'unsub'): ?>
        <?php if ($e['pid'] === null): ?>
          <p class="ed-note">氏名が未照合のため承認できません。<a href="/names">氏名照合</a></p>
        <?php else: ?>
          <div class="ed-f"><label class="w2"><span>理由</span><input name="note" maxlength="200" required value="<?= h((string) ($e['nofile']['over_reason'] ?? '')) ?>" placeholder="申請不要の理由"></label></div>
        <?php endif; ?>
      <?php else:
        $kan = $l['area'] === '関信越';
        $inn = Edit::inn($l);
        $hotelRow = $l['hotel'] || Prep::stayed($l) || $l['hotels'] !== [] || $l['co_hotels'] !== [];
        $askToll = (bool) preg_grep('/^特急と有料道路の内訳/u', $l['stop']) || ($l['toll_from'] ?? '') === '事務入力';
        $askRole = $kan && ($l['role'] === '' || isset($l['role_conflict']) || ($l['role_from'] ?? '') === '事務入力');
        $askMove = $l['hotel'] && !$kan;
        $askTrips = !empty($l['lean']) && $l['hotel'];
        $askRoute = $l['source'] !== 'shiftalk' && ($l['origin'] === '' || $l['dest'] === '' || ($l['fill']['origin'] ?? '') !== '' || ($l['fill']['dest'] ?? '') !== '');
      ?>
        <?php if ($e['pid'] === null): ?><p class="ed-note">氏名が未照合のため編集・承認できません。<a href="/names">氏名照合</a></p><?php endif; ?>
        <div class="ed-f">
          <?php if ($e['area'] === Store::UNKNOWN): ?><label><span>地域</span><select name="pref" required><option value=""></option><?php foreach (\App\Config::get('prefix') as $k => [$ar, $pf]): if ($k === '多') continue; ?><option value="<?= h($k) ?>"><?= h($ar . '・' . $pf) ?></option><?php endforeach; ?></select></label><?php endif; ?>
          <?php if ($hotelRow): ?>
            <label class="w2"><span>ホテル名<?= $kan ? '<i class="rq">*</i>' : '' ?></span><input name="inn" maxlength="120" value="<?= h($inn['inn']) ?>"></label>
            <label><span>支払</span><select name="paid_by"><?php foreach (Edit::PAY as $k => $w): ?><option value="<?= $k ?>"<?= $k === $inn['paid_by'] ? ' selected' : '' ?>><?= $w ?></option><?php endforeach; ?></select></label>
          <?php endif; ?>
          <?php if ($askRoute): ?><label><span>起点<i class="rq">*</i></span><input name="origin" maxlength="60" value="<?= h($l['origin']) ?>" placeholder="自宅の最寄り駅"></label><label><span>終点<i class="rq">*</i></span><input name="dest" maxlength="60" value="<?= h($l['dest']) ?>" placeholder="店の最寄り駅"></label><?php endif; ?>
          <?php if ($askMove): ?><label><span>移動時間</span><input name="move" maxlength="20" value="<?= h($l['move_raw']) ?>" placeholder="2.5h"></label><?php endif; ?>
          <?php if ($askTrips): ?><label><span>往復回数</span><input name="trips" inputmode="numeric" value="<?= isset($l['trips']) ? (int) $l['trips'] : '' ?>"></label><?php endif; ?>
          <?php if ($askToll): ?><label><span>有料道路等</span><input name="toll" inputmode="numeric" value="<?= isset($l['toll']) ? (int) $l['toll'] : '' ?>"></label><?php endif; ?>
          <?php if ($askRole): ?><label><span>役割</span><select name="role"><option value=""></option><?php foreach (['ディレクター', 'クローザー', 'キャッチ'] as $rl): ?><option<?= $rl === $l['role'] ? ' selected' : '' ?>><?= $rl ?></option><?php endforeach; ?></select></label><?php endif; ?>
          <?php if ($e['pid'] !== null): ?><label class="w2"><span>メモ</span><input name="memo" maxlength="100" value="<?= h((string) ($l['fill']['memo'] ?? '')) ?>" placeholder="編集の根拠"></label><?php endif; ?>
        </div>
        <?php if ($l['cands'] !== []): ?>
        <fieldset class="ed-pick"><legend>使用する申請</legend><?php foreach ($l['cands'] as $cd): ?><label><input type="radio" name="response_id" value="<?= h($cd['response_id']) ?>"<?= $cd['used'] ? ' checked' : '' ?>><?= h(date('n/j G:i', strtotime($cd['submitted_at']))) ?> 送信<?= $cd['old'] ? '（旧様式）' : '' ?>　<?= h($md($cd['start']) . '〜' . $md($cd['end'])) ?>　<?= number_format($cd['claim']) ?>円</label><?php endforeach; ?></fieldset>
        <?php endif; ?>
      <?php endif; ?>
      </form>
      <?php if ($l !== null && $e['pid'] !== null): ?>
      <div class="ed-r">
        <span class="lbl">領収書</span>
        <?php foreach ($l['receipts'] as $f): ?><span class="rc"><a href="/forms/files/<?= (int) $f['id'] ?>" target="_blank" rel="noopener"><?= h($f['kind'] . ($f['amount'] !== null ? ' ' . number_format($f['amount']) : '')) ?></a><?php if ($f['line']): ?><button type="button" class="x" data-rdel="<?= (int) $f['id'] ?>" aria-label="<?= h($f['kind']) ?>の領収書を削除">×</button><?php endif; ?></span><?php endforeach; ?>
        <button type="button" class="lk" data-radd-open>＋追加</button>
        <form class="ed-add" enctype="multipart/form-data" hidden>
          <input type="hidden" name="person_id" value="<?= (int) $e['pid'] ?>"><input type="hidden" name="store" value="<?= h($e['store']) ?>"><input type="hidden" name="p" value="<?= h($e['period']) ?>">
          <select name="kind" aria-label="種類"><?php foreach (['ホテル', 'タクシー', '新幹線・特急', '有料道路', 'その他'] as $k): ?><option><?= h($k) ?></option><?php endforeach; ?></select>
          <input type="date" name="date" value="<?= h($l['start']) ?>" aria-label="利用日">
          <input name="amount" inputmode="numeric" placeholder="金額" aria-label="金額">
          <label class="sbtn sm fpick">画像<input type="file" name="file" accept="image/*,application/pdf" aria-label="領収書の画像" hidden></label>
          <button type="button" class="sbtn sm" data-radd>追加</button>
        </form>
      </div>
      <?php endif; ?>
    </div>
    <div class="ed-box ed-rep">
      <h4>確認事項</h4>
      <?php if ($e['kind'] === 'unsub'): ?>
        <ul class="ed-iss"><li class="ng"><b>申請なし</b><?= h(implode('・', array_map(fn($x) => $md($x), $e['u']['days']))) ?> 出勤（<?= h(implode('・', array_map(fn($x) => $x === 'ネーム' ? 'LINE ネーム' : '総合シフト', $e['u']['from'] ?? ['シフト']))) ?>）</li></ul>
      <?php else: $iss = array_merge(array_map(fn($s) => ['ng', $s], $l['hard']), array_map(fn($s) => ['chk', $s], $l['soft'])); ?>
        <?php if ($iss !== []): ?><ul class="ed-iss"><?php foreach ($iss as [$k, $s]): ?><li class="<?= $k ?>"><b><?= h(Prep::short($s)) ?></b><?= h(Prep::detail($s)) ?></li><?php endforeach; ?></ul><?php else: ?><p class="ed-none">なし</p><?php endif; ?>
        <p class="ed-meta">区間 <?= h(($l['origin'] ?: '—') . ' → ' . ($l['dest'] ?: '—')) ?><?= $l['oneway'] !== null ? '（片道 ' . number_format($l['oneway']) . '円）' : '' ?>・<?= h($l['source'] === 'shiftalk' ? 'シフトーク' : (!empty($l['old']) ? '旧様式' : ($l['source'] === 'both' ? 'フォーム・シフトーク' : 'フォーム'))) ?><?= $l['role'] !== '' ? '・' . h($l['role']) : '' ?><?= !empty($l['km']) ? '・車 ' . (int) $l['km'] . 'km' : '' ?></p>
      <?php endif; ?>
    </div>
    </div>
    <div class="ed-b"><span class="ed-msg" role="alert"></span><button type="button" class="sbtn" data-cancel>キャンセル</button><?php if ($e['pid'] !== null || ($e['kind'] !== 'unsub' && $e['area'] === Store::UNKNOWN)): ?><button type="button" class="sbtn pri" data-done><?= $e['kind'] === 'unsub' ? '申請不要として承認' : '完了' ?></button><?php endif; ?></div>
  </div>
</template>
<?php endforeach; endif; ?>
</div>
