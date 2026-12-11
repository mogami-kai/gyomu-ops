import json
import os
import shutil
import sys
import tempfile
import warnings
import zipfile

import openpyxl

warnings.filterwarnings('ignore')
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.dirname(HERE))
import make_week as mw  # noqa: E402
import make_month as mm  # noqa: E402
import ooxml_check  # noqa: E402

A = mw.LS + '/store/attachments/'
WEEKS = {
    '1w.xlsx': A + 'a6ee151993d2/724323cc7fc5a459.xlsx',
    '2w.xlsx': A + 'a6ee151993d2/457ecfc3d0ef89a5.xlsx',
    '3w.xlsx': A + 'a6ee151993d2/ca8ff6a7fc34cfa2.xlsx',
    '4w.xlsx': A + '163f202e4474/ddb808c6c0a977a3.xlsx',
}
REAL = A + '163f202e4474/603e309c6f0a7fd9.xlsx'


def local_name(key):
    """本物の名前は手元の local_names.json だけに置く（GitHub に上げない。本物のファイルで確かめる試験はこの Mac でだけ動く）"""
    with open(os.path.join(HERE, 'local_names.json'), encoding='utf-8') as f:
        return json.load(f)[key]


def real_rows():
    ws = openpyxl.load_workbook(REAL, read_only=True)[mm.SHEET]
    out = []
    for r in ws.iter_rows(min_row=mm.FIRST, max_row=mm.LAST, values_only=True):
        if not r[5] or r[1] is None or r[1].day >= 29:
            continue
        x = r[23]
        if isinstance(x, str):
            x = eval(x[1:])
        t = (r[1].date(), r[9] or 0, (r[11] or 0) + (r[12] or 0), x or 0)
        if any(t[1:]):
            out.append(t)
    return out


def main():
    tmp = tempfile.mkdtemp()
    try:
        src = os.path.join(tmp, 'in')
        os.makedirs(src)
        for n, p in WEEKS.items():
            shutil.copy(p, os.path.join(src, n))
        rows, totals, sums, run = mm.main(['--month', '2026-10', '--in', src,
                                           '--out', os.path.join(tmp, 'out')])
        real = real_rows()
        assert len(rows) == len(real), (len(rows), len(real))
        assert sums['AB'] == sum(j + m + x for _, j, m, x in real) == 1723861, sums
        assert not run.stop, run.stop
        ours = sorted((x.start, x.rail or 0, x.taxi or 0, x.hotel or 0) for x in rows)
        miss = [t for t in sorted(real) if t not in ours]
        assert len(miss) <= 4, miss
        shiki = [x for x in rows if x.name == local_name('month_person') and x.store.endswith('宇都宮本店')]
        assert shiki and shiki[0].taxi == 1400
        assert any('シート「埼）ビックカメラ浦和西口」' in c for c in run.check)
        out = [os.path.join(tmp, 'out', f) for f in os.listdir(os.path.join(tmp, 'out'))
               if f.endswith('.xlsx')][0]
        assert os.path.basename(out) == '【フロンチャー】10月期_実費明細r6_RedSoKSイベント.xlsx'
        wb = openpyxl.load_workbook(out)
        ws = wb[mm.SHEET]
        assert ws['Q2'].value == '=+SUM(Q5:Q204)' or str(ws['Q2'].value).startswith('=')
        assert ws['S5'].hyperlink is not None
        assert [s for s in wb.sheetnames] == openpyxl.load_workbook(mm.TEMPLATE).sheetnames
        sel = [w.title for w in wb.worksheets if w.sheet_view.tabSelected]
        assert wb.active.title == mm.SHEET and sel == [mm.SHEET], (wb.active.title, sel)
        bad = ooxml_check.check(out)[2]
        assert bad == [], bad
        z = zipfile.ZipFile(out)
        assert not any('calcChain' in n for n in z.namelist())
        print('OK', len(rows), '行', sums['AB'])
    finally:
        shutil.rmtree(tmp)


