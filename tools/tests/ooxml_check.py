"""Excel が「修復しますか」と聞く原因になりやすい所を、zip と XML で見る（読むだけ）。
選択中のシートが2枚以上だとグループになり、両方に書き込まれる（r6 で実際にあった）"""
import glob
import posixpath
import re
import sys
import zipfile
from lxml import etree

NS = {'m': 'http://schemas.openxmlformats.org/spreadsheetml/2006/main',
      'r': 'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
      'pr': 'http://schemas.openxmlformats.org/package/2006/relationships',
      'ct': 'http://schemas.openxmlformats.org/package/2006/content-types'}


def col(ref):
    m = re.match(r'([A-Z]+)(\d+)', ref)
    n = 0
    for ch in m.group(1):
        n = n * 26 + ord(ch) - 64
    return n, int(m.group(2))


def rels_of(z, part):
    d, b = posixpath.split(part)
    rp = posixpath.join(d, '_rels', b + '.rels')
    if rp not in z.namelist():
        return {}
    x = etree.fromstring(z.read(rp))
    out = {}
    for r in x.findall('pr:Relationship', NS):
        if r.get('TargetMode') == 'External':
            continue
        t = r.get('Target')
        t = t[1:] if t.startswith('/') else posixpath.normpath(posixpath.join(d, t))
        out[r.get('Id')] = (t, r.get('Type').rsplit('/', 1)[-1])
    return out


