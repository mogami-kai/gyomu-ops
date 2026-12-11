<?php use App\Users\Users; ?>
<h1>利用者 <small>画面を使う人。1人1つのログインID</small></h1>

<?php if ($invite): ?>
<div class="card invite">
  <b><?= h($invite['name']) ?> さんへ送る文（この画面を離れると、もう出ません）</b>
  <textarea id="invText" class="copybox" readonly rows="6"><?= h($invite['text']) ?></textarea>
  <div class="acts flat"><button type="button" class="primary" data-copy="invText">コピーする</button><span class="sub">LINE で本人だけに送る（グループには貼らない）</span></div>
</div>
<?php endif; ?>

<form method="post" action="/users" class="card adduser">
  <?= csrf_field() ?>
  <b>人を足す</b>
  <div class="acts flat">
    <label>名前 <input name="name" required maxlength="80"></label>
    <label>ログインID <input name="login" required maxlength="40" pattern="[A-Za-z0-9._\-]{3,40}" autocapitalize="none" spellcheck="false" placeholder="半角英数字"></label>
    <label>役割 <select name="role"><?php foreach (Users::ROLES as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
    <button class="primary">足して招待の文を出す</button>
  </div>
  <p class="legend"><?php foreach (Users::ROLES as $k => $v): ?><span><b><?= $v ?></b>：<?= Users::ROLE_NOTE[$k] ?></span><?php endforeach; ?></p>
</form>

<div class="wrap">
<table class="grid users">
  <thead><tr><th>名前</th><th>ログインID</th><th>役割</th><th>状態</th><th>最後のログイン</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($users as $u): [$st, $cls] = Users::stateOf($u); $self = (int) $u['id'] === $me; ?>
    <tr<?= (int) $u['active'] !== 1 ? ' class="off"' : '' ?>>
      <td><span class="t"><?= h($u['name']) ?></span><?= $self ? ' <span class="sub">（自分）</span>' : '' ?></td>
      <td><?= h($u['login']) ?></td>
      <td>
        <?php if ($self): ?><?= h(Users::ROLES[$u['role']] ?? $u['role']) ?>
        <?php else: ?>
        <form method="post" action="/users/<?= (int) $u['id'] ?>/role" class="inline"><?= csrf_field() ?>
          <select name="role" aria-label="役割"><?php foreach (Users::ROLES as $k => $v): ?><option value="<?= $k ?>"<?= $u['role'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
          <button>変える</button>
        </form>
        <?php endif; ?>
      </td>
      <td><span class="tag <?= $cls ?>"><?= h($st) ?></span></td>
      <td class="sub"><?= $u['last_login_at'] ? h(date('n/j G:i', strtotime((string) $u['last_login_at']))) : 'まだ' ?></td>
      <td class="act">
        <?php if ((int) $u['active'] === 1): ?>
        <form method="post" action="/users/<?= (int) $u['id'] ?>/invite" class="inline" data-confirm="<?= h($u['name']) ?> さんの招待のリンクを出します。<?= $u['pass_hash'] !== null ? '今のパスワードは、リンクを使うまで使えます。' : '' ?>"><?= csrf_field() ?><button><?= $u['pass_hash'] === null ? '招待の文を出し直す' : 'パスワードを決め直す文' ?></button></form>
        <?php endif; ?>
        <?php if (!$self): ?>
        <form method="post" action="/users/<?= (int) $u['id'] ?>/active" class="inline"<?= (int) $u['active'] === 1 ? ' data-confirm="' . h($u['name']) . ' さんを止めます。ログインはすぐ切れます。"' : '' ?>><?= csrf_field() ?><input type="hidden" name="on" value="<?= (int) $u['active'] === 1 ? '0' : '1' ?>"><button><?= (int) $u['active'] === 1 ? '止める' : '戻す' ?></button></form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
