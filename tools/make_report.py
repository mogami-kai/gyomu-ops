#!/usr/bin/env python3
"""
関信越の週：先方の費用報告書（その月の表。全社の行がある）の「フロンチャー」の行に、先週分までの
宿泊交通費（税抜）と現地採用数（人日）を入れる。配送費があれば その他費（税抜）にも入れる。
ほかの会社の行・人数・これからの週の行には触らない。書式は表のまま（中の XML の値だけ変える）。
元は週の計算（make_week.py が書く 日ごと_*.csv）。税抜は行ごとに 税込 ÷ 1.1 を四捨五入
（表の「税抜金額計算用」の式と同じ）。
"""
import argparse
import collections
import csv
import datetime
import decimal
import glob
import html
import os
import re
import sys
import unicodedata
import zipfile

from lxml import etree

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import make_week as mw  # noqa: E402

q = mw.q
HEAD = {
    'company': '会社名', 'sm': '開始月', 'sd': '開始日', 'em': '終了月', 'ed': '終了日',
    'store': '店舗名', 'キャッチ': 'キャッチャー', 'クローザー': 'クローザー',
    'ディレクター': 'ディレクター', 'travel': '宿泊交通費', 'other': 'その他費',
    'local': '現地採用数',
}
NEED = ('company', 'sd', 'ed', 'store', 'travel', 'local')
ROLES = ('キャッチ', 'クローザー', 'ディレクター')
MONEY = ('交通費', '宿泊費', 'タクシー', 'その他')
US = 'フロンチャー'


def norm(s):
    return re.sub(r'\s', '', unicodedata.normalize('NFKC', str(s or '')))


def zeinuki(n):
    return int((decimal.Decimal(int(n)) / decimal.Decimal('1.1')).quantize(
        decimal.Decimal(1), rounding=decimal.ROUND_HALF_UP))


def number(v):
    if v is None or v == '':
        return None
    if isinstance(v, (int, float)):
        return v
    m = re.search(r'-?\d+(?:\.\d+)?', norm(v).replace(',', '').replace('¥', ''))
    return float(m[0]) if m else None


def md(d):
    return '%d/%d' % (d.month, d.day)


def span(a, b):
    return md(a) if a == b else '%s〜%s' % (md(a), md(b))


class Book:
    def __init__(self, path):
        z = zipfile.ZipFile(path)
        self.parts = collections.OrderedDict((n, z.read(n)) for n in z.namelist())
        z.close()
        self.ss = []
        if 'xl/sharedStrings.xml' in self.parts:
            for si in etree.fromstring(self.parts['xl/sharedStrings.xml']).findall(q('si')):
                self.ss.append(''.join(t.text or '' for t in si.iter(q('t'))
                                       if t.getparent().tag != q('rPh')))
        self.wb = etree.fromstring(self.parts['xl/workbook.xml'])
        self.wrels = etree.fromstring(self.parts['xl/_rels/workbook.xml.rels'])
        self.ct = etree.fromstring(self.parts['[Content_Types].xml'])
        target = {r.get('Id'): r.get('Target') for r in self.wrels}
        self.sheets = [(s.get('name'), mw.resolve('xl/workbook.xml', target[s.get(q('id', mw.NS_R))]))
                       for s in self.wb.find(q('sheets'))]

    def value(self, c):
        if c is None:
            return None
        t, v = c.get('t'), c.find(q('v'))
        if t == 's':
            return self.ss[int(v.text)] if v is not None and v.text else ''
        if t == 'inlineStr':
            return ''.join(x.text or '' for x in c.iter(q('t')))
        if t in ('str', 'e'):
            return v.text if v is not None else ''
        if v is None or v.text is None:
            return None
        f = float(v.text)
        return int(f) if f.is_integer() else f

    def save(self, out):
        for r in list(self.wrels):
            if r.get('Type').endswith('/calcChain'):
                part = mw.resolve('xl/workbook.xml', r.get('Target'))
                self.parts.pop(part, None)
                for o in self.ct.findall(q('Override', mw.NS_CT)):
                    if o.get('PartName') == '/' + part:
                        self.ct.remove(o)
                self.wrels.remove(r)
        calc = self.wb.find(q('calcPr'))
        if calc is not None:
            calc.set('fullCalcOnLoad', '1')
        self.parts['xl/workbook.xml'] = mw.tostr(self.wb)
        self.parts['xl/_rels/workbook.xml.rels'] = mw.tostr(self.wrels)
        self.parts['[Content_Types].xml'] = mw.tostr(self.ct)
        tmp = out + '.part'
        with zipfile.ZipFile(tmp, 'w', zipfile.ZIP_DEFLATED) as zo:
            zo.writestr('[Content_Types].xml', self.parts['[Content_Types].xml'])
            for n, b in self.parts.items():
                if n != '[Content_Types].xml':
                    zo.writestr(n, b)
        os.replace(tmp, out)


