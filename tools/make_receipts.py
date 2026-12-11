#!/usr/bin/env python3
import argparse
import base64
import collections
import csv
import datetime
import hashlib
import html
import io
import os
import re
import shutil
import subprocess
import sys
import warnings

import openpyxl
from openpyxl.drawing.image import Image as XLImage
from openpyxl.drawing.spreadsheet_drawing import AnchorMarker, OneCellAnchor
from openpyxl.drawing.xdr import XDRPositiveSize2D
from openpyxl.styles import Alignment, Border, Font, Side
from openpyxl.utils import get_column_letter
from openpyxl.utils.indexed_list import IndexedList
from PIL import Image, ImageDraw, ImageFont, ImageOps

warnings.filterwarnings('ignore')

HERE = os.path.dirname(os.path.abspath(__file__))
INDEX = '領収書.csv'
FIELDS = ('ファイル', '店舗', '氏名', '種類', '日付', '金額', '根拠', '週')
AREAS = (('関信越', '長群埼栃潟茨'), ('首都圏', '神千東多'))
KINDS = ('宿泊', '交通', 'タクシー', 'その他')
EXCLUDE = '除外'
EXT = ('.jpg', '.jpeg', '.png', '.heic', '.heif', '.pdf', '.webp', '.gif',
       '.bmp', '.tif', '.tiff')
MARU = '①②③④⑤⑥'

COL_PX, ROW_PX, EMU = 64, 18, 9525
PER_ROW, BLOCK_COLS = 7, 9
HEAD_ROWS, LABEL_ROWS, IMG_ROWS = 6, 3, 45
BLOCK_ROWS = LABEL_ROWS + IMG_ROWS
BLOCK_W, IMG_H = BLOCK_COLS * COL_PX, IMG_ROWS * ROW_PX
PAD_X, PAD_Y = 24, 18
LAST_COL = 1 + PER_ROW * BLOCK_COLS
LONG_SIDE = 1400

MED = Side(style='medium')
BASE_FONT = Font(name='ＭＳ Ｐゴシック', sz=11, family=3, charset=128)
HEAD_FONT = Font(name='Meiryo UI', sz=72, b=True, family=3, charset=128)
LABEL_FONT = Font(name='ＭＳ Ｐゴシック', sz=20, b=True, family=3, charset=128)
CENTER = Alignment(horizontal='center', vertical='center')
LABEL_ALIGN = Alignment(horizontal='center', vertical='center',
                        shrink_to_fit=True)


class Run:
    def __init__(self):
        self.stop = []
        self.check = []


def area_of(label):
    if len(label) > 1 and label[1] == '）':
        for area, heads in AREAS:
            if label[0] in heads:
                return area
    return None


def label_of(s):
    s = re.sub(r'^(.)\s*[)）]\s*', r'\1）', s.strip())
    return ''.join(chr(ord(c) + 0xFEE0) if c.isascii() and c.isalnum()
                   else c for c in s)


def parse_date(s):
    s = s.strip()
    for f in ('%Y-%m-%d', '%Y/%m/%d', '%Y%m%d'):
        try:
            return datetime.datetime.strptime(s, f).date()
        except ValueError:
            pass
    return None


def week_of(d):
    thu = d + datetime.timedelta(days=3 - d.weekday())
    return thu.year, thu.month, (thu.day - 1) // 7 + 1


def parse_week(s, year):
    m = re.fullmatch(r'\s*(?:(\d{1,2})\s*月)?\s*([①-⑥]|\d)\s*(?:w|週)?\s*',
                     s)
    if not m:
        return None
    n = MARU.index(m.group(2)) + 1 if m.group(2) in MARU else int(m.group(2))
    return year, int(m.group(1)) if m.group(1) else None, n


def num(s):
    s = re.sub(r'[,，円¥\s]', '', s or '')
    return int(s) if re.fullmatch(r'\d+', s) else None


