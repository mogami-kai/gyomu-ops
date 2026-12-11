#!/usr/bin/env python3
"""関信越の月末の「実費明細r6」を、その月の週の表（イベント費用）から作る。"""
import argparse
import collections
import datetime
import glob
import html
import os
import re
import sys
import unicodedata
import uuid
import warnings
import zipfile

import openpyxl
from lxml import etree

import make_week as mw
from make_week import q, key, yen, md, CAP, AREA, NS_R, NS_XR

warnings.filterwarnings('ignore')

TEMPLATE = os.environ.get('TPL_KANSHINETSU_MONTH') or (
    mw.LS + '/store/attachments/a6ee151993d2/c043b6e358ac3aff.xlsx')
SHEET = '実費請求書'
FIRST, LAST = 5, 204
FIX_ITEMS = ('開始日', '終了日', '日数', '泊数', '起点', '終点', '鉄道運賃',
             '特急', 'バス', 'タクシー', '有料道路', '走行距離', '備考', '宿泊費', '宿泊備考', '除く')


class Row:
    def __init__(self):
        self.week = ''
        self.store = ''
        self.store_full = ''
        self.name = ''
        self.start = self.end = None
        self.days = None
        self.origin = self.dest = ''
        self.rail = None
        self.express = None
        self.bus = None
        self.taxi = None
        self.toll = None
        self.km = None
        self.note = ''
        self.nights = None
        self.hotel = None
        self.hotel_text = None
        self.hotel_note = ''
        self.src = ''
        self.dates_from = '店'


class Run(mw.Run):
    pass


def plain_name(s):
    s = re.split(r'[（(]', s or '')[0]
    return re.sub(r'\s', '', s)


def short_store(full):
    return unicodedata.normalize('NFKC', full[2:]).replace('×', '')


def split_route(s):
    parts = re.split(r'\s*[～〜~]\s*', (s or '').strip(), maxsplit=1)
    if len(parts) != 2:
        return '', ''
    return mw.station(parts[0]), mw.station(parts[1])


def to_date(v):
    if isinstance(v, datetime.datetime):
        return v.date()
    if isinstance(v, datetime.date):
        return v
    return mw.pdate(str(v or ''))


def eval_amount(v):
    if v is None or v == '' or v == '-':
        return 0, None
    if isinstance(v, (int, float)):
        return int(round(v)), int(round(v))
    s = str(v).strip()
    if s.startswith('='):
        body = s[1:]
        if re.fullmatch(r'[\d\s+\-*.()]+', body):
            return int(round(eval(body, {'__builtins__': {}}, {}))), s
        return None, s
    n = mw.num(s)
    return n, n


