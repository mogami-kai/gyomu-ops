<?php
declare(strict_types=1);

namespace App\Util;

/**
 * フォームの答えの表を CSV で保存した物を、1件ずつ読む。BOM・Shift_JIS を読み、引用符の中の改行は1件の中の改行として読む。
 * 行の番号は、その1件が始まるファイルの行(見出しが1行目)
 */
final class CsvRecords
{
    /** @return array{header: list<string>, rows: list<array{line:int, cells:list<string>}>} */
    public static function read(string $csv): array
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        } elseif (!mb_check_encoding($csv, 'UTF-8')) {
            $csv = (string) mb_convert_encoding($csv, 'UTF-8', 'SJIS-win');
        }
        $csv = str_replace(["\r\n", "\r"], "\n", $csv);
        $fh = fopen('php://memory', 'r+');
        fwrite($fh, $csv);
        rewind($fh);
        $rows = [];
        $line = 1;
        $pos = 0;
        while (($r = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $next = (int) ftell($fh);
            $rows[] = ['line' => $line, 'cells' => array_map(fn($c): string => (string) $c, $r)];
            $line += substr_count($csv, "\n", $pos, max(0, $next - $pos));
            $pos = $next;
        }
        fclose($fh);
        $header = $rows === [] ? [] : array_shift($rows)['cells'];
        return ['header' => $header, 'rows' => $rows];
    }
}