def split_ref(ref):
    name, _, pg = ref.partition('#')
    pages = None
    if pg:
        pages = []
        for part in pg.split(','):
            a, _, b = part.partition('-')
            if not a.strip().isdigit() or (b and not b.strip().isdigit()):
                return name.strip(), 'bad'
            pages += list(range(int(a), int(b or a) + 1))
    return name.strip(), pages


def trim(im):
    g = ImageOps.invert(im.convert('L')).point(lambda v: 255 if v > 24 else 0)
    box = g.getbbox()
    if not box:
        return im
    m = 24
    return im.crop((max(box[0] - m, 0), max(box[1] - m, 0),
                    min(box[2] + m, im.width), min(box[3] + m, im.height)))


def pages_of(path, cache):
    ext = os.path.splitext(path)[1].lower()
    if ext == '.pdf':
        import pypdfium2 as pdfium
        doc = pdfium.PdfDocument(path)
        out = [trim(doc[i].render(scale=2).to_pil().convert('RGB'))
               for i in range(len(doc))]
        doc.close()
        return out
    if ext in ('.heic', '.heif') and not shutil.which('sips'):
        try:
            from pillow_heif import register_heif_opener
        except ImportError:
            raise ValueError('HEIC を読めない（サーバーに pillow-heif が要る）')
        register_heif_opener()
    elif ext in ('.heic', '.heif'):
        os.makedirs(cache, exist_ok=True)
        dst = os.path.join(cache, hashlib.sha1(path.encode()).hexdigest()
                           + '.jpg')
        if not os.path.exists(dst):
            r = subprocess.run(['sips', '-s', 'format', 'jpeg', path,
                                '--out', dst], capture_output=True)
            if r.returncode or not os.path.exists(dst):
                raise ValueError('HEIC を読めない')
        path = dst
    im = Image.open(path)
    im = ImageOps.exif_transpose(im)
    return [im.convert('RGB')]


def shrink(im):
    s = LONG_SIDE / max(im.size)
    if s < 1:
        im = im.resize((round(im.width * s), round(im.height * s)),
                       Image.LANCZOS)
    return im


def list_files(folder):
    return sorted(f for f in os.listdir(folder)
                  if not f.startswith('.')
                  and os.path.splitext(f)[1].lower() in EXT
                  and os.path.isfile(os.path.join(folder, f)))


def read_index(folder, run):
    path = os.path.join(folder, INDEX)
    if not os.path.exists(path):
        run.stop.append('%s が無い（prep で作る）' % INDEX)
        return []
    with open(path, encoding='utf-8-sig', newline='') as f:
        rows = list(csv.DictReader(f))
    if rows and set(FIELDS) - set(rows[0]):
        run.stop.append('%s の列が足りない：%s' % (
            INDEX, '・'.join(x for x in FIELDS if x not in rows[0])))
        return []
    return [{k: (r.get(k) or '').strip() for k in FIELDS} for r in rows]


def month_of(e):
    return ((e['date'].year, e['date'].month) if e['date']
            else (e['week'][0], e['week'][1]))


def target_month(entries, month):
    if month:
        y, m = map(int, month.split('-'))
        return y, m
    c = collections.Counter(month_of(e) for e in entries)
    return c.most_common(1)[0][0] if c else (datetime.date.today().year,
                                             datetime.date.today().month)


