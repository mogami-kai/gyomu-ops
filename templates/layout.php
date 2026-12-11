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
  <?php foreach (View::MENU as [$label, $entry, $items]): if (in_array($items[0][2], View::ADMIN, true)) continue; $cur = in_array($tab, array_column($items, 2), true); ?>
    <div class="cat<?= $cur ? ' cur' : '' ?>">
      <a class="cat-h" href="<?= h($entry) ?>"<?= $cur ? ' aria-current="true"' : '' ?>><?= h($label) ?></a>
      <?php if (count($items) > 1): ?><div class="cat-sub"><?php foreach ($items as $i): ?><a href="<?= h(View::subHref($i, $tab)) ?>"<?= $tab === $i[2] ? ' aria-current="page"' : '' ?>><?= h($i[1]) ?></a><?php endforeach; ?></div><?php endif; ?>
    </div>
  <?php endforeach; ?>
    <div class="grp me<?= in_array($tab, View::ADMIN, true) ? ' cur' : '' ?>">
      <button type="button" class="grp-h" aria-expanded="false"><?= h($me['name']) ?></button>
      <div class="grp-pop">
        <span class="who"><?= h(\App\Users\Users::ROLES[$me['role']] ?? '') ?>・<?= h($me['login']) ?></span>
        <?php if (Auth::can('admin')): foreach (View::category('users')[2] as $i): ?><a href="<?= h($i[0]) ?>"<?= $tab === $i[2] ? ' class="on" aria-current="page"' : '' ?>><?= h($i[1]) ?></a><?php endforeach; endif; ?>
        <form method="post" action="/logout"><?= csrf_field() ?><button>ログアウト</button></form>
      </div>
    </div>
  </nav>
  <span class="fresh"><?= h($freshness) ?></span>
  <?php endif; ?>
</header>
<main>
<?php $cat = $bare ? null : View::category($tab); if ($cat !== null && count($cat[2]) > 1): ?>
<nav class="ftabs subnav" aria-label="<?= h($cat[0]) ?>"><?php foreach ($cat[2] as $i): ?><a href="<?= h(View::subHref($i, $tab)) ?>"<?= $tab === $i[2] ? ' aria-current="page"' : '' ?>><?= h($i[1]) ?></a><?php endforeach; ?></nav>
<?php endif; ?>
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
