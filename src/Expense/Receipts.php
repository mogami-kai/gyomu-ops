<?php
declare(strict_types=1);

namespace App\Expense;

use App\Db;
use App\Forms\FormSpec;

/** 申請の行ごとの領収書の写真：本人の「領収書の提出」と、パートナー会社の領収書（店・日・名前が合う物） */
final class Receipts
{
    /** @return array<string, list<array{id:int, name:string, path:string, kind:string, amount:?int, date:string, partner:bool}>> 行の key ごと */
    public static function forLines(array $lines): array
    {
        $own = [];
        $partner = null;
        $group = null;
        $out = [];
        foreach ($lines as $l) {
            $from = date('Y-m-d', strtotime($l['start'] . ' -1 day'));
            $store = Store::key($l['store']);
            if ($l['person_id'] !== null) {
                $own[$l['person_id']] ??= Db::all(
                    "SELECT ff.id, ff.name, ff.path, ff.sha256, r.answers FROM form_files ff JOIN form_responses r ON r.id = ff.response_pk WHERE r.form = 'receipt' AND r.person_id = ? ORDER BY ff.id",
                    [$l['person_id']]
                );
                foreach ($own[$l['person_id']] as $r) {
                    $a = json_decode((string) $r['answers'], true) ?: [];
                    $s = FormSpec::storeOf($a);
                    $d = FormSpec::date($a['利用した日'] ?? '');
                    if ($d !== null && $d >= $from && $d <= $l['end'] && ($s === '' || Store::key($s) === $store)) {
                        $out[$l['key']][] = self::item($r, $a, $d, false);
                    }
                }
            }
            $group ??= array_values(array_filter(
                Db::all("SELECT ff.id, ff.name, ff.path, ff.sha256, r.answers FROM form_files ff JOIN form_responses r ON r.id = ff.response_pk WHERE r.form = 'receipt' AND r.person_id IS NULL ORDER BY ff.id"),
                fn($r) => count(FormSpec::names(FormSpec::text((json_decode((string) $r['answers'], true) ?: [])['誰の分か（名前）'] ?? ''))) > 1
            ));
            foreach ($l['person_id'] !== null ? $group : [] as $r) {
                $a = json_decode((string) $r['answers'], true) ?: [];
                $names = FormSpec::names(FormSpec::text($a['誰の分か（名前）'] ?? ''));
                $s = FormSpec::storeOf($a);
                $d = FormSpec::date($a['利用した日'] ?? '');
                if ($d !== null && $d >= $from && $d <= $l['end'] && ($s === '' || Store::key($s) === $store)
                    && in_array($l['person_id'], array_map(fn($n) => \App\People\Ledger::byName($n), $names), true)) {
                    $out[$l['key']][] = self::item($r, $a, $d, false, count($names));
                }
            }
            $partner ??= Db::all("SELECT ff.id, ff.name, ff.path, ff.sha256, r.answers FROM form_files ff JOIN form_responses r ON r.id = ff.response_pk WHERE r.form = 'partner' ORDER BY ff.id");
            $me = preg_replace('/[\s\x{3000}]+/u', '', $l['name']);
            foreach ($partner as $r) {
                $a = json_decode((string) $r['answers'], true) ?: [];
                $d = FormSpec::date($a['利用した日'] ?? '');
                $who = preg_replace('/[\s\x{3000}]+/u', '', FormSpec::text($a['泊まった人の名前（全員）'] ?? ''));
                if ($d !== null && $d >= $from && $d <= $l['end'] && Store::key(FormSpec::storeOf($a)) === $store && $me !== '' && str_contains((string) $who, (string) $me)) {
                    $out[$l['key']][] = self::item($r, $a, $d, true);
                }
            }
        }
        return $out;
    }

    /** 写真の長い辺がこれより小さいと、先方が字を読めないかもしれない */
    public const MIN_SIDE = 800;

    private static function item(array $r, array $a, string $d, bool $partner, int $people = 1): array
    {
        $file = rtrim((string) \App\Config::get('storage_dir'), '/') . '/' . $r['path'];
        $size = preg_match('/\.(jpe?g|png|gif|webp)$/i', (string) $r['path']) && is_file($file) ? @getimagesize($file) : false;
        $people = $partner ? count(array_filter(preg_split('/[\r\n、,，・]+/u', FormSpec::text($a['泊まった人の名前（全員）'] ?? '')) ?: [], fn($x) => trim($x) !== '')) : $people;
        // 1月からの領収書のフォームは、パートナー会社の分も同じフォームで「払った人」を聞く
        $paid = $partner ? 'partner' : self::paid(FormSpec::text($a['払った人'] ?? ''));
        return [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'path' => (string) $r['path'], 'sha' => (string) ($r['sha256'] ?? ''), 'date' => $d, 'partner' => $paid === 'partner', 'people' => max(1, $people),
            'paid' => $paid, 'hotel' => FormSpec::text($a['ホテル名（ホテルのときだけ）'] ?? ''),
            'kind' => FormSpec::text($a['種類'] ?? $a['用途'] ?? ''), 'amount' => FormSpec::int($a['金額（税込）'] ?? ''),
            'line' => FormSpec::text($a['取得元'] ?? '') === 'LINE',
            'small' => $size !== false && max($size[0], $size[1]) < self::MIN_SIDE,
        ];
    }

    /** 「払った人」の答え → 宿の支払区分（person / company / partner）。答えが無ければ '' */
    public static function paid(string $answer): string
    {
        return match (true) {
            str_starts_with($answer, 'パートナー') => 'partner',
            str_starts_with($answer, 'TRENDLINKS') => 'company',
            str_starts_with($answer, '自分') => 'person',
            default => '',
        };
    }

    /** 領収書の種類 → 申請のどの欄か */
    public static function field(string $kind): ?string
    {
        return match ($kind) {
            'ホテル' => 'hotel_amt',
            'タクシー' => 'taxi',
            '新幹線・特急', '有料道路', '駐車場' => 'express',
            default => null,
        };
    }

    /** 有料道路・駐車場（r6 では特急と別の列） */
    public static function toll(string $kind): bool
    {
        return in_array($kind, ['有料道路', '駐車場'], true);
    }
}
