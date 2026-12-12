<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config;
use App\Db;
use App\Import\Importer;
use App\Web\Http;
use App\Web\UserError;

/** 取り込み：シフトークの CSV・関信越スタッフ情報・総合シフトの CSV を置く */
final class Imports
{
    /** 取り込みの画面はやめた（どの画面でも上の「取り込む」から置ける）。前のリンクは経費へ */
    public static function index(): void
    {
        Http::redirect('/prep' . (preg_match('/^\d{4}-\d{2}$/', Http::query('m')) ? '?m=' . Http::query('m') : ''));
    }

    /** 上の帯の「LINE 更新」：Mac に取り込みを頼む */
    public static function lineAsk(): void
    {
        $r = \App\Import\LineAsk::ask(isset(\App\Web\Auth::user()['id']) ? (int) \App\Web\Auth::user()['id'] : null);
        if (Http::post('js') === '1') {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => true] + \App\Import\LineAsk::state(), JSON_UNESCAPED_UNICODE);
            return;
        }
        Http::flash('ok', $r['new'] ? 'LINE の取り込みを Mac に頼みました。1分以内に始まり、数分で届きます' : 'もう頼んであります（' . date('G:i', strtotime($r['at'])) . '）。届くまで待ってください');
        Http::back();
    }

    /** 上の帯のボタンの様子（頼んだあと、届くまで画面が見に来る） */
    public static function lineState(): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(\App\Import\LineAsk::state(), JSON_UNESCAPED_UNICODE);
    }

    public static function upload(): void
    {
        $f = $_FILES['files'] ?? null;
        if (!is_array($f) || !is_array($f['name'] ?? null) || $f['name'] === [] || ($f['name'][0] ?? '') === '') {
            throw new UserError('ファイルを選んでください');
        }
        $ok = 0;
        foreach ($f['name'] as $i => $name) {
            $name = basename((string) $name);
            if (($f['error'][$i] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'][$i])) {
                Http::flash('error', '「' . $name . '」を受け取れませんでした（大きすぎるか、途中で切れた）');
                continue;
            }
            try {
                $r = Importer::import($name, (string) file_get_contents((string) $f['tmp_name'][$i]));
                $msg = sprintf('%s：%s として %d行 取り込みました', $name, $r['label'], $r['rows']);
                if ($r['changed'] ?? 0) {
                    $msg .= sprintf('（前の取り込みから変わった所 %d）', $r['changed']);
                }
                if ($r['unlinked'] ?? 0) {
                    $msg .= sprintf('。台帳に結べない名前 %d', $r['unlinked']);
                }
                Http::flash('ok', $msg);
                foreach ($r['notes'] ?? [] as $n) {
                    Http::flash('error', $name . '：' . $n);
                }
                $ok++;
            } catch (UserError $e) {
                Http::flash('error', $e->getMessage());
            }
        }
        $back = Http::post('back');
        Http::redirect(preg_match('#^/(?!/)[A-Za-z0-9/_?=&%.\-]*$#', $back) && !str_starts_with($back, '/imports') ? $back : '/prep');
    }

    /** フォームで届いた写真・PDF を見る（領収書・請求書） */
    public static function formFile(string $id): void
    {
        $f = Db::one('SELECT * FROM form_files WHERE id = ?', [(int) $id]) ?? throw new UserError('そのファイルはありません');
        $abs = rtrim((string) Config::get('storage_dir'), '/') . '/' . $f['path'];
        if (!is_file($abs)) {
            Http::notFound();
        }
        $mime = in_array($f['mime'], ['image/jpeg', 'image/png', 'image/heic', 'image/webp', 'application/pdf'], true) ? $f['mime'] : 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header("Content-Security-Policy: sandbox; default-src 'none'; img-src 'self'; object-src 'self'");
        header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode((string) $f['name']));
        header('Content-Length: ' . filesize($abs));
        readfile($abs);
    }
}
