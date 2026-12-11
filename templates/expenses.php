<?php use App\Expense\Week; use App\Web\View;
$u = fn(array $x): string => '/expenses?' . http_build_query(array_merge(['p' => $p, 'area' => $area, 't' => $view], $x));
$diff = $n['cap'] - $n['claim'];
$sign = static fn(int $d): string => ($d > 0 ? '+' : ($d < 0 ? '−' : '')) . number_format(abs($d));
?>
<h1>経費 <small><?= h(Week::partLabel($p)) ?>（<?= h(d($c['from'])) ?>〜<?= h(d($c['to'])) ?>）</small></h1>

<form method="get" action="/expenses" class="acts top0">
  <select name="p" aria-label="週">
  <?php foreach ($periods as $x): [, , $f, $t] = Week::part($x); ?>
    <option value="<?= h($x) ?>"<?= $x === $p ? ' selected' : '' ?>><?= h(Week::partLabel($x)) ?>（<?= h(date('n/j', strtotime($f)) . '〜' . date('n/j', strtotime($t))) ?>）</option>
  <?php endforeach; ?>
  </select>
  <select name="area" aria-label="エリア"><?php foreach (['' => '関信越・首都圏', '関信越' => '関信越', '首都圏' => '首都圏'] as $k => $v): ?><option value="<?= h($k) ?>"<?= $k === $area ? ' selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select>
  <input type="hidden" name="t" value="<?= h($view) ?>">
  <button>見る</button>
</form>

<div class="sum">
  <div class="m"><b>上限・見込み</b><span><?= number_format($n['cap']) ?></span></div><div class="op">−</div>
  <div class="m"><b>申請</b><span><?= number_format($n['claim']) ?></span></div><div class="op">=</div>
  <div class="m<?= $diff < 0 || $n['over'] ? ' red' : ($n['short'] ? ' blue' : '') ?>"><b>差</b><span><?= $sign($diff) ?></span></div>
  <div class="note">
    <?php foreach (['unsub' => ['unsubmitted', '未提出 %d人'], 'defect' => ['defect', '不備あり %d'], 'over' => ['over', '上限超え %d'], 'short' => ['short', '申請不足 %d'], 'filled' => ['filled', 'シフトークで埋めた %d']] as $k => [$tg, $lb]): ?>
      <?= $n[$k] ? View::tag($tg, sprintf($lb, $n[$k])) . ' ' : '' ?>
    <?php endforeach; ?>
    <?= $n['nocap'] ? '<br>上限の無い行 ' . $n['nocap'] . '（式の外）' : '' ?>
  </div>
</div>

<nav class="tabs" aria-label="状態">
<?php foreach (['unsub' => '未提出', 'todo' => '確認前', 'done' => '確認済み', 'returned' => '差し戻し'] as $k => $v): ?>
  <a href="<?= h($u(['t' => $k])) ?>"<?= $view === $k ? ' class="on" aria-current="page"' : '' ?>><?= $v ?></a>
<?php endforeach; ?>
</nav>

