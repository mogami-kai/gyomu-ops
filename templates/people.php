<?php use App\Web\View; ?>
<h1>人財台帳 <small>ネームに出た人を自動で登録・メールアドレスはフォームの回答から</small></h1>

<?php if ($unlinked > 0): ?>
<p class="report">台帳の氏名と一致しない申請が <?= $unlinked ?>件あります。<a href="/names">氏名を照合する</a></p>
<?php endif; ?>

<nav class="tabs" aria-label="区分">
  <a href="/people"<?= $view === 'all' ? ' class="on" aria-current="page"' : '' ?>>すべて <?= $n['all'] ?></a>
  <a href="/people?t=nomail"<?= $view === 'nomail' ? ' class="on" aria-current="page"' : '' ?>>メール未登録 <?= $n['nomail'] ?></a>
</nav>

<form method="get" action="/people" class="acts top0">
  <?php if ($view !== 'all'): ?><input type="hidden" name="t" value="<?= h($view) ?>"><?php endif; ?>
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="氏名・読み・メールアドレスで検索" class="wide" aria-label="検索">
  <button>検索</button>
  <?php if ($q !== ''): ?><a href="/people<?= $view !== 'all' ? '?t=' . h($view) : '' ?>">検索解除</a><?php endif; ?>
</form>

<div class="wrap">
<table class="grid ppl">
  <thead><tr><th>氏名</th><th>メールアドレス</th><th></th></tr></thead>
  <tbody>
  <?php if ($rows === []): ?>
    <tr><td colspan="3"><div class="empty"><?= $q !== '' ? '該当者はいません。' : 'まだいません。ネームが届くと自動で登録されます。' ?></div></td></tr>
  <?php endif; ?>
  <?php foreach ($rows as $p): $id = (int) $p['id']; ?>
    <tr>
      <td><span class="t"><?= h($p['name']) ?></span></td>
      <td class="pre"><?= (string) $p['emails'] !== '' ? h((string) $p['emails']) : View::tag('defect', '未登録') ?></td>
      <td class="act"><button type="button" class="toggle" data-toggle="p<?= $id ?>" aria-expanded="false" aria-label="<?= h($p['name']) ?> を編集">編集</button></td>
    </tr>
    <tr class="more" id="p<?= $id ?>" hidden><td colspan="3">
      <form method="post" action="/people/<?= $id ?>?q=<?= h(rawurlencode($q)) ?>" class="acts flat">
        <?= csrf_field() ?>
        <label>氏名 <input name="name" value="<?= h($p['name']) ?>" required></label>
        <label>メールアドレス追加 <input name="email" type="email" placeholder="例 name@example.com"></label>
        <?php foreach (array_filter(explode("\n", (string) $p['emails'])) as $em): ?><label class="drop"><input type="checkbox" name="drop[]" value="<?= h($em) ?>"> <?= h($em) ?> を外す</label><?php endforeach; ?>
        <button class="primary">保存</button>
      </form>
    </td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