def find_table(book):
    """見出しの行（会社名・宿泊交通費…）のあるシート。見出しの字で列を決める"""
    for name, part in book.sheets:
        root = etree.fromstring(book.parts[part])
        sd = root.find(q('sheetData'))
        for row in sd.findall(q('row')):
            texts = {}
            for c in row.findall(q('c')):
                v = book.value(c)
                if isinstance(v, str) and v.strip():
                    texts[mw.split_ref(c.get('r'))[0]] = norm(v)
            if not any('会社名' in t for t in texts.values()) \
                    or not any('宿泊交通費' in t for t in texts.values()):
                continue
            cols = {}
            for k, word in HEAD.items():
                hit = [c for c, t in sorted(texts.items(), key=lambda x: mw.col_n(x[0]))
                       if word in t and not (k == 'other' and 'スタッフ' in t)]
                if hit:
                    cols[k] = hit[0]
            miss = [HEAD[k] for k in NEED if k not in cols]
            if miss:
                sys.exit('費用報告書の見出しに「%s」が無い。先方の表か確かめる' % '・'.join(miss))
            return name, part, root, sd, int(row.get('r')), cols
    sys.exit('費用報告書の見出し（会社名・宿泊交通費）が見つからない。先方の表か確かめる')


def book_month(name, root, sd, head_row, book):
    m = re.search(r'(\d{1,2})月', norm(name))
    if m:
        return int(m[1])
    for row in sd.findall(q('row')):
        if int(row.get('r')) >= head_row:
            break
        for c in row.findall(q('c')):
            mm = re.fullmatch(r'(\d{1,2})月', norm(book.value(c)))
            if mm:
                return int(mm[1])
    return None


def load_days(indir, run):
    data, where = {}, {}
    for path in sorted(glob.glob(os.path.join(indir, '*日ごと_*.csv'))):
        with open(path, encoding='utf-8-sig') as f:
            for r in csv.DictReader(f):
                d = mw.pdate(r['日付'])
                k = (norm(r['店舗']), d)
                v = {x: int(r.get(x) or 0) for x in MONEY + ('配送費', '現地', '現地は直し') + ROLES}
                v['店舗'] = r['店舗']
                if k in data and where[k] != path:
                    run.check.append('%s %s が2つの週の計算に入っている（あとの週の分を使った）'
                                     % (r['店舗'], md(d)))
                data[k], where[k] = v, path
    return data