<?php if ($view === 'unsub'): ?>
<p class="sub">シフトで出勤なのに申請が無い人（LINE の実施報告があれば報告の通り）</p>
<div class="wrap">
<table class="grid">
  <thead><tr><th>名前</th><th>総合シフトのマス</th><th>日</th></tr></thead>
  <tbody>
  <?php if ($c['unsubmitted'] === []): ?>
    <tr><td colspan="3"><div class="empty">未提出の人はいません。</div></td></tr>
  <?php endif; ?>
  <?php foreach ($c['unsubmitted'] as $u): ?>
    <tr><td><span class="t"><?= h($u['name']) ?></span><?= $u['person_id'] === null ? ' ' . View::tag('defect', '台帳に無い') : '' ?></td><td class="sub"><?= h(implode('・', $u['cells'])) ?></td><td><?= h(\App\Expense\Reminder::days($u['days'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<h2>催促文 <small>コピーして LINE へ</small></h2>
<div class="cols">
  <div class="card">
    <b>フォーム版（首都圏・金額相違）<?= $remind['count_form'] ?>人</b>
    <textarea id="rf" class="copybox" rows="14" readonly><?= h($remind['form'] ?: '（いまは出す相手がいません）') ?></textarea>
    <button type="button" data-copy="rf">コピー</button>
  </div>
  <div class="card">
    <b>シフトーク版（関信越）<?= $remind['count_shiftalk'] ?>人</b>
    <textarea id="rs" class="copybox" rows="14" readonly><?= h($remind['shiftalk'] ?: '（いまは出す相手がいません）') ?></textarea>
    <button type="button" data-copy="rs">コピー</button>
  </div>
</div>
<div class="card top">
  <b>領収書の催促 <?= $remind['count_receipts'] ?>人</b>
  <textarea id="rr" class="copybox" rows="10" readonly><?= h($remind['receipts'] ?: '（いまは出す相手がいません）') ?></textarea>
  <button type="button" data-copy="rr">コピー</button>
</div>
<?php foreach (array_keys($remind['via']) as $i => $co): ?>
<div class="card top">
  <b><?= h($co) ?> あて（協力会社の人には直接送らない）</b>
  <textarea id="rv<?= $i ?>" class="copybox" rows="<?= substr_count($remind['via'][$co], "\n") + 2 ?>" readonly><?= h($remind['via'][$co]) ?></textarea>
  <button type="button" data-copy="rv<?= $i ?>">コピー</button>
</div>
<?php endforeach; ?>
<div class="card top">
  <b>協力会社への宿の頼み方</b>
  <textarea id="rp" class="copybox" rows="8" readonly><?= h($remind['partner']) ?></textarea>
  <button type="button" data-copy="rp">コピー</button>
</div>

<?php else: ?>
<div class="wrap">
<table class="grid">
  <thead><tr>
    <th class="n">#</th><th>名前</th><th class="hide-sp">店</th><th class="hide-sp">期間</th><th class="num hide-sp">日</th>
    <th class="num hide-sp">電車</th><th class="num hide-sp">バス</th><th class="num hide-sp">タクシー</th><th class="num hide-sp">特急など</th><th class="num hide-sp">宿</th>
    <th class="num">申請</th><th class="num hide-sp">上限・見込み</th><th class="num hide-sp">差</th><th>札</th><th></th>
  </tr></thead>
  <tbody>
  <?php if ($lines === []): ?>
    <tr><td colspan="15"><div class="empty">ありません。</div></td></tr>
  <?php endif; ?>
  <?php foreach ($lines as $i => $l): $rid = 'x' . $i; $pid = (int) $l['person_id']; $gap = $l['expect'] !== null ? $l['expect'] - $l['claim'] : null; ?>
    <tr id="l<?= $pid ?>">
      <td class="n"><?= $i + 1 ?></td>
      <td><span class="t"><?= h($l['name']) ?></span><br><span class="sub"><?= h($l['role'] ?: '役割—') ?></span><span class="sub only-sp"><?= h($l['store']) ?>・<?= (int) $l['days'] ?>日</span></td>
      <td class="sub hide-sp"><?= h($l['store']) ?></td>
      <td class="hide-sp"><?= h(date('n/j', strtotime($l['start'])) . '〜' . date('n/j', strtotime($l['end']))) ?></td>
      <td class="num hide-sp"><?= (int) $l['days'] ?></td>
      <td class="num hide-sp"><?= number_format($l['rail']) ?></td>
      <td class="num hide-sp"><?= number_format($l['bus']) ?></td>
      <td class="num hide-sp"><?= number_format($l['taxi']) ?></td>
      <td class="num hide-sp"><?= number_format($l['express']) ?></td>
      <td class="num hide-sp"><?= $l['hotel'] ? number_format($l['hotel_amt']) . '<br><span class="sub">' . (int) $l['nights'] . '泊' . ($l['co_hotel'] || $l['co_amt'] > 0 ? '・会社' : '') . '</span>' : '—' ?></td>
      <td class="num"><b><?= number_format($l['claim']) ?></b></td>
      <td class="num hide-sp"><?= $l['expect'] !== null ? number_format($l['expect']) : '—' ?></td>
      <td class="num hide-sp<?= $gap === null ? '' : ($gap < 0 ? ' red' : (in_array('short', $l['tags'], true) ? ' blue' : ' sub')) ?>"><?= $gap === null ? '—' : $sign($gap) ?></td>
      <td><?php foreach ($l['tags'] as $t) echo View::tag($t), ' '; ?></td>
      <td class="act"><button type="button" class="toggle" data-toggle="<?= $rid ?>" aria-expanded="false" aria-label="中身">▼</button></td>
    </tr>
    <tr class="more" id="<?= $rid ?>" hidden><td colspan="15">
      <div class="split">
      <div>
        <div class="report ai"><b>AIレポート</b>
          <ol>
            <?php if ($l['source'] === 'form'): ?><li>フォームの申請</li><?php elseif ($l['source'] === 'both' && !preg_grep('/^フォームとシフトークの両方/u', $l['why'])): ?><li>フォームを使った（シフトークにもある）</li><?php endif; ?>
            <?php if ($l['expect'] !== null): ?><li><?= h($l['expect_how']) ?> ＝ <?= number_format($l['expect']) ?>円、申請 <?= number_format($l['claim']) ?>円、差 <b class="<?= $gap < 0 ? 'red' : (in_array('short', $l['tags'], true) ? 'blue' : '') ?>"><?= $sign($gap) ?></b></li><?php endif; ?>
            <?php foreach ($l['hard'] as $s): ?><li class="red">✕ <?= h($s) ?></li><?php endforeach; ?>
            <?php foreach ($l['soft'] as $s): ?><li class="warn">⚠ <?= h($s) ?></li><?php endforeach; ?>
            <?php foreach ($l['why'] as $s): ?><li><?= h($s) ?></li><?php endforeach; ?>
          </ol>
        </div>
        <table class="kv">
          <tr><th>区間</th><td><?= h(($l['origin'] ?: '—') . ' → ' . ($l['dest'] ?: '—')) ?><?= $l['oneway'] !== null ? '（片道 ' . h(number_format($l['oneway'])) . '円）' : '' ?></td></tr>
          <?php if ($l['hotel']): ?><tr><th>宿</th><td><?= (int) $l['nights'] ?>泊 <?= yen($l['hotel_amt']) ?><?= $l['co_amt'] > 0 ? '（うち会社が払った ' . yen($l['co_amt']) . '）' : ($l['co_hotel'] ? '（会社が取った宿）' : '') ?><?= $l['hotel_station'] !== '' ? '・最寄り ' . h($l['hotel_station']) : '' ?><?= $l['move'] !== '' ? '・移動 ' . h($l['move']) : '' ?></td></tr><?php endif; ?>
          <?php if (isset($l['can_fare'])): ?><tr><th>出せる交通費</th><td><?= yen($l['can_fare']) ?>（上限 − 宿）</td></tr><?php endif; ?>
          <?php if ($l['note'] !== ''): ?><tr><th>備考</th><td><?= h($l['note']) ?></td></tr><?php endif; ?>
          <?php if ($l['st'] !== null): ?><tr><th>シフトーク</th><td class="sub"><?php foreach ($l['st']['legs'] as $g): ?><?= h(date('n/j', strtotime($g[0])) . ' ' . $g[1] . ' ' . $g[2] . '→' . $g[3] . ' ' . $g[4] . ' ' . number_format($g[5]) . '円') ?><br><?php endforeach; ?></td></tr><?php endif; ?>
        </table>
        <?php if ($l['cands'] !== [] && $l['person_id'] !== null): ?>
        <table class="kv picks">
          <tr><th>送信</th><th>期間</th><th class="num">申請</th><th></th></tr>
          <?php foreach ($l['cands'] as $cd): ?>
          <tr<?= $cd['used'] ? ' class="used"' : '' ?>>
            <td><?= h(date('n/j G:i', strtotime($cd['submitted_at']))) ?></td>
            <td><?= h(date('n/j', strtotime($cd['start'])) . '〜' . date('n/j', strtotime($cd['end']))) ?><br><span class="sub"><?= (int) $cd['days'] ?>日</span></td>
            <td class="num"><?= number_format($cd['claim']) ?><?= $cd['hotel_amt'] ? '<br><span class="sub">宿 ' . number_format($cd['hotel_amt']) . '</span>' : '' ?></td>
            <td><?php if ($cd['used']): ?><b>使う</b><?php else: ?><form method="post" action="/expenses/pick" class="inline">
              <?= csrf_field() ?>
              <input type="hidden" name="person_id" value="<?= $pid ?>"><input type="hidden" name="store" value="<?= h($l['store']) ?>"><input type="hidden" name="p" value="<?= h($p) ?>">
              <input type="hidden" name="area" value="<?= h($area) ?>"><input type="hidden" name="t" value="<?= h($view) ?>"><input type="hidden" name="response_id" value="<?= h($cd['response_id']) ?>">
              <button>これを使う</button></form><?php endif; ?></td>
          </tr>
          <?php endforeach; ?>
        </table>
        <?php endif; ?>
      </div>
      <div class="photos">
        <?php if (empty($files[$l['key']])): ?>
          <div class="empty"><?= $l['taxi'] + $l['express'] + $l['hotel_amt'] > 0 || $l['co_hotel'] ? '領収書がまだ届いていない' : '領収書の要らない申請' ?></div>
        <?php endif; ?>
        <?php foreach ($files[$l['key']] ?? [] as $f): $img = preg_match('/\.(jpe?g|png|webp|gif)$/i', $f['name']); ?>
          <a href="/forms/files/<?= $f['id'] ?>" target="_blank" rel="noopener"><?php if ($img): ?><img src="/forms/files/<?= $f['id'] ?>" alt="領収書" loading="lazy"><?php endif; ?><span><?= h($f['kind'] . ' ' . ($f['amount'] !== null ? number_format($f['amount']) . '円' : '')) ?><?= $f['partner'] ? '（パートナー）' : '' ?></span></a>
        <?php endforeach; ?>
      </div>
      </div>
      <?php if ($l['person_id'] !== null): ?>
      <form method="post" action="/expenses/mark" class="acts">
        <?= csrf_field() ?>
        <input type="hidden" name="person_id" value="<?= $pid ?>"><input type="hidden" name="store" value="<?= h($l['store']) ?>">
        <input type="hidden" name="p" value="<?= h($p) ?>"><input type="hidden" name="area" value="<?= h($area) ?>"><input type="hidden" name="t" value="<?= h($view) ?>">
        <?php if (($l['mark']['state'] ?? '') !== 'done'): ?><button name="state" value="done" class="primary">確認済みにする</button><?php endif; ?>
        <?php if (($l['mark']['state'] ?? '') !== 'returned'): ?><button name="state" value="returned">差し戻す</button><?php endif; ?>
        <?php if ($l['mark'] !== null): ?><button name="state" value="clear">確認前に戻す</button><?php endif; ?>
        <?php $rt = \App\Expense\Reminder::returnText($l, $p); ?>
        <?php if ($rt !== ''): ?><button type="button" data-copy="rb<?= $i ?>">差し戻しの文をコピー</button><?php endif; ?>
      </form>
      <?php if ($rt !== ''): ?>
      <details class="sub"><summary>差し戻しの文を見る</summary><textarea id="rb<?= $i ?>" class="copybox" rows="<?= count($l['stop']) + 4 ?>" readonly><?= h($rt) ?></textarea></details>
      <?php endif; ?>
      <?php endif; ?>
      <?php if ($l['person_id'] !== null):
        $kan = $l['area'] === '関信越';
        $rh = array_sum(array_map(fn($r) => \App\Expense\Receipts::field($r['kind']) === 'hotel_amt' ? (int) $r['amount'] : 0, $l['receipts']));
        $rh = $l['hotels'] === [] && $l['co_hotels'] === [] && $rh > 0 ? $rh : '';
        $hid = '<input type="hidden" name="person_id" value="' . $pid . '"><input type="hidden" name="p" value="' . h($p) . '"><input type="hidden" name="area" value="' . h($area) . '"><input type="hidden" name="t" value="' . h($view) . '">'; ?>
      <?php $pick = $kan || !empty($l['old']); $self = $l['source'] !== 'shiftalk' && empty($l['old']) && !$l['co_hotel'] && $l['own_hotel'] > 0; ?>
      <?php if (!$kan): ?><details class="hotel"<?= ($l['co_hotel'] && $l['co_hotels'] === []) || (!empty($l['old']) && $l['hotel'] && $l['hotels'] === [] && $l['co_hotels'] === []) ? ' open' : '' ?>><summary class="sub"><?= $pick ? '宿を入れる（領収書のとおり）' : '会社・パートナーが払った宿を入れる' ?></summary><?php endif; ?>
      <form method="post" action="/expenses/hotel" class="acts">
        <?= csrf_field() ?><?= $hid ?><input type="hidden" name="store" value="<?= h($l['store']) ?>">
        <input name="hotel" placeholder="ホテル名（領収書のとおり）" required>
        <input name="nights" type="number" min="1" value="<?= max(1, (int) $l['nights']) ?>" aria-label="泊数">
        <input name="amount" inputmode="numeric" placeholder="額（税込）" value="<?= $rh ?>" required>
        <?php if ($pick): ?><select name="paid_by" aria-label="支払区分"><option value="company">会社手配・会社負担</option><option value="partner"<?= !$self && \App\Expense\Reminder::company($l['person_id']) !== null ? ' selected' : '' ?>>パートナー負担</option><option value="person"<?= $self ? ' selected' : '' ?>>個人立替</option></select>
        <?php else: ?><select name="paid_by" aria-label="支払区分"><option value="company">会社手配・会社負担</option><option value="partner"<?= \App\Expense\Reminder::company($l['person_id']) !== null ? ' selected' : '' ?>>パートナー負担</option></select><?php endif; ?>
        <button class="primary">宿を入れる</button>
      </form>
      <?php if (!$kan): ?></details><?php endif; ?>
      <?php foreach (array_merge($l['hotels'], $l['co_hotels']) as $hh): ?>
      <form method="post" action="/expenses/hotel" class="inline" data-confirm="この宿の入力を消しますか">
        <?= csrf_field() ?><?= $hid ?>
        <span class="sub"><?= h(['company' => '会社負担 ', 'partner' => 'パートナー負担 ', 'person' => '個人立替 '][$hh['paid_by']] ?? '') ?><?= h($hh['hotel']) ?> <?= (int) $hh['nights'] ?>泊 <?= yen($hh['amount']) ?></span>
        <button name="delete" value="<?= (int) $hh['id'] ?>">消す</button>
      </form>
      <?php endforeach; ?>
      <?php endif; ?>
    </td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
