"""9月の首都圏 訂正版（先方に出して通った版）を、行の CSV から作り直して同じになるかを見る。
本物は LINE の保存場所を読むだけ。無い所では飛ばす。"""
import collections
import csv
import os
import sys
import tempfile
import warnings
import zipfile

import openpyxl

warnings.filterwarnings('ignore')
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.dirname(HERE))
import make_week as mw  # noqa: E402
import make_shutoken as ms  # noqa: E402
import ooxml_check  # noqa: E402

A = mw.LS + '/store/attachments/a6ee151993d2/'
FIXED = A + '3d7feabbf0d91616.xlsx'
COLMAP = dict(zip('BCDFGHIJKLMPQR', ms.COLS))


def rows_of(path):
    ws = openpyxl.load_workbook(path, data_only=False)[ms.SHEET]
    out = []
    for r in range(7, ws.max_row + 1):
        if ws['B%d' % r].value in (None, ''):
            continue
        row = {}
        for col, name in COLMAP.items():
            v = ws['%s%d' % (col, r)].value
            row[name] = '' if v is None else (str(v) if not isinstance(v, float) else mw.numtxt(v))
        out.append(row)
    return out


def values(path):
    wb = openpyxl.load_workbook(path, data_only=True)
    return wb[ms.SHEET]


def main():
    if not os.path.exists(FIXED) or not os.path.exists(ms.TEMPLATE):
        print('本物が無いので飛ばす')
        return
    want = rows_of(FIXED)
    assert len(want) == 74, len(want)
    with tempfile.TemporaryDirectory() as d:
        src = os.path.join(d, 'rows.csv')
        with open(src, 'w', encoding='utf-8-sig', newline='') as f:
            w = csv.DictWriter(f, fieldnames=ms.COLS)
            w.writeheader()
            w.writerows(want)
        rows, sums, run = ms.main(['--month', '9月', '--csv', src, '--out', d])
        assert not run.stop, run.stop
        out = os.path.join(d, '首都圏交通費等内訳書（イベント9月）.xlsx')
        got = rows_of(out)
        assert got == want, [(a, b) for a, b in zip(got, want) if a != b][:3]
        assert sums['N'] == 934738, sums['N']
        assert sums['O'] == 849758, sums['O']
        assert (sums['J'], sums['K'], sums['L'], sums['M']) == (384744, 55100, 0, 494894), sums
        weeks = collections.Counter(r['週'] for r in got)
        assert [weeks[w] for w in ('9月①', '9月②', '9月③', '9月④')] == [17, 19, 16, 22], weeks
        ws = values(out)
        assert ws['O2'].value == 934738 and ws['O4'].value == 849758 and ws['O3'].value == 84980
        assert ws['E7'].value == 4 and ws['W7'].value == '-'
        assert all(ws['B%d' % r].value in (None, '') for r in range(81, 157))
        assert ws['A156'].value == 150
        tpl = zipfile.ZipFile(ms.TEMPLATE)
        res = zipfile.ZipFile(out)
        drawings = [n for n in tpl.namelist() if n.startswith('xl/drawings/')]
        for n in drawings:
            assert res.read(n) == tpl.read(n), n
        assert 'xl/calcChain.xml' not in res.namelist()
        wbo = openpyxl.load_workbook(out)
        sel = [w.title for w in wbo.worksheets if w.sheet_view.tabSelected]
        assert wbo.active.title == ms.SHEET and sel == [ms.SHEET], (wbo.active.title, sel)
        bad = ooxml_check.check(out)[2]
        assert bad == [], bad
        wb = openpyxl.load_workbook(out)
        assert wb.sheetnames[:2] == ['交通費等内訳書', '領収書等貼付'], wb.sheetnames
        head = [wb[ms.SHEET].cell(6, c).value for c in range(2, 19)]
        head_t = [openpyxl.load_workbook(ms.TEMPLATE)[ms.SHEET].cell(6, c).value for c in range(2, 19)]
        assert head == head_t
    # 止める決まり
    with tempfile.TemporaryDirectory() as d:
        src = os.path.join(d, 'bad.csv')
        with open(src, 'w', encoding='utf-8-sig', newline='') as f:
            w = csv.DictWriter(f, fieldnames=ms.COLS)
            w.writeheader()
            w.writerow({'週': '12月①', '開始日': '3', '終了日': '6', '屋号': 'ヤマダデンキ', '店舗': 'テスト店',
                        '起点': 'A駅', '終点': 'B駅', '鉄道運賃': '1,000円+ホテル代', 'バス運賃': '0', 'タクシー': '',
                        '宿泊費': '9000', 'スタッフ名': '青木健', '移動時間': '', '宿泊有無': '無し'})
        _, _, run = ms.main(['--month', '12月', '--csv', src, '--out', d])
        assert any('数字でも足し算でもない' in x for x in run.stop), run.stop
        assert any('宿泊無しなのに' in x for x in run.stop), run.stop
        assert os.path.exists(os.path.join(d, '（直してから）首都圏交通費等内訳書（イベント12月）.xlsx'))
    print('OK', len(want), '行', sums['N'])


if __name__ == '__main__':
    main()
