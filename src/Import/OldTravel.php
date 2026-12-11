<?php
declare(strict_types=1);

namespace App\Import;

use App\Forms\FormInbox;
use App\Forms\FormRejected;
use App\Forms\FormSpec as F;
use App\Util\Text;

/**
 * 旧様式：会社の Google フォーム「交通費集計」の回答表（書き出したファイル）。
 * 1行を新しいフォーム（交通費・宿泊費の申請）の答えの形にして入れる。取得元「旧様式」の印を付ける。
 * 旧様式に無い項目（出勤日数・泊数・宿泊費・役割・移動時間・タクシー・特急）は空のまま。Claims が補う（シフト・領収書・事務の入力）
 * 12月の2回目の提出までの間だけ使う（本人 12/11）。同じ週・同じ店に新しいフォームの申請もあれば、新しいフォームを使う。
 * 同じ答えは1件：行の位置＋名前で覚える（回答を編集すると同じ行が新しくなる）。前に入れた表と時刻＋名前が同じ行も同じ答え
 */
final class OldTravel
{
    public const SOURCE = \App\Expense\Claims::OLD;

    public static function looks(array $header): bool
    {
        $h = array_flip($header);
        return isset($h['名前（漢字）'], $h['交通費総合計金額'], $h['稼働開始日']);
    }

    /** @return array{rows:int, changed:int, unlinked:int, notes:list<string>, from:?string, to:?string} */
    public static function import(array $t): array
    {
        $col = [];
        foreach ($t['header'] as $i => $name) {
            if ($name !== '' && !isset($col[$name])) {
                $col[$name] = $i;
            }
        }
        $n = $changed = $unlinked = 0;
        $notes = [];
        $from = $to = null;
        foreach ($t['rows'] as $i => $r) {
            $c = $r['cells'];
            $get = static fn(string $k): string => isset($col[$k]) ? Text::trim((string) ($c[$col[$k]] ?? '')) : '';
            $name = $get('名前（漢字）');
            $start = F::date($get('稼働開始日'));
            if ($name === '' && $start === null) {
                continue;
            }
            $at = FormSheet::time($get('タイムスタンプ'));
            if ($name === '' || $start === null || $at === null) {
                $notes[] = $r['line'] . '行目：名前・稼働開始日・タイムスタンプのどれかが読めない（入れていない）';
                continue;
            }
            $store = $get('稼働店舗');
            $railOne = F::int($get('交通費金額（電車）片道'));
            $busOne = F::int($get('交通費金額（バス）片道'));
            $hotel = in_array($get('ホテル利用'), ['有り', 'あり', '有'], true);
            $answers = array_filter([
                '名前' => $name,
                '案件先' => str_contains($get('案件先'), 'フロンチャー') ? 'フロンチャー' : $get('案件先'),
                '稼働店舗' => $store,
                F::OTHER_STORE => $get('店舗名（上の質問その他の方のみ）'),
                '稼働開始日' => $start,
                '稼働終了日' => F::date($get('稼働終了日')) ?? $start,
                '起点（自宅の最寄り駅）' => $get('出発駅（電車）') ?: $get('出発駅（バス）'),
                '終点（店の最寄り駅）' => $get('店舗最寄り駅（電車）') ?: $get('店舗最寄り駅（バス）'),
                '片道の運賃（電車＋バス）' => $railOne === null && $busOne === null ? '' : (string) (($railOne ?? 0) + ($busOne ?? 0)),
                '電車の合計' => (string) (F::int($get('交通費集計金額（電車）')) ?? ''),
                'バスの合計' => (string) (F::int($get('交通費集計金額（バス）')) ?? ''),
                'ホテルに泊まりましたか' => $hotel ? '泊まった' : '泊まっていない',
                'ホテルの最寄り駅' => $hotel ? ($get('ホテル最寄り駅（電車）') ?: $get('ホテル最寄り駅（バス）')) : '',
                'ホテルと店の間の片道運賃' => $hotel ? $get('ホテル最寄りからの交通費') : '',
                '交通費総合計金額' => $get('交通費総合計金額'),
                '取得元' => self::SOURCE,
            ], fn($v) => $v !== '');
            $rid = 'old:' . ($i + 1) . ':' . substr(sha1(\App\People\Ledger::key($name)), 0, 12);
            try {
                $res = FormInbox::accept(['form' => 'travel', 'response_id' => $rid, 'email' => $get('メールアドレス'), 'submitted_at' => $at, 'answers' => $answers]);
            } catch (FormRejected $e) {
                $notes[] = $r['line'] . '行目：' . $e->getMessage();
                continue;
            }
            $n++;
            $changed += $res['changed'] ? 1 : 0;
            $unlinked += $res['person_id'] === null && !in_array($res['reason'], ['older', 'same'], true) ? 1 : 0;
            $from = $from === null || $start < $from ? $start : $from;
            $to = $to === null || $start > $to ? $start : $to;
        }
        return ['rows' => $n, 'changed' => $changed, 'unlinked' => $unlinked, 'notes' => $notes, 'from' => $from, 'to' => $to];
    }
}
