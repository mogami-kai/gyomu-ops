<?php
declare(strict_types=1);

namespace App\Util;

/**
 * .xlsx の表を行の並びとして読む(読むだけ)。表の XML だけを開き、貼られた写真などは読まない。
 * 式のセルは保存されている値を読む。エラーのセル(#VALUE! など)は空にする。
 * 日付・時刻の書式のセルは「2026/12/05」「2026/12/05 10:23:45」の字にする(CSV で書き出したときと同じ形)
 */
final class XlsxSheet
{
    private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * @return array<string, list<array{line:int, cells:list<string>}>> シートの名前 => 行(line はシートの行の番号)
     */
    public static function read(string $path): array
    {
        $z = new \ZipArchive();
        if ($z->open($path, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('xlsx を開けません');
        }
        try {
            $strings = self::strings($z);
            $dates = self::dateStyles($z);
            $wb = self::xml($z, 'xl/workbook.xml');
            $rels = self::xml($z, 'xl/_rels/workbook.xml.rels');
            if ($wb === null || $rels === null) {
                throw new \RuntimeException('xlsx の中身が読めません');
            }
            $targets = [];
            foreach ($rels->Relationship as $r) {
                $targets[(string) $r['Id']] = (string) $r['Target'];
            }
            $out = [];
            foreach ($wb->sheets->sheet as $s) {
                $target = $targets[(string) $s->attributes(self::NS_REL)['id']] ?? null;
                if ($target === null) {
                    continue;
                }
                $sheet = self::xml($z, str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target);
                if ($sheet !== null) {
                    $out[(string) $s['name']] = self::rows($sheet, $strings, $dates);
                }
            }
            return $out;
        } finally {
            $z->close();
        }
    }

    /** @return list<array{line:int, cells:list<string>}> */
    private static function rows(\SimpleXMLElement $sheet, array $strings, array $dates): array
    {
        $rows = [];
        foreach ($sheet->sheetData->row ?? [] as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $col = self::col((string) $c['r']);
                if ($col === null) {
                    $col = count($cells);
                }
                $cells[$col] = self::value($c, $strings, $dates);
            }
            if ($cells === []) {
                continue;
            }
            $line = [];
            for ($i = 0, $n = max(array_keys($cells)); $i <= $n; $i++) {
                $line[] = $cells[$i] ?? '';
            }
            $rows[] = ['line' => (int) $row['r'], 'cells' => $line];
        }
        return $rows;
    }

    private static function value(\SimpleXMLElement $c, array $strings, array $dates): string
    {
        $t = (string) $c['t'];
        $v = (string) $c->v;
        if (($t === '' || $t === 'n') && is_numeric($v) && isset($dates[(int) $c['s']]) && (float) $v > 0) {
            return self::serial((float) $v);
        }
        return match ($t) {
            's' => $strings[(int) $v] ?? '',
            'inlineStr' => self::text($c->is),
            'e' => '',
            'b' => $v === '1' ? 'TRUE' : 'FALSE',
            default => is_numeric($v) && (float) $v === floor((float) $v) && abs((float) $v) < 1e15 ? (string) (int) $v : $v,
        };
    }

    /** Excel の日付の数(1900 年始まり)→ 2026/12/05、時刻があれば 2026/12/05 10:23:45 */
    public static function serial(float $v): string
    {
        $sec = (int) round($v * 86400);
        $day = intdiv($sec, 86400);
        $rest = $sec - $day * 86400;
        $d = (new \DateTimeImmutable('1899-12-30', new \DateTimeZone('UTC')))->modify("+{$day} day");
        return $rest === 0 ? $d->format('Y/m/d') : $d->format('Y/m/d') . ' ' . gmdate('H:i:s', $rest);
    }

    /** 日付・時刻の書式の番号(styles の cellXfs の順) @return array<int, true> */
    private static function dateStyles(\ZipArchive $z): array
    {
        $x = self::xml($z, 'xl/styles.xml');
        if ($x === null) {
            return [];
        }
        $custom = [];
        foreach ($x->numFmts->numFmt ?? [] as $f) {
            $code = (string) preg_replace('/"[^"]*"|\\\\.|\[[^\]]*\]/u', '', (string) $f['formatCode']);
            if (preg_match('/[ymdhs]/i', $code) === 1) {
                $custom[(int) $f['numFmtId']] = true;
            }
        }
        $out = [];
        $i = 0;
        foreach ($x->cellXfs->xf ?? [] as $xf) {
            $id = (int) $xf['numFmtId'];
            if (($id >= 14 && $id <= 22) || ($id >= 45 && $id <= 47) || ($id >= 27 && $id <= 36) || ($id >= 50 && $id <= 58) || isset($custom[$id])) {
                $out[$i] = true;
            }
            $i++;
        }
        return $out;
    }

    /** "AB12" の列の番号(0 から)。読めなければ null */
    private static function col(string $ref): ?int
    {
        if (preg_match('/^([A-Z]{1,3})\d+$/', $ref, $m) !== 1) {
            return null;
        }
        $n = 0;
        foreach (str_split($m[1]) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }
        return $n - 1;
    }

    /** @return list<string> */
    private static function strings(\ZipArchive $z): array
    {
        $x = self::xml($z, 'xl/sharedStrings.xml');
        if ($x === null) {
            return [];
        }
        $out = [];
        foreach ($x->si as $si) {
            $out[] = self::text($si);
        }
        return $out;
    }

    private static function text(?\SimpleXMLElement $e): string
    {
        if ($e === null) {
            return '';
        }
        $t = isset($e->t) ? (string) $e->t : '';
        foreach ($e->r ?? [] as $r) {
            $t .= (string) $r->t;
        }
        return $t;
    }

    private static function xml(\ZipArchive $z, string $name): ?\SimpleXMLElement
    {
        $s = $z->getFromName($name);
        if ($s === false || $s === '') {
            return null;
        }
        $x = simplexml_load_string($s, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        return $x === false ? null : $x;
    }
}
