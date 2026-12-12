<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config;
use App\Db;
use App\Output\Templates;
use App\Web\Http;
use App\Web\UserError;
use App\Web\View;

/** 設定（管理者だけ）：先方のひな形を置く・フォームをつなぐ値・LINE の受け取り */
final class Settings
{
    public static function index(): void
    {
        $tpl = [];
        foreach (Templates::LABELS as $k => $label) {
            if ($k !== 'kanshinetsu_report') {
                $tpl[$k] = ['label' => $label] + Templates::state($k);
            }
        }
        $line = Db::one("SELECT at, detail FROM events WHERE action = 'line' ORDER BY id DESC LIMIT 1");
        View::page('設定', 'settings', [
            'tpl' => $tpl,
            'hookUrl' => Users::base() . '/hook/form',
            'formSecret' => (string) Config::get('form_secret'),
            'lineAt' => $line['at'] ?? null,
            'lineDetail' => json_decode((string) ($line['detail'] ?? ''), true) ?: [],
            'lineSecret' => strlen((string) Config::get('line_secret')) >= 32,
        ], 'settings');
    }

    public static function template(): void
    {
        $key = Http::post('key');
        $f = $_FILES['file'] ?? null;
        if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            throw new UserError('ファイルを選択してください');
        }
        Templates::put($key, (string) $f['tmp_name']);
        Http::flash('ok', Templates::LABELS[$key] . ' のひな形を登録しました。次回の作成から使用します。');
        Http::redirect('/settings');
    }
}
