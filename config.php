<?php
// 設定。値は環境変数（またはリポジトリ直下の .env。コミットしない）で渡す。鍵をこのファイルに書かない。
$env = static fn (string $k, string $default = ''): string => (string) (getenv($k) !== false ? getenv($k) : $default);
$home = (string) getenv('HOME');
$ls = $home . '/claude-ws/projects/assign-ai/data/line-sync/store/attachments';

return [
    // local: 手元（エラーの詳細を出す）/ production: 本番
    'app_env' => $env('APP_ENV', 'production'),
    'timezone' => 'Asia/Tokyo',
    // 画面を開ける接続元（カンマ区切り。IP か CIDR。* は全部）。本番はインターネットから開くので *（守りは一人ずつのログイン）
    'allowed_ips' => $env('ALLOWED_IPS', '127.0.0.1,::1'),
    // 画面の URL（招待のリンクに使う。例 https://〜.ts.net:8443）。空なら開いている画面の URL
    'app_url' => $env('APP_URL'),
    // ログイン中の画面の情報の置き場（本番は storage/sessions。空なら PHP の既定）
    'session_dir' => $env('SESSION_DIR'),
    'db' => [
        'dsn' => $env('DB_DSN', 'mysql:host=127.0.0.1;port=3306;dbname=gyomu_ops;charset=utf8mb4'),
        'user' => $env('DB_USER', 'gyomu'),
        'password' => $env('DB_PASSWORD', 'gyomu'),
    ],
    // フォームの写真・ファイルと、作った提出ファイルの置き場（公開しない所）
    'storage_dir' => $env('STORAGE_DIR', __DIR__ . '/storage/files'),
    'out_dir' => $env('OUT_DIR', __DIR__ . '/storage/out'),
    // 回答の表の Apps Script と同じ合言葉。空のままなら受け口は何も受け取らない
    'form_secret' => $env('FORM_SECRET'),
    // Mac の LINE（bin/line-push.php）と同じ合言葉。空のままなら /hook/line は何も受け取らない
    'line_secret' => $env('LINE_SECRET'),
    // 管理者が「設定」で置いた先方のひな形（あれば templates より先に使う）
    'template_dir' => $env('TEMPLATE_DIR', __DIR__ . '/storage/templates'),
    // 提出ファイルを作る道具（Python）と、先方のひな形（閲覧だけ。ここへは書かない）
    'python' => $env('PYTHON', 'python3'),
    'tools_dir' => $env('TOOLS_DIR', __DIR__ . '/tools'),
    'templates' => [
        'kanshinetsu_report' => $env('TPL_KANSHINETSU_REPORT', ''),
        'kanshinetsu_week' => $env('TPL_KANSHINETSU_WEEK', $ls . '/a6ee151993d2/0a55ff1b07427b0b.xlsx'),
        'kanshinetsu_month' => $env('TPL_KANSHINETSU_MONTH', $ls . '/a6ee151993d2/c043b6e358ac3aff.xlsx'),
        'shutoken_month' => $env('TPL_SHUTOKEN_MONTH', $ls . '/a6ee151993d2/8e8c096c43f4c52e.xlsx'),
    ],
    // 1日1人あたりの交通宿泊費の上限（税込）。先方の担当 10/8「イベント各種報告物について」
    'caps' => [
        '長野' => 16700, '群馬' => 12500, '埼玉' => 4100, '栃木' => 11700, '新潟' => 11500, '茨城' => 10700,
    ],
    // 頭の字の無い店名（フォームの選択肢）のエリア：店名に含む字 → 頭の字。ここに無い店は「地域不明」で止まり、提出前整理で選ぶ（表 store_areas）
    // LINE の実施報告：トークの名前と、Mac の line-sync の保存（bin/line-import.php が読むだけ）
    'line_report_talk' => $env('LINE_REPORT_TALK', 'イベント実施報告(TL様)'),
    // フロンチャーのグループ：ネーム（店・日・名前）を読む。未提出の照らし合わせに使う
    'line_names_talk' => $env('LINE_NAMES_TALK', 'TRENDLINKS様×フロンチャー'),
    'line_names_nexcel_talk' => $env('LINE_NAMES_NEXCEL_TALK', 'docomo ネクセル様'),
    'line_sync_db' => $env('LINE_SYNC_DB', $home . '/claude-ws/projects/assign-ai/data/line-sync/linesync_v2.db'),
    'store_pref' => ['羽生' => '埼', '春日部' => '埼', '浦和' => '埼', '熊谷' => '埼', '大宮' => '埼', '新三郷' => '埼', '太田' => '群', 'さくら' => '栃', '宇都宮' => '栃',
        '飯田' => '長', '松本' => '長', '新潟' => '潟',
        '横浜' => '神', '海老名' => '神', '橋本' => '神', '足立' => '東', '葛西' => '東', '江戸川' => '東', '志村' => '東', '有明' => '東', '用賀' => '東',
        '渋谷' => '東', '江北' => '東', '池袋' => '東', '立川' => '多', '八王子' => '多', '聖蹟桜' => '多', '西東京' => '多', 'ひばりが丘' => '多', 'ひばりヶ丘' => '多',
        '蘇我' => '千', '習志野' => '千', '流山' => '千', '千葉' => '千'],
    // 屋号（店名の頭から探す）
    'yago' => ['エディオン', 'ジョーシン', 'ヤマダデンキ', 'コジマ', 'ビックカメラ', 'ケーズ', 'ノジマ', 'ヨドバシ', 'エイデン', 'ベイシア'],
    // 首都圏の内訳書の店名：書き方が決まっている店（比べる形 → 内訳書の書き方）。ほかは空白と×を詰めて「店」で終える
    'shutoken_store_names' => ['ビックカメラjr八王子駅' => 'ビックカメラJR八王子駅前店'],
    // 9月 訂正版に出てきた店名（これ以外の書き方は「確かめること」に出す）
    'shutoken_known' => ['ヤマダデンキTLS横浜本店', 'ビックカメラJR八王子駅前店', 'コジマビックカメラCOTOE流山おおたかの森店', 'コジマビックカメラ習志野店',
        'ビックカメラ立川店', 'コジマビックカメラ西東京店', 'ビックカメラ千葉駅前店', 'コジマビックカメラ西友ひばりが丘店', 'コジマビックカメラ用賀店',
        'ビックカメラ渋谷東口店', 'コジマビックカメラ江北駅前店', 'コジマビックカメラCOTOE橋本店', 'コジマビックカメラ江戸川店', 'ヤマダデンキLABI池袋店'],
    // 首都圏の宿泊費の上限（1人1泊）
    'shutoken_hotel_cap' => 12000,
    // 店名の頭の字 → エリアと県
    'prefix' => [
        '長' => ['関信越', '長野'], '群' => ['関信越', '群馬'], '埼' => ['関信越', '埼玉'],
        '栃' => ['関信越', '栃木'], '潟' => ['関信越', '新潟'], '茨' => ['関信越', '茨城'],
        '神' => ['首都圏', '神奈川'], '千' => ['首都圏', '千葉'], '東' => ['首都圏', '東京'], '多' => ['首都圏', '東京'],
    ],
];
