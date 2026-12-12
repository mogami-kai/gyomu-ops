<?php
use App\Output\Builder;
use App\Web\Auth;

// 経費の画面の「出力」：3つのファイル（関信越 費用報告書・関信越 r6・首都圏 内訳書）を作る・落とす・出した印。中身は右に開く
$can = Auth::can('edit');
$yen = static fn($n): string => '<small>¥</small>' . number_format((int) $n);
$dt = static fn(?string $x): string => $x ? date('n/j G:i', strtotime($x)) : '';
$ST = ['can' => ['ok', '作成可能'], 'no' => ['ng', '作成不可'], 'made' => ['done', '出力済'], 'sent' => ['ok', '提出済'], 'redo' => ['chk', '要再作成']];
$areaOf = ['kr' => '関信越', 'km' => '関信越', 'sm' => '首都圏', 'ss' => '首都圏'];
$rows = array_values(array_filter($due, fn($f) => $area === '' || $areaOf[$f['kind']] === $area));
$sep = array_values(array_filter($groups, fn($g) => $g['label'] !== null));
$mn = (int) substr($m, 5, 2);
$short = ['kr' => '関信越 費用報告書', 'km' => '関信越 r6', 'sm' => '首都圏 内訳書', 'ss' => '首都圏 内訳書（単発）'];
?>
<template id="t-out">
  <div class="dh">
    <div class="tt"><h2 id="drName">出力　<?= $mn ?>月<?= $area !== '' ? '・' . h($area) : '' ?></h2><button type="button" class="x" data-close aria-label="閉じる">×</button></div>
    <div class="sub">作る → Excel を落とす → 先方に出したら中身で「提出済」</div>
  </div>
  <div class="db">
    <?php if ($rows === []): ?><p class="sub">この月に出すファイルはまだありません。</p><?php else: ?>
    <div class="otab">
      <?php foreach ($rows as $f): [$pc, $pw] = $ST[$f['st']]; $v = $f['v']; $stop = $stopOf[$f['key']] ?? 0; $wait = array_values(array_filter($f['why'], fn($w) => !in_array($w[1], ['ng', 'area'], true))); ?>
      <div class="orow" id="o-<?= h($f['key']) ?>">
        <span class="c-name"><b><?= h($short[$f['kind']] ?? $f['name']) ?></b><span class="sub"><?= h($f['sub']) ?><?= $f['n'] ? '・' . $f['tot']['people'] . '名・' . $yen($f['tot']['gross']) : '' ?></span></span>
        <span class="c-st"><span class="pill <?= $pc ?>"><?= h($pw) ?></span>
          <?php if (!in_array($f['st'], ['made', 'sent'], true)): ?>
            <?php if ($stop > 0): ?><button type="button" class="ostop" data-file="<?= h($f['key']) ?>">止まっている <?= $stop ?>件</button><?php endif; ?>
            <?php foreach ($wait as $w): ?><?= $w[1] === 'book' ? '<button type="button" class="why lk" data-sec="o-book">' . h($w[0]) . '</button>' : '<span class="why">' . h($w[0]) . '</span>' ?><?php endforeach; ?>
          <?php endif; ?>
          <?php if ($f['st'] === 'redo'): ?><span class="why"><?= $f['changes'] !== [] ? '作った後に ' . count($f['changes']) . '行変わった' : '作った後に申請が変わった' ?></span><?php endif; ?>
        </span>
        <span class="c-op">
          <?php if ($can && $f['kind'] !== 'ss' && $f['can'] && in_array($f['st'], ['can', 'redo'], true)): ?>
          <form method="post" action="/files/build" class="inl"<?= $f['open'] !== [] ? ' data-confirm="' . h('確認待ちが ' . count($f['open']) . '件あります（' . implode('・', $f['open']) . '）。このまま作ると、ファイルの「確かめること」に入り、確認待ちのまま作った記録が残ります。作りますか？') . '"' : '' ?>><?= csrf_field() ?><input type="hidden" name="kind" value="<?= h($f['kind']) ?>"><input type="hidden" name="period" value="<?= h($f['period']) ?>"><button class="sbtn sm pri"><?= $f['st'] === 'redo' ? '作り直す' : '作る' ?></button></form>
          <?php endif; ?>
          <?php if ($v !== null): ?><a class="sbtn sm" href="/files/<?= (int) $v['id'] ?>/download" title="<?= h($v['file_name']) ?>">Excel</a><?php endif; ?>
          <button type="button" class="sbtn sm" data-tpl="c-<?= h($f['key']) ?>">中身</button>
        </span>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

