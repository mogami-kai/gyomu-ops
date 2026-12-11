#!/usr/bin/env python3
"""首都圏の「交通費等内訳書（イベント○月）」を、週×人の行の CSV から作る。

ひな形（先方の【フォーマット】）の zip の中の XML を直して書く（図形を消さないため openpyxl で保存しない）。
式は残し、式の結果の値も入れる。開いたときに Excel が計算し直す。

入力 CSV の見出し：週,開始日,終了日,屋号,店舗,起点,終点,鉄道運賃,バス運賃,タクシー,宿泊費,スタッフ名,移動時間,宿泊有無
  金額は 数字 か「=1000+2000」（足し算の式）。開始日・終了日は日にち（3）か日付（2026-09-03）。
"""
import argparse
import collections
import csv
import datetime
import decimal
import html
import io
import os
import re
import sys
import uuid
import zipfile

from lxml import etree

import make_week as mw
from make_week import q, NS_R, NS_XR

TEMPLATE = os.environ.get('TPL_SHUTOKEN_MONTH') or (
    mw.LS + '/store/attachments/a6ee151993d2/8e8c096c43f4c52e.xlsx')
SHEET = '交通費等内訳書'
FIRST, LAST = 7, 156
HOTEL_CAP = 12000
COLS = ('週', '開始日', '終了日', '屋号', '店舗', '起点', '終点', '鉄道運賃',
        'バス運賃', 'タクシー', '宿泊費', 'スタッフ名', '移動時間', '宿泊有無')
INPUT_COLS = 'BCDFGHIJKLMPQR'
MONEY = {'J': '鉄道運賃', 'K': 'バス運賃', 'L': 'タクシー', 'M': '宿泊費'}


def xround(x):
    return int(decimal.Decimal(str(x)).quantize(decimal.Decimal('1'),
                                                rounding=decimal.ROUND_HALF_UP))


class Run:
    def __init__(self):
        self.stop, self.check, self.info = [], [], []


def money(s, where, run):
    """数字か「=a+b」→（書く値, 値）。読めなければ止める"""
    s = (s or '').strip().replace(',', '').replace('，', '')
    if s == '':
        return None, 0
    t = s[1:] if s.startswith('=') else s
    t = t.translate(str.maketrans('０１２３４５６７８９＋', '0123456789+'))
    if re.fullmatch(r'\d+', t):
        return int(t), int(t)
    if re.fullmatch(r'\d+(\+\d+)+', t):
        return '=' + t, sum(int(x) for x in t.split('+'))
    run.stop.append('%s：金額「%s」が数字でも足し算でもない' % (where, s))
    return None, 0


def day_of(s, where, run):
    s = (s or '').strip()
    m = re.fullmatch(r'(\d{4})[-/](\d{1,2})[-/](\d{1,2})', s)
    if m:
        return int(m.group(3))
    if re.fullmatch(r'\d{1,2}', s):
        return int(s)
    run.stop.append('%s：日「%s」が読めない' % (where, s))
    return None


