<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config;
use App\Db;
use App\Import\Importer;
use App\Web\Http;
use App\Web\UserError;
use App\Web\View;

/** 取り込み：シフトークの CSV・関信越スタッフ情報・総合シフトの CSV を置く */
final class Imports
{
    public static function index(): void
    {
        $rows = Db::all('SELECT * FROM imports ORDER BY id DESC LIMIT 40');
        foreach ($rows as &$r) {
            $r['summary'] = json_decode((string) $r['summary'], true) ?: [];
            $r['label'] = Importer::label($r['kind']);
        }
        unset($r);
        $f = Flow::data();
        $dups = count(array_filter($f['d']['entries'], fn($e) => $e['line'] !== null && $e['line']['cands'] !== [] && !$e['line']['picked'] && preg_grep('/^同じ週・同じ店の申請が/u', $e['line']['soft'])));
        $areaUnknown = count(array_filter($f['d']['entries'], fn($e) => $e['area'] === \App\Expense\Store::UNKNOWN));
        View::page('データ取り込み', 'imports', $f + [
            'rows' => $rows, 'std' => true, 'src' => \App\Expense\Sources::month($f['m']),
            'waiting' => ['names' => (int) Db::value('SELECT COUNT(*) FROM unlinked_names'), 'dups' => $dups, 'area' => $areaUnknown],
        ], 'imports');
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
        Http::redirect('/imports' . (preg_match('/^\d{4}-\d{2}$/', Http::post('m')) ? '?m=' . Http::post('m') : ''));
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
