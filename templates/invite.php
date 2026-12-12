<?php use App\Users\Users; ?>
<div class="auth">
  <h1>パスワードの設定</h1>
  <?php if ($u === null): ?>
  <div class="flash error" role="alert">このリンクは無効です（期限切れまたは使用済）。管理者に再発行を依頼してください。</div>
  <p><a href="/login">ログイン画面へ</a></p>
  <?php else: ?>
  <?php if (!empty($error)): ?><div class="flash error" role="alert"><?= h($error) ?></div><?php endif; ?>
  <form method="post" class="card">
    <?= csrf_field() ?>
    <p class="who"><?= h($u['name']) ?> さん　ログインID：<b><?= h($u['login']) ?></b></p>
    <input type="text" name="username" value="<?= h($u['login']) ?>" autocomplete="username" hidden>
    <label>パスワード（<?= Users::MIN_PASSWORD ?>文字以上）<input type="password" name="password" autocomplete="new-password" minlength="<?= Users::MIN_PASSWORD ?>" required autofocus></label>
    <label>確認用<input type="password" name="password2" autocomplete="new-password" minlength="<?= Users::MIN_PASSWORD ?>" required></label>
    <button class="primary">設定してログイン</button>
  </form>
  <?php endif; ?>
</div>
