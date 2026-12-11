<?php
use App\Web\Controllers\Flow;

$flowTabs = [['/imports', 'imports', 'データ取り込み'], ['/prep', 'prep', '提出前整理'], ['/files', 'files', '提出ファイル']];
$here = array_values(array_filter($flowTabs, fn($t) => $t[1] === $tab))[0] ?? $flowTabs[1];
$fs = $sum;
?>
<div class="crumb">経費管理 / 提出管理</div>
<div class="fhead">
  <div>
    <h1>提出管理</h1>
    <label class="month"><span class="vh">対象月</span><select id="month" data-month="<?= h($here[0]) ?>" data-area="<?= h($area) ?>"><?php foreach ($months as $x): ?><option value="<?= h($x) ?>"<?= $x === $m ? ' selected' : '' ?>><?= h(date('Y年n月', strtotime($x . '-01'))) ?>度</option><?php endforeach; ?></select></label>
  </div>
  <dl class="fsum" id="fsum">
    <div><dt>対象者</dt><dd><?= $fs['people'] ?><small>名</small></dd></div>
    <div><dt>未提出</dt><dd<?= $fs['unsub'] ? ' class="ng"' : '' ?>><?= $fs['unsub'] ?><small>名</small></dd></div>
    <div><dt>不備</dt><dd<?= $fs['defect'] ? ' class="chk"' : '' ?>><?= $fs['defect'] ?><small>件</small></dd></div>
  </dl>
</div>
<nav class="ftabs" aria-label="提出管理">
  <?php foreach ($flowTabs as [$path, $key, $label]): ?>
  <a href="<?= h(Flow::url($path, $m, $area)) ?>" data-flow="<?= h($path) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
  <?php endforeach; ?>
  <?php if ($area !== ''): ?><span class="farea"><?= h($area) ?>だけ</span><?php endif; ?>
</nav>
