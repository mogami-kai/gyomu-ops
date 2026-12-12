<?php $why = ['none' => '人財台帳に該当なし', 'many' => '人財台帳に同名が複数', 'conflict' => 'メールアドレスと氏名が別人を示している']; ?>
<h1>氏名照合 <small>一度照合すると以後は自動で照合します</small></h1>

<?php if ($rows === []): ?>
  <div class="empty">照合待ちの氏名はありません。</div>
<?php else: ?>
<div class="wrap">
<table class="grid">
  <thead><tr><th>#</th><th>氏名（受信時の表記）</th><th>出所</th><th>照合できない理由</th><th>照合</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $i => $r): ?>
    <tr>
      <td class="n"><?= $i + 1 ?></td>
      <td><span class="t"><?= h($r['raw']) ?></span><br><span class="sub"><?= (int) $r['seen'] ?>回・最終 <?= h(date('n/j G:i', strtotime($r['last_seen']))) ?></span></td>
      <td><?= h(str_replace(['form:', 'shiftalk', 'shift', 'line'], ['フォーム ', 'シフトーク', 'シフト', 'LINE ネーム'], $r['source'])) ?><br><span class="sub"><?= h($r['sample']) ?></span></td>
      <td><?= $r['reason'] === 'conflict' ? '<span class="tag warn">要確認</span> ' : '' ?><?= h($why[$r['reason']] ?? $r['reason']) ?></td>
      <td>
        <?php foreach ($r['candidates'] as $c): ?>
        <form method="post" action="/names/link" class="inline">
          <?= csrf_field() ?><input type="hidden" name="raw" value="<?= h($r['raw']) ?>"><input type="hidden" name="person_id" value="<?= $c['id'] ?>">
          <span>候補 <?= h($c['name']) ?></span><button>照合</button>
        </form><br>
        <?php endforeach; ?>
        <form method="post" action="/names/link" class="inline">
          <?= csrf_field() ?><input type="hidden" name="raw" value="<?= h($r['raw']) ?>">
          <select name="person_id" aria-label="照合する人"><option value="">人財台帳から選択</option><?php foreach ($people as $p): ?><option value="<?= (int) $p['id'] ?>"><?= h($p['name']) ?><?= $p['kana'] ? '（' . h($p['kana']) . '）' : '' ?></option><?php endforeach; ?></select>
          <button>照合</button>
        </form>
        <?php if ($r['reason'] === 'none'): ?>
        <form method="post" action="/names/add" class="inline" data-confirm="「<?= h($r['raw']) ?>」を新規の人として人財台帳に登録します。既存の人の表記揺れではないことを確認してください。">
          <?= csrf_field() ?><input type="hidden" name="raw" value="<?= h($r['raw']) ?>"><button class="link">新規登録</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
