<?php
use App\Web\Controllers\Flow;

$at = static fn(?string $x): string => $x ? date('n/j G:i', strtotime($x)) : '';
$srcRow = static function (array $s) use ($at): string {
    $none = $s['at'] === null;
    $st = $none ? '<span class="pill mu">未取得</span>' : ($s['n'] > 0 ? '<span class="pill ok">取得済</span>' : '<span class="pill mu">この月は0件</span>');
    return '<tr><td data-l=""><span class="b">' . h($s['name']) . '</span><span class="sub">' . h($s['how']) . '</span></td>'
        . '<td data-l="最終取得" class="src-at' . ($none ? ' src-none' : '') . '">' . ($none ? '—' : h($at($s['at']) . (isset($s['via']) && $s['via'] !== '自動' ? '（' . $s['via'] . '）' : ''))) . '</td>'
        . '<td data-l="この月" class="num">' . number_format((int) $s['n']) . h($s['unit']) . (isset($s['sub']) ? '<span class="sub">' . h($s['sub']) . '</span>' : '') . '</td>'
        . '<td data-l="状態">' . $st . '</td></tr>';
};
$wait = $waiting['names'] + $waiting['dups'] + $waiting['area'];
?>
<?= \App\Web\View::render('_flow', get_defined_vars()) ?>

<div class="shead">
  <h2 class="sh">データ取り込み</h2>
  <?php if (\App\Web\Auth::can('edit')): ?>
  <form method="post" action="/imports" enctype="multipart/form-data" class="drop">
    <?= csrf_field() ?><input type="hidden" name="m" value="<?= h($m) ?>">
    <p>ファイルを置く（いくつでも。種類はアプリが見分ける。同じファイルを何度入れても重ならない）</p>
    <label class="sbtn pri">ファイルを選ぶ<input type="file" name="files[]" accept=".csv,.xlsx,.txt,text/csv,text/plain" multiple hidden></label>
  </form>
  <?php endif; ?>
</div>

<div class="work tv">
  <div class="gh"><b>申請データ</b><span><?= h(date('Y年n月', strtotime($m . '-01'))) ?>の分</span></div>
  <div class="wrap"><table class="tb stack">
    <thead><tr><th>取得元</th><th>最終取得</th><th class="num">この月</th><th>状態</th></tr></thead>
    <tbody><?php foreach ($src['apply'] as $s): ?><?= $srcRow($s) ?><?php endforeach; ?></tbody>
  </table></div>
  <div class="gh"><b>照合用データ</b><span>未提出・出勤日・宿の確認に使う</span></div>
  <div class="wrap"><table class="tb stack">
    <thead><tr><th>取得元</th><th>最終取得</th><th class="num">この月</th><th>状態</th></tr></thead>
    <tbody><?php foreach ($src['match'] as $s): ?><?= $srcRow($s) ?><?php endforeach; ?></tbody>
  </table></div>
  <div class="gh"><b>照合待ち</b><span><?= $wait ? '直すと提出前整理の不備が減る' : 'ありません' ?></span></div>
  <div class="kv2">
    <a href="/names"><span>台帳に結べない名前</span><b class="<?= $waiting['names'] ? 'tng' : '' ?>"><?= $waiting['names'] ?>件</b></a>
    <a href="<?= h(Flow::url('/prep', $m, $area)) ?>"><span>重複した申請（使う方を選ぶ）</span><b class="<?= $waiting['dups'] ? 'tchk' : '' ?>"><?= $waiting['dups'] ?>件</b></a>
    <a href="<?= h(Flow::url('/prep', $m, $area)) ?>"><span>地域が分からない店</span><b class="<?= $waiting['area'] ? 'tng' : '' ?>"><?= $waiting['area'] ?>件</b></a>
  </div>
</div>