def check(path):
    bad = []
    z = zipfile.ZipFile(path)
    names = z.namelist()
    if len(names) != len(set(names)):
        bad.append('zip に同じ名前の部品が2つある')
    xml = {}
    for n in names:
        if n.endswith('.xml') or n.endswith('.rels') or n.endswith('.vml'):
            try:
                xml[n] = etree.fromstring(z.read(n))
            except Exception as e:
                bad.append(f'{n} が XML として読めない: {e}')
    ct = xml['[Content_Types].xml']
    defaults = {d.get('Extension').lower() for d in ct.findall('ct:Default', NS)}
    overrides = {o.get('PartName').lstrip('/') for o in ct.findall('ct:Override', NS)}
    for o in overrides:
        if o not in names:
            bad.append(f'Content_Types に有るのに部品が無い: {o}')
    for n in names:
        if n.endswith('/'):
            continue
        if n not in overrides and n.rsplit('.', 1)[-1].lower() not in defaults:
            bad.append(f'Content_Types に型が無い部品: {n}')
    for n in names:
        if n.endswith('.rels'):
            d = posixpath.dirname(posixpath.dirname(n))
            src = posixpath.join(d, posixpath.basename(n)[:-5])
            for rid, (t, typ) in rels_of(z, src).items():
                if t not in names:
                    bad.append(f'{n} {rid} の先が無い: {t}')
    wb = xml['xl/workbook.xml']
    wrels = rels_of(z, 'xl/workbook.xml')
    sheets = wb.findall('m:sheets/m:sheet', NS)
    sheet_part = {s.get('name'): wrels[s.get('{%s}id' % NS['r'])][0] for s in sheets}
    bv = wb.find('m:bookViews/m:workbookView', NS)
    active = int(bv.get('activeTab', '0')) if bv is not None else 0
    first = int(bv.get('firstSheet', '0')) if bv is not None else 0
    if active >= len(sheets):
        return '?', [x.get('name') for x in sheets], bad + ['activeTab がシートの数を超える']
    if sheets[active].get('state') in ('hidden', 'veryHidden'):
        bad.append('開くシートが隠しシート')
    if first > active:
        bad.append('firstSheet が activeTab より後ろ')
    selected = []
    sst = xml.get('xl/sharedStrings.xml')
    nsst = len(sst.findall('m:si', NS)) if sst is not None else 0
    if sst is not None and sst.get('uniqueCount') and int(sst.get('uniqueCount')) != nsst:
        bad.append(f'sharedStrings の uniqueCount {sst.get("uniqueCount")} と実数 {nsst} が違う')
    has_f = {}
    for name, part in sheet_part.items():
        x = xml[part]
        for v in x.findall('m:sheetViews/m:sheetView', NS):
            if v.get('tabSelected') in ('1', 'true'):
                selected.append(name)
        seen = set()
        last_r = 0
        for row in x.findall('m:sheetData/m:row', NS):
            r = int(row.get('r'))
            if r <= last_r:
                bad.append(f'{name}: 行 {r} の順が前後している')
            last_r = r
            last_c = 0
            for c in row.findall('m:c', NS):
                cc, rr = col(c.get('r'))
                if rr != r:
                    bad.append(f'{name}: {c.get("r")} が行 {r} の中にある')
                if cc <= last_c:
                    bad.append(f'{name}: {c.get("r")} の列の順が前後している')
                last_c = cc
                if c.get('r') in seen:
                    bad.append(f'{name}: {c.get("r")} が2つある')
                seen.add(c.get('r'))
                if c.get('t') == 's':
                    v = c.find('m:v', NS)
                    if v is None or not v.text or int(v.text) >= nsst:
                        bad.append(f'{name}: {c.get("r")} の共有文字の番号が範囲外')
                if c.find('m:f', NS) is not None:
                    has_f[(name, c.get('r'))] = True
                if c.get('t') == 'n' or c.get('t') is None:
                    v = c.find('m:v', NS)
                    if v is not None and v.text is not None:
                        try:
                            float(v.text)
                        except ValueError:
                            bad.append(f'{name}: {c.get("r")} 数の型なのに数でない値 {v.text!r}')
        boxes = []
        for mc in x.findall('m:mergeCells/m:mergeCell', NS):
            a, b = mc.get('ref').split(':')
            (c1, r1), (c2, r2) = col(a), col(b)
            for (d1, s1, d2, s2) in boxes:
                if not (c2 < d1 or d2 < c1 or r2 < s1 or s2 < r1):
                    bad.append(f'{name}: 結合 {mc.get("ref")} がほかの結合と重なる')
                    break
            boxes.append((c1, r1, c2, r2))
        mcs = x.find('m:mergeCells', NS)
        if mcs is not None and mcs.get('count') and int(mcs.get('count')) != len(boxes):
            bad.append(f'{name}: mergeCells の count が実数と違う')
    if len(selected) > 1 or (selected and selected[0] != sheets[active].get('name')):
        bad.append(f'選択中のシート {selected} と開くシート {sheets[active].get("name")} が合わない')
    cc = xml.get('xl/calcChain.xml')
    if cc is not None:
        ids = [s.get('sheetId') for s in sheets]
        by_id = {s.get('sheetId'): s.get('name') for s in sheets}
        cur = None
        for c in cc.findall('m:c', NS):
            cur = c.get('i', cur)
            nm = by_id.get(cur) if cur in by_id else (sheets[int(cur) - 1].get('name') if cur and int(cur) <= len(sheets) else None)
            if (nm, c.get('r')) not in has_f:
                bad.append(f'calcChain に式の無いセル {nm}!{c.get("r")}')
                break
    names_ok = {s.get('name') for s in sheets}
    for dn in wb.findall('m:definedNames/m:definedName', NS):
        for ref in re.findall(r"'?([^'!=,]+?)'?!", dn.text or ''):
            if ref not in names_ok and ref != '#REF':
                bad.append(f'名前の定義 {dn.get("name")} が無いシート {ref} を指す')
    return sheets[active].get('name'), [s.get('name') for s in sheets], bad


if __name__ == '__main__':
    for d in sys.argv[1:]:
        for p in sorted(glob.glob(d.rstrip('/') + '/*.xls[xm]')):
            act, names, bad = check(p)
            print(('OK  ' if not bad else 'NG  ') + posixpath.basename(p), '| 開く:', act)
            for b in bad[:15]:
                print('    -', b)
