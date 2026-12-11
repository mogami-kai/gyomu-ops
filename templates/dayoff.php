<?php $wd = ['日', '月', '火', '水', '木', '金', '土']; ?>
<h1>希望休 <small>シフト提出フォームの答え</small></h1>
<form method="get" class="acts top0">
  <select name="m" aria-label="月"><?php foreach ($months as $x): ?><option value="<?= h($x) ?>"<?= $x === $ym ? ' selected' : '' ?>><?= (int) substr($x, 5, 2) ?>月</option><?php endforeach; ?></select>
  <button>見る</button>
</form>
<?php if ($missing !== []): ?>
<div class="report"><b>まだ出していない <?= count($missing) ?>人</b>（<?= (int) date('n', strtotime($ym . '-01 -1 month')) ?>月にシフトがある人）<br><?= h(implode('、', $missing)) ?></div>
<?php endif; ?>
<?php if ($rows === []): ?>
  <div class="empty"><?= $m ?>月の答えはまだありません。</div>
<?php else: ?>
<p class="legend"><span class="who absent-off">休</span> フル稼働の休みたい日 <span class="who on">○</span> スポットの出られる日</p>
<div class="scroll">
<table class="grid dayoff">
  <thead><tr><th>名前</th><?php for ($d = 1; $d <= $last; $d++): $w = (int) date('w', mktime(0, 0, 0, $m, $d, $y)); ?><th class="<?= $w === 0 || $w === 6 ? 'we' : '' ?>"><?= $d ?><br><small><?= $wd[$w] ?></small></th><?php endfor; ?></tr></thead>
  <tbody>
    <tr class="tot"><th>休</th><?php for ($d = 1; $d <= $last; $d++): ?><td class="off"><?= $off[$d] ?: '' ?></td><?php endfor; ?></tr>
    <tr class="tot"><th>○</th><?php for ($d = 1; $d <= $last; $d++): ?><td class="on"><?= $on[$d] ?: '' ?></td><?php endfor; ?></tr>
    <?php foreach ($rows as $r): ?>
    <tr><th class="name"><?= h($r['name']) ?><?= $r['note'] !== '' ? ' <span title="' . h($r['note']) . '">💬</span>' : '' ?></th>
      <?php for ($d = 1; $d <= $last; $d++): ?><td class="<?= $r['full'] ? 'off' : 'on' ?>"><?= isset($r['days'][$d]) ? ($r['full'] ? '休' : '○') : '' ?></td><?php endfor; ?>
    </tr>
    <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
