#!/usr/bin/env python3
import argparse
import collections
import csv
import datetime
import glob
import html
import io
import os
import re
import sqlite3
import sys
import uuid
import warnings
import zipfile

import openpyxl
from lxml import etree

warnings.filterwarnings('ignore')

HOME = os.path.expanduser('~')
LS = HOME + '/claude-ws/projects/assign-ai/data/line-sync'
TEMPLATE = os.environ.get('TPL_KANSHINETSU_WEEK') or (
    LS + '/store/attachments/a6ee151993d2/0a55ff1b07427b0b.xlsx')
HERE = os.path.dirname(os.path.abspath(__file__))

NS_M = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'
NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
NS_PR = 'http://schemas.openxmlformats.org/package/2006/relationships'
NS_CT = 'http://schemas.openxmlformats.org/package/2006/content-types'
NS_XR = 'http://schemas.microsoft.com/office/spreadsheetml/2014/revision'
NS_EP = 'http://schemas.openxmlformats.org/officeDocument/2006/extended-properties'
NS_VT = 'http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes'

AREA = {'長': '長野', '群': '群馬', '埼': '埼玉', '栃': '栃木',
        '潟': '新潟', '茨': '茨城'}
CAP = {'長野': 16700, '群馬': 12500, '埼玉': 4100, '栃木': 11700,
       '新潟': 11500, '茨城': 10700}
YAGO = ('エディオン', 'ジョーシン', 'ヤマダ', 'コジマ', 'ビック',
        'ケーズ', 'ノジマ', 'ヨドバシ', 'エイデン', 'ベイシア')
ROLES = (('ディレクター', 6), ('クローザー', 7), ('キャッチ', 8))
FIRST, LAST = 14, 23
STORE_ITEMS = ('開始日', '終了日', 'ディレクター', 'クローザー', 'キャッチ',
               '現地ディレクター', '現地クローザー', '現地キャッチ',
               '物品配送費', 'タクシー', 'タクシー区間')
PERSON_ITEMS = ('区間', '往復料金', 'その他')


def q(tag, ns=NS_M):
    return '{%s}%s' % (ns, tag)


def key(name):
    return re.sub(r'\s', '', name or '')


def num(s):
    s = re.sub(r'[,円\s]', '', str(s or ''))
    if not s:
        return 0
    return int(float(s))


def pdate(s):
    m = re.match(r'(\d{4})[/-](\d{1,2})[/-](\d{1,2})', (s or '').strip())
    if not m:
        return None
    return datetime.date(int(m[1]), int(m[2]), int(m[3]))


def station(s):
    s = (s or '').split('／')[0]
    s = re.sub(r'[（(][^)）]*[)）]', '', s).strip()
    return re.sub(r'駅$', '', s)


def md(d):
    return '%d/%d' % (d.month, d.day)


def yen(n):
    return '{:,}'.format(int(round(n)))


def is_kanshinetsu(name):
    return len(name) > 1 and name[1] == '）' and name[0] in AREA


def role_of(s):
    for r, _ in ROLES:
        if r in (s or ''):
            return r
    return None


def read_csv(path):
    raw = open(path, 'rb').read()
    for enc in ('utf-8-sig', 'cp932'):
        try:
            text = raw.decode(enc)
            break
        except UnicodeDecodeError:
            continue
    else:
        sys.exit('文字コードが読めない: ' + path)
    rd = csv.DictReader(io.StringIO(text, newline=''))
    rows = [{k: (v or '').strip() for k, v in r.items() if k} for r in rd]
    return rd.fieldnames or [], rows


def kind(fields):
    f = set(fields)
    if '交通手段' in f:
        return '交通費'
    if '経費種別' in f:
        return '経費'
    if {'氏名', 'ホテル名', '金額'} <= f:
        return '宿'
    if {'項目', '値'} <= f:
        return '直し'
    if {'氏名', '店舗', '日付', '職種'} <= f:
        return '稼働日'
    return None


class Person:
    def __init__(self, name):
        self.name = name
        self.day_role = {}
        self.legs = []
        self.fare = 0
        self.other = 0
        self.notes = []
        self.hotels = []
        self.route = ''
        self.fix = {}
        self.src = []


class Store:
    def __init__(self, name):
        self.name = name
        self.people = collections.OrderedDict()
        self.taxi = []
        self.fix = {}

    def person(self, name):
        k = key(name)
        if k not in self.people:
            self.people[k] = Person(name)
        return self.people[k]


class Run:
    def __init__(self):
        self.stop = []
        self.check = []
        self.info = []