def read_week(path, run):
    rows, totals = [], []
    base = os.path.basename(path)
    try:
        wb = openpyxl.load_workbook(path)
    except Exception as ex:
        run.stop.append('%s：開けない（%s）' % (base, ex))
        return rows, totals
    for ws in wb.worksheets:
        if ws.title in ('記入例', 'フォーマット'):
            continue
        store_full = ws['H2'].value or ws.title
        if mw.is_kanshinetsu(ws.title) and ws.title != store_full:
            run.check.append('%s：シート「%s」の店舗欄（H2）が「%s」になっている。シート名の店で入れた'
                             % (base, ws.title, store_full))
            store_full = ws.title
        if not mw.is_kanshinetsu(store_full):
            run.info.append('%s「%s」：関信越の店でないので入れない' % (base, store_full))
            continue
        start, end = to_date(ws['C2'].value), to_date(ws['E2'].value)
        if not start or not end:
            run.stop.append('%s「%s」：実施日（C2・E2）が無い' % (base, ws.title))
            continue
        haiso, _ = eval_amount(ws['G13'].value)
        people, taxi, taxi_label = [], 0, ''
        week_total = haiso or 0
        for r in range(mw.FIRST, mw.LAST + 1):
            b = ws.cell(r, 2).value
            if not isinstance(b, str) or not b.strip():
                continue
            c = ws.cell(r, 3).value
            d, _ = eval_amount(ws.cell(r, 4).value)
            f, ftext = eval_amount(ws.cell(r, 6).value)
            g, _ = eval_amount(ws.cell(r, 7).value)
            if None in (d, f, g):
                run.stop.append('%s「%s」%d行目：金額の式が読めない' % (base, ws.title, r))
                continue
            week_total += d + f + g
            if b.strip() == 'タクシー':
                taxi += d
                taxi_label = c or taxi_label
                continue
            x = Row()
            x.week = base
            x.store_full = store_full
            x.store = short_store(store_full)
            x.name = plain_name(b)
            x.start, x.end = start, end
            x.week_start = start
            x.origin, x.dest = split_route(c)
            x.rail = d if ws.cell(r, 4).value not in (None, '') else None
            x.hotel, x.hotel_text = (f, ftext) if f else (None, None)
            x.hotel_names = ws.cell(r, 5).value if ws.cell(r, 5).value not in (None, '-') else ''
            x.other = g
            x.src = '%s「%s」%d行目' % (base, ws.title, r)
            people.append(x)
        if taxi:
            if people:
                own = [p for p in people if p.origin and p.origin in (taxi_label or '')]
                payer = own[0] if len(own) == 1 else people[0]
                payer.taxi = taxi
                payer.note = 'タクシー：%s' % (taxi_label or 'ホテル～店舗')
                why = '区間の駅が起点の' if payer in own else '店の合計。1行目の'
                run.check.append('%s %s〜%s：タクシー %s円（%s）は%s %s さんに載せた（払った人が違えば 月.csv）'
                                 % (store_full, md(start), md(end), yen(taxi), taxi_label or '区間なし',
                                    why, payer.name))
            else:
                run.stop.append('%s「%s」：タクシーだけで人がいない' % (base, ws.title))
        rows += people
        totals.append((base, store_full, start, end, week_total, haiso or 0))
    return rows, totals


def read_days(paths):
    out = {}
    for p in paths:
        for r in mw.read_csv(p)[1]:
            k = (r.get('店舗', ''), key(r.get('氏名', '')), r.get('週の開始日', ''))
            out[k] = r
    return out


def apply_fix(rows, fixes, run):
    for r in fixes:
        s, nm, wk = r.get('店舗', ''), key(r.get('氏名', '')), r.get('週の開始日', '')
        it, v = r.get('項目', ''), r.get('値', '')
        if it not in FIX_ITEMS:
            run.stop.append('月.csv の項目「%s」は使えない（%s）' % (it, '・'.join(FIX_ITEMS)))
            continue
        d = mw.pdate(wk) if wk else None
        hit = [x for x in rows if key(x.name) == nm
               and (not s or s in (x.store, x.store_full))
               and (not wk or x.week_start == d or (d and x.start and x.end and x.start <= d <= x.end))]
        if len(hit) != 1:
            run.stop.append('月.csv の %s %s %s：当てはまる行が %d' % (s, r.get('氏名', ''), wk, len(hit)))
            continue
        x = hit[0]
        if it == '除く':
            x.drop = v or '理由なし'
        elif it in ('開始日', '終了日'):
            setattr(x, 'start' if it == '開始日' else 'end', mw.pdate(v))
            x.dates_from = '月.csv'
        elif it == '日数':
            x.days = mw.num(v)
        elif it == '泊数':
            x.nights = mw.num(v)
            x.nights_set = True
        elif it == '起点':
            x.origin = v
        elif it == '終点':
            x.dest = v
        elif it == '鉄道運賃':
            x.rail = mw.num(v)
        elif it == '特急':
            x.express = mw.num(v)
        elif it == 'バス':
            x.bus = mw.num(v)
        elif it == 'タクシー':
            x.taxi = mw.num(v) or None
        elif it == '有料道路':
            x.toll = mw.num(v) or None
        elif it == '走行距離':
            x.km = mw.num(v) or None
        elif it == '備考':
            x.note = v
        elif it == '宿泊費':
            x.hotel, x.hotel_text = eval_amount(v)
        elif it == '宿泊備考':
            x.hotel_note = v


