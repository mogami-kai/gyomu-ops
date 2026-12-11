<?php $why = ['none' => '台帳に同じ名前が無い', 'many' => '台帳に同じ名前が2人以上いる', 'conflict' => 'メールと名前が別の人を指している']; ?>
<h1>結べない名前 <small>1回結べば次から自動</small></h1>

<?php if ($rows === []): ?>
  <div class="empty">結べない名前はありません。</div>
<?php else: ?>
<div class="wrap">
<table class="grid">
  <thead><tr><th>#</th><th>名前（届いた表記）</th><th>どこで見たか</th><th>なぜ結べないか</th><th>結ぶ</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $i => $r): ?>
    <tr>
      <td class="n"><?= $i + 1 ?></td>
      <td><span class="t"><?= h($r['raw']) ?></span><br><span class="sub"><?= (int) $r['seen'] ?>回・最後 <?= h(date('n/j G:i', strtotime($r['last_seen']))) ?></span></td>
      <td><?= h(str_replace(['form:', 'shiftalk', 'shift'], ['フォーム ', 'シフトーク', 'シフト'], $r['source'])) ?><br><span class="sub"><?= h($r['sample']) ?></span></td>
      <td><?= $r['reason'] === 'conflict' ? '<span class="tag warn">要確認</span> ' : '' ?><?= h($why[$r['reason']] ?? $r['reason']) ?></td>
      <td>
        <?php foreach ($r['candidates'] as $c): ?>
        <form method="post" action="/names/link" class="inline">
          <?= csrf_field() ?><input type="hidden" name="raw" value="<?= h($r['raw']) ?>"><input type="hidden" name="person_id" value="<?= $c['id'] ?>">
          <span>候補 <?= h($c['name']) ?></span><button>結ぶ</button>
        </form><br>
        <?php endforeach; ?>
        <form method="post" action="/names/link" class="inline">
          <?= csrf_field() ?><input type="hidden" name="raw" value="<?= h($r['raw']) ?>">
          <select name="person_id" aria-label="結ぶ人"><option value="">台帳から選ぶ</option><?php foreach ($people as $p): ?><option value="<?= (int) $p['id'] ?>"><?= h($p['name']) ?><?= $p['kana'] ? '（' . h($p['kana']) . '）' : '' ?></option><?php endforeach; ?></select>
          <button>結ぶ</button>
        </form>
        <?php if ($r['reason'] === 'none'): ?>
        <form method="post" action="/names/add" class="inline" data-confirm="「<?= h($r['raw']) ?>」を新しい人として台帳に足します。台帳にいる人の書き間違いではありませんか？">
          <?= csrf_field() ?><input type="hidden" name="raw" value="<?= h($r['raw']) ?>"><button class="link">新しい人として足す</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