def load(files, start, end, run):
    stores = collections.OrderedDict()
    hotels, fixes = [], []
    outside = collections.Counter()
    other_area = collections.Counter()
    for path in files:
        fields, rows = read_csv(path)
        k = kind(fields)
        base = os.path.basename(path)
        if k is None:
            run.stop.append(base + '：何の表か分からない（見出しの行を確かめる）')
            continue
        run.info.append('%s：%s（%d行）' % (base, k, len(rows)))
        if k == '宿':
            hotels += rows
            continue
        if k == '直し':
            fixes += rows
            continue
        if k == '稼働日':
            for r in rows:
                d = pdate(r.get('日付'))
                sname = r.get('店舗', '')
                if d is None or not (start <= d <= end) or not is_kanshinetsu(sname):
                    continue
                st = stores.setdefault(sname, Store(sname))
                st.person(r.get('氏名', '')).day_role.setdefault(d, r.get('職種', ''))
            continue
        for r in rows:
            d = pdate(r.get('シフト日'))
            if d is None or not (start <= d <= end):
                outside[k] += 1
                continue
            sname = r.get('店舗名', '')
            if not is_kanshinetsu(sname):
                other_area[sname or '（店舗名なし）'] += 1
                continue
            st = stores.setdefault(sname, Store(sname))
            p = st.person(r.get('スタッフ名', ''))
            p.day_role.setdefault(d, r.get('職種名', ''))
            amt = num(r.get('税込金額[円]'))
            if k == '交通費':
                fr, to = r.get('出発駅', ''), r.get('到着駅', '')
                line = '%s %s %s→%s %s %s円' % (
                    md(d), r.get('交通手段', ''), fr, to,
                    r.get('往復/片道', ''), yen(amt))
                if r.get('備考'):
                    line += '（備考：%s）' % html.unescape(r['備考'])
                if r.get('交通手段') == 'タクシー':
                    st.taxi.append((amt, '%s %s' % (p.name, line), fr, d))
                    continue
                p.fare += amt
                try:
                    no = int(r.get('明細番号') or 0)
                except ValueError:
                    no = 0
                used = pdate(r.get('利用日')) or d
                p.legs.append((used, no, fr, to, r.get('往復/片道', ''), amt))
                p.src.append('交通費 ' + line)
            else:
                desc = ' '.join(x for x in (
                    r.get('経費種別'), r.get('摘要(説明)'),
                    r.get('支払先名')) if x)
                line = '%s %s %s円' % (md(d), desc, yen(amt))
                if 'タクシー' in desc:
                    st.taxi.append((amt, '%s 経費 %s' % (p.name, line), '', d))
                    continue
                p.other += amt
                p.notes.append(line)
                p.src.append('経費 ' + line)
    for k, n in outside.items():
        run.info.append('%s：期間の外の行 %d は使っていない' % (k, n))
    for s, n in other_area.items():
        run.info.append('関信越でない店「%s」の行 %d は入れていない' % (s, n))
    return stores, hotels, fixes


def apply_hotels(stores, hotels, run):
    for r in hotels:
        nm, s = r.get('氏名', ''), r.get('店舗', '')
        if not nm:
            continue
        hit = [st for st in stores.values()
               if (not s or st.name == s) and key(nm) in st.people]
        if not hit and s and is_kanshinetsu(s):
            st = stores.setdefault(s, Store(s))
            st.person(nm)
            hit = [st]
        if len(hit) != 1:
            why = 'どの店にもいない' if not hit else '2つ以上の店にいる'
            run.stop.append('宿.csv の %s：%s（店舗の列を入れる）' % (nm, why))
            continue
        p = hit[0].people[key(nm)]
        p.hotels.append((r.get('ホテル名', ''), num(r.get('金額'))))


def apply_fixes(stores, fixes, run):
    for r in fixes:
        s, nm = r.get('店舗', ''), r.get('氏名', '')
        it, v = r.get('項目', ''), r.get('値', '')
        if s not in stores:
            if not is_kanshinetsu(s):
                run.stop.append('直し.csv の店舗「%s」が分からない' % s)
                continue
            stores[s] = Store(s)
        st = stores[s]
        if nm:
            if it not in PERSON_ITEMS:
                run.stop.append('直し.csv の項目「%s」は人には使えない' % it)
                continue
            st.person(nm).fix[it] = v
        else:
            if it not in STORE_ITEMS:
                run.stop.append('直し.csv の項目「%s」が分からない' % it)
                continue
            st.fix[it] = v


def harvest_kana(extra=None):
    m = {}
    routes = collections.defaultdict(list)
    db = 'file:%s/linesync_v2.db?mode=ro' % LS
    try:
        con = sqlite3.connect(db, uri=True)
        rows = con.execute(
            "select path from attachments where name like '%イベント費用%'"
            " and status='saved'").fetchall()
        con.close()
    except sqlite3.Error:
        rows = []
    paths = sorted({re.sub(r'^/Users/[^/]+/', HOME + '/', r[0]) for r in rows})
    pat = re.compile(r'^(.+?)\s*[（(]\s*(.+?)\s*[)）]\s*$')
    for p in paths:
        if not os.path.exists(p) or p == TEMPLATE:
            continue
        wb = openpyxl.load_workbook(p, read_only=True)
        for ws in wb.worksheets:
            if ws.title in ('記入例', 'フォーマット'):
                continue
            day = None
            for row in ws.iter_rows(min_row=2, max_row=2, min_col=3,
                                    max_col=3, values_only=True):
                day = row[0]
            for row in ws.iter_rows(min_row=FIRST, max_row=LAST,
                                    min_col=2, max_col=3, values_only=True):
                v = row[0]
                if not isinstance(v, str):
                    continue
                mm = pat.match(v.strip())
                if mm:
                    m[key(mm[1])] = (mm[1].strip(), mm[2])
                if isinstance(row[1], str) and isinstance(day, datetime.date):
                    k = key(mm[1] if mm else v)
                    routes[k].append((day.date() if hasattr(day, 'date')
                                      else day, row[1], ws.title))
        wb.close()
    for own in [os.path.join(HERE, '読み.csv')] + ([extra] if extra else []):
        if not os.path.exists(own):
            continue
        for r in read_csv(own)[1]:
            if r.get('氏名') and r.get('読み'):
                m[key(r['氏名'])] = (r['氏名'], r['読み'])
    return m, routes


def kana_fmt(k):
    return re.sub(r'\s+', '　', k.strip())


def name_fmt(n):
    parts = n.split()
    return '　'.join(parts) if len(parts) == 2 else n


