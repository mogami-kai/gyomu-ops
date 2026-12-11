<div class="auth">
  <h1>ログイン</h1>
  <?php if (!empty($error)): ?><div class="flash error" role="alert"><?= h($error) ?></div><?php endif; ?>
  <form method="post" action="/login<?= $next !== '/' ? '?next=' . rawurlencode($next) : '' ?>" class="card">
    <?= csrf_field() ?>
    <label>ログインID<input name="login" value="<?= h($login) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus></label>
    <label>パスワード<input type="password" name="password" autocomplete="current-password" required></label>
    <button class="primary">ログイン</button>
  </form>
  <p class="sub">はじめての人・パスワードを忘れた人は、管理者に「招待のリンク」を出してもらってください。</p>
</div>
