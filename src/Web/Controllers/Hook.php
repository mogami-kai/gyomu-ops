<?php
declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config;
use App\Db;
use App\Forms\FormInbox;
use App\Forms\FormRejected;
use App\Import\Importer;
use App\Import\LineNames;
use App\Import\LineReports;

/** 受け口。フォームは Apps Script から、LINE は Mac（bin/line-push.php）から JSON で届く。返すのも JSON */
final class Hook
{
    public const MAX_BODY = 60_000_000;
    public const MAX_LINE_BODY = 30_000_000;
    public const MAX_MESSAGES = 50_000;

    public static function form(string $method): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        try {
            if ($method !== 'POST') {
                throw new FormRejected(405, 'POST だけ');
            }
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::MAX_BODY) {
                throw new FormRejected(413, '大きすぎます');
            }
            $body = (string) file_get_contents('php://input');
            FormInbox::verify((string) ($_SERVER['HTTP_X_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_SIGNATURE'] ?? ''), $body);
            $p = json_decode($body, true);
            if (!is_array($p)) {
                throw new FormRejected(400, 'JSON が読めません');
            }
            $r = FormInbox::accept($p);
            Db::exec('INSERT INTO events (ip, action, detail) VALUES (?, ?, ?)', [(string) ($_SERVER['REMOTE_ADDR'] ?? ''), 'form', json_encode(['form' => $p['form'], 'id' => $r['id'], 'created' => $r['created'], 'changed' => $r['changed'], 'reason' => $r['reason']])]);
            echo json_encode(['ok' => true] + $r, JSON_UNESCAPED_UNICODE);
        } catch (FormRejected $e) {
            http_response_code($e->status);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[gyomu-ops] hook ' . $e);
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => '受け取れませんでした'], JSON_UNESCAPED_UNICODE);
        }
    }

    public static function line(string $method): void
    {
        header('Content-Type: application/json; charset=UTF-8');
        try {
            if ($method !== 'POST') {
                throw new FormRejected(405, 'POST だけ');
            }
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::MAX_LINE_BODY) {
                throw new FormRejected(413, '大きすぎます');
            }
            $secret = (string) Config::get('line_secret');
            if (strlen($secret) < 32) {
                throw new FormRejected(503, 'LINE の合言葉が設定されていません');
            }
            $body = (string) file_get_contents('php://input');
            FormInbox::verify((string) ($_SERVER['HTTP_X_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_SIGNATURE'] ?? ''), $body, null, $secret);
            $p = json_decode($body, true);
            if (!is_array($p)) {
                throw new FormRejected(400, 'JSON が読めません');
            }
            if (isset($p['poll'])) {
                // Mac が1分おきに見に来る：画面で「LINE 更新」が押されていれば頼みを返す
                echo json_encode(['ok' => true, 'ask' => \App\Import\LineAsk::poll(is_array($p['poll']) ? $p['poll'] : [])], JSON_UNESCAPED_UNICODE);
                return;
            }
            $r = self::acceptLine($p);
            \App\Import\LineAsk::done();
            Db::exec('INSERT INTO events (ip, action, detail) VALUES (?, ?, ?)', [(string) ($_SERVER['REMOTE_ADDR'] ?? ''), 'line', json_encode($r)]);
            echo json_encode(['ok' => true] + $r, JSON_UNESCAPED_UNICODE);
        } catch (FormRejected $e) {
            http_response_code($e->status);
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            error_log('[gyomu-ops] hook line ' . $e);
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => '受け取れませんでした'], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * 実施報告のトークとフロンチャー・ネクセルのグループ（ネーム。発言に client）の発言を入れる。同じ発言は何度届いても1回
     * @param array{reports?:list<array>, names?:list<array>} $p
     * @return array{reports:array{seen:int, rows:int}, names:array{seen:int, rows:int}}
     * @throws FormRejected
     */
    public static function acceptLine(array $p): array
    {
        $reports = self::messages($p['reports'] ?? []);
        $names = self::messages($p['names'] ?? []);
        $out = ['reports' => ['seen' => 0, 'rows' => 0], 'names' => ['seen' => 0, 'rows' => 0]];
        if ($reports !== []) {
            $r = Importer::line('line-sync：' . LineReports::talk(), json_encode($reports) ?: '', $reports);
            $out['reports'] = ['seen' => (int) (json_decode((string) Db::value('SELECT summary FROM imports WHERE id = ?', [$r['id']]), true)['seen'] ?? 0), 'rows' => (int) $r['rows']];
        }
        if ($names !== []) {
            $out['names'] = LineNames::store($names);
        }
        return $out;
    }

    /** @return list<array{day:string, hhmm:string, text:string}> */
    private static function messages(mixed $list): array
    {
        if (!is_array($list) || !array_is_list($list) || count($list) > self::MAX_MESSAGES) {
            throw new FormRejected(400, '発言の形が違います');
        }
        $out = [];
        foreach ($list as $m) {
            if (!is_array($m) || !is_string($m['day'] ?? null) || !is_string($m['hhmm'] ?? null) || !is_string($m['text'] ?? null)
                || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $m['day']) || !preg_match('/^\d{2}:\d{2}$/', $m['hhmm']) || strlen($m['text']) > 100_000) {
                throw new FormRejected(400, '発言の形が違います');
            }
            $out[] = ['day' => $m['day'], 'hhmm' => $m['hhmm'], 'text' => $m['text']] + (isset(LineNames::CLIENTS[$m['client'] ?? '']) ? ['client' => $m['client']] : []);
        }
        return $out;
    }
}