def collect(folder, month, run):
    rows = read_index(folder, run)
    files = list_files(folder)
    used = set()
    entries, excluded = [], []
    seen_ref = {}
    year = int(month.split('-')[0]) if month else datetime.date.today().year
    for i, r in enumerate(rows, 2):
        if not any(r.values()):
            continue
        where = '%s %d行目（%s）' % (INDEX, i, r['ファイル'] or '名前なし')
        name, pages = split_ref(r['ファイル'])
        if pages == 'bad':
            run.stop.append('%s：ページの書き方が分からない' % where)
            continue
        if name not in files:
            run.stop.append('%s：フォルダにそのファイルが無い' % where)
            continue
        used.add(name)
        if r['種類'] == EXCLUDE:
            if not r['根拠']:
                run.stop.append('%s：除外の理由（根拠）が無い' % where)
            excluded.append(r)
            continue
        label = label_of(r['店舗'])
        area = area_of(label)
        if not r['店舗']:
            run.stop.append('%s：店舗が無い（仕分けできない）' % where)
            continue
        if not area:
            run.stop.append('%s：店舗「%s」の頭が 長群埼栃潟茨／神千東多 の'
                            'どれでもない' % (where, r['店舗']))
            continue
        if r['種類'] not in KINDS:
            run.stop.append('%s：種類「%s」は %s のどれか' % (
                where, r['種類'], '・'.join(KINDS + (EXCLUDE,))))
            continue
        d = parse_date(r['日付']) if r['日付'] else None
        if r['日付'] and not d:
            run.stop.append('%s：日付「%s」は 2026-11-05 の形で' % (
                where, r['日付']))
            continue
        if r['週']:
            wk = parse_week(r['週'], year)
            if not wk:
                run.stop.append('%s：週「%s」は 11月③ か 3w の形で' % (
                    where, r['週']))
                continue
            if wk[1] is None:
                if month:
                    wk = (wk[0], int(month.split('-')[1]), wk[2])
                elif d:
                    wk = (wk[0], week_of(d)[1], wk[2])
                else:
                    run.stop.append('%s：週に月が無い（11月③ の形で）'
                                    % where)
                    continue
        elif d:
            wk = week_of(d)
        else:
            run.stop.append('%s：日付も週も無い' % where)
            continue
        if not r['氏名']:
            run.check.append('%s：氏名が空' % where)
        if not r['根拠']:
            run.check.append('%s：どの店か決めた根拠が空' % where)
        amount = num(r['金額'])
        if r['金額'] and amount is None:
            run.check.append('%s：金額「%s」が数字でない' % (where, r['金額']))
        key = (name, tuple(pages) if pages else None)
        if key in seen_ref:
            run.check.append('%s：%s と同じファイル・ページを2回使っている'
                             % (where, seen_ref[key]))
        seen_ref[key] = where
        entries.append({'row': r, 'file': name, 'pages': pages,
                        'label': label, 'area': area, 'date': d,
                        'week': wk, 'kind': r['種類'], 'name': r['氏名'],
                        'amount': amount, 'where': where})
    for f in files:
        if f not in used:
            run.stop.append('%s に載っていないファイル：%s（店を入れるか、'
                            '種類を「除外」にして理由を書く）' % (INDEX, f))
    digests = collections.defaultdict(list)
    for f in files:
        with open(os.path.join(folder, f), 'rb') as fh:
            digests[hashlib.sha1(fh.read()).hexdigest()].append(f)
    for same in digests.values():
        if len(same) > 1:
            run.check.append('中身がまったく同じファイル：%s' % '、'.join(same))
    dup = collections.defaultdict(list)
    for e in entries:
        if e['name'] and e['date']:
            dup[(e['name'], e['date'], e['kind'])].append(e['file'])
    for (n, d, k), fs in dup.items():
        if len(fs) > 1:
            run.check.append('%s さんの %s の%sが %d 枚（二重でないか）：%s' % (
                n, d.strftime('%-m/%-d'), k, len(fs), '、'.join(fs)))
    return entries, excluded


def order_key(e):
    heads = ''.join(h for _, h in AREAS)
    return (e['week'], heads.index(e['label'][0]), e['label'],
            KINDS.index(e['kind']), e['name'], e['date'] or datetime.date.min,
            e['file'])


def week_title(wk, ym):
    return ('%dw' % wk[2] if (wk[0], wk[1]) == ym
            else '%d月%dw' % (wk[1], wk[2]))


def box(ws, r1, c1, r2, c2):
    ws.cell(r1, c1).border = Border(left=MED, right=MED, top=MED, bottom=MED)
    for r in range(r1, r2 + 1):
        for c in range(c1, c2 + 1):
            if (r, c) == (r1, c1):
                continue
            cell = ws.cell(r, c)
            b = cell.border
            cell.border = Border(
                left=MED if c == c1 else b.left,
                right=MED if c == c2 else b.right,
                top=MED if r == r1 else b.top,
                bottom=MED if r == r2 else b.bottom)


