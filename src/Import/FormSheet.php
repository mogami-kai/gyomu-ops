<?php
declare(strict_types=1);

namespace App\Import;

use App\Forms\FormInbox;
use App\Forms\FormRejected;
use App\Forms\FormSpec as F;
use App\People\Ledger;
use App\Util\Text;
use App\Util\XlsxSheet;

/**
 * 新しいフォームの回答のスプレッドシート（タイムスタンプの列がある回答のシート）を書き出した物を読む。
 * 交通費・宿泊費の申請／領収書の提出／領収書の提出（パートナー会社）。1行を sync.gs と同じ形の答えにして入れる。
 * 同じ答えは1件：行の位置＋名前で覚え（回答を編集するとシートの同じ行が新しくなる）、
 * sync.gs で先に届いた答えとは 送った時刻＋名前 で同じと分かる（FormInbox::accept）。
 * 写真はシートに Drive のリンクしか無いので入らない（写真は sync.gs か、明細の「LINE で届いた領収書を足す」）。
 */
final class FormSheet
{
    /** 見出しにこの問いがそろっていれば、そのフォームの回答のシート */
    private const SIGNS = [
        'travel' => ['名前', '稼働開始日', 'ホテルに泊まりましたか'],
        'receipt' => ['誰の分か（名前）', '種類'],
        'partner' => ['泊まった人の名前（全員）', '種類'],
    ];

    public static function form(array $header): ?string
    {
        if (!in_array('タイムスタンプ', $header, true)) {
            return null;
        }
        foreach (self::SIGNS as $form => $need) {
            if (array_diff($need, $header) === []) {
                return $form;
            }
        }
        return null;
    }

    /** @return array{rows:int, changed:int, unlinked:int, notes:list<string>, from:?string, to:?string} */
    public static function import(string $form, array $t): array
    {
        $n = $changed = $unlinked = 0;
        $notes = [];
        $from = $to = null;
        foreach ($t['rows'] as $i => $r) {
            $answers = [];
            $at = null;
            $email = '';
            foreach ($t['header'] as $c => $title) {
                $v = Text::trim((string) ($r['cells'][$c] ?? ''));
                if ($title === '' || $v === '') {
                    continue;
                }
                if ($title === 'タイムスタンプ') {
                    $at = self::time($v);
                } elseif ($title === 'メールアドレス') {
                    $email = $v;
                } else {
                    $answers[$title] = self::files($v) ?? $v;
                }
            }
            if ($answers === []) {
                continue;
            }
            if ($at === null) {
                $notes[] = $r['line'] . '行目：タイムスタンプが読めない（入れていない）';
                continue;
            }
            $name = F::nameOf($form, $answers);
            $rid = 'sheet:' . $form . ':' . ($i + 1) . ':' . substr(sha1(Ledger::key($name)), 0, 12);
            try {
                $res = FormInbox::accept(['form' => $form, 'response_id' => $rid, 'email' => $email, 'submitted_at' => $at, 'answers' => $answers]);
            } catch (FormRejected $e) {
                $notes[] = $r['line'] . '行目：' . $e->getMessage();
                continue;
            }
            $n++;
            $changed += $res['changed'] ? 1 : 0;
            $unlinked += $res['person_id'] === null && !in_array($res['reason'], ['older', 'same', 'group', 'none'], true) ? 1 : 0;
            $d = F::date($answers['稼働開始日'] ?? $answers['利用した日'] ?? '');
            if ($d !== null) {
                $from = $from === null || $d < $from ? $d : $from;
                $to = $to === null || $d > $to ? $d : $to;
            }
        }
        if ($form !== 'travel' && $n > 0) {
            $notes[] = '写真はシートからは入らない（sync.gs で届くか、明細の「LINE で届いた領収書を足す」で入れる）';
        }
        return ['rows' => $n, 'changed' => $changed, 'unlinked' => $unlinked, 'notes' => $notes, 'from' => $from, 'to' => $to];
    }

    /** タイムスタンプ（2026/12/07 10:00:00）→ Y-m-d H:i:s。読めなければ null */
    public static function time(string $v): ?string
    {
        $v = \Normalizer::normalize($v, \Normalizer::FORM_KC) ?: $v;
        if (is_numeric($v)) {
            $v = XlsxSheet::serial((float) $v);
        }
        if (preg_match('#^(\d{4})[/-](\d{1,2})[/-](\d{1,2})(?:[ T](\d{1,2}):(\d{2})(?::(\d{2}))?)?#', $v, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[1], $m[2], $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0), (int) ($m[6] ?? 0));
    }

    /** 写真の問い：シートでは Drive のリンクを「, 」でつないだ字 → sync.gs と同じファイルの ID の並び */
    private static function files(string $v): ?array
    {
        $ids = [];
        foreach (preg_split('/\s*,\s*/', $v) ?: [] as $u) {
            if (preg_match('#^https://drive\.google\.com/open\?id=([A-Za-z0-9_-]+)$#', $u, $m) !== 1) {
                return null;
            }
            $ids[] = $m[1];
        }
        return $ids === [] ? null : $ids;
    }
}
