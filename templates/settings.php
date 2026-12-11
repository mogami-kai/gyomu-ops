<h1>設定 <small>管理者だけ</small></h1>

<h2>先方のひな形</h2>
<p class="sub">フロンチャーのグループに届いた Excel を、そのまま置きます。提出ファイルはこのひな形に数を入れて作ります。</p>
<div class="wrap">
<table class="grid">
  <thead><tr><th>ひな形</th><th>状態</th><th>置き直す</th></tr></thead>
  <tbody>
  <?php foreach ($tpl as $k => $t): ?>
    <tr>
      <td><span class="t"><?= h($t['label']) ?></span></td>
      <td><?php if ($t['own']): ?><span class="tag ok">置いた <?= h(date('n/j G:i', (int) $t['at'])) ?></span>
        <?php elseif ($t['ok']): ?><span class="tag info">LINE の保存から読んでいる</span>
        <?php else: ?><span class="tag bad">まだ（このファイルは作れない）</span><?php endif; ?></td>
      <td>
        <form method="post" action="/settings/template" enctype="multipart/form-data" class="inline"><?= csrf_field() ?>
          <input type="hidden" name="key" value="<?= h($k) ?>">
          <input type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required aria-label="<?= h($t['label']) ?> のファイル">
          <button>置く</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<h2>フォームをアプリにつなぐ</h2>
<p class="sub">回答の表の Apps Script（sync.gs）の「スクリプト プロパティ」に、この2つを入れます。</p>
<table class="kv">
  <tr><th>APP_URL</th><td><input id="hookUrl" class="wide" value="<?= h($hookUrl) ?>" readonly> <button type="button" data-copy="hookUrl">コピー</button></td></tr>
  <tr><th>FORM_SECRET</th><td>
    <?php if (strlen($formSecret) >= 32): ?>
    <details><summary>表示する（ほかの人に見せない）</summary><input id="formSecret" class="wide" value="<?= h($formSecret) ?>" readonly> <button type="button" data-copy="formSecret">コピー</button></details>
    <?php else: ?><span class="tag bad">まだ（サーバーの .env に FORM_SECRET が無い）</span><?php endif; ?>
  </td></tr>
</table>

<h2>LINE の受け取り</h2>
<p class="sub">Mac が30分おきに LINE を取り込んだあと、実施報告とフロンチャーのグループ（ネーム）を送ってきます。</p>
<table class="kv">
  <tr><th>合言葉</th><td><?= $lineSecret ? '<span class="tag ok">ある</span>' : '<span class="tag bad">まだ（サーバーの .env に LINE_SECRET が無い）</span>' ?></td></tr>
  <tr><th>最後に受け取った</th><td><?= $lineAt ? h(date('n/j G:i', strtotime((string) $lineAt))) . '　実施報告 新しく ' . (int) ($lineDetail['reports']['rows'] ?? 0) . '件・ネーム 新しく ' . (int) ($lineDetail['names']['rows'] ?? 0) . '行' : 'まだ' ?></td></tr>
</table>