def frame(ws, r1, c1, r2, c2, first):
    for r in range(r1, r2 + 1):
        for c in range(c1, c2 + 1):
            if not (c == c2 or r == r2 or (first and c == c1)):
                continue
            cell = ws.cell(r, c)
            b = cell.border
            cell.border = Border(
                left=MED if first and c == c1 else b.left,
                right=MED if c == c2 else b.right,
                top=b.top, bottom=MED if r == r2 else b.bottom)


def new_book():
    wb = openpyxl.Workbook()
    wb._fonts = IndexedList([BASE_FONT])
    ws = wb.active
    ws.title = '領収書等貼付'
    ws.sheet_format.defaultRowHeight = 13.5
    ws.sheet_format.baseColWidth = 8
    ws.column_dimensions['A'].width = 2.04296875
    ws.row_dimensions[1].height = 15
    ws.sheet_view.zoomScale = 36
    ws.sheet_view.showGridLines = False
    ws.page_setup.orientation = 'portrait'
    ws.page_setup.paperSize = 9
    pm = ws.page_margins
    pm.left = pm.right = 0.2362204724409449
    pm.top = pm.bottom = 0.7480314960629921
    pm.header = pm.footer = 0.31496062992125984
    ws.print_options.horizontalCentered = True
    return wb, ws


def place(ws, path, size, top_row, slot):
    w, h = size
    s = min((BLOCK_W - 2 * PAD_X) / w, (IMG_H - 2 * PAD_Y) / h)
    dw, dh = max(int(w * s), 1), max(int(h * s), 1)
    left = slot * BLOCK_W + (BLOCK_W - dw) // 2
    top = (IMG_H - dh) // 2
    img = XLImage(path)
    img.width, img.height = dw, dh
    img.anchor = OneCellAnchor(
        _from=AnchorMarker(col=1 + left // COL_PX,
                           colOff=(left % COL_PX) * EMU,
                           row=top_row - 1 + top // ROW_PX,
                           rowOff=(top % ROW_PX) * EMU),
        ext=XDRPositiveSize2D(dw * EMU, dh * EMU))
    ws.add_image(img)


def build(entries, ym, out_path, cache, folder):
    wb, ws = new_book()
    r = 2
    blocks = 0
    weeks = collections.OrderedDict()
    for e in sorted(entries, key=order_key):
        weeks.setdefault(e['week'], []).append(e)
    os.makedirs(cache, exist_ok=True)
    for wk, es in weeks.items():
        ws.merge_cells(start_row=r, start_column=2, end_row=r + HEAD_ROWS - 1,
                       end_column=LAST_COL)
        c = ws.cell(r, 2, week_title(wk, ym))
        c.font, c.alignment = HEAD_FONT, CENTER
        box(ws, r, 2, r + HEAD_ROWS - 1, LAST_COL)
        r += HEAD_ROWS
        items = []
        for e in es:
            ims = pages_of(os.path.join(folder, e['file']), cache)
            sel = e['pages'] or range(1, len(ims) + 1)
            for p in sel:
                if not 1 <= p <= len(ims):
                    raise ValueError('%s：%d ページ目が無い（%d ページまで）' % (
                        e['where'], p, len(ims)))
                items.append((e, p, ims[p - 1]))
        for start in range(0, len(items), PER_ROW):
            chunk = items[start:start + PER_ROW]
            for slot in range(PER_ROW):
                c1 = 2 + slot * BLOCK_COLS
                c2 = c1 + BLOCK_COLS - 1
                ws.merge_cells(start_row=r, start_column=c1,
                               end_row=r + LABEL_ROWS - 1, end_column=c2)
                lc = ws.cell(r, c1)
                lc.font, lc.alignment = LABEL_FONT, LABEL_ALIGN
                box(ws, r, c1, r + LABEL_ROWS - 1, c2)
                frame(ws, r + LABEL_ROWS, c1, r + BLOCK_ROWS - 1, c2,
                      slot == 0)
                if slot >= len(chunk):
                    continue
                e, p, im = chunk[slot]
                lc.value = e['label']
                im = shrink(im)
                path = os.path.join(cache, '%04d.jpg' % blocks)
                im.save(path, 'JPEG', quality=82, optimize=True)
                place(ws, path, im.size, r + LABEL_ROWS, slot)
                e.setdefault('cells', []).append(
                    '%s%d' % (get_column_letter(c1), r))
                blocks += 1
            r += BLOCK_ROWS
    os.makedirs(os.path.dirname(out_path), exist_ok=True)
    wb.save(out_path)
    return blocks