def display(p, kana, warn):
    k = key(p.name)
    if k in kana:
        return '%s（%s）' % (name_fmt(p.name), kana_fmt(kana[k][1]))
    parts = p.name.split()
    if len(parts) == 2:
        cand = [v for kk, v in kana.items()
                if kk.startswith(parts[0]) and len(kk) == len(k)
                and sum(a != b for a, b in zip(kk, k)) == 1]
        if len(cand) == 1:
            warn('%s：前の担当の表では「%s」。読みはそちらから取った'
                 '（どちらの字が正しいか確かめる）' % (p.name, cand[0][0]))
            return '%s（%s）' % (name_fmt(p.name), kana_fmt(cand[0][1]))
    warn('%s：読み（カナ）が分からない。読み.csv に足す' % p.name)
    return name_fmt(p.name)


def runs_of(days):
    out, cur = [], []
    for d in sorted(days):
        if cur and (d - cur[-1]).days == 1:
            cur.append(d)
        else:
            if cur:
                out.append(cur)
            cur = [d]
    if cur:
        out.append(cur)
    return out


def origin_of(route):
    return station(re.split(r'[～〜~]', route or '')[0].replace('線', ' ')
                   .split()[-1] if route else '')


def compute(st, kana, routes, run):
    def warn(msg):
        run.check.append('%s｜%s' % (st.name, msg))

    st.area = AREA[st.name[0]]
    hits = [(st.name.find(y), y) for y in YAGO if y in st.name]
    st.yago = min(hits)[1] if hits else ''
    if not st.yago:
        warn('屋号が分からない')
    days = sorted({d for p in st.people.values() for d in p.day_role})
    try:
        st.start = pdate(st.fix['開始日']) if '開始日' in st.fix else days[0]
        st.end = pdate(st.fix['終了日']) if '終了日' in st.fix else days[-1]
    except IndexError:
        run.stop.append('%s：稼働日が1日も分からない（直し.csv に開始日・終了日）'
                        % st.name)
        st.start = st.end = None
    cnt = collections.Counter(
        station(leg[3]) for p in st.people.values() for leg in p.legs)
    st.station = cnt.most_common(1)[0][0] if cnt else ''
    n, local = collections.Counter(), collections.Counter()
    for p in st.people.values():
        for d, r in p.day_role.items():
            role = role_of(r)
            if role is None:
                warn('%s %s：職種「%s」が分からない' % (p.name, md(d), r))
                continue
            n[role] += 1
        if not p.hotels:
            for run_ in runs_of(p.day_role):
                if len(run_) >= 2:
                    for d in run_:
                        role = role_of(p.day_role[d])
                        if role:
                            local[role] += 1
    st.ninichi = {r: num(st.fix.get(r, n[r])) for r, _ in ROLES}
    st.local = {r: num(st.fix.get('現地' + r, local[r])) for r, _ in ROLES}
    for r, _ in ROLES:
        if r in st.fix and num(st.fix[r]) != n[r]:
            warn('%sの人日：シフトークでは %d、直し.csv の %s を使った'
                 % (r, n[r], st.fix[r]))
    if '物品配送費' in st.fix:
        st.haiso = num(st.fix['物品配送費'])
    else:
        st.haiso = None
    if 'タクシー' in st.fix:
        csv_taxi = sum(t[0] for t in st.taxi)
        st.taxi_total = num(st.fix['タクシー'])
        if st.taxi and csv_taxi != st.taxi_total:
            warn('タクシー：シフトークでは %s円、直し.csv の %s円を使った'
                 % (yen(csv_taxi), yen(st.taxi_total)))
    else:
        st.taxi_total = sum(t[0] for t in st.taxi)
    froms = {station(t[2]) for t in st.taxi if t[2]}
    if 'タクシー区間' in st.fix:
        st.taxi_label = st.fix['タクシー区間']
    elif len(froms) == 1:
        st.taxi_label = '%s～店舗' % froms.pop()
    else:
        st.taxi_label = 'ホテル～店舗'

    order = {r: i for i, (r, _) in enumerate(ROLES)}

    def sort_key(item):
        p = item[1]
        roles = [order.get(role_of(r), 9) for r in p.day_role.values()]
        return min(roles) if roles else 9

    people = [p for _, p in sorted(st.people.items(), key=sort_key)]
    lines = []
    share = st.taxi_total / len(people) if people else 0
    for p in people:
        p.legs.sort()
        if '区間' in p.fix:
            p.route = p.fix['区間']
        elif p.legs:
            p.route = '%s～%s' % (station(p.legs[0][2]), st.station)
        if '往復料金' in p.fix:
            if p.legs and num(p.fix['往復料金']) != p.fare:
                warn('%s の交通費：シフトークでは %s円、直し.csv の %s円を使った'
                     % (p.name, yen(p.fare), yen(num(p.fix['往復料金']))))
            p.fare = num(p.fix['往復料金'])
        if 'その他' in p.fix:
            p.other = num(p.fix['その他'])
        past = [x for x in routes.get(key(p.name), []) if x[0] < st.start] \
            if st.start else []
        if p.route and past:
            last = max(past)
            a, b = origin_of(p.route), origin_of(last[1])
            if a and b and a not in b and b not in a:
                warn('%s：起点が「%s」。%s の表では「%s」だった'
                     % (p.name, a, md(last[0]), b))
        if not p.legs and '往復料金' not in p.fix:
            warn('%s：シフトークに交通費の入力が無い' % p.name)
        if not p.day_role:
            warn('%s：稼働日が分からない（人日に入っていない）' % p.name)
        if not p.hotels and p.legs:
            home = station(p.legs[0][2])
            by_day = collections.defaultdict(list)
            for leg in p.legs:
                by_day[leg[0]].append(leg)
            away = [d for d, legs in by_day.items()
                    if any(x[4] == '片道' for x in legs)
                    and not any(station(x[3]) == home for x in legs)]
            if away:
                warn('%s：%s は片道だけで帰っていない。宿が無い（宿.csv を確かめる）'
                     % (p.name, '・'.join(md(d) for d in sorted(away))))
        if p.notes:
            warn('%s：その他に入れた経費 %s' % (p.name, '／'.join(p.notes)))
        hotel_amt = sum(h[1] for h in p.hotels)
        if len(p.hotels) > 1:
            f_val = '=' + '+'.join(str(h[1]) for h in p.hotels)
        elif p.hotels:
            f_val = p.hotels[0][1]
        else:
            f_val = 0
        e_val = '、'.join(h[0] for h in p.hotels) if p.hotels else '-'
        p.total = p.fare + hotel_amt + p.other
        p.per_day = None
        if p.day_role:
            p.per_day = (p.total + share) / len(p.day_role)
            if p.per_day > CAP[st.area]:
                warn('%s：1日あたり %s円で、%sの上限 %s円を超える'
                     % (p.name, yen(p.per_day), st.area, yen(CAP[st.area])))
        fare_val = p.fare if (p.legs or '往復料金' in p.fix) else None
        lines.append([display(p, kana, warn), p.route, fare_val,
                      e_val, f_val, p.other or None])
    if st.taxi_total:
        lines.append(['タクシー', st.taxi_label, st.taxi_total,
                      None, None, None])
    if len(lines) > LAST - FIRST + 1:
        run.stop.append('%s：%d行あり、先方の形（10行）に入らない'
                        % (st.name, len(lines)))
    st.lines = lines
    st.people_sorted = people
    st.share = share


