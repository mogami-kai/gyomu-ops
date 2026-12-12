<?php use App\Import\LineNames; use App\Web\Controllers\Shift;
$first = $ym . '-01';
$prev = date('Y-m', strtotime($first . ' -1 month'));
$next = date('Y-m', strtotime($first . ' +1 month'));
$u = fn(string $m, ?string $c): string => '/shift?' . http_build_query(array_filter(['m' => $m, 'c' => $c]));
$sites = array_sum(array_map(fn($w) => count($w['sites']), $weeks)); ?>
<h1>シフト <small>フロンチャー・ネクセルのネーム</small></h1>

<div class="mnav">
  <a class="btn" href="<?= h($u($prev, $client)) ?>" aria-label="前の月">‹</a>
  <b><?= (int) substr($ym, 0, 4) ?>年<?= (int) substr($ym, 5, 2) ?>月</b>
  <a class="btn" href="<?= h($u($next, $client)) ?>" aria-label="次の月">›</a>
  <?php if ($ym !== date('Y-m')): ?><a href="<?= h($u(date('Y-m'), $client)) ?>">今月</a><?php endif; ?>
  <span class="sub">最新のネーム <?= $latest ? h(date('n/j G:i', strtotime($latest))) : 'なし' ?></span>
</div>

<nav class="tabs" aria-label="取引先">
  <a href="<?= h($u($ym, null)) ?>"<?= $client === null ? ' class="on" aria-current="page"' : '' ?>>すべて</a>
<?php foreach (LineNames::CLIENTS as $k => $v): ?>
  <a href="<?= h($u($ym, $k)) ?>"<?= $client === $k ? ' class="on" aria-current="page"' : '' ?>><?= h($v) ?></a>
<?php endforeach; ?>
</nav>

<?php if ($weeks === []): ?>
  <div class="empty"><?= (int) substr($ym, 5, 2) ?>月のネームはありません。</div>
<?php else: ?>
<p class="sub">現場 <?= $sites ?>件・同じ枠は最新のネームを表示</p>
<?php foreach ($weeks as $w): $now = $today >= $w['from'] && $today <= $w['to']; ?>
<section class="swk<?= $now ? ' now' : '' ?>">
  <h2><?= h($w['label']) ?> <small><?= h(date('n/j', strtotime($w['from'])) . '〜' . date('n/j', strtotime($w['to']))) ?></small><?= $now ? ' <span class="cl now">今週</span>' : '' ?></h2>
  <div class="sites">
  <?php foreach ($w['sites'] as $s): ?>
    <article class="site">
      <header>
        <b><?= $s['store'] === '' ? '店舗未定' : h($s['store']) ?></b>
        <span class="sd"><?= h(Shift::days($s['dates'])) ?></span>
        <?php if ($client === null): ?><span class="cl <?= h($s['client']) ?>"><?= h(LineNames::CLIENTS[$s['client']]) ?></span><?php endif; ?>
      </header>
      <ul>
      <?php foreach ($s['people'] as $p): ?>
        <li><span class="rl"><?= h($p['role'] ?: '—') ?></span><span class="nm"><?= h($p['name']) ?></span><?php if ($p['days'] !== $s['dates']): ?><span class="pd"><?= h(Shift::days($p['days'])) ?></span><?php endif; ?></li>
      <?php endforeach; ?>
      </ul>
    </article>
  <?php endforeach; ?>
  </div>
</section>
<?php endforeach; ?>
<?php endif; ?>
