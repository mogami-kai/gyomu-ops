<?php use App\Users\Users; ?>
<div class="auth">
  <h1>パスワードを決める</h1>
  <?php if ($u === null): ?>
  <div class="flash error" role="alert">このリンクは使えません（期限が切れたか、もう使った）。管理者にリンクを出し直してもらってください。</div>
  <p><a href="/login">ログインの画面へ</a></p>
  <?php else: ?>
  <?php if (!empty($error)): ?><div class="flash error" role="alert"><?= h($error) ?></div><?php endif; ?>
  <form method="post" class="card">
    <?= csrf_field() ?>
    <p class="who"><?= h($u['name']) ?> さん　ログインID：<b><?= h($u['login']) ?></b></p>
    <input type="text" name="username" value="<?= h($u['login']) ?>" autocomplete="username" hidden>
    <label>パスワード（<?= Users::MIN_PASSWORD ?>文字以上）<input type="password" name="password" autocomplete="new-password" minlength="<?= Users::MIN_PASSWORD ?>" required autofocus></label>
    <label>もう一度<input type="password" name="password2" autocomplete="new-password" minlength="<?= Users::MIN_PASSWORD ?>" required></label>
    <button class="primary">決めて入る</button>
  </form>
  <?php endif; ?>
</div>