def refresh(book, sd, rows):
    """変えた行の式の値を入れ直す（足し算・掛け算・SUM だけ。読めない式は開いたとき Excel が計算する）"""
    cells = {c.get('r'): c for c in sd.iter(q('c'))}
    shared = {}
    for ref, c in cells.items():
        f = c.find(q('f'))
        if f is not None and f.get('t') == 'shared' and f.text:
            shared[f.get('si')] = (ref, f.text)

    def formula(ref):
        c = cells.get(ref)
        f = c.find(q('f')) if c is not None else None
        if f is None:
            return None
        if f.text:
            return f.text
        if f.get('si') not in shared:
            return None
        mref, text = shared[f.get('si')]
        (mc, mr), (cc, cr) = mw.split_ref(mref), mw.split_ref(ref)
        return mw.shift_formula(text, cr - mr, mw.col_n(cc) - mw.col_n(mc))

    memo = {}

    def val(ref):
        if ref not in memo:
            c = cells.get(ref)
            fx = formula(ref)
            res = None
            if fx is not None and mw.split_ref(ref)[1] in rows:
                try:
                    res = mw.evaluate(fx, val)
                except Exception:
                    res = book.value(c)
            elif c is not None:
                res = book.value(c)
                if isinstance(res, str):
                    res = None if res == '' else 'text'
            memo[ref] = res
        return memo[ref]

    for ref, c in cells.items():
        if mw.split_ref(ref)[1] not in rows or formula(ref) is None:
            continue
        try:
            res = mw.evaluate(formula(ref), val)
        except Exception:
            continue
        if not isinstance(res, (int, float)) or isinstance(res, bool):
            continue
        v = c.find(q('v'))
        if v is None:
            v = etree.SubElement(c, q('v'))
        c.attrib.pop('t', None)
        v.text = mw.numtxt(float(res))