def jp_font(size, bold=False):
    for p in ('/System/Library/Fonts/ヒラギノ角ゴシック W6.ttc' if bold else
              '/System/Library/Fonts/ヒラギノ角ゴシック W3.ttc',
              '/System/Library/Fonts/Hiragino Sans GB.ttc',
              '/usr/share/fonts/opentype/noto/NotoSansCJK-Bold.ttc' if bold else
              '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc'):
        if os.path.exists(p):
            return ImageFont.truetype(p, size)
    return ImageFont.load_default()


def preview(xlsx, scale=0.25):
    wb = openpyxl.load_workbook(xlsx)
    ws = wb['領収書等貼付']
    a_px = 20
    W = a_px + (LAST_COL - 1) * COL_PX
    H = (ws.max_row + 1) * ROW_PX
    can = Image.new('RGB', (int(W * scale), int(H * scale)), 'white')
    dr = ImageDraw.Draw(can)

    def xy(col, row):
        return ((a_px + (col - 2) * COL_PX) * scale,
                (row - 1) * ROW_PX * scale)

    for m in ws.merged_cells.ranges:
        x1, y1 = xy(m.min_col, m.min_row)
        x2, y2 = xy(m.max_col + 1, m.max_row + 1)
        dr.rectangle([x1, y1, x2, y2], outline='black', width=2)
        v = ws.cell(m.min_row, m.min_col).value
        if v:
            big = m.max_col - m.min_col > BLOCK_COLS
            f = jp_font(int((72 if big else 20) * 4 / 3 * scale * 0.9), True)
            tw = dr.textlength(str(v), font=f)
            fs = f.size
            while tw > (x2 - x1) * 0.96 and fs > 6:
                fs -= 1
                f = jp_font(fs, True)
                tw = dr.textlength(str(v), font=f)
            dr.text(((x1 + x2 - tw) / 2, (y1 + y2 - fs) / 2), str(v),
                    font=f, fill='black')
    inside = {(r, c) for m in ws.merged_cells.ranges
              for r in range(m.min_row, m.max_row + 1)
              for c in range(m.min_col, m.max_col + 1)}
    for row in ws.iter_rows():
        for c in row:
            if (c.row, c.column) in inside:
                continue
            b = c.border
            x1, y1 = xy(c.column, c.row)
            x2, y2 = xy(c.column + 1, c.row + 1)
            if b.right.style:
                dr.line([x2, y1, x2, y2], fill='black', width=2)
            if b.left.style:
                dr.line([x1, y1, x1, y2], fill='black', width=2)
            if b.bottom.style:
                dr.line([x1, y2, x2, y2], fill='black', width=2)
    for im in ws._images:
        a = im.anchor
        f = a._from
        x = (a_px + (f.col - 1) * COL_PX + f.colOff / EMU) * scale
        y = (f.row * ROW_PX + f.rowOff / EMU) * scale
        w, h = a.ext.width / EMU * scale, a.ext.height / EMU * scale
        pic = Image.open(io.BytesIO(im._data())).convert('RGB')
        can.paste(pic.resize((max(int(w), 1), max(int(h), 1))),
                  (int(x), int(y)))
    return can