<details class="fold" id="o-sep"<?= $sep !== [] ? ' open' : '' ?>>
  <summary>単発契約の店（首都圏とは別ファイル） <?= count(array_unique(array_column($sep, 'label'))) ?></summary>
  <?php if ($groups === []): ?>
    <p class="sub rules">この月のフォームの申請はまだありません。</p>
  <?php else: ?>
  <form method="post" action="/files/separate">
    <?= csrf_field() ?><input type="hidden" name="m" value="<?= h($m) ?>">
    <div class="wrap"><table class="tb stack">
      <thead><tr><th>別ファイル</th><th>店</th><th>ファイル名の【】</th></tr></thead>
      <tbody>
      <?php foreach ($groups as $g): $id = h($g['id']); ?>
        <tr>
          <td data-l=""><input type="checkbox" name="on[<?= $id ?>]" value="1" aria-label="<?= h($g['name']) ?>を別ファイルにする"<?= $g['label'] !== null ? ' checked' : '' ?>></td>
          <td data-l="店"><?= h($g['name']) ?><span class="sub"><?= h(date('n/j', strtotime($g['from'])) . ($g['to'] !== $g['from'] ? '〜' . date('n/j', strtotime($g['to'])) : '')) ?>・<?= (int) $g['people'] ?>人</span></td>
          <td data-l="【】">【<input type="text" name="label[<?= $id ?>]" value="<?= h($g['guess']) ?>" maxlength="30" aria-label="ファイル名の【】" class="inp">】</td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if ($can): ?><div class="btns rules"><button class="sbtn">決める</button></div><?php endif; ?>
  </form>
  <?php endif; ?>
</details>

<details class="fold" id="o-book"<?= $book['ok'] ? '' : ' open' ?>>
  <summary>関信越 費用報告書の表（先方から届く） <?= $book['ok'] ? h(($book['month'] ? $book['month'] . '月の表' : '月が読めない表') . ($book['at'] ? '・' . date('n/j', $book['at']) . ' 置いた' : '')) : '<span class="tng">まだ無い</span>' ?></summary>
  <?php if ($can): ?>
  <form method="post" action="/files/book" enctype="multipart/form-data" class="drop rules">
    <?= csrf_field() ?><input type="hidden" name="m" value="<?= h($m) ?>">
    <p>月が替わると先方から新しい表が届く。届いたらここに置く（次に作る時から使う）</p>
    <label class="sbtn">表を置く<input type="file" name="file" accept=".xlsx" hidden data-submit></label>
  </form>
  <?php endif; ?>
</details>

<details class="fold" id="o-hist">
  <summary>作ったファイル（前の版も残る） <?= count($outs) ?></summary>
  <div class="wrap"><table class="tb stack">
    <thead><tr><th>出力</th><th>ファイル</th><th>状況</th><th></th></tr></thead>
    <tbody>
    <?php if ($outs === []): ?><tr><td colspan="4" class="sub">まだありません。</td></tr><?php endif; ?>
    <?php foreach ($outs as $o): $id = (int) $o['id']; ?>
      <tr id="o<?= $id ?>">
        <td data-l="出力" class="src-at"><?= h($dt($o['made_at'])) ?><span class="sub"><?= (int) $o['version'] ?>版目<?= isset($o['report']['by']) ? '・' . h($o['report']['by']) : '' ?></span><?php if (!empty($o['report']['open'])): ?><span class="sub tchk">確認待ち <?= count($o['report']['open']) ?>件のまま</span><?php endif; ?></td>
        <td data-l="ファイル"><span class="b"><?= h(Builder::KINDS[$o['kind']] ?? $o['kind']) ?> <?= h($o['label']) ?></span></td>
        <td data-l="状況"><?= $o['submitted_at'] !== null ? '<span class="pill ok">提出済 ' . h(date('n/j', strtotime($o['submitted_at']))) . '</span>' : ((int) $o['blocked'] ? '<span class="pill ng">下書き（直してから）</span>' : '<span class="pill done">出力済</span>') ?></td>
        <td data-l="" class="nw"><a class="sbtn sm" href="/files/<?= $id ?>/download" title="<?= h($o['file_name']) ?>">Excel</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</details>
  </div>
  <div class="dfoot"><button type="button" class="sbtn" data-close>閉じる</button></div>