def read_rows(path, run):
    raw = open(path, 'rb').read()
    text = raw.decode('utf-8-sig')
    rd = csv.DictReader(io.StringIO(text, newline=''))
    miss = [c for c in COLS if c not in (rd.fieldnames or [])]
    if miss:
        sys.exit('見出しが足りない：' + '・'.join(miss))
    rows = []
    for i, r in enumerate(rd, start=2):
        r = {k: (v or '').strip() for k, v in r.items() if k}
        if not any(r.values()):
            continue
        where = '%d行目 %s %s' % (i, r['週'], r['スタッフ名'] or '（名前なし）')
        x = {'B': r['週'], 'F': r['屋号'], 'G': r['店舗'], 'H': r['起点'],
             'I': r['終点'], 'P': r['スタッフ名'], 'Q': r['移動時間'],
             'R': r['宿泊有無']}
        x['C'] = day_of(r['開始日'], where, run)
        x['D'] = day_of(r['終了日'], where, run)
        vals = {}
        for col, name in MONEY.items():
            x[col], vals[col] = money(r[name], where + ' ' + name, run)
        x['_v'] = vals
        for col, name in (('B', '週'), ('G', '店舗'), ('H', '起点'),
                          ('I', '終点'), ('P', 'スタッフ名')):
            if not x[col]:
                run.stop.append('%s：%s が空' % (where, name))
        if x['R'] not in ('有り', '無し'):
            run.stop.append('%s：宿泊有無は「有り」か「無し」（今は「%s」）' % (where, x['R']))
        if x['J'] is None:
            run.stop.append('%s：鉄道運賃が空（0円なら 0）' % where)
        if x['R'] == '有り' and not vals['M']:
            run.check.append('%s：宿泊有りなのに宿泊費が空' % where)
        if x['R'] == '無し' and vals['M']:
            run.stop.append('%s：宿泊無しなのに宿泊費がある' % where)
        if x['C'] and x['D'] and x['D'] < x['C']:
            run.stop.append('%s：終了日が開始日より前（月をまたぐときは月ごとに分ける）' % where)
        q_ = x['Q']
        if x['R'] == '有り' and q_:
            mm = re.match(r'([\d.]+)', q_)
            if mm and float(mm.group(1)) < 2:
                run.check.append('%s：移動時間 %s で宿泊有り（2時間以上が決まり）' % (where, q_))
        rows.append(x)
    if len(rows) > LAST - FIRST + 1:
        run.stop.append('%d行あり、ひな形の %d行に入らない' % (len(rows), LAST - FIRST + 1))
    names = collections.defaultdict(set)
    for x in rows:
        names[re.sub(r'\s+', '', x['P'])[:2]].add(x['P'])
    return rows


def fill(xml, rows):
    root = etree.fromstring(xml)
    root.set(q('uid', NS_XR), '{%s}' % str(uuid.uuid4()).upper())
    sd = root.find(q('sheetData'))
    idx = {c.get('r'): c for c in sd.iter(q('c'))}

    def cell(ref):
        return mw.cell_of(sd, idx, ref)

    def put(ref, val):
        c = cell(ref)
        for ch in list(c):
            c.remove(ch)
        c.attrib.pop('t', None)
        if val is None or val == '':
            return
        if isinstance(val, str) and val.startswith('='):
            etree.SubElement(c, q('f')).text = val[1:]
        elif isinstance(val, (int, float)):
            etree.SubElement(c, q('v')).text = mw.numtxt(val)
        else:
            c.set('t', 'inlineStr')
            is_ = etree.SubElement(c, q('is'))
            etree.SubElement(is_, q('t')).text = str(val)

    def cache(ref, v):
        c = idx.get(ref)
        if c is None or c.find(q('f')) is None:
            return
        vv = c.find(q('v'))
        if vv is None:
            vv = etree.SubElement(c, q('v'))
        if isinstance(v, bool):
            c.set('t', 'b')
            vv.text = '1' if v else '0'
        elif isinstance(v, str):
            c.set('t', 'str')
            vv.text = v
        else:
            c.attrib.pop('t', None)
            vv.text = mw.numtxt(v)

    def cache_value(ref, v):
        c = idx.get(ref)
        if c is not None and c.find(q('f')) is not None:
            cache(ref, v)
        elif c is not None and v is not None and c.find(q('v')) is not None:
            pass

    sums = collections.Counter()
    aeon = 0
    for i in range(LAST - FIRST + 1):
        r = FIRST + i
        x = rows[i] if i < len(rows) else None
        for col in INPUT_COLS:
            put('%s%d' % (col, r), x[col] if x else None)
        v = x['_v'] if x else {}
        c_, d_ = (x['C'] or 0, x['D'] or 0) if x else (0, 0)
        e = d_ - c_ + 1
        n = sum(v.get(k, 0) for k in 'JKLM')
        o = xround(n / 1.1)
        t = xround(v.get('M', 0) / 1.1)
        u = t / e if e else ''
        cache('E%d' % r, e)
        cache('N%d' % r, n)
        cache('O%d' % r, o)
        cache('T%d' % r, t)
        cache('U%d' % r, u)
        if u == '':
            cache('V%d' % r, '#VALUE!')
            cache('W%d' % r, '#VALUE!')
        else:
            vv = HOTEL_CAP - u
            cache('V%d' % r, vv)
            cache('W%d' % r, 'NG' if vv < 0 else '-')
        for k in 'JKLM':
            sums[k] += v.get(k, 0)
        sums['N'] += n
        sums['O'] += o
        if x and x['F'] == 'イオン':
            aeon += o
    cache('O2', sums['N'])
    cache('O4', sums['O'])
    cache('O3', sums['N'] - sums['O'])
    cache('G2', aeon)
    cache('G3', sums['O'] - aeon)
    cache('G4', sums['O'])
    cache('H4', True)
    for pane in root.iter(q('pane')):
        pass
    return mw.tostr(root), sums