def page(month, until, rows, run, out, kw_checks):
    e = html.escape
    filled = [r for r in rows if r['state'] == '入れた']
    h = ['<!doctype html><html lang="ja"><head><meta charset="utf-8">',
         '<meta name="viewport" content="width=device-width,initial-scale=1">'
         '<meta name="color-scheme" content="light">',
         '<title>確認 費用報告書（%d月）</title><style>' % month,
         'body{font:14px/1.6 -apple-system,"Hiragino Sans",sans-serif;color:#1f2328;background:#fff;'
         'margin:24px auto;max-width:1100px;padding:0 16px}h1{font-size:20px}'
         'h2{font-size:16px;margin-top:28px}table{border-collapse:collapse;width:100%;margin:6px 0}'
         'th,td{border:1px solid #d0d7de;padding:4px 8px;text-align:left;vertical-align:top;'
         'white-space:nowrap}th{background:#f6f8fa;font-weight:600}'
         'td.n{text-align:right;font-variant-numeric:tabular-nums}.ng{color:#b42318;font-weight:600}'
         '.muted{color:#656d76}.wrap{overflow-x:auto}</style></head><body>',
         '<h1>費用報告書（%d月）　%sまで</h1>' % (month, md(until)),
         '<p>%s ／ フロンチャーの行 %d（入れた %d）／ 宿泊交通費（税抜）の計 <b>%s円</b></p>' % (
             e(os.path.basename(out)), len(rows), len(filled),
             mw.yen(sum(r['new'] for r in filled)))]
    if run.stop:
        h.append('<h2 class="ng">止まった所（%d件）</h2><ol>%s</ol>' % (
            len(run.stop), ''.join('<li>%s</li>' % e(x) for x in run.stop)))
    h.append('<h2>確かめること（%d件）</h2>' % len(run.check))
    h.append('<ol>%s</ol>' % ''.join('<li>%s</li>' % e(x) for x in run.check)
             if run.check else '<p>なし</p>')
    h.append('<h2>フロンチャーの行</h2><div class="wrap"><table><tr><th>行</th><th>店</th>'
             '<th>期間</th><th>人数 キャッチ／クローザー／ディレクター</th><th>交通・宿（税込）</th>'
             '<th>宿泊交通費（税抜）</th><th>現地採用（人日）</th><th>配送費（税抜）</th><th></th></tr>')
    for r in rows:
        cls = ' class="muted"' if r['state'] != '入れた' else ''
        old = '' if r['old'] in (None, '') or number(r['old']) == r['new'] else \
            '<span class="ng">表は %s</span>' % mw.yen(number(r['old']) or 0)
        h.append('<tr%s><td class="n">%d</td><td>%s</td><td>%s</td><td>%s</td><td class="n">%s</td>'
                 '<td class="n"><b>%s</b> %s</td><td class="n">%s</td><td class="n">%s</td><td>%s</td></tr>' % (
                     cls, r['row'], e(r['store']), span(r['start'], r['end']), e(r['people']),
                     mw.yen(r['gross']) if r['gross'] is not None else '',
                     mw.yen(r['new']) if r['new'] is not None else '', old,
                     r['local'] if r['local'] is not None else '',
                     mw.yen(r['haiso']) if r.get('haiso') else '', e(r['state'])))
    h.append('</table></div>')
    h.append('<p class="muted">税抜は行ごとに 税込 ÷ 1.1 を四捨五入（表の「税抜金額計算用」と同じ）。'
             'ほかの会社の行・人数・これからの週の行は変えていない。</p>')
    if kw_checks:
        h.append('<h2>週の計算の確かめること（%d件）</h2><ol>%s</ol>' % (
            len(kw_checks), ''.join('<li>%s</li>' % e(x) for x in kw_checks)))
    h.append('</body></html>')
    return '\n'.join(h)


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument('--book', required=True, help='先方の費用報告書（その月の表）')
    ap.add_argument('--month', required=True, help='2026-12')
    ap.add_argument('--until', required=True, help='この日までに終わる行を入れる')
    ap.add_argument('--in', dest='indir', required=True, help='日ごと_*.csv の置き場')
    ap.add_argument('--out', default=os.path.join(HERE, '出力'))
    a = ap.parse_args(argv)
    year, month = int(a.month[:4]), int(a.month[5:7])
    until = mw.pdate(a.until)
    first = datetime.date(year, month, 1)
    run = mw.Run()
    book = Book(a.book)
    name, part, root, sd, head, cols = find_table(book)
    bm = book_month(name, root, sd, head, book)
    if bm is not None and bm != month:
        sys.exit('置いてある費用報告書は %d月の表です。%d月の表を置いてください' % (bm, month))
    data = load_days(a.indir, run)
    kw_checks = []
    extra = os.path.join(a.indir, '週の確かめること.txt')
    if os.path.exists(extra):
        with open(extra, encoding='utf-8') as f:
            kw_checks = [x.strip() for x in f if x.strip()]

    def year_of(m):
        return year + (1 if month == 12 and m == 1 else -1 if month == 1 and m == 12 else 0)

    idx = {c.get('r'): c for c in sd.iter(q('c'))}
    styles = collections.defaultdict(dict)
    for ref, c in idx.items():
        if c.get('s'):
            col, r = mw.split_ref(ref)
            styles[col][r] = c.get('s')

    def get(col, r):
        return book.value(idx.get('%s%d' % (col, r)))

    def write(col, r, v):
        ref = '%s%d' % (col, r)
        old = book.value(idx.get(ref))
        if ref not in idx:
            above = [x for x in styles[col] if x < r]
            c = mw.cell_of(sd, idx, ref)
            if above:
                c.set('s', styles[col][max(above)])
        mw.put(idx[ref], v)
        return old

    rows, used, changed = [], set(), set()
    for row in sd.findall(q('row')):
        r = int(row.get('r'))
        if r <= head or US not in norm(get(cols['company'], r)):
            continue
        sd_, ed_ = number(get(cols['sd'], r)), number(get(cols['ed'], r))
        sm_ = number(get(cols['sm'], r)) if 'sm' in cols else month
        em_ = number(get(cols['em'], r)) if 'em' in cols else sm_
        store = str(get(cols['store'], r) or '').strip()
        try:
            start = datetime.date(year_of(int(sm_)), int(sm_), int(sd_))
            end = datetime.date(year_of(int(em_)), int(em_), int(ed_))
        except (TypeError, ValueError):
            run.check.append('%d行目（%s）：開始日・終了日が読めない（入れていない）' % (r, store))
            continue
        want = {k: int(number(get(cols[k], r)) or 0) for k in ROLES if k in cols}
        info = {'row': r, 'store': store, 'start': start, 'end': end, 'gross': None, 'new': None,
                'local': None, 'old': get(cols['travel'], r), 'state': '',
                'people': '／'.join(str(want.get(k, '')) for k in ROLES)}
        rows.append(info)
        if end > until:
            info['state'] = 'これからの週'
            continue
        days = [start + datetime.timedelta(n) for n in range((end - start).days + 1)]
        got = {d: data[(norm(store), d)] for d in days if (norm(store), d) in data}
        used.update((norm(store), d) for d in got)
        if not got:
            if info['old'] in (None, ''):
                run.stop.append('%s %s：週の計算に無い（その週の申請・シフトークを確かめる）'
                                % (store, span(start, end)))
                info['state'] = '計算なし'
            else:
                run.check.append('%s %s：週の計算に無いので、表の %s円 のまま'
                                 % (store, span(start, end), mw.yen(number(info['old']) or 0)))
                info['state'] = '表のまま'
            continue
        gross = sum(v[k] for v in got.values() for k in MONEY)
        haiso = sum(v['配送費'] for v in got.values())
        local = sum(v['現地'] for v in got.values())
        info.update(gross=gross, new=zeinuki(gross), local=local, state='入れた',
                    haiso=zeinuki(haiso) if haiso else 0)
        bad = [d for d in days if want and any(
            (got[d][k] if d in got else 0) != want.get(k, 0) for k in want)]
        if bad:
            d = bad[0]
            mine = '／'.join(str(got[d][k] if d in got else 0) for k in ROLES)
            run.check.append('%s %s：人数が表は %s、シフトークは %s（%s）'
                             % (store, span(start, end), info['people'], mine,
                                '・'.join(md(x) for x in bad)))
        if any(v['現地は直し'] for v in got.values()):
            run.check.append('%s %s：現地採用は直しで週ごとに決めてある（%d人日を入れた）。行に合うか確かめる'
                             % (store, span(start, end), local))
        old = write(cols['travel'], r, info['new'])
        if old not in (None, '') and number(old) != info['new']:
            run.check.append('%s %s：表にあった %s円 を %s円 にした'
                             % (store, span(start, end), mw.yen(number(old) or 0), mw.yen(info['new'])))
        write(cols['local'], r, local)
        if haiso:
            if 'other' in cols:
                write(cols['other'], r, info['haiso'])
            else:
                run.check.append('%s %s：配送費 %s円 を入れる列が無い' % (store, span(start, end), mw.yen(haiso)))
        changed.add(r)
        print('行：%s %s｜%d' % (store, span(start, end), info['new']))

    missing = collections.defaultdict(list)
    for (k, d), v in sorted(data.items(), key=lambda x: x[0][1]):
        if first <= d <= until and (k, d) not in used:
            missing[v['店舗']].append((d, v))
    for store, xs in missing.items():
        money = sum(v[k] for _, v in xs for k in MONEY)
        run.check.append('表に行が無い：%s %s（交通・宿 %s円）。先方に行を足してもらう'
                         % (store, '・'.join(md(d) for d, _ in xs), mw.yen(money)))
    if not changed and not run.stop:
        run.stop.append('%sまでに終わるフロンチャーの行が表に無い' % md(until))

    refresh(book, sd, changed)
    book.parts[part] = etree.tostring(root, xml_declaration=True, encoding='UTF-8', standalone=True)
    os.makedirs(a.out, exist_ok=True)
    out = os.path.join(a.out, '【フロンチャー】費用報告書（%d月）.xlsx' % month)
    book.save(out)
    out_html = os.path.join(a.out, '確認_費用報告書_%d月.html' % month)
    with open(out_html, 'w', encoding='utf-8') as f:
        f.write(page(month, until, rows, run, out, kw_checks))
    for x in run.stop:
        print('止まった：' + x)
    for x in run.check:
        print('確かめる：' + x)
    print('確かめること %d件 ／ 止まった所 %d件' % (len(run.check), len(run.stop)))
    print(out)
    print(out_html)
    return rows, run


if __name__ == '__main__':
    main()
