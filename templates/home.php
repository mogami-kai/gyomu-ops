<?php use App\Expense\Week; ?>
<h1>今日やること <small><?= h(date('n月j日')) ?>（<?= ['日', '月', '火', '水', '木', '金', '土'][(int) date('w')] ?>）・集める週は <?= h(Week::partLabel($p)) ?>（<?= h(date('n/j', strtotime($c['from'])) . '〜' . date('n/j', strtotime($c['to']))) ?>）</small></h1>

<div class="sum">
  <div class="m"><b>行（人×店）</b><span><?= number_format($n['lines']) ?></span></div>
  <div class="m<?= $n['unsub'] ? ' red' : '' ?>"><b>未提出</b><span><?= number_format($n['unsub']) ?></span></div>
  <div class="m<?= $n['hard'] ? ' red' : '' ?>"><b>直すまで出せない</b><span><?= number_format($n['hard']) ?></span></div>
  <div class="m"><b>確かめること</b><span><?= number_format($n['soft']) ?></span></div>
  <div class="m blue"><b>シフトークで埋めた</b><span><?= number_format($n['filled']) ?></span></div>
  <div class="m"><b>そのまま出せる</b><span><?= number_format($n['ready']) ?></span></div>
</div>

<h2>やること <small>上から順に</small></h2>
<div class="wrap">
<table class="grid">
  <tbody>
  <?php if ($todo === []): ?>
    <tr><td><div class="empty">いまやることはありません。</div></td></tr>
  <?php endif; ?>
  <?php foreach ($todo as $i => [$kind, $text, $href, $btn, $cls]): ?>
    <tr>
      <td class="n hide-sp"><?= $i + 1 ?></td>
      <td><span class="tag <?= h($cls) ?>"><?= h($kind) ?></span></td>
      <td><?= h($text) ?></td>
      <td class="act"><a class="btn<?= $i === 0 ? ' primary' : '' ?>" href="<?= h($href) ?>"><?= h($btn) ?></a></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<h2>この1週間に届いたフォーム</h2>
<?php $names = ['travel' => '交通費・宿泊費', 'receipt' => '領収書', 'invoice' => '請求書', 'shift' => 'シフト提出', 'roster' => '名簿', 'partner' => 'パートナー会社の領収書']; ?>
<p class="sub">
<?php if ($recent === []): ?>まだ届いていません。<?php endif; ?>
<?php foreach ($recent as $r): ?><?= h(($names[$r['form']] ?? $r['form']) . ' ' . $r['n'] . '件') ?>　<?php endforeach; ?>
</p>
