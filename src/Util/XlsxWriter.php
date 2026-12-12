<?php
declare(strict_types=1);

namespace App\Util;

/** 1シートの Excel を書く（見出し1行・数の列は桁区切り・見出しを固定・絞り込みつき） */
final class XlsxWriter
{
    /**
     * @param list<string> $head
     * @param list<list<string|int|null>> $rows
     * @param list<int> $widths 列の幅（文字数）
     */
    public static function write(string $path, string $sheet, array $head, array $rows, array $widths = []): void
    {
        $esc = static fn(string $s): string => htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? '', ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $col = static function (int $i): string {
            $s = '';
            for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
                $s = chr(65 + ($i - 1) % 26) . $s;
            }
            return $s;
        };
        $cell = static function (int $c, int $r, $v, bool $bold) use ($esc, $col): string {
            $ref = $col($c) . $r;
            if ($v === null || $v === '') {
                return $bold ? "<c r=\"{$ref}\" s=\"1\"/>" : '';
            }
            if (is_int($v)) {
                return "<c r=\"{$ref}\" s=\"2\"><v>{$v}</v></c>";
            }
            if (!$bold && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v)) {
                $n = intdiv((int) (new \DateTimeImmutable((string) $v, new \DateTimeZone('UTC')))->format('U') + 2209161600, 86400);
                return "<c r=\"{$ref}\" s=\"3\"><v>{$n}</v></c>";
            }
            return "<c r=\"{$ref}\" t=\"inlineStr\"" . ($bold ? ' s="1"' : '') . "><is><t xml:space=\"preserve\">{$esc((string) $v)}</t></is></c>";
        };
        $xml = '';
        foreach (array_merge([$head], $rows) as $i => $row) {
            $xml .= '<row r="' . ($i + 1) . '">';
            foreach (array_values($row) as $c => $v) {
                $xml .= $cell($c, $i + 1, $v, $i === 0);
            }
            $xml .= '</row>';
        }
        $last = $col(max(0, count($head) - 1)) . (count($rows) + 1);
        $cols = '';
        foreach ($widths as $i => $w) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $w . '" customWidth="1"/>';
        }
        $ns = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?><workbook {$ns}><sheets><sheet name=\"{$esc(mb_substr($sheet, 0, 31))}\" sheetId=\"1\" r:id=\"rId1\"/></sheets><definedNames><definedName name=\"_xlnm._FilterDatabase\" localSheetId=\"0\" hidden=\"1\">'{$esc(mb_substr($sheet, 0, 31))}'!\$A\$1:\$" . preg_replace('/(\d+)$/', '\$$1', $last) . '</definedName></definedNames></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
            'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Yu Gothic"/></font><font><b/><sz val="11"/><name val="Yu Gothic"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF2F4F7"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="14" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>',
            'xl/worksheets/sheet1.xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?><worksheet {$ns}><sheetViews><sheetView workbookViewId=\"0\"><pane ySplit=\"1\" topLeftCell=\"A2\" activePane=\"bottomLeft\" state=\"frozen\"/></sheetView></sheetViews>"
                . ($cols !== '' ? "<cols>{$cols}</cols>" : '') . "<sheetData>{$xml}</sheetData><autoFilter ref=\"A1:{$last}\"/></worksheet>",
        ];
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Excel ファイルを作成できません');
        }
        foreach ($files as $name => $body) {
            $zip->addFromString($name, $body);
        }
        $zip->close();
    }
}
