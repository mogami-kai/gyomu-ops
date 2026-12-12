<?php use App\Web\Auth; $can = Auth::can('edit'); $why = ['none' => '人財台帳に該当なし', 'many' => '人財台帳に同名が複数', 'conflict' => 'メールアドレスと氏名が別人を示している', 'undone' => '照合を取り消した']; ?>
<h1>氏名照合 <small>一度照合すると以後は自動で照合します</small></h1>

<?php if ($rows === []): ?>
  <div class="empty">照合待ちの氏名はありません。</div>
<?php else: ?>
<div class="wrap">
<table class="grid">
  <thead><tr><th class="n">#</th><th>氏名（受信時の表記）</th><th>出所</th><th>照合できない理由</th><th>照合</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $i => $r): $ask = static fn(string $who): string => '「' . $r['raw'] . '」を ' . $who . ' に照合します。この表記の申請・シフトはすべて ' . $who . ' として扱います。'; ?>
    <tr>
      <td class="n"><?= $i + 1 ?></td>
      <td><span class="t"><?= h($r['raw']) ?></span><br><span class="sub"><?= (int) $r['seen'] ?>回・最終 <?= h(date('n/j G:i', strtotime($r['last_seen']))) ?></span></td>
      <td><?= h(str_replace(['form:', 'shiftalk', 'shift', 'line', 'undo'], ['フォーム ', 'シフトーク', 'シフト', 'LINE ネーム', '照合の取消'], $r['source'])) ?><br><span class="sub"><?= h($r['sample']) ?></span></td>
      <td><?= $r['reason'] === 'conflict' ? '<span class="tag warn">要確認</span> ' : '' ?><?= h($why[$r['reason']] ?? $r['reason']) ?></td>
      <td>
        <?php if ($can): ?>
        <?php foreach ($r['candidates'] as $c): ?>
        <form method="post" action="/names/link" class="inline" data-confirm="<?= h($ask($c['name'])) ?>">
          <?= csrf_field() ?><input type="hidden" name="raw" value="<?= h($r['raw']) ?>"><input type="hidden" name="person_id" value="<?= $c['id'] ?>">
          <span>候補 <?= h($c['name']) ?></span><button>照合</button>
        </form><br>
        <?php endforeach; ?>
        <form method="post" action="/names/link" class="inline" data-confirm="<?= h('「' . $r['raw'] . '」を選んだ人に照合します。この表記の申請・シフトはすべてその人として扱います。') ?>">
          <?= csrf_field() ?><input type="hidden" name="raw" value="<?= h($r['raw']) ?>">
          <select name="person_id" aria-label="照合する人"><option value="">人財台帳から選択</option><?php foreach ($people as $p): ?><option value="<?= (int) $p['id'] ?>"><?= h($p['name']) ?><?= $p['kana'] ? '（' . h($p['kana']) . '）' : '' ?></option><?php endforeach; ?></select>
          <button>照合</button>
        </form>
        <?php if (in_array($r['reason'], ['none', 'undone'], true)): ?>
        <form method="post" action="/names/add" class="inline" data-confirm="「<?= h($r['raw']) ?>」を新規の人として人財台帳に登録します。既存の人の表記揺れではないことを確認してください。">
          <?= csrf_field() ?><input type="hidden" name="raw" value="<?= h($r['raw']) ?>"><button class="link">新規登録</button>
        </form>
        <?php endif; ?>
        <?php else: ?>—<?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($linked !== []): ?>
<h2 class="lnk">照合した表記 <small>誤って照合したときは取り消して、選び直してください</small></h2>
<div class="wrap">
<table class="grid">
  <thead><tr><th>表記</th><th>照合した人</th><th>照合</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($linked as $a): ?>
    <tr>
      <td><span class="t"><?= h($a['raw']) ?></span></td>
      <td><?= h($a['name']) ?></td>
      <td><?= $a['source'] === 'line' ? 'LINE ネーム（読みが同じ）' : '手で照合' ?><br><span class="sub"><?= h(date('n/j G:i', strtotime($a['created_at']))) ?></span></td>
      <td><?php if ($can): ?><form method="post" action="/names/unlink" class="inline" data-confirm="<?= h('「' . $a['raw'] . '」の ' . $a['name'] . ' への照合を取り消します。この表記の申請・シフトは照合待ちに戻ります。') ?>"><?= csrf_field() ?><input type="hidden" name="key" value="<?= h($a['alias_key']) ?>"><button class="link">取消</button></form><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
