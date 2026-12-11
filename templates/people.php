<?php use App\People\Ledger; use App\Web\View;
$mo = (int) date('n');
$days = static fn(array $stores): string => implode('　', array_map(fn($st, $ds) => $st . ' ' . \App\Expense\Reminder::days(array_map(fn($d) => sprintf('2000-01-%02d', $d), $ds)), array_keys($stores), $stores));
$st = static fn(string $x): string => Ledger::key(preg_replace('/駅$/u', '', trim($x)) ?? '');
?>
<h1>人財台帳 <small>1人1行。全部ここに結ぶ</small></h1>

<?php $tot = [array_sum(array_column($mx, 0)), array_sum(array_column($mx, 1))]; ?>
<div class="scroll">
<table class="grid mx">
  <thead><tr><th><?= $mo ?>月に稼働</th><th class="num">人</th><th class="num">名簿あり</th><th class="num">名簿が無い</th></tr></thead>
  <tbody>
  <?php foreach (['own' => '自社', 'partner' => 'パートナー', 'none' => '台帳に結べない'] as $k => $label): [$all, $ok] = $mx[$k]; $no = $all - $ok; ?>
    <tr><th><?= $label ?></th><td class="num"><?= $all ?></td><td class="num"><?= $ok ?></td><td class="num<?= $no ? ' red' : '' ?>"><?= $no ? '<a href="' . ($k === 'none' ? '/names' : '/people?t=miss') . '">' . $no . '</a>' : '0' ?></td></tr>
  <?php endforeach; ?>
    <tr class="tot"><th>合計</th><td class="num"><?= $tot[0] ?></td><td class="num"><?= $tot[1] ?></td><td class="num"><?= $tot[0] - $tot[1] ?></td></tr>
  </tbody>
</table>
</div>
<?php if ($unlinked): ?><p class="acts top0"><a class="btn" href="/names">結べない名前 <?= $unlinked ?></a></p><?php endif; ?>

<nav class="tabs" aria-label="分け方">
<?php foreach (['miss' => '名簿に無い', 'own' => '自社', 'partner' => 'パートナー', 'off' => '休止'] as $k => $v): ?>
  <a href="/people?t=<?= $k ?>"<?= $view === $k ? ' class="on" aria-current="page"' : '' ?>><?= $v ?></a>
<?php endforeach; ?>
</nav>

<?php if ($view === 'miss'): ?>
<div class="wrap">
<table class="grid">
  <thead><tr><th class="n">#</th><th>名前</th><th><?= $mo ?>月の店・日</th><th>足りない物</th></tr></thead>
  <tbody>
  <?php if ($missing === []): ?><tr><td colspan="4"><div class="empty">ありません。</div></td></tr><?php endif; ?>
  <?php foreach ($missing as $i => $m): ?>
    <tr>
      <td class="n"><?= $i + 1 ?></td>
      <td><span class="t"><?= h($m['name']) ?></span></td>
      <td class="sub"><?= h($days($m['stores'])) ?></td>
      <td><?= $m['pid'] === null ? '<a href="/names">' . View::tag('defect', '台帳に結べない') . '</a>' : View::tag('unsubmitted', '名簿フォームが無い') ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php else: ?>
<form method="get" action="/people" class="acts top0">
  <input type="hidden" name="t" value="<?= h($view) ?>">
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="名前・読み・メールで探す" class="wide">
  <button>探す</button>
  <?php if ($q !== ''): ?><a href="/people?t=<?= h($view) ?>">全員</a><?php endif; ?>
</form>