def receipts():
    """宿の領収書を r6 の「領収書等貼付_宿泊費」の №N 段に貼る（10月の本物の r6 と同じ置き方）"""
    import csv
    from PIL import Image
    tmp = tempfile.mkdtemp()
    try:
        src = os.path.join(tmp, 'in')
        os.makedirs(src)
        for n, p in WEEKS.items():
            shutil.copy(p, os.path.join(src, n))
        rows, _, _, _ = mm.main(['--month', '2026-10', '--in', src, '--out', os.path.join(tmp, 'o1')])
        hot = [(n, x) for n, x in enumerate(rows, start=1) if x.hotel][:2]
        assert len(hot) == 2
        recs = []
        for i, (n, x) in enumerate(hot):
            for j in range(2 if i == 0 else 1):
                f = os.path.join(tmp, 'r%d%d.png' % (i, j))
                Image.new('RGB', (3000, 4000) if j == 0 else (1600, 900), (250, 250, 240)).save(f)
                recs.append({'氏名': x.name, '店舗': x.store_full, '開始日': x.start.isoformat(),
                             '終了日': x.end.isoformat(), '種類': 'ホテル', 'ファイル': f})
        recs.append({'氏名': '架空 太郎', '店舗': '群）見本店', '開始日': '2026-10-01', '終了日': '2026-10-02',
                     '種類': 'ホテル', 'ファイル': f})
        rc = os.path.join(tmp, '領収書.csv')
        with open(rc, 'w', encoding='utf-8-sig', newline='') as fh:
            w = csv.DictWriter(fh, fieldnames=list(recs[0]))
            w.writeheader()
            w.writerows(recs)
        rows2, _, sums, run = mm.main(['--month', '2026-10', '--in', src, '--out', os.path.join(tmp, 'o2'), '--receipts', rc])
        assert sums['receipts'] == {'交通': 0, '宿泊': 3}, sums['receipts']
        assert not run.stop, run.stop
        assert any('架空 太郎' in c and '合う行が無い' in c for c in run.check)
        lack = [c for c in run.check if c.startswith('宿泊費があるのに')]
        assert lack and '№%d ' % hot[0][0] not in lack[0], lack
        out = os.path.join(tmp, 'o2', [f for f in os.listdir(os.path.join(tmp, 'o2')) if f.endswith('.xlsx')][0])
        assert ooxml_check.check(out)[2] == []
        wb = openpyxl.load_workbook(out)
        ws = wb['領収書等貼付_宿泊費']
        pos = sorted((im.anchor._from.row, im.anchor._from.col) for im in ws._images)
        n0, n1 = hot[0][0], hot[1][0]
        assert len(pos) == 3
        assert pos[0][0] - 2 - 16 * (n0 - 1) in range(0, 15) and pos[0][1] in range(1, 11), (pos, n0)
        assert sorted(p[1] // 10 for p in pos if p[0] < 2 + 16 * n0) == [0, 1], pos
        assert pos[2][0] - 2 - 16 * (n1 - 1) in range(0, 15), (pos, n1)
        assert wb['領収書等貼付_交通費']._images == []
        assert os.path.getsize(out) < 6 * 1024 * 1024, os.path.getsize(out)
        print('OK 領収書', len(pos), '枚', round(os.path.getsize(out) / 1024 / 1024, 1), 'MB')
    finally:
        shutil.rmtree(tmp)


def toll():
    """特急（K列・再掲）、有料道路・駐車場（P列）、走行距離（O列）。N列（km×18＋P）は原本の式のまま、週の「その他」と1円まで合う"""
    import csv
    import re
    tmp = tempfile.mkdtemp()
    try:
        src = os.path.join(tmp, 'in')
        os.makedirs(src)
        for n, p in WEEKS.items():
            shutil.copy(p, os.path.join(src, n))
        rows0, _, sums0, _ = mm.main(['--month', '2026-10', '--in', src, '--out', os.path.join(tmp, 'o1')])
        x = next(r for r in rows0 if r.rail and not r.taxi and not r.hotel and not getattr(r, 'other', 0))
        sheet, line = re.search(r'「(.+)」(\d+)行目', x.src).groups()
        wb = openpyxl.load_workbook(os.path.join(src, x.week))
        wb[sheet].cell(int(line), 7).value = 2900
        wb.save(os.path.join(src, x.week))
        with open(os.path.join(src, '月.csv'), 'w', encoding='utf-8-sig', newline='') as fh:
            w = csv.writer(fh)
            w.writerow(['店舗', '氏名', '週の開始日', '項目', '値'])
            for it, v in (('特急', 1000), ('有料道路', 2000), ('走行距離', 50)):
                w.writerow([x.store_full, x.name, x.week_start.isoformat(), it, v])
        import contextlib
        import io
        said = io.StringIO()
        with contextlib.redirect_stdout(said):
            rows, _, sums, run = mm.main(['--month', '2026-10', '--in', src, '--out', os.path.join(tmp, 'o2')])
        assert '週の表から {:,}'.format(sums['AB']) in said.getvalue(), said.getvalue()
        assert not run.stop, run.stop
        assert sums['AB'] == sums0['AB'] + 2900, (sums['AB'], sums0['AB'])
        assert not any(x.name in c and 'その他' in c for c in run.check), [c for c in run.check if x.name in c]
        i = next(i for i, r in enumerate(rows) if r.name == x.name and r.week_start == x.week_start and r.toll)
        out = os.path.join(tmp, 'o2', [f for f in os.listdir(os.path.join(tmp, 'o2')) if f.endswith('.xlsx')][0])
        ws = openpyxl.load_workbook(out)[mm.SHEET]
        r = mm.FIRST + i
        assert (ws['K%d' % r].value, ws['O%d' % r].value, ws['P%d' % r].value) == (1000, 50, 2000), (
            ws['K%d' % r].value, ws['O%d' % r].value, ws['P%d' % r].value)
        assert str(ws['N%d' % r].value).startswith('=IF(O%d' % r) and str(ws['Q%d' % r].value).startswith('=')
        assert ooxml_check.check(out)[2] == []
        print('OK 特急・有料道路・走行距離', sums['AB'])
    finally:
        shutil.rmtree(tmp)


if __name__ == '__main__':
    main()
    receipts()
    toll()
