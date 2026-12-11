import collections
import csv
import json
import os
import re
import sys
import tempfile
import warnings
import zipfile

import openpyxl

warnings.filterwarnings('ignore')
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.environ.get('MW_DIR') or os.path.dirname(HERE))
import make_week as mw  # noqa: E402
import ooxml_check  # noqa: E402

A = mw.LS + '/store/attachments/a6ee151993d2/'
KOTSU = A + 'f799af779fbb3000.csv'
KEIHI = A + '54d7fced08a4b719.csv'
ORIG = A + '724323cc7fc5a459.xlsx'
SAKURA = '栃）コジマ×ビックカメラさくら店'
KASUKABE = '埼）ヤマダデンキＴＬＳ春日部本店'
HANYU = '埼）ジョーシン羽生イオンモール店'


def orig():
    wb = openpyxl.load_workbook(ORIG, data_only=False)
    out = {}
    for ws in wb.worksheets:
        if ws.title in ('記入例', 'フォーマット'):
            continue
        rows = []
        for r in range(14, 24):
            b = ws.cell(r, 2).value
            if isinstance(b, str):
                rows.append([ws.cell(r, c).value for c in range(2, 8)])
        out[ws.title] = {
            'rows': rows,
            'nin': [ws['D6'].value, ws['D7'].value, ws['D8'].value],
            'local': [ws['F6'].value, ws['F7'].value, ws['F8'].value],
        }
    return out


def real(key):
    """本物の名前は手元の local_names.json だけに置く（GitHub に上げない。本物のファイルで確かめる試験はこの Mac でだけ動く）"""
    with open(os.path.join(HERE, 'local_names.json'), encoding='utf-8') as f:
        return json.load(f)[key]


def write_csv(path, header, rows):
    with open(path, 'w', encoding='utf-8', newline='') as f:
        w = csv.writer(f)
        w.writerow(header)
        w.writerows(rows)


def base(name):
    return mw.key(re.split(r'[（(]', name)[0])