RECEIPT_SHEET = '領収書等貼付'
BOX_COLS, BOXES, BOX_ROWS = 6, 6, 31
COL_EMU, ROW_EMU, PAD = 619125, 165100, 0.06
COL_A_EMU = 142875
LONG_SIDE = 1600
NS_XDR = 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing'
NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main'


def read_receipts(path, run):
    """領収書.csv（週,週番号,店舗,ファイル）→ 貼る順の写真。1ページ1枠"""
    import make_receipts as mr
    out = []
    cache = os.path.join(os.path.dirname(os.path.abspath(path)), '_heic')
    with open(path, encoding='utf-8-sig', newline='') as f:
        for i, r in enumerate(csv.DictReader(f), start=2):
            r = {k: (v or '').strip() for k, v in r.items() if k}
            where = '領収書 %s %s' % (r.get('週', ''), r.get('店舗', ''))
            if not r.get('ファイル') or not os.path.exists(r['ファイル']):
                run.stop.append('%s：写真のファイルが見つからない（%s）' % (where, os.path.basename(r.get('ファイル', ''))))
                continue
            try:
                pages = mr.pages_of(r['ファイル'], cache)
            except Exception:
                run.stop.append('%s：写真を開けない（%s）' % (where, os.path.basename(r['ファイル'])))
                continue
            for im in pages:
                s = LONG_SIDE / max(im.size)
                if s < 1:
                    im = im.resize((max(round(im.width * s), 1), max(round(im.height * s), 1)))
                buf = io.BytesIO()
                im.convert('RGB').save(buf, 'JPEG', quality=85)
                out.append({'week': r.get('週', ''), 'n': r.get('週番号', ''), 'store': r.get('店舗', ''),
                            'data': buf.getvalue(), 'size': im.size})
    return out


def col_name(c):
    s = ''
    while c:
        c, m = divmod(c - 1, 26)
        s = chr(65 + m) + s
    return s


class Styles:
    """styles.xml に枠線と文字の形を足して、セルの書式番号を返す"""

    def __init__(self, xml):
        self.root = etree.fromstring(xml)
        self.fonts = self.root.find(q('fonts'))
        self.borders = self.root.find(q('borders'))
        self.xfs = self.root.find(q('cellXfs'))
        self.font_ids, self.border_ids, self.xf_ids = {}, {}, {}

    def _add(self, parent, el):
        parent.append(el)
        parent.set('count', str(len(parent)))
        return len(parent) - 1

    def font(self, size):
        if size not in self.font_ids:
            f = etree.Element(q('font'))
            etree.SubElement(f, q('b'))
            etree.SubElement(f, q('sz')).set('val', str(size))
            etree.SubElement(f, q('name')).set('val', 'ＭＳ Ｐゴシック')
            etree.SubElement(f, q('family')).set('val', '3')
            etree.SubElement(f, q('charset')).set('val', '128')
            self.font_ids[size] = self._add(self.fonts, f)
        return self.font_ids[size]

    def border(self, sides):
        key = ''.join(s for s in 'LRTB' if s in sides)
        if key not in self.border_ids:
            b = etree.Element(q('border'))
            for s, tag in (('L', 'left'), ('R', 'right'), ('T', 'top'), ('B', 'bottom')):
                e = etree.SubElement(b, q(tag))
                if s in sides:
                    e.set('style', 'medium')
                    etree.SubElement(e, q('color')).set('indexed', '64')
            etree.SubElement(b, q('diagonal'))
            self.border_ids[key] = self._add(self.borders, b)
        return self.border_ids[key]

    def xf(self, sides, size=None):
        key = (''.join(s for s in 'LRTB' if s in sides), size)
        if key not in self.xf_ids:
            x = etree.Element(q('xf'))
            x.set('numFmtId', '0')
            x.set('fontId', str(self.font(size)) if size else '0')
            x.set('fillId', '0')
            x.set('borderId', str(self.border(sides)))
            x.set('xfId', '0')
            x.set('applyBorder', '1')
            if size:
                x.set('applyFont', '1')
                x.set('applyAlignment', '1')
                a = etree.SubElement(x, q('alignment'))
                a.set('horizontal', 'center')
                a.set('vertical', 'center')
                a.set('wrapText', '1')
            self.xf_ids[key] = self._add(self.xfs, x)
        return self.xf_ids[key]