class Err:
    def __init__(self, code):
        self.code = code


class XErr(Exception):
    pass


def col_n(c):
    n = 0
    for ch in c:
        n = n * 26 + ord(ch) - 64
    return n


def col_s(n):
    s = ''
    while n:
        n, r = divmod(n - 1, 26)
        s = chr(65 + r) + s
    return s


def split_ref(ref):
    m = re.match(r'([A-Z]+)(\d+)$', ref)
    return m[1], int(m[2])


def shift_formula(text, dr, dc):
    def sub(m):
        c, r = m[2], int(m[4])
        if not m[1]:
            c = col_s(col_n(c) + dc)
        if not m[3]:
            r += dr
        return '%s%s%s%d' % (m[1], c, m[3], r)
    return re.sub(r'(\$?)([A-Z]{1,3})(\$?)(\d+)', sub, text)


def cell_of(sd, idx, ref):
    if ref in idx:
        return idx[ref]
    c_letters, r = split_ref(ref)
    row = None
    for el in sd.findall(q('row')):
        if int(el.get('r')) == r:
            row = el
            break
    if row is None:
        row = etree.Element(q('row'))
        row.set('r', str(r))
        rows = sd.findall(q('row'))
        after = [el for el in rows if int(el.get('r')) < r]
        if after:
            after[-1].addnext(row)
        else:
            sd.insert(0, row)
    c = etree.Element(q('c'))
    c.set('r', ref)
    before = [el for el in row.findall(q('c'))
              if col_n(split_ref(el.get('r'))[0]) < col_n(c_letters)]
    if before:
        before[-1].addnext(c)
    else:
        row.insert(0, c)
    idx[ref] = c
    return c


def put(c, val):
    for ch in list(c):
        c.remove(ch)
    c.attrib.pop('t', None)
    if val is None or val == '':
        return
    if isinstance(val, str) and val.startswith('='):
        etree.SubElement(c, q('f')).text = val[1:]
    elif isinstance(val, datetime.date):
        etree.SubElement(c, q('v')).text = str(
            (val - datetime.date(1899, 12, 30)).days)
    elif isinstance(val, (int, float)):
        etree.SubElement(c, q('v')).text = numtxt(val)
    else:
        c.set('t', 'inlineStr')
        is_ = etree.SubElement(c, q('is'))
        etree.SubElement(is_, q('t')).text = str(val)


def numtxt(x):
    if isinstance(x, float) and x.is_integer():
        return str(int(x))
    return repr(x) if isinstance(x, float) else str(x)


def recalc(sd):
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
        mref, text = shared[f.get('si')]
        (mc, mr), (cc, cr) = split_ref(mref), split_ref(ref)
        return shift_formula(text, cr - mr, col_n(cc) - col_n(mc))

    memo = {}

    def val(ref):
        if ref in memo:
            return memo[ref]
        c = cells.get(ref)
        res = None
        if c is not None:
            fx = formula(ref)
            if fx is not None:
                res = evaluate(fx, val)
            else:
                t, v = c.get('t'), c.find(q('v'))
                if t == 'inlineStr':
                    res = ''.join(c.itertext())
                elif t in ('s', 'str'):
                    res = 'text'
                elif t == 'e':
                    res = Err(v.text if v is not None else '#N/A')
                elif v is not None and v.text is not None:
                    res = float(v.text)
        memo[ref] = res
        return res

    for ref, c in cells.items():
        if formula(ref) is None:
            continue
        res = val(ref)
        v = c.find(q('v'))
        if v is None:
            v = etree.SubElement(c, q('v'))
        if isinstance(res, Err):
            c.set('t', 'e')
            v.text = res.code
        else:
            c.attrib.pop('t', None)
            v.text = numtxt(float(res or 0))
    return val