def png_uri(im, max_w=1000):
    if im.width > max_w:
        im = im.resize((max_w, round(im.height * max_w / im.width)))
    buf = io.BytesIO()
    im.save(buf, 'JPEG', quality=80)
    return 'data:image/jpeg;base64,' + base64.b64encode(
        buf.getvalue()).decode()


def page(title, results, excluded, run, ym):
    e = html.escape
    h = ['<!doctype html><html lang="ja"><head><meta charset="utf-8">',
         '<meta name="viewport" content="width=device-width,initial-scale=1">',
         '<title>確認 %s</title><style>' % e(title),
         'body{font:14px/1.6 -apple-system,"Hiragino Sans",sans-serif;'
         'color:#1f2328;margin:24px auto;max-width:1100px;padding:0 16px}',
         'h1{font-size:20px}h2{font-size:16px;margin-top:28px}',
         'table{border-collapse:collapse;width:100%;margin:6px 0}',
         'th,td{border:1px solid #d0d7de;padding:4px 8px;text-align:left;'
         'vertical-align:top}th{background:#f6f8fa;font-weight:600}',
         'td.n{text-align:right;font-variant-numeric:tabular-nums}',
         '.ng{color:#b42318;font-weight:600}.wrap{overflow-x:auto}',
         'td,th{white-space:nowrap}img.pv{width:100%;border:1px solid '
         '#d0d7de}</style></head><body>',
         '<h1>%s</h1>' % e(title)]
    h.append('<p>%s</p>' % '／'.join(
        '%s %d枚 → %s' % (a, n, e(os.path.basename(p)) if p else '作らない')
        for a, n, p, _, _ in results))
    if run.stop:
        h.append('<h2 class="ng">止まった所（%d件）</h2><ol>' % len(run.stop))
        h += ['<li>%s</li>' % e(x) for x in run.stop]
        h.append('</ol>')
    h.append('<h2>確かめること（%d件）</h2>' % len(run.check))
    h.append('<ol>%s</ol>' % ''.join('<li>%s</li>' % e(x) for x in run.check)
             if run.check else '<p>なし</p>')
    for area, n, path, es, pv in results:
        if not es:
            continue
        h.append('<h2>%s（%d件・%d枚）</h2>' % (area, len(es), n))
        h.append('<div class="wrap"><table><tr><th>週</th><th>店舗</th>'
                 '<th>氏名</th><th>種類</th><th>日付</th><th>金額</th>'
                 '<th>貼った所</th><th>根拠</th><th>ファイル</th></tr>')
        for x in sorted(es, key=order_key):
            h.append('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td>'
                     '<td>%s</td><td class="n">%s</td><td>%s</td><td>%s</td>'
                     '<td>%s</td></tr>' % (
                         week_title(x['week'], ym), e(x['label']),
                         e(x['name']), e(x['kind']),
                         x['date'].strftime('%-m/%-d') if x['date'] else '',
                         '{:,}'.format(x['amount']) if x['amount'] is not None
                         else '', '・'.join(x.get('cells', [])),
                         e(x['row']['根拠']), e(x['row']['ファイル'])))
        h.append('</table></div>')
        if pv:
            h.append('<img class="pv" alt="%s のシート" src="%s">' % (
                e(area), pv))
    if excluded:
        h.append('<h2>入れなかったもの（%d件）</h2><table><tr><th>ファイル'
                 '</th><th>理由</th></tr>' % len(excluded))
        h += ['<tr><td>%s</td><td>%s</td></tr>' % (e(x['ファイル']),
                                                   e(x['根拠']))
              for x in excluded]
        h.append('</table>')
    h.append('</body></html>')
    return '\n'.join(h)


