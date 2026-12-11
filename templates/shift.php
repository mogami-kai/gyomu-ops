<?php use App\Expense\Week; $wd = ['日', '月', '火', '水', '木', '金', '土'];
$u = fn(string $x): string => '/shift?' . http_build_query(['w' => $w, 'v' => $x]);
$mark = ['ok' => '✓', 'extra' => '＋', 'tbd' => '⚠'];
$head = function (string $first) use ($days, $today, $wd): string {
    $o = '<thead><tr><th class="store">' . $first . '</th>';
    foreach ($days as $d) {
        $o .= '<th class="' . ($d === $today ? 'today' : '') . '">' . date('n/j', strtotime($d)) . '(' . $wd[(int) date('w', strtotime($d))] . ')</th>';
    }
    return $o . '</tr></thead>';
}; ?>
<h1>シフト <small>総合シフト × LINE の実施報告</small></h1>
<form method="get" class="acts top0">
  <input type="hidden" name="v" value="<?= h($v) ?>">
  <select name="w" aria-label="週"><?php foreach ($weeks as $k): [$a, $b] = Week::range($k); ?><option value="<?= h($k) ?>"<?= $k === $w ? ' selected' : '' ?>><?= h(Week::label($k) . '（' . date('n/j', strtotime($a)) . '〜' . date('n/j', strtotime($b)) . '）') ?></option><?php endforeach; ?></select>
  <button>見る</button>
</form>

<nav class="tabs" aria-label="表の向き">
  <a href="<?= h($u('store')) ?>"<?= $v === 'store' ? ' class="on" aria-current="page"' : '' ?>>店 × 日</a>
  <a href="<?= h($u('person')) ?>"<?= $v === 'person' ? ' class="on" aria-current="page"' : '' ?>>人 × 日</a>
</nav>

<?php if ($grid === []): ?>
  <div class="empty">この週のシフトはまだありません。取り込みに総合シフトを置く。</div>
<?php else: ?>
<p class="legend"><span><span class="who ok">✓ 報告あり</span> <b><?= $n['ok'] ?></b></span><span>報告まだ <b><?= $n['wait'] ?></b></span><span><span class="who absent">来ていない</span> <b><?= $n['absent'] ?></b></span><span><span class="who extra">＋交代</span> <b><?= $n['extra'] ?></b></span><span class="who tbd">⚠ 調整中</span><?php if ($v === 'person'): ?><?php if (array_filter($people, fn($byDay) => max(array_map('count', $byDay)) > 1)): ?><span class="dupkey">同じ日に2か所</span><?php endif; ?><?php else: ?><span class="who"><i class="chg">●</i> 前の取り込みから変わった</span><?php endif; ?></p>
<?php if ($v === 'person'): ?>
<div class="scroll">
<table class="grid shift person">
  <?= $head('人') ?>
  <tbody>
    <tr class="tot"><th class="store">シフトの人数</th><?php foreach ($days as $d): ?><td class="<?= $d === $today ? 'today' : '' ?>"><?= $perDay[$d] ?: '' ?></td><?php endforeach; ?></tr>
  <?php foreach ($people as $name => $byDay): ?>
    <tr><th class="store"><?= h((string) $name) ?></th>
    <?php foreach ($days as $d): $xs = $byDay[$d] ?? []; ?><td class="<?= trim(($d === $today ? 'today' : '') . (count($xs) > 1 ? ' dup' : '')) ?>"<?= count($xs) > 1 ? ' title="同じ日に2か所"' : '' ?>>
      <?php foreach ($xs as $x): ?><span class="who <?= h($x['state']) ?>" title="<?= h($x['cell']) ?>"><?= $mark[$x['state']] ?? '' ?><?= h($x['store']) ?></span><?php endforeach; ?>
    </td><?php endforeach; ?></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php else: ?>
<div class="scroll">
<table class="grid shift">
  <?= $head('店') ?>
  <tbody>
  <?php foreach ($grid as $cell => $byDay): ?>
    <tr><th class="store"><?= preg_match('/埋めて|調整|[？?]/u', (string) $cell) ? '⚠ 店が未定<br><small>' . h($cell) . '</small>' : h($cell) ?></th>
    <?php foreach ($days as $d): ?><td class="<?= $d === $today ? 'today' : '' ?>">
      <?php foreach ($byDay[$d] ?? [] as $p): ?><span class="who <?= h($p['state']) ?>"<?= $p['was'] !== '' ? ' title="' . h($p['was']) . '"' : '' ?>><?= $mark[$p['state']] ?? '' ?><?= h($p['name']) ?><?= $p['changed'] ? '<i class="chg" aria-label="変わった">●</i>' : '' ?></span><?php endforeach; ?>
    </td><?php endforeach; ?></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($nocell !== []): ?>
  <div class="report"><b>店が分からない報告</b><ul class="checks"><?php foreach ($nocell as $r): ?><li><?= h(date('n/j', strtotime($r['the_date'])) . ' ' . $r['store_raw'] . '：' . $r['names_raw']) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<?php if ($gone !== []): ?>
  <div class="report"><b>前の取り込みから外れた人</b><ul><?php foreach ($gone as $o): ?><li><?= h(date('n/j', strtotime($o['the_date'])) . ' ' . $o['cell'] . ' ' . ($o['pname'] ?? $o['raw_name'])) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<?php if ($reports === 0 && $grid !== []): ?>
  <p class="sub">この週の LINE の実施報告はまだ入っていません。</p>
<?php endif; ?>