def evaluate(fx, val):
    rng = re.compile(r'SUM\(\$?([A-Z]+)\$?(\d+):\$?([A-Z]+)\$?(\d+)\)')
    expr = rng.sub(lambda m: '_sum("%s%s","%s%s")' % (m[1], m[2], m[3], m[4]),
                   fx)
    expr = re.sub(r'(?<![A-Z"])\$?([A-Z]{1,3})\$?(\d+)(?![\d"])',
                  lambda m: '_v("%s%s")' % (m[1], m[2]), expr)

    def _v(r):
        x = val(r)
        if isinstance(x, Err):
            raise XErr(x.code)
        if x is None:
            return 0
        if isinstance(x, str):
            raise XErr('#VALUE!')
        return x

    def _sum(a, b):
        (ac, ar), (bc, br) = split_ref(a), split_ref(b)
        tot = 0
        for r in range(ar, br + 1):
            for c in range(col_n(ac), col_n(bc) + 1):
                x = val('%s%d' % (col_s(c), r))
                if isinstance(x, Err):
                    raise XErr(x.code)
                if isinstance(x, (int, float)):
                    tot += x
        return tot

    try:
        return eval(expr, {'__builtins__': {}}, {'_v': _v, '_sum': _sum})
    except ZeroDivisionError:
        return Err('#DIV/0!')
    except XErr as e:
        return Err(e.args[0])


def fill_sheet(xml, st):
    root = etree.fromstring(xml)
    root.set(q('uid', NS_XR), '{%s}' % str(uuid.uuid4()).upper())
    sd = root.find(q('sheetData'))
    idx = {c.get('r'): c for c in sd.iter(q('c'))}
    vals = {'B2': 'フロンチャー', 'C2': st.start, 'E2': st.end,
            'F2': st.area, 'G2': st.yago, 'H2': st.name,
            'G13': st.haiso}
    for r, row in ROLES:
        vals['D%d' % row] = st.ninichi[r]
        vals['F%d' % row] = st.local[r]
    for i, line in enumerate(st.lines[:LAST - FIRST + 1]):
        for col, v in zip('BCDEFG', line):
            vals['%s%d' % (col, FIRST + i)] = v
    for ref, v in vals.items():
        put(cell_of(sd, idx, ref), v)
    val = recalc(sd)
    st.h24 = val('H24')
    st.d24, st.f24 = val('D24'), val('F24')
    return etree.tostring(root, xml_declaration=True, encoding='UTF-8',
                          standalone=True)


def resolve(base, target):
    if target.startswith('/'):
        return target[1:]
    parts = os.path.dirname(base).split('/') + target.split('/')
    out = []
    for p in parts:
        if p == '..':
            out.pop()
        elif p and p != '.':
            out.append(p)
    return '/'.join(out)


def rels_of(part):
    d, b = os.path.split(part)
    return '%s/_rels/%s.rels' % (d, b)


def tostr(el):
    return etree.tostring(el, xml_declaration=True, encoding='UTF-8',
                          standalone=True)


def select_sheet(parts, wb, wrels, name):
    """開いたときに出るシートを1つにする（ほかに選択が残るとグループになり、両方に書き込まれる）"""
    sheets = list(wb.find(q('sheets')))
    bv = wb.find(q('bookViews'))
    if bv is not None:
        for v in bv:
            v.set('activeTab', str([s.get('name') for s in sheets].index(name)))
    target = {r.get('Id'): r.get('Target') for r in wrels}
    for s in sheets:
        part = resolve('xl/workbook.xml', target[s.get(q('id', NS_R))])
        b = parts[part]
        m = re.search(rb'<(?:\w+:)?sheetView\b[^>]*>', b)
        if not m:
            continue
        tag = re.sub(rb'\s+tabSelected="[^"]*"', b'', m.group(0))
        if s.get('name') == name:
            tag = re.sub(rb'^(<(?:\w+:)?sheetView)', rb'\1 tabSelected="1"', tag)
        parts[part] = b[:m.start()] + tag + b[m.end():]


