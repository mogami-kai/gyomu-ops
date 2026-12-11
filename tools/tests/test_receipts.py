#!/usr/bin/env python3
import csv
import datetime
import os
import shutil
import subprocess
import sys
import tempfile

import openpyxl
from PIL import Image, ImageDraw

sys.path.insert(0, os.environ.get('MR_DIR') or os.path.join(
    os.path.dirname(os.path.abspath(__file__)), '..'))
import make_receipts as mr  # noqa: E402
import ooxml_check  # noqa: E402

EMU, CW, RH = 9525, 64, 18
fails = []


def ok(cond, msg):
    if not cond:
        fails.append(msg)


def photo(path, w, h, color, exif_rot=False):
    im = Image.new('RGB', (w, h), color)
    ImageDraw.Draw(im).rectangle([w // 10, h // 10, w // 3, h // 3],
                                 fill='black')
    if exif_rot:
        ex = Image.Exif()
        ex[0x0112] = 6
        im.save(path, exif=ex.tobytes())
    else:
        im.save(path)


def pdf(path, n):
    pages = []
    for i in range(n):
        im = Image.new('RGB', (1240, 1754), 'white')
        ImageDraw.Draw(im).rectangle([320, 700, 920, 1000],
                                     fill=(40 * i, 0, 0))
        pages.append(im)
    pages[0].save(path, save_all=True, append_images=pages[1:])


def write_index(folder, rows):
    with open(os.path.join(folder, mr.INDEX), 'w', encoding='utf-8-sig',
              newline='') as f:
        w = csv.writer(f)
        w.writerow(mr.FIELDS)
        for r in rows:
            w.writerow(r + [''] * (len(mr.FIELDS) - len(r)))


def blocks_of(ws):
    out = {}
    for m in ws.merged_cells.ranges:
        if m.max_row - m.min_row == mr.LABEL_ROWS - 1 and \
                m.max_col - m.min_col == mr.BLOCK_COLS - 1:
            out[(m.min_row, m.min_col)] = ws.cell(m.min_row, m.min_col).value
    return out


def img_box(im):
    a = im.anchor
    x = (a._from.col - 1) * CW + a._from.colOff / EMU
    y = a._from.row * RH + a._from.rowOff / EMU
    return x, y, x + a.ext.width / EMU, y + a.ext.height / EMU


def owner(ws, im):
    x1, y1, x2, y2 = img_box(im)
    for (r, c), v in blocks_of(ws).items():
        bx1 = (c - 2) * CW
        by1 = (r - 1 + mr.LABEL_ROWS) * RH
        if bx1 <= x1 and x2 <= bx1 + mr.BLOCK_W and by1 <= y1 and \
                y2 <= by1 + mr.IMG_H:
            return (r, c), v, (x1 - bx1, bx1 + mr.BLOCK_W - x2)
    return None, None, None


def heads(ws):
    return [(m.min_row, ws.cell(m.min_row, 2).value)
            for m in sorted(ws.merged_cells.ranges, key=lambda m: m.min_row)
            if m.min_col == 2 and m.max_col == mr.LAST_COL]


def main():
    ok(mr.week_of(datetime.date(2026, 11, 5)) == (2026, 11, 1), '週 11/5')
    ok(mr.week_of(datetime.date(2026, 10, 31)) == (2026, 10, 5), '週 10/31')
    ok(mr.week_of(datetime.date(2026, 11, 20)) == (2026, 11, 3), '週 11/20')
    ok(mr.week_of(datetime.date(2026, 11, 30)) == (2026, 12, 1), '週 11/30')
    ok(mr.week_of(datetime.date(2027, 1, 1)) == (2026, 12, 5), '週 1/1')
    ok(mr.week_of(datetime.date(2026, 12, 3)) == (2026, 12, 1), '週 12/3')
    ok(mr.label_of('神)ヤマダデンキTLS横浜本店') == '神）ヤマダデンキＴＬＳ横浜本店',
       'ラベルの全角')
    ok(mr.area_of('埼）ヤマダデンキ春日部本店') == '関信越', '埼玉は関信越')
    ok(mr.area_of('多）ビックカメラ立川店') == '首都圏', '多摩は首都圏')
    ok(mr.parse_week('11月③', 2026) == (2026, 11, 3), '週の書き方 ③')
    ok(mr.parse_week('3w', 2026) == (2026, None, 3), '週の書き方 3w')

    tmp = tempfile.mkdtemp()
    try:
        src = os.path.join(tmp, 'in')
        out = os.path.join(tmp, 'out')
        os.makedirs(src)
        photo(os.path.join(src, 'a.jpg'), 1800, 1200, 'red', exif_rot=True)
        photo(os.path.join(src, 'b.png'), 1600, 900, 'green')
        pdf(os.path.join(src, 'c.pdf'), 2)
        pdf(os.path.join(src, 'p.pdf'), 3)
        photo(os.path.join(src, 'd0.jpg'), 900, 1300, 'blue')
        subprocess.run(['sips', '-s', 'format', 'heic',
                        os.path.join(src, 'd0.jpg'), '--out',
                        os.path.join(src, 'd.heic')], capture_output=True)
        os.remove(os.path.join(src, 'd0.jpg'))
        for i in range(8):
            photo(os.path.join(src, 'k%d.jpg' % i), 1000, 1400 + i * 10,
                  (200, 200, 20 * i))
        photo(os.path.join(src, 'x.jpg'), 500, 500, 'gray')
        photo(os.path.join(src, 'm.jpg'), 900, 1200, 'orange')
        rows = [['a.jpg', '長）エディオン飯田インター店', '山田', '宿泊',
                 '2026-11-05', '8,800', '宿の控え 11/5'],
                ['b.png', '神)ヤマダデンキTLS横浜本店', '佐藤', '宿泊',
                 '2026-11-13', '9000', 'シフト'],
                ['c.pdf', '群）ジョーシン太田', '鈴木', '交通', '2026-11-20',
                 '4730', 'えきねっと'],
                ['p.pdf#2', '群）ジョーシン太田', '鈴木', 'タクシー',
                 '2026-11-21', '1800', '3枚のうち2枚目だけ'],
                ['d.heic', '千）ケーズデンキオーツーパーク稲毛店', '田中', '宿泊',
                 '2026-10-31', '', '10月⑤の分'],
                ['x.jpg', '', '', '除外', '', '', '個人の買い物'],
                ['m.jpg', '栃）ケーズデンキ宇都宮本店', '木村', '宿泊',
                 '2026-11-30', '6000', '月末の月曜']]
        rows += [['k%d.jpg' % i, '長）エディオン飯田インター店', '人%d' % i,
                  '宿泊', '2026-11-06', '7000', 'シフト'] for i in range(8)]
        write_index(src, rows)
        run, results, hp = mr.cmd_build(src, '2026-11', out)
        ok(not run.stop, '止まった所が出た：%s' % run.stop)
        ok(any('10月の分' in c and 'd.heic' in c for c in run.check),
           '別の月の分を確かめることに出していない')
        ok(any('m.jpg' in c and '12月①' in c for c in run.check),
           '月をまたぐ週を確かめることに出していない')
        kn = os.path.join(out, '関信越_領収書等貼付（イベント11月）.xlsx')
        sh = os.path.join(out, '首都圏_領収書等貼付（イベント11月）.xlsx')
        ok(os.path.exists(kn) and os.path.exists(sh), 'ファイルが2つ無い')
        ok(os.path.exists(hp), '確認ページが無い')
        page = open(hp, encoding='utf-8').read()
        for f in ('a.jpg', 'b.png', 'c.pdf', 'p.pdf#2', 'd.heic', 'x.jpg',
                  '個人の買い物'):
            ok(f in page, '確認ページに %s が無い' % f)
        ok(page.count('data:image/jpeg;base64') == 2, '確認ページの絵が2枚でない')

        ok(ooxml_check.check(kn)[2] == [], 'Excel が修復を聞く恐れ %s' % ooxml_check.check(kn)[2])
        wb = openpyxl.load_workbook(kn)
        ok(wb.sheetnames == ['領収書等貼付'], 'シート名')
        ws = wb['領収書等貼付']
        ok(wb._fonts[0].name == 'ＭＳ Ｐゴシック', '既定の字')
        ok(ws.sheet_view.zoomScale == 36 and not ws.sheet_view.showGridLines,
           '表示の倍率・目盛線')
        ok(ws.page_setup.paperSize == 9 and
           ws.page_setup.orientation == 'portrait', '用紙')
        ok(abs(ws.column_dimensions['A'].width - 2.04) < 0.01, 'A列の幅')
        ok(heads(ws) == [(2, '1w'), (104, '3w'), (158, '12月1w')],
           '関信越の週の見出し：%s' % heads(ws))
        ok(ws['B2'].font.name == 'Meiryo UI' and ws['B2'].font.sz == 72 and
           ws['B2'].font.b, '週の見出しの字')
        bl = blocks_of(ws)
        ok(bl.get((8, 2)) == '長）エディオン飯田インター店', 'B8 の店名')
        ok(ws['B8'].font.sz == 20 and ws['B8'].font.b and
           ws['B8'].font.name == 'ＭＳ Ｐゴシック', '店名の字')
        labels_1w = [v for (r, c), v in sorted(bl.items()) if r < 104 and v]
        ok(len(labels_1w) == 9, '1w の枚数 %d' % len(labels_1w))
        ok(bl.get((56, 2)) == '長）エディオン飯田インター店' and
           bl.get((56, 11)) == '長）エディオン飯田インター店' and
           bl.get((56, 20)) is None and (56, 56) in bl,
           '8枚目から2段目に回っていない・空き枠が無い')
        ok([v for (r, c), v in sorted(bl.items()) if 104 <= r < 158 and v] ==
           ['群）ジョーシン太田'] * 3, '3w の店名（交通2枚＋タクシー1枚）')
        ok(bl.get((164, 2)) == '栃）ケーズデンキ宇都宮本店', '11/30 の分が 12月1w にない')
        ok(len(ws._images) == 13, '関信越の画像の数 %d' % len(ws._images))
        seen = []
        for im in ws._images:
            pos, v, mg = owner(ws, im)
            ok(pos is not None and v, '枠からはみ出した画像 %s' % (img_box(im),))
            ok(not mg or abs(mg[0] - mg[1]) <= 2,
               '画像が枠の真ん中にない %s' % (mg,))
            seen.append(pos)
        ok(len(set(seen)) == len(seen), '1つの枠に画像が2枚')
        cell_a = [x for x in results[0][3] if x['file'] == 'a.jpg'][0]['cells']
        ok(cell_a == ['K56'], 'a.jpg の場所 %s' % cell_a)
        a = ([im for im in ws._images if owner(ws, im)[0] == (56, 11)] or
             ws._images)[0]
        ok(a.anchor.ext.height > a.anchor.ext.width and
           abs(a.anchor.ext.width / a.anchor.ext.height - 1200 / 1800) < 0.02,
           '写真の向き（EXIF）か縦横の比が崩れた')
        pdf_imgs = [im for im in ws._images
                    if 104 <= (owner(ws, im)[0] or (0,))[0] < 158]
        ok(all(im.anchor.ext.width > im.anchor.ext.height for im in pdf_imgs),
           'PDF の余白を切っていない')
        ok(ws.cell(11, 2).border.left.style == 'medium' and
           ws.cell(11, 10).border.right.style == 'medium' and
           ws.cell(55, 5).border.bottom.style == 'medium' and
           ws.cell(30, 64).border.right.style == 'medium' and
           ws.cell(8, 2).border.top.style == 'medium',
           '枠線')

        ok(ooxml_check.check(sh)[2] == [], 'Excel が修復を聞く恐れ %s' % ooxml_check.check(sh)[2])
        wb2 = openpyxl.load_workbook(sh)
        ws2 = wb2['領収書等貼付']
        ok(heads(ws2) == [(2, '10月5w'), (56, '2w')],
           '首都圏の週の見出し：%s' % heads(ws2))
        v2 = [v for _, v in sorted(blocks_of(ws2).items()) if v]
        ok(v2 == ['千）ケーズデンキオーツーパーク稲毛店', '神）ヤマダデンキＴＬＳ横浜本店'],
           '首都圏の店名：%s' % v2)
        ok(all(mr.area_of(v) == '首都圏' for v in v2) and
           all(mr.area_of(v) == '関信越' for v in bl.values() if v),
           '関信越と首都圏が混ざった')
        ok(len(ws2._images) == 2, '首都圏の画像の数')

        photo(os.path.join(src, 'y.jpg'), 400, 600, 'white')
        run2, results2, _ = mr.cmd_build(src, '2026-11', out)
        ok(any('y.jpg' in s for s in run2.stop), '一覧に無いファイルで止まらない')
        ok(os.path.exists(os.path.join(
            out, '（直してから）関信越_領収書等貼付（イベント11月）.xlsx')) and
           not os.path.exists(kn), '止まったのに名前が「（直してから）」でない')
        rc = mr.main(['build', src, '--month', '2026-11', '--out', out])
        ok(rc == 1, '止まったのに終了コードが 1 でない')
        os.remove(os.path.join(src, 'y.jpg'))
        shutil.copy(os.path.join(src, 'b.png'), os.path.join(src, 'b2.png'))
        with open(os.path.join(src, mr.INDEX), 'a', encoding='utf-8',
                  newline='') as f:
            csv.writer(f).writerow(['b2.png', '神）ヤマダデンキＴＬＳ横浜本店',
                                    '佐藤', '宿泊', '2026-11-13', '9000',
                                    '同じ物', ''])
        run3, _, _ = mr.cmd_build(src, '2026-11', out)
        ok(any('同じファイル' in c for c in run3.check), '中身が同じファイルを見逃した')
        ok(any('二重' in c for c in run3.check), '同じ人・同じ日の宿2枚を見逃した')
        ok(not run3.stop and os.path.exists(kn) and not os.path.exists(
            os.path.join(out, '（直してから）関信越_領収書等貼付（イベント11月）.xlsx')),
           '直したあとも「（直してから）」の古いファイルが残る')
    finally:
        shutil.rmtree(tmp)
    if fails:
        print('NG %d' % len(fails))
        for f in fails:
            print(' -', f)
        return 1
    print('OK')
    return 0


if __name__ == '__main__':
    sys.exit(main())