def receipt_layout(items):
    """先方の 9月の貼り方：1枠＝横6列×縦31行、1段に6枠。店名は枠の上2行で、同じ店の枠をまたいで結合。
    週の見出し（2w など）は2週目から。1週目は見出しなし"""
    cells, merges, heights, boxes = {}, [], {1: 15}, []
    weeks = collections.OrderedDict()
    for it in items:
        weeks.setdefault((it['week'], it['n']), []).append(it)
    r = 2
    first = True
    for (wk, n), its in weeks.items():
        if not first:
            heights[r] = 13
            r += 1
        if not (first and n == '1'):
            merges.append((r, 2, r, 1 + BOXES * BOX_COLS))
            cells[(r, 2)] = ('%sw' % n if n else wk, 26)
            heights[r] = 40.5
            r += 1
        first = False
        for i in range(0, len(its), BOXES):
            band = its[i:i + BOXES]
            j = 0
            while j < len(band):
                k = j
                while k + 1 < len(band) and band[k + 1]['store'] == band[j]['store']:
                    k += 1
                c1, c2 = 2 + j * BOX_COLS, 1 + (k + 1) * BOX_COLS
                merges.append((r, c1, r + 1, c2))
                cells[(r, c1)] = (band[j]['store'], 12)
                j = k + 1
            for slot, it in enumerate(band):
                c1 = 2 + slot * BOX_COLS
                merges.append((r + 2, c1, r + 1 + BOX_ROWS, c1 + BOX_COLS - 1))
                boxes.append((r + 2, c1, it))
            for x in range(r, r + 2 + BOX_ROWS):
                heights[x] = 13
            r += 2 + BOX_ROWS
    return cells, merges, heights, boxes


