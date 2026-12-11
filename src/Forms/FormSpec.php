<?php
declare(strict_types=1);

namespace App\Forms;

/** 6つのフォーム（frontier-expense/forms/make_forms.gs と同じ質問の名前） */
final class FormSpec
{
    public const FORMS = [
        'travel' => ['label' => '交通費・宿泊費', 'name' => '名前'],
        'receipt' => ['label' => '領収書', 'name' => '誰の分か（名前）'],
        'invoice' => ['label' => '請求書', 'name' => '請求する人・会社の名前'],
        'shift' => ['label' => 'シフト提出', 'name' => '名前'],
        'roster' => ['label' => '名簿', 'name' => '名前'],
        'partner' => ['label' => 'パートナー領収書', 'name' => null],
    ];

    public const OTHER_STORE = '店舗名（「その他」を選んだ人だけ）';

    public static function valid(string $form): bool
    {
        return isset(self::FORMS[$form]);
    }

    public static function label(string $form): string
    {
        return self::FORMS[$form]['label'] ?? $form;
    }

    /** 何人分かまとめた領収書の「誰の分か」：「、」や改行で区切った名前（・ は外国の名前にあるので区切らない） @return list<string> */
    public static function names(string $raw): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\r\n、,，\/／]+/u', $raw) ?: []), fn($x) => $x !== ''));
    }

    /** 答えから、その答えの人の名前（パートナー会社の領収書は人ではないので空） */
    public static function nameOf(string $form, array $answers): string
    {
        $q = self::FORMS[$form]['name'] ?? null;
        return $q === null ? '' : self::text($answers[$q] ?? '');
    }

    /** 店：一覧で選んだ店。「その他」なら下に書いた店名 */
    public static function storeOf(array $answers): string
    {
        $s = self::text($answers['稼働店舗'] ?? '');
        return $s === 'その他' ? self::text($answers[self::OTHER_STORE] ?? '') : $s;
    }

    public static function text(mixed $v): string
    {
        if (is_array($v)) {
            return trim(implode("\n", array_map(fn($x): string => is_scalar($x) ? (string) $x : '', $v)));
        }
        return trim(is_scalar($v) ? (string) $v : '');
    }

    /** 数の答え（数字だけ・全角も可）。空・読めなければ null */
    public static function int(mixed $v): ?int
    {
        $s = (string) preg_replace('/[,，円¥\s]/u', '', \Normalizer::normalize(self::text($v), \Normalizer::FORM_KC) ?: '');
        return preg_match('/^-?\d{1,9}$/', $s) ? (int) $s : null;
    }

    /** 日付の答え（2026-12-03 / 2026/12/3）→ Y-m-d。読めなければ null */
    public static function date(mixed $v): ?string
    {
        $s = \Normalizer::normalize(self::text($v), \Normalizer::FORM_KC) ?: '';
        if (preg_match('#^(\d{4})[-/](\d{1,2})[-/](\d{1,2})#', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        }
        return null;
    }
}