</template>

<?php foreach ($due as $f): $v = $f['v']; $r = $v['r'] ?? []; $t = $f['tot']; [$pc, $pw] = $ST[$f['st']]; ?>
<template id="c-<?= h($f['key']) ?>">
  <div class="dh">
    <div class="tt"><button type="button" class="back" data-tpl="t-out" aria-label="出力の一覧に戻る">‹</button><h2 id="drName"><?= h($f['name']) ?></h2><span class="pill <?= $pc ?>"><?= h($pw) ?></span><button type="button" class="x" data-close aria-label="閉じる">×</button></div>
    <div class="sub"><?= h($f['sub']) ?>・<?= h($f['cad']) ?></div>
  </div>
  <div class="db">
    <section class="sec"><h3>中身（いまの申請）</h3>
      <table class="tot"><tbody>
        <tr><th>対象スタッフ</th><td><?= $t['people'] ?>名</td></tr>
        <tr><th>店舗</th><td><?= $t['stores'] ?>店</td></tr>
        <tr><th>交通費</th><td><?= number_format($t['fare']) ?>円</td></tr>
        <tr><th>宿泊費</th><td><?= number_format($t['hotel']) ?>円<?= $t['company'] ? '<span class="sub">うち会社・パートナー負担 ' . number_format($t['company']) . '円</span>' : '' ?></td></tr>
        <tr class="b"><th>税込</th><td><?= number_format($t['gross']) ?>円</td></tr>
        <tr><th>税抜</th><td><?= number_format($t['net']) ?>円<span class="sub">1行ずつ 税込÷1.1 を四捨五入</span></td></tr>
      </tbody></table>
    </section>
    <section class="sec"><h3>作る前の確認</h3>
      <ul class="chk-list"><?php foreach ($f['checks'] as [$k, $s, $say]): ?><li class="<?= $s ?>"><b><?= $s === 'ok' ? '✓' : ($s === 'ng' ? '×' : '!') ?></b><span><?= h($k) ?>：<?= h($say) ?></span></li><?php endforeach; ?></ul>
      <?php if ($f['why'] !== [] && !in_array($f['st'], ['made', 'sent'], true)): ?><p class="it-t tng">作成不可：<?= h(implode('・', array_column($f['why'], 0))) ?></p><?php endif; ?>
      <?php if ($f['st'] === 'redo'): ?><p class="it-t tchk">作った後に申請が変わった。作り直してから出す<?= $v['submitted_at'] !== null ? '（もう出した版と違う）' : '' ?></p>
        <?php if ($f['changes'] !== []): ?><ul class="iss chg"><?php foreach (array_slice($f['changes'], 0, 8) as $s): ?><li class="chk"><b>変更</b><?= h($s) ?></li><?php endforeach; ?><?php if (count($f['changes']) > 8): ?><li class="chk"><b>ほか</b><?= count($f['changes']) - 8 ?>行</li><?php endif; ?></ul><?php endif; ?>
      <?php endif; ?>
    </section>
    <?php if ($v !== null): ?>
    <section class="sec"><h3>いまの版</h3>
      <p class="sub"><?= h($v['file_name']) ?>・出力 <?= h($dt($v['made_at'])) ?><?= $v['submitted_at'] !== null ? '・提出 ' . h($dt($v['submitted_at'])) : '' ?></p>
      <?php if (!empty($r['stops'])): ?><ul class="iss"><?php foreach ($r['stops'] as $s): ?><li class="ng"><b>止まった</b><?= h($s) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php if (!empty($r['open'])): ?><p class="it-t tchk">確認待ちのまま作った：<?= h(implode('・', $r['open'])) ?>（<?= h($r['by'] ?? '') ?>）</p><?php endif; ?>
      <?php if (!empty($r['notes'])): ?><details class="memo"><summary>確かめること <?= count($r['notes']) ?>件</summary><ul><?php foreach ($r['notes'] as $s): ?><li><?= h($s) ?></li><?php endforeach; ?></ul></details><?php endif; ?>
      <?php if (!empty($r['base'])): ?><details class="memo"><summary><?= !empty($r['corrected']) ? '訂正版：提出した版からの変わり' : '前の版からの変わり' ?></summary><?php if (!empty($r['diff'])): ?><ul><?php foreach ($r['diff'] as $s): ?><li><?= h($s) ?></li><?php endforeach; ?></ul><?php else: ?><p class="sub">額の変わりはありません</p><?php endif; ?></details><?php endif; ?>
      <?php if (!(int) $v['blocked']): $msg = Builder::message($v + ['report' => json_encode($r)]); ?>
      <div class="blk"><span class="lbl">LINE に貼る文（@ は LINE で付ける）</span><textarea id="msg-<?= h($f['key']) ?>" rows="<?= substr_count($msg, "\n") + 2 ?>" readonly><?= h($msg) ?></textarea><div class="btns"><button type="button" class="sbtn sm" data-copy="msg-<?= h($f['key']) ?>">コピー</button></div></div>
      <?php endif; ?>
      <div class="btns">
        <a class="sbtn" href="/files/<?= (int) $v['id'] ?>/download">ダウンロード</a>
        <?php if (!empty($r['html'])): ?><a class="sbtn" href="/files/<?= (int) $v['id'] ?>/check" target="_blank" rel="noopener">中身の確認ページ</a><?php endif; ?>
      </div>
    </section>
    <?php endif; ?>
  </div>
  <?php if ($can): ?>
  <div class="df">
    <?php if ($f['kind'] !== 'ss'): ?>
    <form method="post" action="/files/build" class="inl"<?= $f['open'] !== [] ? ' data-confirm="' . h('確認待ちが ' . count($f['open']) . '件あります（' . implode('・', $f['open']) . '）。このまま作ると、ファイルの「確かめること」に入り、確認待ちのまま作った記録が残ります。作りますか？') . '"' : '' ?>>
      <?= csrf_field() ?><input type="hidden" name="kind" value="<?= h($f['kind']) ?>"><input type="hidden" name="period" value="<?= h($f['period']) ?>">
      <button class="sbtn<?= in_array($f['st'], ['can', 'redo'], true) ? ' pri' : '' ?>"<?= $f['can'] ? '' : ' disabled' ?>><?= $v === null ? 'この内容で作成' : '作り直す' ?></button>
    </form>
    <?php endif; ?>
    <?php if ($v !== null && !(int) $v['blocked']): ?>
    <form method="post" action="/files/<?= (int) $v['id'] ?>/submitted" class="inl"<?= $v['submitted_at'] === null ? ' data-confirm="フロンチャーに出しましたか？（送るのは人。この印は記録だけ）"' : '' ?>>
      <?= csrf_field() ?><button class="sbtn<?= $f['st'] === 'made' ? ' pri' : '' ?>"<?= $f['st'] === 'redo' && $v['submitted_at'] === null ? ' disabled' : '' ?>><?= $v['submitted_at'] === null ? '提出済にする' : '提出済を外す' ?></button>
    </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <div class="dfoot"><button type="button" class="sbtn" data-close>閉じる</button></div>
</template>
<?php endforeach; ?>