<details class="fold">
  <summary>取り込みの記録</summary>
  <div class="wrap"><table class="tb stack">
    <thead><tr><th>いつ</th><th>種類</th><th>ファイル</th><th>範囲</th><th class="num">行</th><th class="num">変わった</th><th class="num">結べない名前</th></tr></thead>
    <tbody>
    <?php if ($rows === []): ?><tr><td colspan="7" class="sub">まだ何も取り込んでいません。</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): $s = $r['summary']; ?>
      <tr>
        <td data-l="いつ" class="src-at"><?= h($at($r['created_at'])) ?></td>
        <td data-l="種類"><?= h($r['label']) ?></td>
        <td data-l="ファイル" class="sub"><?= h($r['file_name']) ?><?php foreach ($s['notes'] ?? [] as $n): ?><span class="sub">・<?= h($n) ?></span><?php endforeach; ?></td>
        <td data-l="範囲" class="sub"><?= $r['period_from'] ? h(date('n/j', strtotime($r['period_from'])) . '〜' . date('n/j', strtotime($r['period_to']))) : '' ?></td>
        <td data-l="行" class="num"><?= number_format((int) $r['rows_in']) ?></td>
        <td data-l="変わった" class="num"><?= number_format((int) ($s['changed'] ?? 0)) ?></td>
        <td data-l="結べない名前" class="num"><?= ($s['unlinked'] ?? 0) ? '<a href="/names">' . (int) $s['unlinked'] . '</a>' : '0' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</details>

<details class="fold">
  <summary>ファイルの出し方</summary>
  <div class="wrap"><table class="tb stack">
    <tbody>
      <tr><th>シフトーク</th><td data-l="">交通費・経費の書き出し（Excel か CSV）</td></tr>
      <tr><th>フォームの回答</th><td data-l="">普段は送られた時に自動で届く。届いていない時は、回答のスプレッドシート → ファイル → ダウンロード → Excel（3つのフォームのシートが入っていてよい。写真は入らない）</td></tr>
      <tr><th>旧フォーム</th><td data-l="">「交通費集計」の回答のスプレッドシート → Excel か CSV（12月の2回目まで。新しいフォームと重なれば新しい方）</td></tr>
      <tr><th>総合シフト</th><td data-l="">月のタブを開いて ファイル → ダウンロード → CSV</td></tr>
      <tr><th>LINE</th><td data-l="">普段は Mac から30分おきに自動。手で入れる時は「イベント実施報告」とフロンチャーのグループ → トーク履歴を保存</td></tr>
      <tr><th>スタッフ情報</th><td data-l="">関信越のスタッフ一覧（名前・コードだけ使う）</td></tr>
    </tbody>
  </table></div>
</details>

<details class="fold">
  <summary>取得元の決まり（同じ申請が何か所にもあるとき）</summary>
  <div class="rules">
    <p class="sub">採用＝この値を使う。照合＝突き合わせだけ（違えば確認待ち）。元のデータは全部残し、どれを使ったかを明細に出す。</p>
    <?php $rh = ['項目', 'ネーム（LINE）・シフト', '新フォーム', '旧フォーム', 'シフトーク', '領収書', '事務入力'];
    $rule = [
      ['出す人（未提出の判定）', '採用（人×店×日）', '照合', '照合', '照合', '', ''],
      ['同じ人・週・店の交通費', '', '採用', '新フォームが無い時', 'フォームの期間に無い日だけ', '', ''],
      ['フォームが宿泊費だけ', '', '宿泊費を採用', '', '交通費を採用', '', ''],
      ['金額が違う', '', '採用（差額は確認待ち）', '', '照合', '', ''],
      ['同じフォームを2回', '', '後に送った方（明細で変えられる）', '', '', '', ''],
      ['出勤日数', '旧フォーム：採用', '採用', '欄なし', '採用', '', '旧フォーム：採用'],
      ['タクシー・特急', '', '採用', '欄なし', '採用', '旧フォーム：採用／他：照合', ''],
      ['宿泊費・支払区分', '', '本人の立替', '欄なし', '', '照合', '会社手配・パートナー負担'],
      ['店の地域', '店名の頭の字', '', '', '', '', '分からない店は選ぶ（首都圏に決めつけない）'],
    ]; ?>
    <table class="stack"><thead><tr><?php foreach ($rh as $x): ?><th><?= h($x) ?></th><?php endforeach; ?></tr></thead><tbody>
      <?php foreach ($rule as $r): ?><tr><?php foreach ($r as $i => $v): ?><td data-l="<?= $i ? h($rh[$i]) : '' ?>"<?= $i === 0 || str_starts_with($v, '採用') ? ' class="a"' : '' ?>><?= h($v) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
    </tbody></table>
  </div>
</details>
