"""費用報告書（週）：架空の表と架空の日ごとの計算で、フロンチャーの行だけが先週分まで埋まるか"""
import csv
import os
import re
import sys
import tempfile
import warnings
import zipfile

import openpyxl

warnings.filterwarnings('ignore')
HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.dirname(HERE))
sys.path.insert(0, HERE)
import make_report as mr  # noqa: E402
import ooxml_check  # noqa: E402
import fake_book  # noqa: E402

HEAD = ['店舗', '日付', '交通費', '宿泊費', 'タクシー', 'その他', '配送費',
        'ディレクター', 'クローザー', 'キャッチ', '現地', '現地は直し']
K, O, S = fake_book.KASUKABE, fake_book.OTA, fake_book.SAKURA
HANYU = '埼）ジョーシン羽生イオンモール店'
DAYS = [
    # 店, 日, 交通費, 宿泊費, タクシー, その他, 配送費, DL, CL, キャッチ, 現地
    (K, '2026-12-04', 1715, 0, 0, 0, 1100, 1, 2, 0, 3),
    (K, '2026-12-05', 3000, 0, 477, 0, 0, 1, 2, 1, 4),
    (K, '2026-12-06', 3000, 0, 0, 0, 0, 1, 2, 1, 4),
    (O, '2026-12-05', 5000, 6000, 0, 0, 0, 1, 1, 0, 0),
    (O, '2026-12-06', 5000, 6000, 0, 0, 0, 1, 2, 0, 0),
    (HANYU, '2026-12-05', 1000, 0, 0, 0, 0, 1, 1, 0, 2),
    (S, '2026-12-12', 9999, 0, 0, 0, 0, 1, 2, 0, 0),
]


def main():
    fails = []

    def check(cond, msg):
        if not cond:
            fails.append(msg)

    check(mr.zeinuki(1715) == 1559 and mr.zeinuki(6477) == 5888 and mr.zeinuki(7500) == 6818
          and mr.zeinuki(1630) == 1482, '税抜の四捨五入（表の「税抜金額計算用」の例 7500→6818・1630→1482）')
    with tempfile.TemporaryDirectory() as td:
        book = os.path.join(td, 'book.xlsx')
        fake_book.make(book, '2026-12')
        before = openpyxl.load_workbook(book)
        indir = os.path.join(td, 'in')
        os.makedirs(indir)
        with open(os.path.join(indir, '01_日ごと_12月1週.csv'), 'w', encoding='utf-8-sig', newline='') as f:
            w = csv.writer(f)
            w.writerow(HEAD)
            for d in DAYS:
                w.writerow(list(d) + [0])
        with open(os.path.join(indir, '週の確かめること.txt'), 'w', encoding='utf-8') as f:
            f.write('12月1週：架空の確かめること\n')
        out = os.path.join(td, 'out')
        rows, run = mr.main(['--book', book, '--month', '2026-12', '--until', '2026-12-06',
                             '--in', indir, '--out', out])
        xlsx = os.path.join(out, '【フロンチャー】費用報告書（12月）.xlsx')
        check(os.path.exists(xlsx), '先方と同じ名前のファイルが無い')
        wb = openpyxl.load_workbook(xlsx)
        ws = wb.worksheets[0]
        v = {r: (ws['S%d' % r].value, ws['Z%d' % r].value, ws['W%d' % r].value) for r in range(8, 15)}
        check(v[8] == (12345, None, None), 'ほかの会社の行を変えた %s' % (v[8],))
        check(v[9] == (1559, 3, 1000), '春日部 12/4：%s' % (v[9],))
        check(v[10] == (5888, 8, None), '春日部 12/5〜6：%s' % (v[10],))
        check(v[11] == (20000, 0, None), '太田 12/5〜6：%s' % (v[11],))
        check(v[12] == (None, None, None), 'ほかの会社の行（同じ店）を変えた %s' % (v[12],))
        check(v[13] == (None, None, None) and v[14] == (None, None, None), 'これからの週を埋めた')
        check(not run.stop, '止まった %s' % run.stop)
        text = '\n'.join(run.check)
        check('999円 を 5,888円' in text, '前の値を直したことを知らせない')
        check(re.search(r'太田.*人数が表は 0／1／1、シフトークは 0／2／1（12/6）', text), '人数の違いを知らせない：' + text)
        check('表に行が無い：' + HANYU + ' 12/5' in text, '表に無い日を知らせない')
        check('さくら' not in text, 'これからの週の分を「表に無い」と言う')
        b0 = before.worksheets[0]
        for ref in ('S9', 'Z9', 'W9', 'L9', 'B6', 'S13'):
            check(ws[ref].number_format == b0[ref].number_format, '%s の書式が変わった' % ref)
        check(ws['K9'].value == K and ws['C9'].value == 'フロンチャー', '店・会社の字が変わった')
        check(ws['Y10'].value == '=SUM(S10:X10)', '式が消えた')
        check(wb.sheetnames == ['費用報告 (12月)', '税抜金額計算用'], 'シート %s' % wb.sheetnames)
        cached = openpyxl.load_workbook(xlsx, data_only=True).worksheets[0]
        check(cached['Y10'].value == 5888 + 292000 + 29200, '費用合計の値 %s' % cached['Y10'].value)
        z = zipfile.ZipFile(xlsx)
        check(z.testzip() is None and 'xl/calcChain.xml' not in z.namelist(), 'zip・calcChain')
        check('fullCalcOnLoad="1"' in z.read('xl/workbook.xml').decode(), '開いたとき計算し直さない')
        bad = ooxml_check.check(xlsx)[2]
        check(not bad, 'Excel が修復を聞く恐れ %s' % bad)
        page = open(os.path.join(out, '確認_費用報告書_12月.html'), encoding='utf-8').read()
        check('架空の確かめること' in page and '20,000' in page, '確認ページ')

        again = os.path.join(td, 'out2')
        _, run2 = mr.main(['--book', xlsx, '--month', '2026-12', '--until', '2026-12-06',
                           '--in', indir, '--out', again])
        check(not any('円 を' in x for x in run2.check), '同じ計算で作り直したのに「直した」と言う')
        ws2 = openpyxl.load_workbook(os.path.join(again, '【フロンチャー】費用報告書（12月）.xlsx')).worksheets[0]
        check([ws2['S%d' % r].value for r in range(8, 15)] == [v[r][0] for r in range(8, 15)], '作り直すと値が変わる')

        try:
            mr.main(['--book', book, '--month', '2027-01', '--until', '2027-01-03', '--in', indir,
                     '--out', os.path.join(td, 'x')])
            check(False, '月の違う表で作れてしまう')
        except SystemExit as e:
            check('12月の表' in str(e) and '1月の表' in str(e), '月の違いの知らせ %s' % e)

    for f in fails:
        print('NG ' + f)
    print('OK' if not fails else 'NG %d件' % len(fails))
    return 1 if fails else 0


if __name__ == '__main__':
    sys.exit(main())