<div class="wrap">
<table class="grid">
  <thead><tr><th class="n">#</th><th>名前・読み</th><th class="hide-sp">所属</th><th class="hide-sp">起点</th><th class="hide-sp">メール</th><th class="num"><?= $mo ?>月</th><th>札</th><th></th></tr></thead>
  <tbody>
  <?php if ($people === []): ?>
    <tr><td colspan="8"><div class="empty">いません。</div></td></tr>
  <?php endif; ?>
  <?php foreach ($people as $i => $p): $id = (int) $p['id']; $mm = $month['p' . $id] ?? null; $f = $forms[$id] ?? [];
    $tags = [];
    if (!isset($roster[$id])) $tags[] = View::tag('unsubmitted', '名簿が無い');
    if (trim((string) $p['emails']) === '') $tags[] = View::tag('defect', 'メールが無い');
    if (($lastOrigin[$id] ?? '') !== '' && $p['origin_station'] !== '' && $st($lastOrigin[$id]) !== $st($p['origin_station'])) $tags[] = View::tag('defect', '起点が違う'); ?>
    <tr>
      <td class="n"><?= $i + 1 ?></td>
      <td><span class="t"><?= h($p['name']) ?></span><br><span class="sub"><?= h($p['kana'] ?: '読みが無い') ?></span></td>
      <td class="hide-sp"><?= h($p['company']) ?></td>
      <td class="hide-sp"><?= h($p['origin_station'] ?: '—') ?></td>
      <td class="sub pre hide-sp"><?= h($p['emails'] ?: '—') ?></td>
      <td class="num"><?= $mm ? array_sum(array_map('count', $mm['stores'])) . '日' : '—' ?></td>
      <td><?= implode(' ', $tags) ?></td>
      <td class="act"><button type="button" class="toggle" data-toggle="p<?= $id ?>" aria-expanded="false" aria-label="開く">▼</button></td>
    </tr>
    <tr class="more" id="p<?= $id ?>" hidden><td colspan="8">
      <table class="kv">
        <tr><th><?= $mo ?>月の店・日</th><td><?= h($mm ? $days($mm['stores']) : '—') ?></td></tr>
        <tr><th><?= $mo ?>月に届いた</th><td>交通費 <?= (int) ($f['travel'] ?? 0) ?>・領収書 <?= (int) ($f['receipt'] ?? 0) ?><?= $p['company'] !== 'TRENDLINKS' || isset($f['invoice']) ? '・請求書 ' . (int) ($f['invoice'] ?? 0) : '' ?></td></tr>
        <tr><th>希望休（<?= h($next) ?>）</th><td><?= isset($f['dayoff']) ? '出した' : 'まだ' ?></td></tr>
        <?php if (($lastOrigin[$id] ?? '') !== ''): ?><tr><th>前の申請の起点</th><td><?= h($lastOrigin[$id]) ?></td></tr><?php endif; ?>
        <tr><th>ほかの表記</th><td class="pre"><?= h($p['aliases'] ?: '—') ?></td></tr>
      </table>
      <form method="post" action="/people/<?= $id ?>?q=<?= h(rawurlencode($q)) ?>" class="acts flat">
        <?= csrf_field() ?>
        <label>名前 <input name="name" value="<?= h($p['name']) ?>" required></label>
        <label>読み <input name="kana" value="<?= h($p['kana']) ?>"></label>
        <label>所属 <input name="company" value="<?= h($p['company']) ?>"></label>
        <label>起点 <input name="origin_station" value="<?= h($p['origin_station']) ?>"></label>
        <label>メールを足す <input name="email" type="email" placeholder="例 name@example.com"></label>
        <label><select name="active"><option value="1"<?= $p['active'] ? ' selected' : '' ?>>稼働中</option><option value="0"<?= $p['active'] ? '' : ' selected' ?>>休止</option></select></label>
        <button class="primary">直す</button>
      </form>
    </td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<h2>手で足す</h2>
<form method="post" action="/people" class="acts">
  <?= csrf_field() ?>
  <input name="name" placeholder="名前（漢字のフルネーム）" required>
  <input name="kana" placeholder="読み（カナ）">
  <input name="company" placeholder="所属（空なら TRENDLINKS）">
  <input name="origin_station" placeholder="自宅の最寄り駅">
  <input name="email" type="email" placeholder="メール">
  <button class="primary">足す</button>
</form>