def cmd_prep(folder):
    files = list_files(folder)
    path = os.path.join(folder, INDEX)
    have = set()
    if os.path.exists(path):
        with open(path, encoding='utf-8-sig', newline='') as f:
            have = {split_ref(r.get('ファイル') or '')[0]
                    for r in csv.DictReader(f)}
    new = [f for f in files if f not in have]
    write_head = not os.path.exists(path)
    with open(path, 'a', encoding='utf-8-sig' if write_head else 'utf-8',
              newline='') as f:
        w = csv.writer(f)
        if write_head:
            w.writerow(FIELDS)
        for name in new:
            w.writerow([name] + [''] * (len(FIELDS) - 1))
    view = os.path.join(folder, '.見る')
    os.makedirs(view, exist_ok=True)
    for name in files:
        try:
            ims = pages_of(os.path.join(folder, name),
                           os.path.join(folder, '.貼る'))
        except Exception as ex:
            print('読めない：%s（%s）' % (name, ex))
            continue
        for i, im in enumerate(ims, 1):
            out = os.path.join(view, '%s_p%d.jpg' % (name, i))
            if not os.path.exists(out):
                shrink(im).save(out, 'JPEG', quality=80)
    print('ファイル %d（一覧に足した %d）。見る用：%s' % (len(files), len(new),
                                                view))


def cmd_build(folder, month, out_dir):
    run = Run()
    entries, excluded = collect(folder, month, run)
    ym = target_month(entries, month)
    title = '領収書等貼付（イベント%d月）' % ym[1]
    for x in entries:
        wk = x['week']
        if month_of(x) != ym:
            run.check.append('%s：%d月の分（%d月のファイルに入れた）' % (
                x['where'], month_of(x)[1], ym[1]))
        elif (wk[0], wk[1]) != ym:
            run.check.append('%s：%s は %d月%s の週。月末で切る決まりで %d月の'
                             'ファイルに入れた' % (
                                 x['where'], x['date'].strftime('%-m/%-d'),
                                 wk[1], MARU[wk[2] - 1], ym[1]))
    results = []
    cache = os.path.join(folder, '.貼る')
    for area, _ in AREAS:
        for old in ('%s_%s.xlsx' % (area, title),
                    '（直してから）%s_%s.xlsx' % (area, title)):
            if os.path.exists(os.path.join(out_dir, old)):
                os.remove(os.path.join(out_dir, old))
    for area, _ in AREAS:
        es = [x for x in entries if x['area'] == area]
        if not es:
            results.append((area, 0, None, es, None))
            continue
        name = '%s_%s.xlsx' % (area, title)
        path = os.path.join(out_dir, name)
        try:
            n = build(es, ym, path, cache, folder)
        except Exception as ex:
            run.stop.append('%s のファイルを作れない：%s' % (area, ex))
            results.append((area, 0, None, es, None))
            continue
        results.append((area, n, path, es, None))
    if run.stop:
        fixed = []
        for area, n, path, es, pv in results:
            if path:
                bad = os.path.join(out_dir, '（直してから）' +
                                   os.path.basename(path))
                os.replace(path, bad)
                path = bad
            fixed.append((area, n, path, es, pv))
        results = fixed
    results = [(a, n, p, es, png_uri(preview(p)) if p else None)
               for a, n, p, es, _ in results]
    hp = os.path.join(out_dir, '確認_%s.html' % title)
    with open(hp, 'w', encoding='utf-8') as f:
        f.write(page(title, results, excluded, run, ym))
    for a, n, p, es, _ in results:
        print('%s：%d件 %d枚 → %s' % (a, len(es), n, p or '作らない'))
    print('止まった所 %d・確かめること %d → %s' % (len(run.stop),
                                              len(run.check), hp))
    return run, results, hp


def main(argv=None):
    ap = argparse.ArgumentParser()
    sp = ap.add_subparsers(dest='cmd', required=True)
    p = sp.add_parser('prep')
    p.add_argument('folder')
    b = sp.add_parser('build')
    b.add_argument('folder')
    b.add_argument('--month')
    b.add_argument('--out', default=os.path.join(HERE, '出力'))
    a = ap.parse_args(argv)
    if a.cmd == 'prep':
        cmd_prep(a.folder)
        return 0
    run, _, _ = cmd_build(a.folder, a.month, a.out)
    return 1 if run.stop else 0


if __name__ == '__main__':
    sys.exit(main())
