<?php use App\Web\Auth; use App\Web\View; $me = Auth::user(); $bare = !empty($bare) || $me === null; ?>
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#FFFFFF">
<title><?= h($title) ?> | TL 回収</title>
<?php $asset = static fn(string $f): string => '/' . $f . '?v=' . hash_file('crc32b', dirname(__DIR__) . '/public/' . $f); ?>
<link rel="stylesheet" href="<?= $asset('app.css') ?>">
<script src="<?= $asset('app.js') ?>" defer></script>
<link rel="stylesheet" href="<?= $asset('std.css') ?>">
<script src="<?= $asset('std.js') ?>" defer></script>
</head>
<?php $cls = array_filter(['std', $bare ? 'bare' : '', !$bare && !Auth::can('edit') ? 'ro' : '']); ?>
<body<?= $cls ? ' class="' . implode(' ', $cls) . '"' : '' ?>>
<header class="top">
  <a class="brand" href="/">TL 回収</a>
  <?php if (!$bare): ?>
  <button type="button" class="nav-btn" aria-controls="site-nav" aria-expanded="false" aria-label="メニュー">☰</button>
  <nav class="nav" id="site-nav" aria-label="メニュー">
  <?php foreach (View::MENU as [$label, $items]): $items = array_values(array_filter($items, fn($i) => Auth::can('admin') || !in_array($i[2], View::ADMIN, true))); $on = fn(array $i): bool => $tab === $i[2] || in_array($tab, $i[3] ?? [], true); $cur = (bool) array_filter($items, $on); if ($items === []) continue; ?>
    <div class="grp<?= $cur ? ' cur' : '' ?>">
      <button type="button" class="grp-h" aria-expanded="false"><?= h($label) ?></button>
      <div class="grp-pop">
        <?php foreach ($items as $i): [$href, $name] = $i; ?>
        <a href="<?= h($href) ?>"<?= $on($i) ? ' class="on" aria-current="page"' : '' ?>><?= h($name) ?></a>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
    <div class="grp me">
      <button type="button" class="grp-h" aria-expanded="false"><?= h($me['name']) ?></button>
      <div class="grp-pop">
        <span class="who"><?= h(\App\Users\Users::ROLES[$me['role']] ?? '') ?>・<?= h($me['login']) ?></span>
        <form method="post" action="/logout"><?= csrf_field() ?><button>ログアウト</button></form>
      </div>
    </div>
  </nav>
  <span class="fresh"><?= h($freshness) ?></span>
  <?php endif; ?>
</header>
<main>
<?php if (!empty($lineStale)): ?>
  <div class="flash error stale" role="alert">LINE が <?= h($lineStale) ?> から届いていません（Mac の30分おきの取り込みが止まっている）。止まっている間は、未提出と「実施報告が無い日」が正しく出ません。</div>
<?php endif; ?>
<?php foreach ($flash as $f): ?>
  <div class="flash <?= $f['type'] === 'error' ? 'error' : 'ok' ?>" role="<?= $f['type'] === 'error' ? 'alert' : 'status' ?>"><?= h($f['message']) ?>
  <?php if (!empty($f['undo'])): $u = $f['undo']; ?>
    <form method="post" action="<?= h($u['action']) ?>"><?= csrf_field() ?><?php foreach ($u as $k => $v): if ($k === 'action') continue; ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?><button>元に戻す</button></form>
  <?php endif; ?>
  </div>
<?php endforeach; ?>
<?= $content ?>
</main>
</body>
</html>