def receipt_sheet(old_xml, styles, items):
    cells, merges, heights, boxes = receipt_layout(items)
    grid = {}
    for (r1, c1, r2, c2) in merges:
        for r in range(r1, r2 + 1):
            for c in range(c1, c2 + 1):
                if r in (r1, r2) or c in (c1, c2):
                    sides = set()
                    sides |= {'L'} if c == c1 else set()
                    sides |= {'R'} if c == c2 else set()
                    sides |= {'T'} if r == r1 else set()
                    sides |= {'B'} if r == r2 else set()
                    grid.setdefault((r, c), set()).update(sides)
    old = etree.fromstring(old_xml)
    ws = etree.Element(q('worksheet'), nsmap={None: mw.NS_M, 'r': NS_R})
    last = max(heights) if heights else 1
    etree.SubElement(ws, q('dimension')).set('ref', 'A1:%s%d' % (col_name(1 + BOXES * BOX_COLS), last))
    sv = etree.SubElement(etree.SubElement(ws, q('sheetViews')), q('sheetView'))
    for k, v in (('showGridLines', '0'), ('zoomScale', '40'), ('zoomScaleNormal', '40'), ('workbookViewId', '0')):
        sv.set(k, v)
    fp = etree.SubElement(ws, q('sheetFormatPr'))
    fp.set('defaultColWidth', '8.81640625')
    fp.set('defaultRowHeight', '13')
    col = etree.SubElement(etree.SubElement(ws, q('cols')), q('col'))
    for k, v in (('min', '1'), ('max', '1'), ('width', '2.1796875'), ('customWidth', '1')):
        col.set(k, v)
    sd = etree.SubElement(ws, q('sheetData'))
    for r in range(1, last + 1):
        row = etree.SubElement(sd, q('row'))
        row.set('r', str(r))
        row.set('ht', str(heights.get(r, 13)))
        row.set('customHeight', '1')
        cols = sorted({c for (rr, c) in grid if rr == r} | {c for (rr, c) in cells if rr == r})
        for c in cols:
            val = cells.get((r, c))
            e = etree.SubElement(row, q('c'))
            e.set('r', '%s%d' % (col_name(c), r))
            e.set('s', str(styles.xf(grid.get((r, c), set()), val[1] if val else None)))
            if val:
                e.set('t', 'inlineStr')
                etree.SubElement(etree.SubElement(e, q('is')), q('t')).text = val[0]
    mc = etree.SubElement(ws, q('mergeCells'))
    mc.set('count', str(len(merges)))
    for (r1, c1, r2, c2) in merges:
        etree.SubElement(mc, q('mergeCell')).set('ref', '%s%d:%s%d' % (col_name(c1), r1, col_name(c2), r2))
    for tag in ('printOptions', 'pageMargins', 'pageSetup'):
        e = old.find(q(tag))
        if e is not None:
            ws.append(e)
    etree.SubElement(ws, q('drawing')).set(q('id', NS_R), 'rIdReceipts')
    return mw.tostr(ws), boxes