def finish(rows, month, days_map, run):
    y, m = month
    first = datetime.date(y, m, 1)
    last = (first.replace(day=28) + datetime.timedelta(days=4)).replace(day=1) - datetime.timedelta(days=1)
    for x in rows:
        d = days_map.get((x.store_full, key(x.name), x.week_start.isoformat()))
        if d and not x.hotel and x.dates_from != '月.csv':
            x.start, x.end = mw.pdate(d['開始日']), mw.pdate(d['終了日'])
            x.days = mw.num(d['日数'])
            x.dates_from = 'シフトーク'
        if x.days is None and x.start and x.end:
            x.days = (x.end - x.start).days + 1
        for dd in (x.start, x.end):
            if dd and not (first <= dd <= last):
                run.stop.append('%s %s：%s は %d月の外（月はまたがない。前の月か次の月の分に入れる）'
                                % (x.store, x.name, md(dd), m))
        if x.hotel and x.nights is None:
            x.nights = x.days
            x.nights_guess = True
        if not x.origin or not x.dest:
            run.check.append('%s %s：起点・終点が読めない（週の表の区間を確かめる）' % (x.store, x.name))
        if x.rail is None:
            run.check.append('%s %s %s〜%s：鉄道運賃が空' % (x.store, x.name, md(x.start), md(x.end)))
        if car(x) > (getattr(x, 'other', 0) or 0):
            run.check.append('%s %s：車・有料道路・駐車場 %s円が週の表の「その他」に無い（往復料金に入っている）。明細でも鉄道運賃のままにした'
                             % (x.store, x.name, yen(car(x))))
            x.toll = x.km = None
        rest = (getattr(x, 'other', 0) or 0) - car(x)
        if rest:
            run.check.append('%s %s：週の表の「その他」%s円は明細に欄が無いので入れていない'
                             % (x.store, x.name, yen(rest)))
        if x.dates_from == '店' and x.hotel:
            x.dates_from = '店（宿あり）'
        area = AREA[x.store_full[0]]
        tot = (x.rail or 0) + (x.bus or 0) + (x.taxi or 0) + car(x) + (x.hotel or 0)
        if x.days:
            per = tot / x.days
            x.per_day = per
            if per > CAP[area]:
                run.check.append('%s %s %s〜%s：1日あたり %s円で、%sの上限 %s円を超える'
                                 % (x.store, x.name, md(x.start), md(x.end), yen(per), area, yen(CAP[area])))
        else:
            x.per_day = None
    seen = collections.defaultdict(list)
    for x in rows:
        if x.start and x.end:
            d = x.start
            while d <= x.end:
                seen[(key(x.name), d)].append(x.store)
                d += datetime.timedelta(days=1)
    for (k, d), v in sorted(seen.items(), key=lambda t: t[0][1]):
        if len(set(v)) > 1:
            run.check.append('%s：%s に %s の2店に入っている' % (k, md(d), '・'.join(sorted(set(v)))))
    guess = [x for x in rows if getattr(x, 'nights_guess', False) and not getattr(x, 'drop', None)]
    if guess:
        run.check.append('宿のある %d行は、日付を店の実施期間、泊数を日数と同じにした（10月に前の担当が出した形と同じ）。'
                         '途中から入った人・前泊しなかった人だけ 月.csv の開始日・終了日・泊数で直す。下の表の「日付の元」が「店（宿あり）」の行'
                         % len(guess))
    no_day = [x for x in rows if x.dates_from == '店' and not getattr(x, 'drop', None)]
    if no_day:
        run.check.append('宿の無い %d人は、人ごとの日（make_week が出す 人ごとの日_○週.csv）が無いので店の実施日を入れた：%s'
                         % (len(no_day), '、'.join('%s %s' % (x.store, x.name) for x in no_day[:8])
                            + ('ほか' if len(no_day) > 8 else '')))


def car(x):
    """自動車料金（原本の N列＝走行距離×18＋有料道路・駐車場）"""
    return (x.km or 0) * 18 + (x.toll or 0)


def put(c, val, cached=None):
    for ch in list(c):
        c.remove(ch)
    c.attrib.pop('t', None)
    if val is None or val == '':
        return
    if isinstance(val, str) and val.startswith('='):
        etree.SubElement(c, q('f')).text = val[1:]
        if cached is not None:
            etree.SubElement(c, q('v')).text = mw.numtxt(cached)
    elif isinstance(val, datetime.date):
        etree.SubElement(c, q('v')).text = str((val - datetime.date(1899, 12, 30)).days)
    elif isinstance(val, (int, float)):
        etree.SubElement(c, q('v')).text = mw.numtxt(val)
    else:
        c.set('t', 'inlineStr')
        is_ = etree.SubElement(c, q('is'))
        etree.SubElement(is_, q('t')).text = str(val)


