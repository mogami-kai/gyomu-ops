<?php
declare(strict_types=1);

namespace App\Web;

use App\Db;

final class View
{
    /** メニュー：大カテゴリー → 小カテゴリー [パス, 名前, 鍵]。上の帯は大カテゴリーだけ（押すと入口の画面）、小カテゴリーは画面の上のタブ。管理は名前のメニューから */
    public const MENU = [
        ['今日やること', '/', [['/', '今日やること', 'home']]],
        ['経費', '/prep', [['/imports', 'データ取り込み', 'imports'], ['/prep', '提出前整理', 'prep'], ['/files', '提出ファイル', 'files']]],
        ['人の手配', '/shift', [['/shift', 'シフト', 'shift'], ['/dayoff', '希望休', 'dayoff'], ['/people', '人財台帳', 'people'], ['/names', '結べない名前', 'names']]],
        ['管理', '/users', [['/users', '利用者', 'users'], ['/settings', '設定', 'settings']]],
    ];

    /** 月と地域を持ち回る小カテゴリー（経費の3つ） */
    public const FLOW = ['imports', 'prep', 'files'];

    /** @return array{0:string,1:string,2:list<array>}|null 今の画面が入る大カテゴリー */
    public static function category(string $tab): ?array
    {
        foreach (self::MENU as $c) {
            if (in_array($tab, array_column($c[2], 2), true)) {
                return $c;
            }
        }
        return null;
    }

    /** 小カテゴリーのリンク。経費の中で動くときは、見ている月と地域を持ち回る */
    public static function subHref(array $item, string $tab): string
    {
        if (in_array($item[2], self::FLOW, true) && in_array($tab, self::FLOW, true) && (string) Http::query('m') !== '') {
            $area = in_array(Http::query('area'), \App\Web\Controllers\Flow::AREAS, true) ? (string) Http::query('area') : '';
            return \App\Web\Controllers\Flow::url($item[0], (string) Http::query('m'), $area);
        }
        return $item[0];
    }

    /** 札（色だけでなく文字でも分かるように） */
    public const TAGS = [
        'unsubmitted' => ['未提出', 'bad'],
        'defect' => ['不備あり', 'warn'],
        'over' => ['上限超え', 'bad'],
        'short' => ['申請不足', 'info'],
        'ok' => ['確認推奨', 'ok'],
        'done' => ['確認済み', 'ok'],
        'returned' => ['差し戻し', 'warn'],
        'filled' => ['シフトークで埋めた', 'info'],
        'separate' => ['単発の店（別ファイル）', 'info'],
        'submitted' => ['出した', 'ok'],
        'stopped' => ['止まった所あり', 'bad'],
        'ready' => ['出せる', 'ok'],
    ];

    public static function page(string $title, string $template, array $data = [], string $tab = ''): void
    {
        $data['title'] = $title;
        $data['tab'] = $tab;
        $data['flash'] = Http::takeFlash();
        $data['freshness'] = self::freshness();
        $data['lineStale'] = self::lineStale();
        $content = self::render($template, $data);
        echo self::render('layout', $data + ['content' => $content]);
    }

    public static function render(string $template, array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__, 2) . "/templates/{$template}.php";
        return (string) ob_get_clean();
    }

    public static function tag(string $key, ?string $label = null): string
    {
        [$l, $cls] = self::TAGS[$key] ?? [$key, 'muted'];
        return '<span class="tag ' . $cls . '">' . h($label ?? $l) . '</span>';
    }

    public static function csrf(): string
    {
        return '<input type="hidden" name="_csrf" value="' . h(Auth::csrf()) . '">';
    }

    /** 管理者だけの画面 */
    public const ADMIN = ['users', 'settings'];

    /** LINE は Mac から30分おきに届く。2時間届かなければ止まっている。返すのは最後に届いた時（止まっていなければ null） */
    public static function lineStale(): ?string
    {
        if (Auth::user() === null) {
            return null;
        }
        try {
            $l = Db::value("SELECT MAX(created_at) FROM imports WHERE kind = 'line'");
        } catch (\Throwable) {
            return null;
        }
        if ($l !== null && strtotime((string) $l) >= strtotime('-2 hours')) {
            return null;
        }
        return $l === null ? 'まだ一度も' : date('n/j G:i', strtotime((string) $l));
    }

    /** 上の帯の右：いつの分のデータか（フォーム・シフト・シフトーク） */
    public static function freshness(): string
    {
        if (Auth::user() === null) {
            return '';
        }
        try {
            $f = Db::value('SELECT MAX(received_at) FROM form_responses');
            $s = Db::value("SELECT MAX(created_at) FROM imports WHERE kind = 'shift'");
            $t = Db::value("SELECT MAX(created_at) FROM imports WHERE kind LIKE 'shiftalk%'");
            $l = Db::value("SELECT MAX(created_at) FROM imports WHERE kind = 'line'");
        } catch (\Throwable) {
            return '';
        }
        $fmt = static fn($v): string => $v === null ? 'まだ' : (date('Y-m-d', strtotime((string) $v)) === date('Y-m-d') ? date('G:i', strtotime((string) $v)) : date('n/j G:i', strtotime((string) $v)));
        return 'フォーム ' . $fmt($f) . '・シフト ' . $fmt($s) . '・シフトーク ' . $fmt($t) . '・LINE ' . $fmt($l);
    }
}
