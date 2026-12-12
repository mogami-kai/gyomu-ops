<?php use App\Users\Users; ?>
<h1>利用者 <small>1名につき1つのログインID</small></h1>

<?php if ($invite): ?>
<div class="card invite">
  <b><?= h($invite['name']) ?> さんへの送付文（この画面を離れると再表示されません）</b>
  <textarea id="invText" class="copybox" readonly rows="6"><?= h($invite['text']) ?></textarea>
  <div class="acts flat"><button type="button" class="primary" data-copy="invText">コピー</button><span class="sub">LINE で本人へ個別に送付してください（グループへの投稿は不可）</span></div>
</div>
<?php endif; ?>

<form method="post" action="/users" class="card adduser">
  <?= csrf_field() ?>
  <b>利用者の追加</b>
  <div class="acts flat">
    <label>氏名 <input name="name" required maxlength="80"></label>
    <label>ログインID <input name="login" required maxlength="40" pattern="[A-Za-z0-9._\-]{3,40}" autocapitalize="none" spellcheck="false" placeholder="半角英数字"></label>
    <label>権限 <select name="role"><?php foreach (Users::ROLES as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
    <button class="primary">追加して招待文を発行</button>
  </div>
  <p class="legend"><?php foreach (Users::ROLES as $k => $v): ?><span><b><?= $v ?></b>：<?= Users::ROLE_NOTE[$k] ?></span><?php endforeach; ?></p>
</form>

<div class="wrap">
<table class="grid users">
  <thead><tr><th>氏名</th><th>ログインID</th><th>権限</th><th>状態</th><th>最終ログイン</th><th></th></tr></thead>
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
          <button>変更</button>
        </form>
        <?php endif; ?>
      </td>
      <td><span class="tag <?= $cls ?>"><?= h($st) ?></span></td>
      <td class="sub"><?= $u['last_login_at'] ? h(date('n/j G:i', strtotime((string) $u['last_login_at']))) : '未ログイン' ?></td>
      <td class="act">
        <?php if ((int) $u['active'] === 1): ?>
        <form method="post" action="/users/<?= (int) $u['id'] ?>/invite" class="inline" data-confirm="<?= h($u['name']) ?> さんの招待リンクを発行します。<?= $u['pass_hash'] !== null ? '現在のパスワードは、リンクの使用まで有効です。' : '' ?>"><?= csrf_field() ?><button><?= $u['pass_hash'] === null ? '招待文を再発行' : 'パスワード再設定の文面を発行' ?></button></form>
        <?php endif; ?>
        <?php if (!$self): ?>
        <form method="post" action="/users/<?= (int) $u['id'] ?>/active" class="inline"<?= (int) $u['active'] === 1 ? ' data-confirm="' . h($u['name']) . ' さんの利用を停止します。ログインは直ちに無効になります。"' : '' ?>><?= csrf_field() ?><input type="hidden" name="on" value="<?= (int) $u['active'] === 1 ? '0' : '1' ?>"><button><?= (int) $u['active'] === 1 ? '利用停止' : '利用再開' ?></button></form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