def set_cached(c, v):
    if c is None:
        return
    vv = c.find(q('v'))
    if vv is None:
        vv = etree.SubElement(c, q('v'))
    if v == '':
        c.set('t', 'str')
        vv.text = None
    else:
        c.attrib.pop('t', None)
        vv.text = mw.numtxt(float(v))


def fill(xml, rows):
    root = etree.fromstring(xml)
    root.set(q('uid', NS_XR), '{%s}' % str(uuid.uuid4()).upper())
    sd = root.find(q('sheetData'))
    idx = {c.get('r'): c for c in sd.iter(q('c'))}
    for pane in root.iter(q('pane')):
        pane.set('topLeftCell', 'H5')
    for sel in root.iter(q('selection')):
        if sel.get('pane') == 'bottomRight':
            sel.set('activeCell', 'F5')
            sel.set('sqref', 'F5')
    sums = collections.Counter()
    for i, x in enumerate(rows):
        r = FIRST + i
        vals = {'B': x.start, 'D': x.end, 'E': x.days, 'F': x.name, 'G': x.store,
                'H': x.origin, 'I': x.dest, 'J': x.rail, 'K': x.express,
                'L': x.bus, 'M': x.taxi, 'R': x.note, 'W': x.nights,
                'O': (x.km or 0) if (x.toll or x.km) else None, 'P': x.toll,
                'Y': x.hotel_note}
        for col, v in vals.items():
            put(mw.cell_of(sd, idx, '%s%d' % (col, r)), v)
        put(mw.cell_of(sd, idx, 'X%d' % r),
            x.hotel_text if x.hotel else None, x.hotel)
        qv = (x.rail or 0) + (x.bus or 0) + (x.taxi or 0) + car(x)
        xv = x.hotel or 0
        set_cached(idx.get('N%d' % r), car(x) if (x.toll or x.km) else '')
        set_cached(idx.get('Q%d' % r), qv)
        set_cached(idx.get('AB%d' % r), qv + xv)
        set_cached(idx.get('V%d' % r), xv / x.nights if x.hotel and x.nights else '')
        sums['Q'] += qv
        sums['X'] += xv
        sums['AB'] += qv + xv
    for col in ('Q', 'X', 'AB'):
        set_cached(idx.get('%s2' % col), sums[col])
        set_cached(idx.get('%s1' % col), round(sums[col] / 1.1))
    return mw.tostr(root), sums


RECEIPT_SHEETS = (('交通', '領収書等貼付_交通費', 10), ('宿泊', '領収書等貼付_宿泊費', 8))
BAND, BOX_COLS, BOX_ROWS = 16, 10, 15
# 10月の本物 r6 の写真の位置から出した1列・1行の幅（列 20pt）
COL_EMU, ROW_EMU, PAD = 254000, 211666, 0.04
COL_A_EMU = 560917
LONG_SIDE = 1400
BIG_MB = 30
NS_XDR = 'http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing'
NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main'
AFTER_DRAWING = ('legacyDrawing', 'legacyDrawingHF', 'drawingHF', 'picture', 'oleObjects', 'controls',
                 'webPublishItems', 'tableParts', 'extLst')