def build(stores, out_path):
    z = zipfile.ZipFile(TEMPLATE)
    parts = collections.OrderedDict((n, z.read(n)) for n in z.namelist())
    z.close()
    wb = etree.fromstring(parts['xl/workbook.xml'])
    wrels = etree.fromstring(parts['xl/_rels/workbook.xml.rels'])
    ct = etree.fromstring(parts['[Content_Types].xml'])
    overrides = {o.get('PartName'): o for o in ct.findall(q('Override', NS_CT))}
    rel_by_id = {r.get('Id'): r for r in wrels}
    sheets_el = wb.find(q('sheets'))
    old = list(sheets_el)
    old_names = [s.get('name') for s in old]
    fmt = old[old_names.index('フォーマット')]
    fmt_part = resolve('xl/workbook.xml',
                       rel_by_id[fmt.get(q('id', NS_R))].get('Target'))
    fmt_rels = etree.fromstring(parts[rels_of(fmt_part)])

    def drop(part):
        parts.pop(part, None)
        o = overrides.pop('/' + part, None)
        if o is not None:
            ct.remove(o)

    for s in old:
        if s.get('name') in ('記入例', 'フォーマット'):
            continue
        rel = rel_by_id[s.get(q('id', NS_R))]
        part = resolve('xl/workbook.xml', rel.get('Target'))
        rp = rels_of(part)
        if rp in parts:
            for r in etree.fromstring(parts[rp]):
                sub = resolve(part, r.get('Target'))
                drop(rels_of(sub))
                drop(sub)
            drop(rp)
        drop(part)
        wrels.remove(rel)
        sheets_el.remove(s)
    for r in list(wrels):
        if r.get('Type').endswith('/calcChain'):
            drop(resolve('xl/workbook.xml', r.get('Target')))
            wrels.remove(r)
    calc = wb.find(q('calcPr'))
    if calc is not None:
        calc.set('fullCalcOnLoad', '1')

    next_id = max(int(s.get('sheetId')) for s in old) + 1
    for i, st in enumerate(stores):
        n = 101 + i
        part = 'xl/worksheets/sheet%d.xml' % n
        parts[part] = fill_sheet(parts[fmt_part], st)
        new_rels = etree.fromstring(tostr(fmt_rels))
        for r in new_rels:
            src = resolve(fmt_part, r.get('Target'))
            dst_name = re.sub(r'\d+(\.\w+)$', r'%d\1' % n,
                              os.path.basename(src))
            dst = os.path.dirname(src) + '/' + dst_name
            parts[dst] = parts[src]
            r.set('Target', re.sub(r'[^/]+$', dst_name, r.get('Target')))
            if '/' + src in overrides:
                o = etree.SubElement(ct, q('Override', NS_CT))
                o.set('PartName', '/' + dst)
                o.set('ContentType', overrides['/' + src].get('ContentType'))
        parts[rels_of(part)] = tostr(new_rels)
        o = etree.SubElement(ct, q('Override', NS_CT))
        o.set('PartName', '/' + part)
        o.set('ContentType', overrides['/' + fmt_part].get('ContentType'))
        rid = 'rId%d' % (1000 + n)
        rel = etree.SubElement(wrels, q('Relationship', NS_PR))
        rel.set('Id', rid)
        rel.set('Type', NS_R + '/worksheet')
        rel.set('Target', 'worksheets/sheet%d.xml' % n)
        sh = etree.Element(q('sheet'))
        sh.set('name', st.name)
        sh.set('sheetId', str(next_id))
        sh.set(q('id', NS_R), rid)
        next_id += 1
        fmt.addprevious(sh)

    final = [s.get('name') for s in sheets_el]
    dn = wb.find(q('definedNames'))
    pa_tpl = None
    if dn is not None:
        for d in list(dn):
            ls = d.get('localSheetId')
            if ls is None:
                continue
            name = old_names[int(ls)]
            if name == 'フォーマット' and d.get('name') == '_xlnm.Print_Area':
                pa_tpl = d.text.split('!', 1)[1]
            if name in ('記入例', 'フォーマット'):
                d.set('localSheetId', str(final.index(name)))
            else:
                dn.remove(d)
        for st in stores:
            d = etree.SubElement(dn, q('definedName'))
            d.set('name', '_xlnm.Print_Area')
            d.set('localSheetId', str(final.index(st.name)))
            d.text = "'%s'!%s" % (st.name.replace("'", "''"),
                                  pa_tpl or '$A$1:$J$28')
    app = etree.fromstring(parts['docProps/app.xml'])
    titles = app.find('.//' + q('TitlesOfParts', NS_EP))
    heads = app.find('.//' + q('HeadingPairs', NS_EP))
    if titles is not None and heads is not None:
        names = list(final)
        if dn is not None:
            for d in dn:
                if d.get('name') == '_xlnm.Print_Area':
                    s = final[int(d.get('localSheetId'))]
                    qn = s if re.match(r'^\w+$', s) else "'%s'" % s
                    names.append(qn + '!Print_Area')
        vec = titles.find(q('vector', NS_VT))
        for ch in list(vec):
            vec.remove(ch)
        for nm in names:
            etree.SubElement(vec, q('lpstr', NS_VT)).text = nm
        vec.set('size', str(len(names)))
        i4 = heads.findall('.//' + q('i4', NS_VT))
        if len(i4) >= 1:
            i4[0].text = str(len(final))
        if len(i4) >= 2:
            i4[1].text = str(len(names) - len(final))
        parts['docProps/app.xml'] = tostr(app)
    if stores:
        select_sheet(parts, wb, wrels, stores[0].name)
    parts['xl/workbook.xml'] = tostr(wb)
    parts['xl/_rels/workbook.xml.rels'] = tostr(wrels)
    parts['[Content_Types].xml'] = tostr(ct)
    tmp = out_path + '.part'
    with zipfile.ZipFile(tmp, 'w', zipfile.ZIP_DEFLATED) as zo:
        zo.writestr('[Content_Types].xml', parts.pop('[Content_Types].xml'))
        for n, b in parts.items():
            zo.writestr(n, b)
    os.replace(tmp, out_path)


def area_order(st):
    return (list(AREA).index(st.name[0]), st.name)