def main():
    m = orig()
    fails = []

    def check(cond, msg):
        if not cond:
            fails.append(msg)

    with tempfile.TemporaryDirectory() as td:
        hotel = [[SAKURA, r[0].split('（')[0].split('(')[0].strip(), r[3], r[4]]
                 for r in m[SAKURA]['rows'] if r[0] != 'タクシー']
        write_csv(os.path.join(td, '宿.csv'), ['店舗', '氏名', 'ホテル名', '金額'],
                  hotel)
        write_csv(os.path.join(td, '直し.csv'), ['店舗', '氏名', '項目', '値'], [
            [KASUKABE, '', 'タクシー', '6000'],
            [KASUKABE, '', 'タクシー区間', '春日部～店舗'],
            [SAKURA, '', 'タクシー', '1800'],
            [SAKURA, '', 'クローザー', '4'],
        ])
        out = os.path.join(td, 'out')
        stores, run = mw.main([
            '--name', '10月1週', '--start', '2026-10-01', '--end',
            '2026-10-04', '--csv', KOTSU, KEIHI, '--in', td, '--out', out])
        st = {s.name: s for s in stores}
        xlsx = os.path.join(out, '【株式会社フロンチャー】 イベント費用（10月1週分）.xlsx')
        check(os.path.exists(xlsx), '先方の名前のファイルが無い')

        for store in (HANYU, KASUKABE, SAKURA):
            mine = {base(l[0]): l[2] for l in st[store].lines}
            for r in m[store]['rows']:
                k = base(r[0])
                want = r[2]
                if store == SAKURA and k == '永井綾':
                    want = r[2] - 1800
                if k not in mine:
                    alt = [x for x in mine if x[:2] == k[:2]]
                    k = alt[0] if len(alt) == 1 else k
                check(mine.get(k) == want,
                      '%s %s：%s（前の担当 %s）' % (store, k, mine.get(k), want))
        def kana(s):
            mm = re.search(r'[（(](.+)[)）]', s or '')
            return mw.key(mm[1]) if mm else None
        for store in (HANYU, KASUKABE, SAKURA):
            mine = {base(l[0])[:2]: kana(l[0]) for l in st[store].lines}
            for r in m[store]['rows']:
                if r[0] == 'タクシー':
                    continue
                check(mine.get(base(r[0])[:2]) == kana(r[0]),
                      '%s %s の読み' % (store, r[0]))
        for store in (HANYU, KASUKABE, SAKURA):
            mine = {base(l[0])[:2]: l[1] for l in st[store].lines}
            for r in m[store]['rows']:
                if r[0] == 'タクシー':
                    continue
                a = (mine.get(base(r[0])[:2]) or '～').split('～')
                b = re.sub(r'駅', '', r[1]).replace('〜', '～').split('～')
                ok = a[0] and a[0] in b[0].strip() and a[1] in b[1]
                check(ok, '%s %s の区間 %s（前の担当 %s）'
                      % (store, r[0], '～'.join(a), r[1]))
        check(abs(st[HANYU].h24 - 21580) < 1, '羽生の合計 %s' % st[HANYU].h24)
        check(abs(st[KASUKABE].h24 - 14922) < 1,
              '春日部の合計 %s' % st[KASUKABE].h24)
        check(abs(st[SAKURA].h24 - (40577 - 1800)) < 1,
              'さくらの合計 %s' % st[SAKURA].h24)
        check([st[HANYU].ninichi[r] for r, _ in mw.ROLES] == m[HANYU]['nin'],
              '羽生の人日')
        check([st[HANYU].local[r] for r, _ in mw.ROLES] == m[HANYU]['local'],
              '羽生の現地採用')
        check([st[KASUKABE].local[r] for r, _ in mw.ROLES]
              == m[KASUKABE]['local'], '春日部の現地採用')
        check([st[SAKURA].ninichi[r] for r, _ in mw.ROLES] == m[SAKURA]['nin'],
              'さくらの人日')
        check([st[SAKURA].local[r] for r, _ in mw.ROLES] == [0, 0, 0],
              'さくらの現地採用（全員宿泊）')
        sak = {base(l[0]): l for l in st[SAKURA].lines}
        check(sak[real('sakura_hotel')][3] == 'ビジネスホテル　一力'
              and sak[real('sakura_hotel')][4] == 12000, 'さくらの宿')
        check(sak['タクシー'][2] == 1800, 'さくらのタクシー')

        check(any(real('needs_hotel') in x and '片道' in x for x in run.check), '宿の要る人を見逃す')
        check(not any(real('day_trip') in x and '片道' in x for x in run.check), '日帰りの人を宿ありと言う')
        import datetime
        fake = {mw.key(real('origin')): [(datetime.date(2026, 9, 20), '所沢～南羽生', 'x')]}
        r2 = mw.Run()
        mw.compute(st[HANYU], {}, fake, r2)
        check(any('起点' in x and '所沢' in x for x in r2.check), '起点の変化を見逃す')
        r3 = mw.Run()
        mw.compute(st[HANYU], {}, {mw.key(real('origin')): [(datetime.date(2026, 9, 20), '新秋津駅～南羽生駅', 'x')]}, r3)
        check(not any('起点' in x for x in r3.check), '同じ起点なのに知らせる')

        with open(os.path.join(out, '日ごと_10月1週.csv'), encoding='utf-8-sig') as f:
            days = list(csv.DictReader(f))
        check(not any('日ごとに分けた' in x for x in run.check), '日ごとの合計が表と合わない')
        for store in (HANYU, KASUKABE, SAKURA):
            mine = [r for r in days if r['店舗'] == store]
            money = sum(int(r[k]) for r in mine
                        for k in ('交通費', '宿泊費', 'タクシー', 'その他', '配送費'))
            check(money == round(st[store].h24), '%s の日ごとの合計 %d' % (store, money))
            for role, _ in mw.ROLES:
                check(role in st[store].fix
                      or sum(int(r[role]) for r in mine) == st[store].ninichi[role],
                      '%s の日ごとの%s' % (store, role))
            check(sum(int(r['現地']) for r in mine) == sum(st[store].local.values()),
                  '%s の日ごとの現地' % store)
        check(sum(int(r['タクシー']) for r in days if r['店舗'] == SAKURA) == 1800,
              'さくらのタクシーを日に入れる')

        z = zipfile.ZipFile(xlsx)
        check(z.testzip() is None, 'zip が壊れている')
        names = z.namelist()
        check('xl/calcChain.xml' not in names, 'calcChain が残っている')
        wbx = z.read('xl/workbook.xml').decode()
        sheets = re.findall(r'<sheet name="([^"]+)"', wbx)
        check(sheets[0] == '記入例' and sheets[-1] == 'フォーマット',
              'シートの並び %s' % sheets)
        loc = re.findall(r'localSheetId="(\d+)"', wbx)
        dup = [k for k, v in collections.Counter(loc).items() if v > 1]
        check(not dup, '印刷範囲が重なっている %s' % dup)
        check(len(loc) == len(sheets), '印刷範囲の数 %d／%d' % (len(loc), len(sheets)))
        for n in names:
            if re.match(r'xl/worksheets/_rels/sheet\d+\.xml\.rels$', n):
                check('drawing' in z.read(n).decode(), n + ' に図形が無い')
        wb = openpyxl.load_workbook(xlsx, data_only=True)
        check(wb.sheetnames == sheets, 'openpyxl で開けない')
        bad = ooxml_check.check(xlsx)[2]
        check(not bad, 'Excel が修復を聞く恐れ %s' % bad)
        sel = [w.title for w in wb.worksheets if w.sheet_view.tabSelected]
        check(wb.active.title == sheets[1] and sel == [sheets[1]],
              '開いたときのシート %s・選択 %s' % (wb.active.title, sel))
        ws = wb[SAKURA]
        check(ws['C2'].is_date, '実施日が日付でない')
        check(abs((ws['H24'].value or 0) - st[SAKURA].h24) < 1, '計算済みの値が違う')
        g = wb[KASUKABE]
        check(abs(g['D27'].value - 14922 / 1.1) < 0.01, '税抜の計算')

    for f in fails:
        print('NG ' + f)
    print('OK' if not fails else 'NG %d件' % len(fails))
    return 1 if fails else 0


if __name__ == '__main__':
    sys.exit(main())