def read_receipts(path, rows, run):
    """領収書.csv（氏名,店舗,開始日,終了日,種類,ファイル）→ {(交通|宿泊, 明細の№): [写真]}。
    先方の r6 と同じ：№N の行の写真は「領収書等貼付_○○費」の N 段目に、①②…と横に並べる"""
    import csv
    import io
    import make_receipts as mr
    out = collections.defaultdict(list)
    cache = os.path.join(os.path.dirname(os.path.abspath(path)), '_heic')
    with open(path, encoding='utf-8-sig', newline='') as f:
        recs = [{k: (v or '').strip() for k, v in r.items() if k} for r in csv.DictReader(f)]
    for r in recs:
        kind = '宿泊' if r.get('種類') in ('ホテル', '宿泊') else '交通'
        s, e = mw.pdate(r.get('開始日')), mw.pdate(r.get('終了日'))
        where = '領収書 %s %s %s〜%s' % (r.get('氏名', ''), r.get('店舗', ''), md(s) if s else '', md(e) if e else '')
        near = [n for n, x in enumerate(rows, start=1)
                if key(x.name) == key(r.get('氏名')) and s and e and x.start and x.end and x.start <= e and s <= x.end]
        same = [n for n in near if short_store(rows[n - 1].store_full) == short_store(r.get('店舗', ''))]
        hit = same if len(same) == 1 else (near if len(near) == 1 and not same else [])
        if not hit:
            run.check.append('%s：明細に合う行が無いので貼っていない' % where)
            continue
        if not os.path.exists(r.get('ファイル', '')):
            run.stop.append('%s：写真のファイルが見つからない（%s）' % (where, os.path.basename(r.get('ファイル', ''))))
            continue
        try:
            pages = mr.pages_of(r['ファイル'], cache)
        except Exception:
            run.stop.append('%s：写真を開けない（%s）' % (where, os.path.basename(r['ファイル'])))
            continue
        for im in pages:
            sc = LONG_SIDE / max(im.size)
            if sc < 1:
                im = im.resize((max(round(im.width * sc), 1), max(round(im.height * sc), 1)))
            buf = io.BytesIO()
            im.convert('RGB').save(buf, 'JPEG', quality=80, optimize=True)
            out[(kind, hit[0])].append({'data': buf.getvalue(), 'size': im.size})
    for kind, _, cap in RECEIPT_SHEETS:
        for (k, n), its in list(out.items()):
            if k == kind and len(its) > cap:
                x = rows[n - 1]
                run.check.append('№%d %s %s：%s費の写真が %d枚で、先方の枠（%d）に入らない。%d枚目までを貼った'
                                 % (n, x.store, x.name, kind, len(its), cap, cap))
                out[(k, n)] = its[:cap]
    return out


def hotel_without_receipt(rows, photos):
    return ['№%d %s %s' % (n, x.store, x.name) for n, x in enumerate(rows, start=1)
            if x.hotel and not photos.get(('宿泊', n))]