def page(name, start, end, stores, run, out_xlsx):
    total = sum(st.h24 for st in stores
                if isinstance(st.h24, (int, float)))
    e = html.escape
    h = ['<!doctype html><html lang="ja"><head><meta charset="utf-8">',
         '<meta name="viewport" content="width=device-width,initial-scale=1">'
         '<meta name="color-scheme" content="light">',
         '<title>確認 %s</title><style>' % e(name),
         'body{font:14px/1.6 -apple-system,"Hiragino Sans",sans-serif;'
         'color:#1f2328;background:#fff;margin:24px auto;max-width:1100px;padding:0 16px}',
         'h1{font-size:20px}h2{font-size:16px;margin-top:28px}'
         'h3{font-size:14px;margin:20px 0 6px}',
         'table{border-collapse:collapse;width:100%;margin:6px 0}',
         'th,td{border:1px solid #d0d7de;padding:4px 8px;text-align:left;'
         'vertical-align:top}th{background:#f6f8fa;font-weight:600}',
         'td.n{text-align:right;font-variant-numeric:tabular-nums}',
         '.ng{color:#b42318;font-weight:600}.muted{color:#656d76}',
         'details{margin:4px 0}summary{cursor:pointer;color:#0969da}',
         'ol li{margin:2px 0}.wrap{overflow-x:auto}'
         'td,th{white-space:nowrap}</style></head><body>']
    h.append('<h1>イベント費用（%s分）</h1>' % e(name))
    h.append('<p>%s ／ 期間 %s〜%s ／ %d店 ／ 交通・宿泊の合計（税込）'
             '<b>%s円</b></p>' % (e(os.path.basename(out_xlsx)), md(start),
                                md(end), len(stores), yen(total)))
    if run.stop:
        h.append('<h2 class="ng">止まった所（%d件）</h2><ol>' % len(run.stop))
        h += ['<li>%s</li>' % e(x) for x in run.stop]
        h.append('</ol>')
    h.append('<h2>確かめること（%d件）</h2>' % len(run.check))
    if run.check:
        h.append('<ol>' + ''.join('<li>%s</li>' % e(x) for x in run.check)
                 + '</ol>')
    else:
        h.append('<p>なし</p>')
    h.append('<h2>店ごと</h2><div class="wrap"><table><tr><th>店</th><th>期間</th>'
             '<th>人日 DL／CL／キャッチ</th><th>現地採用</th><th>交通費</th>'
             '<th>宿泊費</th><th>タクシー</th><th>合計（税込）</th></tr>')
    for st in stores:
        h.append('<tr><td>%s</td><td>%s〜%s</td><td>%s</td><td>%s</td>'
                 '<td class="n">%s</td><td class="n">%s</td>'
                 '<td class="n">%s</td><td class="n"><b>%s</b></td></tr>' % (
                     e(st.name), md(st.start) if st.start else '?',
                     md(st.end) if st.end else '?',
                     '／'.join(str(st.ninichi[r]) for r, _ in ROLES),
                     '／'.join(str(st.local[r]) for r, _ in ROLES),
                     yen(st.d24 - st.taxi_total), yen(st.f24),
                     yen(st.taxi_total),
                     yen(st.h24) if isinstance(st.h24, (int, float)) else '?'))
    h.append('</table></div>')
    for st in stores:
        h.append('<h3>%s（%s・上限 1日 %s円）</h3>' % (
            e(st.name), st.area, yen(CAP[st.area])))
        h.append('<div class="wrap"><table><tr><th>氏名</th><th>日</th>'
                 '<th>区間</th>'
                 '<th>交通費</th><th>宿</th><th>宿泊費</th><th>その他</th>'
                 '<th>1日あたり</th></tr>')
        for p in st.people_sorted:
            days = '・'.join(md(d) for d in sorted(p.day_role))
            per = ''
            if p.per_day is not None:
                cls = ' ng' if p.per_day > CAP[st.area] else ''
                per = '<span class="%s">%s</span>' % (cls.strip(),
                                                      yen(p.per_day))
            h.append('<tr><td>%s</td><td>%s</td><td>%s</td><td class="n">%s'
                     '</td><td>%s</td><td class="n">%s</td><td class="n">%s'
                     '</td><td class="n">%s</td></tr>' % (
                         e(p.name), days, e(p.route), yen(p.fare),
                         e('、'.join(x[0] for x in p.hotels)) or '-',
                         yen(sum(x[1] for x in p.hotels)), yen(p.other), per))
        if st.taxi_total:
            h.append('<tr><td>タクシー</td><td></td><td>%s</td>'
                     '<td class="n">%s</td><td></td><td></td><td></td>'
                     '<td></td></tr>' % (
                         e(st.taxi_label), yen(st.taxi_total)))
        h.append('</table></div>')
        src = []
        for p in st.people_sorted:
            src += ['%s｜%s' % (p.name, s) for s in p.src]
        src += ['タクシー｜' + t[1] for t in st.taxi]
        if src:
            h.append('<details><summary>出どころ（シフトークの行 %d）</summary>'
                     '<ul>%s</ul></details>' % (
                         len(src), ''.join('<li>%s</li>' % e(s) for s in src)))
    if run.info:
        h.append('<details><summary>読んだファイル</summary><ul>%s</ul>'
                 '</details>' % ''.join('<li>%s</li>' % e(x) for x in run.info))
    h.append('</body></html>')
    return '\n'.join(h)


def write_days(path, stores):
    with open(path, 'w', encoding='utf-8-sig', newline='') as f:
        w = csv.writer(f)
        w.writerow(['店舗', '氏名', '週の開始日', '開始日', '終了日', '日数'])
        for st in stores:
            for p in st.people.values():
                if not p.day_role:
                    continue
                ds = sorted(p.day_role)
                w.writerow([st.name, key(p.name), st.start.isoformat(),
                            ds[0].isoformat(), ds[-1].isoformat(), len(ds)])


def spread(total, days):
    """額を日に割る（1円未満は最後の日へ）"""
    days = sorted(days)
    if not days or not total:
        return {}
    each = int(total) // len(days)
    out = {d: each for d in days}
    out[days[-1]] += int(total) - each * len(days)
    return out


def nearest(d, days):
    after = [x for x in days if x >= d]
    return min(after) if after else max(days)


