<h1>設定 <small>管理者専用</small></h1>

<h2>先方のひな形</h2>
<p class="sub">フロンチャーのグループで受領した Excel をそのまま登録します。提出ファイルはこのひな形に数値を記入して作成します。</p>
<div class="wrap">
<table class="grid">
  <thead><tr><th>ひな形</th><th>状態</th><th>再登録</th></tr></thead>
  <tbody>
  <?php foreach ($tpl as $k => $t): ?>
    <tr>
      <td><span class="t"><?= h($t['label']) ?></span></td>
      <td><?php if ($t['own']): ?><span class="tag ok">登録 <?= h(date('n/j G:i', (int) $t['at'])) ?></span>
        <?php elseif ($t['ok']): ?><span class="tag info">LINE の保存データから読込</span>
        <?php else: ?><span class="tag bad">未登録（このファイルは作成不可）</span><?php endif; ?></td>
      <td>
        <form method="post" action="/settings/template" enctype="multipart/form-data" class="inline"><?= csrf_field() ?>
          <input type="hidden" name="key" value="<?= h($k) ?>">
          <input type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required aria-label="<?= h($t['label']) ?> のファイル">
          <button>登録</button>
        </form>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<h2>フォーム連携</h2>
<p class="sub">回答スプレッドシートの Apps Script（sync.gs）の「スクリプト プロパティ」に、次の2項目を設定します。</p>
<table class="kv">
  <tr><th>APP_URL</th><td><input id="hookUrl" class="wide" value="<?= h($hookUrl) ?>" readonly> <button type="button" data-copy="hookUrl">コピー</button></td></tr>
  <tr><th>FORM_SECRET</th><td>
    <?php if (strlen($formSecret) >= 32): ?>
    <details><summary>表示（第三者に開示しないこと）</summary><input id="formSecret" class="wide" value="<?= h($formSecret) ?>" readonly> <button type="button" data-copy="formSecret">コピー</button></details>
    <?php else: ?><span class="tag bad">未設定（サーバーの .env に FORM_SECRET がありません）</span><?php endif; ?>
  </td></tr>
</table>

<h2>LINE 受信</h2>
<p class="sub">Mac が30分ごとに LINE を取り込み、実施報告とフロンチャーのグループ（ネーム）を送信します。</p>
<table class="kv">
  <tr><th>共有鍵</th><td><?= $lineSecret ? '<span class="tag ok">設定済</span>' : '<span class="tag bad">未設定（サーバーの .env に LINE_SECRET がありません）</span>' ?></td></tr>
  <tr><th>最終受信</th><td><?= $lineAt ? h(date('n/j G:i', strtotime((string) $lineAt))) . '　実施報告 新規 ' . (int) ($lineDetail['reports']['rows'] ?? 0) . '件・ネーム 新規 ' . (int) ($lineDetail['names']['rows'] ?? 0) . '行' : '未受信' ?></td></tr>
</table>