def receipt_drawing(items, first):
    dr = etree.Element('{%s}wsDr' % NS_XDR, nsmap={'xdr': NS_XDR, 'a': NS_A, 'r': NS_R})
    X = lambda t: '{%s}%s' % (NS_XDR, t)
    A = lambda t: '{%s}%s' % (NS_A, t)
    W, H = BOX_COLS * COL_EMU, BOX_ROWS * ROW_EMU
    rels = etree.Element(q('Relationships', mw.NS_PR), nsmap={None: mw.NS_PR})
    media = {}
    for i, (n, slot, it) in enumerate(items):
        w, h = it['size']
        s = min(W * (1 - 2 * PAD) / w, H * (1 - 2 * PAD) / h)
        dw, dh = int(w * s), int(h * s)
        ox, oy = (W - dw) // 2, (H - dh) // 2
        # 本物と同じ twoCellAnchor（oneCellAnchor は Quick Look などで左上に重なる）
        an = etree.SubElement(dr, X('twoCellAnchor'))
        an.set('editAs', 'oneCell')
        c0, r0 = 1 + slot * BOX_COLS, 2 + BAND * (n - 1)
        for el, x, y in (('from', ox, oy), ('to', ox + dw, oy + dh)):
            fr = etree.SubElement(an, X(el))
            for tag, v in (('col', c0 + x // COL_EMU), ('colOff', x % COL_EMU), ('row', r0 + y // ROW_EMU), ('rowOff', y % ROW_EMU)):
                etree.SubElement(fr, X(tag)).text = str(v)
        pic = etree.SubElement(an, X('pic'))
        nv = etree.SubElement(pic, X('nvPicPr'))
        cn = etree.SubElement(nv, X('cNvPr'))
        cn.set('id', str(i + 2))
        cn.set('name', '領収書 №%d %s' % (n, '①②③④⑤⑥⑦⑧⑨⑩'[slot]))
        etree.SubElement(etree.SubElement(nv, X('cNvPicPr')), A('picLocks')).set('noChangeAspect', '1')
        bf = etree.SubElement(pic, X('blipFill'))
        etree.SubElement(bf, A('blip')).set(q('embed', NS_R), 'rId%d' % (i + 1))
        etree.SubElement(etree.SubElement(bf, A('stretch')), A('fillRect'))
        sp = etree.SubElement(pic, X('spPr'))
        xf = etree.SubElement(sp, A('xfrm'))
        off = etree.SubElement(xf, A('off'))
        off.set('x', str(COL_A_EMU + (c0 - 1) * COL_EMU + ox))
        off.set('y', str(r0 * ROW_EMU + oy))
        e2 = etree.SubElement(xf, A('ext'))
        e2.set('cx', str(dw))
        e2.set('cy', str(dh))
        etree.SubElement(etree.SubElement(sp, A('prstGeom'), prst='rect'), A('avLst'))
        etree.SubElement(an, X('clientData'))
        name = 'receipt%d.jpeg' % (first + i)
        media['xl/media/' + name] = it['data']
        rel = etree.SubElement(rels, q('Relationship', mw.NS_PR))
        rel.set('Id', 'rId%d' % (i + 1))
        rel.set('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image')
        rel.set('Target', '../media/' + name)
    return mw.tostr(dr), mw.tostr(rels), media


def add_receipts(parts, wb, rel_by_id, ct, photos):
    counts = {}
    first = 1
    for kind, sheet, _ in RECEIPT_SHEETS:
        items = [(n, slot, it) for (k, n), its in sorted(photos.items()) if k == kind for slot, it in enumerate(its)]
        counts[kind] = len(items)
        if not items:
            continue
        target = None
        for s in wb.find(q('sheets')):
            if s.get('name') == sheet:
                target = mw.resolve('xl/workbook.xml', rel_by_id[s.get(q('id', NS_R))].get('Target'))
        if target is None:
            sys.exit('ひな形にシート「%s」が無い' % sheet)
        ws = etree.fromstring(parts[target])
        for d in ws.findall(q('drawing')):
            ws.remove(d)
        el = etree.Element(q('drawing'))
        el.set(q('id', NS_R), 'rIdReceipts')
        nxt = [c for c in ws if etree.QName(c).localname in AFTER_DRAWING]
        if nxt:
            nxt[0].addprevious(el)
        else:
            ws.append(el)
        parts[target] = mw.tostr(ws)
        k = 1
        while 'xl/drawings/drawing%d.xml' % k in parts:
            k += 1
        dname = 'xl/drawings/drawing%d.xml' % k
        parts[dname], parts['xl/drawings/_rels/drawing%d.xml.rels' % k], media = receipt_drawing(items, first)
        first += len(items)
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
        rel.set('Target', '../drawings/drawing%d.xml' % k)
        parts[srels_name] = mw.tostr(srels)
        if not any(d.get('Extension') == 'jpeg' for d in ct.findall(q('Default', mw.NS_CT))):
            d = etree.Element(q('Default', mw.NS_CT))
            d.set('Extension', 'jpeg')
            d.set('ContentType', 'image/jpeg')
            ct.insert(0, d)
        o = etree.SubElement(ct, q('Override', mw.NS_CT))
        o.set('PartName', '/' + dname)
        o.set('ContentType', 'application/vnd.openxmlformats-officedocument.drawing+xml')
    return counts


def build(rows, out_path, photos=None):
    z = zipfile.ZipFile(TEMPLATE)
    parts = collections.OrderedDict((n, z.read(n)) for n in z.namelist())
    z.close()
    wb = etree.fromstring(parts['xl/workbook.xml'])
    wrels = etree.fromstring(parts['xl/_rels/workbook.xml.rels'])
    ct = etree.fromstring(parts['[Content_Types].xml'])
    rel_by_id = {r.get('Id'): r for r in wrels}
    target = None
    for s in wb.find(q('sheets')):
        if s.get('name') == SHEET:
            target = mw.resolve('xl/workbook.xml', rel_by_id[s.get(q('id', NS_R))].get('Target'))
    parts[target], sums = fill(parts[target], rows)
    sums['receipts'] = add_receipts(parts, wb, rel_by_id, ct, photos or {})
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


def page(label, rows, totals, sums, run, out_xlsx):
    e = html.escape
    week_sum = sum(t[4] for t in totals)
    haiso = sum(t[5] for t in totals)
    other = sum((getattr(x, 'other', 0) or 0) - car(x) for x in rows)
    dropped = sum((x.rail or 0) + (x.taxi or 0) + car(x) + (x.hotel or 0) for x in rows if getattr(x, 'drop', None))
    h = ['<!doctype html><html lang="ja"><head><meta charset="utf-8">',
         '<meta name="viewport" content="width=device-width,initial-scale=1">',
         '<title>確認 %s 実費明細</title><style>' % e(label),
         'body{font:14px/1.6 -apple-system,"Hiragino Sans",sans-serif;color:#1f2328;'
         'margin:24px auto;max-width:1200px;padding:0 16px}h1{font-size:20px}'
         'h2{font-size:16px;margin-top:28px}table{border-collapse:collapse;width:100%;margin:6px 0}'
         'th,td{border:1px solid #d0d7de;padding:4px 8px;text-align:left;vertical-align:top;white-space:nowrap}'
         'th{background:#f6f8fa;font-weight:600}td.n{text-align:right;font-variant-numeric:tabular-nums}'
         '.ng{color:#b42318;font-weight:600}.ok{color:#1a7f37;font-weight:600}.muted{color:#656d76}'
         '.wrap{overflow-x:auto}ol li{margin:2px 0}</style></head><body>',
         '<h1>%s 実費明細（関信越）</h1>' % e(label),
         '<p>%s ／ %d行 ／ 総計（税込）<b>%s円</b>（交通費 %s円・宿泊費 %s円）</p>' % (
             e(os.path.basename(out_xlsx)), len(rows), yen(sums['AB']), yen(sums['Q']), yen(sums['X']))]
    diff = week_sum - haiso - other - dropped - sums['AB']
    cls = 'ok' if diff == 0 else 'ng'
    h.append('<h2>週の表の合計と合うか</h2><p class="%s">週の表の合計 %s円 − 物品配送費 %s円 − その他 %s円 − 除いた行 %s円 ＝ %s円 ／ この明細 %s円 ／ 差 %s円</p>' % (
        cls, yen(week_sum), yen(haiso), yen(other), yen(dropped),
        yen(week_sum - haiso - other - dropped), yen(sums['AB']), yen(diff)))
    h.append('<div class="wrap"><table><tr><th>週の表</th><th>店</th><th>期間</th><th>合計（税込）</th></tr>')
    for t in totals:
        h.append('<tr><td>%s</td><td>%s</td><td>%s〜%s</td><td class="n">%s</td></tr>' % (
            e(t[0]), e(t[1]), md(t[2]), md(t[3]), yen(t[4])))
    h.append('</table></div>')
    if run.stop:
        h.append('<h2 class="ng">止まった所（%d件）</h2><ol>' % len(run.stop))
        h += ['<li>%s</li>' % e(x) for x in run.stop]
        h.append('</ol>')
    h.append('<h2>確かめること（%d件）</h2>' % len(run.check))
    h.append('<ol>' + ''.join('<li>%s</li>' % e(x) for x in run.check) + '</ol>' if run.check else '<p>なし</p>')
    h.append('<h2>入れた行</h2><div class="wrap"><table><tr><th>No</th><th>開始</th><th>終了</th><th>日数</th>'
             '<th>氏名</th><th>店舗</th><th>起点</th><th>終点</th><th>鉄道</th><th>タクシー</th>'
             '<th>泊数</th><th>宿泊費</th><th>宿</th><th>1日あたり</th><th>日付の元</th></tr>')
    for i, x in enumerate(rows, 1):
        area = AREA[x.store_full[0]]
        per = ''
        if x.per_day is not None:
            per = '<span class="%s">%s</span>' % ('ng' if x.per_day > CAP[area] else '', yen(x.per_day))
        h.append('<tr><td class="n">%d</td><td>%s</td><td>%s</td><td class="n">%s</td><td>%s</td><td>%s</td>'
                 '<td>%s</td><td>%s</td><td class="n">%s</td><td class="n">%s</td><td class="n">%s</td>'
                 '<td class="n">%s</td><td class="muted">%s</td><td class="n">%s</td><td class="muted">%s</td></tr>' % (
                     i, md(x.start), md(x.end), x.days or '', e(x.name), e(x.store), e(x.origin), e(x.dest),
                     yen(x.rail) if x.rail is not None else '', yen(x.taxi) if x.taxi else '',
                     x.nights or '', yen(x.hotel) if x.hotel else '', e(x.hotel_names or ''), per,
                     e(x.dates_from)))
    h.append('</table></div>')
    if run.info:
        h.append('<h2>読んだもの</h2><ul class="muted">' + ''.join('<li>%s</li>' % e(x) for x in run.info) + '</ul>')
    rc = sums.get('receipts', {})
    h.append('<p class="muted">領収書の写真：交通費 %d枚・宿泊費 %d枚を「領収書等貼付」のシートに貼った（明細の№と同じ段）。</p>'
             % (rc.get('交通', 0), rc.get('宿泊', 0)))
    h.append('</body></html>')
    return ''.join(h)


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument('--month', required=True, help='2026-12')
    ap.add_argument('--in', dest='indir', required=True, help='その月の週の表を置いたフォルダ')
    ap.add_argument('--out', default=os.path.join(mw.HERE, '出力'))
    ap.add_argument('--receipts', help='領収書.csv（氏名,店舗,開始日,終了日,種類,ファイル）')
    a = ap.parse_args(argv)
    y, m = map(int, a.month.split('-'))
    run = Run()
    rows, totals = [], []
    weeks = sorted(glob.glob(os.path.join(a.indir, '*.xlsx')))
    weeks = [w for w in weeks if not os.path.basename(w).startswith(('~$', '（直してから）'))]
    if not weeks:
        sys.exit('週の表（xlsx）が無い: ' + a.indir)
    for w in weeks:
        r, t = read_week(w, run)
        rows += r
        totals += t
        run.info.append('%s：%d人' % (os.path.basename(w), len(r)))
    days_map = read_days(sorted(glob.glob(os.path.join(a.indir, '人ごとの日_*.csv'))))
    fix_path = os.path.join(a.indir, '月.csv')
    if os.path.exists(fix_path):
        apply_fix(rows, mw.read_csv(fix_path)[1], run)
    finish(rows, (y, m), days_map, run)
    rows = [x for x in rows if not getattr(x, 'drop', None)]
    rows.sort(key=lambda x: (x.start or datetime.date.min, list(AREA).index(x.store_full[0]), x.store))
    if len(rows) > LAST - FIRST + 1:
        run.stop.append('%d行あり、先方の形（200行）に入らない' % len(rows))
    rows = rows[:LAST - FIRST + 1]
    photos = read_receipts(a.receipts, rows, run) if a.receipts else {}
    lack = hotel_without_receipt(rows, photos)
    if lack:
        run.check.append('宿泊費があるのに宿の領収書が無い %d行（先方の r6 は宿の領収書を貼って出している）：%s'
                         % (len(lack), '、'.join(lack[:8]) + ('ほか' if len(lack) > 8 else '')))
    os.makedirs(a.out, exist_ok=True)
    label = '%d月期' % m
    name = '【フロンチャー】%s_実費明細r6_RedSoKSイベント.xlsx' % label
    if run.stop:
        name = '（直してから）' + name
    out_xlsx = os.path.join(a.out, name)
    sums = build(rows, out_xlsx, photos)
    size = os.path.getsize(out_xlsx) / 1024 / 1024
    if size > BIG_MB:
        run.check.append('ファイルが %.1fMB ある。先方が開けないことがある（11/2 に 38.5MB を開けなかった）。写真の枚数を確かめる' % size)
    week_sum = sum(t[4] for t in totals) - sum(t[5] for t in totals) \
        - sum((getattr(x, 'other', 0) or 0) - car(x) for x in rows)
    out_html = os.path.join(a.out, '確認_%s_実費明細.html' % label)
    with open(out_html, 'w', encoding='utf-8') as f:
        f.write(page(label, rows, totals, sums, run, out_xlsx))
    print('%d行｜交通費 %s｜宿泊費 %s｜総計 %s｜週の表から %s' % (
        len(rows), yen(sums['Q']), yen(sums['X']), yen(sums['AB']), yen(week_sum)))
    print('確かめること %d件 ／ 止まった所 %d件' % (len(run.check), len(run.stop)))
    for x in run.stop:
        print('止まった：' + x)
    print(out_xlsx)
    print(out_html)
    return rows, totals, sums, run


if __name__ == '__main__':
    main()