def receipt_drawing(boxes, first_image, heights=None):
    dr = etree.Element('{%s}wsDr' % NS_XDR, nsmap={'xdr': NS_XDR, 'a': NS_A, 'r': NS_R})
    X = lambda t: '{%s}%s' % (NS_XDR, t)
    A = lambda t: '{%s}%s' % (NS_A, t)
    W, H = BOX_COLS * COL_EMU, BOX_ROWS * ROW_EMU
    for i, (r, c, it) in enumerate(boxes):
        w, h = it['size']
        s = min(W * (1 - 2 * PAD) / w, H * (1 - 2 * PAD) / h)
        dw, dh = int(w * s), int(h * s)
        ox, oy = (W - dw) // 2, (H - dh) // 2
        # r6 の本物と同じ twoCellAnchor と絶対位置（oneCellAnchor・位置 0 だと Quick Look などで左上に重なる）
        an = etree.SubElement(dr, X('twoCellAnchor'))
        an.set('editAs', 'oneCell')
        for el, x, y in (('from', ox, oy), ('to', ox + dw, oy + dh)):
            fr = etree.SubElement(an, X(el))
            for tag, v in (('col', c - 1 + x // COL_EMU), ('colOff', x % COL_EMU), ('row', r - 1 + y // ROW_EMU), ('rowOff', y % ROW_EMU)):
                etree.SubElement(fr, X(tag)).text = str(v)
        top = int(sum((heights or {}).get(k, 13) for k in range(1, r)) * 12700)
        pic = etree.SubElement(an, X('pic'))
        nv = etree.SubElement(pic, X('nvPicPr'))
        cn = etree.SubElement(nv, X('cNvPr'))
        cn.set('id', str(i + 2))
        cn.set('name', '領収書 %d' % (i + 1))
        etree.SubElement(etree.SubElement(nv, X('cNvPicPr')), A('picLocks')).set('noChangeAspect', '1')
        bf = etree.SubElement(pic, X('blipFill'))
        etree.SubElement(bf, A('blip')).set(q('embed', NS_R), 'rId%d' % (i + 1))
        etree.SubElement(etree.SubElement(bf, A('stretch')), A('fillRect'))
        sp = etree.SubElement(pic, X('spPr'))
        xf = etree.SubElement(sp, A('xfrm'))
        off = etree.SubElement(xf, A('off'))
        off.set('x', str(COL_A_EMU + (c - 2) * COL_EMU + ox))
        off.set('y', str(top + oy))
        e2 = etree.SubElement(xf, A('ext'))
        e2.set('cx', str(dw))
        e2.set('cy', str(dh))
        etree.SubElement(etree.SubElement(sp, A('prstGeom'), prst='rect'), A('avLst'))
        etree.SubElement(an, X('clientData'))
    rels = etree.Element(q('Relationships', mw.NS_PR), nsmap={None: mw.NS_PR})
    media = {}
    for i, (r, c, it) in enumerate(boxes):
        name = 'xl/media/receipt%d.jpeg' % (first_image + i)
        media[name] = it['data']
        rel = etree.SubElement(rels, q('Relationship', mw.NS_PR))
        rel.set('Id', 'rId%d' % (i + 1))
        rel.set('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image')
        rel.set('Target', '../media/receipt%d.jpeg' % (first_image + i))
    return mw.tostr(dr), mw.tostr(rels), media


def add_receipts(parts, wb, rel_by_id, ct, items):
    target = None
    for s in wb.find(q('sheets')):
        if s.get('name') == RECEIPT_SHEET:
            target = mw.resolve('xl/workbook.xml', rel_by_id[s.get(q('id', NS_R))].get('Target'))
    if target is None:
        sys.exit('ひな形にシート「%s」が無い' % RECEIPT_SHEET)
    styles = Styles(parts['xl/styles.xml'])
    parts[target], boxes = receipt_sheet(parts[target], styles, items)
    parts['xl/styles.xml'] = mw.tostr(styles.root)
    n = 1
    while 'xl/drawings/drawing%d.xml' % n in parts:
        n += 1
    dname = 'xl/drawings/drawing%d.xml' % n
    parts[dname], parts['xl/drawings/_rels/drawing%d.xml.rels' % n], media = receipt_drawing(boxes, 1, receipt_layout(items)[2])
    parts.update(media)
    srels_name = os.path.dirname(target) + '/_rels/' + os.path.basename(target) + '.rels'
    if srels_name in parts:
        srels = etree.fromstring(parts[srels_name])
    else:
        srels = etree.Element(q('Relationships', mw.NS_PR), nsmap={None: mw.NS_PR})
    for r in list(srels):
        if r.get('Type').endswith('/drawing'):
            srels.remove(r)
    rel = etree.SubElement(srels, q('Relationship', mw.NS_PR))
    rel.set('Id', 'rIdReceipts')
    rel.set('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing')
    rel.set('Target', '../drawings/drawing%d.xml' % n)
    parts[srels_name] = mw.tostr(srels)
    if not any(d.get('Extension') == 'jpeg' for d in ct.findall(q('Default', mw.NS_CT))):
        d = etree.Element(q('Default', mw.NS_CT))
        d.set('Extension', 'jpeg')
        d.set('ContentType', 'image/jpeg')
        ct.insert(0, d)
    o = etree.SubElement(ct, q('Override', mw.NS_CT))
    o.set('PartName', '/' + dname)
    o.set('ContentType', 'application/vnd.openxmlformats-officedocument.drawing+xml')
    return len(boxes)


def build(rows, out_path, template=None, receipts=None):
    z = zipfile.ZipFile(template or TEMPLATE)
    parts = collections.OrderedDict((n, z.read(n)) for n in z.namelist())
    z.close()
    wb = etree.fromstring(parts['xl/workbook.xml'])
    wrels = etree.fromstring(parts['xl/_rels/workbook.xml.rels'])
    ct = etree.fromstring(parts['[Content_Types].xml'])
    rel_by_id = {r.get('Id'): r for r in wrels}
    target = None
    names = []
    for s in wb.find(q('sheets')):
        names.append(s.get('name'))
        if s.get('name') == SHEET:
            target = mw.resolve('xl/workbook.xml', rel_by_id[s.get(q('id', NS_R))].get('Target'))
    if target is None:
        sys.exit('ひな形にシート「%s」が無い' % SHEET)
    parts[target], sums = fill(parts[target], rows)
    sums['receipts'] = add_receipts(parts, wb, rel_by_id, ct, receipts) if receipts else 0
    for r in list(wrels):
        if r.get('Type').endswith('/calcChain'):
            part = mw.resolve('xl/workbook.xml', r.get('Target'))
            parts.pop(part, None)
            for o in ct.findall(q('Override', mw.NS_CT)):
                if o.get('PartName') == '/' + part:
                    ct.remove(o)
            wrels.remove(r)
    calc = wb.find(q('calcPr'))
    if calc is not None:
        calc.set('fullCalcOnLoad', '1')
    mw.select_sheet(parts, wb, wrels, SHEET)
    parts['xl/workbook.xml'] = mw.tostr(wb)
    parts['xl/_rels/workbook.xml.rels'] = mw.tostr(wrels)
    parts['[Content_Types].xml'] = mw.tostr(ct)
    tmp = out_path + '.part'
    with zipfile.ZipFile(tmp, 'w', zipfile.ZIP_DEFLATED) as zo:
        zo.writestr('[Content_Types].xml', parts.pop('[Content_Types].xml'))
        for n, b in parts.items():
            zo.writestr(n, b)
    os.replace(tmp, out_path)
    return sums


def page(month, rows, sums, run, out_xlsx):
    e = html.escape
    li = lambda xs: ''.join('<li>%s</li>' % e(x) for x in xs) or '<li>なし</li>'
    by_week = collections.Counter(x['B'] for x in rows)
    return ('<!doctype html><meta charset="utf-8"><title>確認 首都圏 %s</title>'
            '<style>body{font-family:sans-serif;margin:24px}li{margin:.3em 0}</style>'
            '<h1>首都圏 交通費等内訳書（%s）</h1><p>%s</p>'
            '<p>行 %d（%s）・宿泊有り %d・税込 %s円・税抜 %s円・消費税 %s円</p>'
            '<h2>止まった所 %d</h2><ul>%s</ul><h2>確かめること %d</h2><ul>%s</ul>') % (
        e(month), e(month), e(os.path.basename(out_xlsx)), len(rows),
        '・'.join('%s %d' % kv for kv in by_week.items()),
        sum(1 for x in rows if x['R'] == '有り'), mw.yen(sums['N']), mw.yen(sums['O']),
        mw.yen(sums['N'] - sums['O']), len(run.stop), li(run.stop), len(run.check), li(run.check))


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument('--month', required=True, help='12月')
    ap.add_argument('--csv', required=True)
    ap.add_argument('--out', default=os.path.join(mw.HERE, '出力'))
    ap.add_argument('--template')
    ap.add_argument('--receipts', help='領収書.csv（週,週番号,店舗,ファイル）')
    ap.add_argument('--prefix', default='', help='単発契約の店の別ファイル：【エディオン飯田】')
    a = ap.parse_args(argv)
    run = Run()
    rows = read_rows(a.csv, run)
    receipts = read_receipts(a.receipts, run) if a.receipts else []
    os.makedirs(a.out, exist_ok=True)
    base = a.prefix + '首都圏交通費等内訳書（イベント%s）.xlsx' % a.month
    out = os.path.join(a.out, ('（直してから）' + base) if run.stop else base)
    sums = build(rows, out, a.template, receipts)
    out_html = os.path.join(a.out, '確認_首都圏_%s.html' % a.month)
    with open(out_html, 'w', encoding='utf-8') as f:
        f.write(page(a.month, rows, sums, run, out))
    for x in run.stop:
        print('止まった：' + x)
    print('行 %d｜税込 %s｜税抜 %s｜領収書 %d枚' % (len(rows), mw.yen(sums['N']), mw.yen(sums['O']), sums['receipts']))
    print('確かめること %d件 ／ 止まった所 %d件' % (len(run.check), len(run.stop)))
    print(out)
    print(out_html)
    return rows, sums, run


if __name__ == '__main__':
    main()