def daily(st):
    """店×日の額（税込）と人数。費用報告書（先方の行は人の組み合わせで日を分ける）を埋める元"""
    days = sorted({d for p in st.people.values() for d in p.day_role})
    if not days and st.start:
        days = [st.start]
    if not days:
        return {}
    row = {d: {'交通費': 0, '宿泊費': 0, 'タクシー': 0, 'その他': 0, '配送費': 0,
               'ディレクター': 0, 'クローザー': 0, 'キャッチ': 0, '現地': 0}
           for d in days}

    def add(d, k, v):
        row[nearest(d, days)][k] += v

    for p in st.people.values():
        mine = sorted(p.day_role) or days
        if p.legs and '往復料金' not in p.fix:
            for leg in p.legs:
                add(leg[0], '交通費', leg[5])
        else:
            for d, v in spread(p.fare, mine).items():
                add(d, '交通費', v)
        for d, v in spread(sum(h[1] for h in p.hotels), mine).items():
            add(d, '宿泊費', v)
        for d, v in spread(p.other, mine).items():
            add(d, 'その他', v)
        local = set()
        if not p.hotels:
            for run_ in runs_of(p.day_role):
                if len(run_) >= 2:
                    local.update(run_)
        for d, r in p.day_role.items():
            role = role_of(r)
            if role:
                row[d][role] += 1
                if d in local:
                    row[d]['現地'] += 1
    if st.taxi and sum(t[0] for t in st.taxi) == st.taxi_total:
        for t in st.taxi:
            add(t[3], 'タクシー', t[0])
    else:
        for d, v in spread(st.taxi_total, days).items():
            add(d, 'タクシー', v)
    if st.haiso:
        add(st.start or days[0], '配送費', st.haiso)
    return row


def write_daily(path, stores, run):
    head = ['店舗', '日付', '交通費', '宿泊費', 'タクシー', 'その他', '配送費',
            'ディレクター', 'クローザー', 'キャッチ', '現地', '現地は直し']
    with open(path, 'w', encoding='utf-8-sig', newline='') as f:
        w = csv.writer(f)
        w.writerow(head)
        for st in stores:
            row = daily(st)
            fixed = any(('現地' + r) in st.fix for r, _ in ROLES)
            money = sum(v[k] for v in row.values()
                        for k in ('交通費', '宿泊費', 'タクシー', 'その他', '配送費'))
            if isinstance(st.h24, (int, float)) and round(st.h24) != money:
                run.check.append('%s：日ごとに分けた合計 %s円 が表の合計 %s円 と違う'
                                 % (st.name, yen(money), yen(st.h24)))
            for d in sorted(row):
                v = row[d]
                w.writerow([st.name, d.isoformat()] + [v[k] for k in head[2:11]]
                           + [1 if fixed else 0])


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument('--name', required=True)
    ap.add_argument('--start', required=True)
    ap.add_argument('--end', required=True)
    ap.add_argument('--in', dest='indir')
    ap.add_argument('--csv', nargs='*', default=[])
    ap.add_argument('--out', default=os.path.join(HERE, '出力'))
    ap.add_argument('--kana', help='読み.csv（氏名,読み）。台帳から')
    a = ap.parse_args(argv)
    start, end = pdate(a.start), pdate(a.end)
    files = list(a.csv)
    if a.indir:
        files += sorted(glob.glob(os.path.join(a.indir, '*.csv')))
    if not files:
        sys.exit('CSV がない')
    run = Run()
    stores, hotels, fixes = load(files, start, end, run)
    apply_hotels(stores, hotels, run)
    apply_fixes(stores, fixes, run)
    if not stores:
        sys.exit('期間内の関信越の行がない')
    kana, routes = harvest_kana(a.kana)
    ordered = sorted(stores.values(), key=area_order)
    for st in ordered:
        compute(st, kana, routes, run)
    seen = collections.defaultdict(list)
    for st in ordered:
        for p in st.people.values():
            for d in p.day_role:
                seen[(key(p.name), d)].append((p.name, st.name))
    for (k, d), v in sorted(seen.items(), key=lambda x: x[0][1]):
        if len(v) > 1:
            run.check.append('%s：%s に %s の2店に入っている' % (
                v[0][0], md(d), '・'.join(s for _, s in v)))
    os.makedirs(a.out, exist_ok=True)
    out_xlsx = os.path.join(
        a.out, '【株式会社フロンチャー】 イベント費用（%s分）.xlsx' % a.name)
    if run.stop:
        for x in run.stop:
            print('止まった：' + x)
        out_xlsx = os.path.join(a.out, '（直してから）イベント費用（%s分）.xlsx'
                                % a.name)
    build(ordered, out_xlsx)
    write_days(os.path.join(a.out, '人ごとの日_%s.csv' % a.name), ordered)
    write_daily(os.path.join(a.out, '日ごと_%s.csv' % a.name), ordered, run)
    out_html = os.path.join(a.out, '確認_%s.html' % a.name)
    with open(out_html, 'w', encoding='utf-8') as f:
        f.write(page(a.name, start, end, ordered, run, out_xlsx))
    for st in ordered:
        print('%s｜人日 %s｜合計 %s円' % (
            st.name, '/'.join(str(st.ninichi[r]) for r, _ in ROLES),
            yen(st.h24) if isinstance(st.h24, (int, float)) else '?'))
    print('確かめること %d件 ／ 止まった所 %d件' % (len(run.check), len(run.stop)))
    print(out_xlsx)
    print(out_html)
    return ordered, run


if __name__ == '__main__':
    main()
