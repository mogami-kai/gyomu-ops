"""
試しの費用報告書（架空）。先方の表（【フロンチャー】費用報告書（11月））と同じ見出し・並び・書式の形だけをまねる。
  python3 fake_book.py <出す先.xlsx> <月 2026-12>
"""
import sys

import openpyxl
from openpyxl.styles import Alignment

HEAD = ['項番', '会社名', '週', '開始月', '開始日', '終了月', '終了日', '日数合計', '屋号名', '店舗名',
        'キャッチャー', 'クローザー', 'ディレクター', 'その他スタッフ', 'スポット増員\n登録',
        '（合計）\nイベントスタッフ数', '延べスタッフ数', '宿泊交通費(税抜)\n※行期間計',
        '人件費(税抜)\n※行期間計', '会場費(税抜)\n※行期間計', '備品費(税抜)\n※行期間計',
        'その他費(税抜)\n※行期間計', '事務局費(税抜)\n※行期間計', '費用合計（税抜）',
        '現地採用数（人日）', '現地採用率', '備考']
KASUKABE = '埼）ヤマダデンキＴＬＳ春日部本店'
OTA = '群）ジョーシン太田店'
SAKURA = '栃）コジマ×ビックカメラさくら店'
# 会社, 週, 開始日, 終了日, 屋号, 店, キャッチャー, クローザー, ディレクター, 宿泊交通費（前から入っている値）
ROWS = [
    ('Ａ社', '1W', 4, 6, 'ケーズデンキ', '茨）ケーズデンキ水戸本店', 0, 3, 1, 12345),
    ('フロンチャー', '1W', 4, 4, 'ヤマダデンキ', KASUKABE, 0, 2, 1, None),
    ('フロンチャー', '1W', 5, 6, 'ヤマダデンキ', KASUKABE, 1, 2, 1, 999),
    ('フロンチャー', '1W', 5, 6, 'Joshin', OTA, 0, 1, 1, None),
    ('Ｂ社', '2W', 11, 13, 'Joshin', OTA, 0, 2, 1, None),
    ('フロンチャー', '2W', 11, 13, 'コジマ', SAKURA, 0, 2, 1, None),
    ('フロンチャー', '3W', 18, 20, 'ヤマダデンキ', KASUKABE, 0, 2, 1, None),
]


def make(path, ym):
    m = int(ym[5:7])
    wb = openpyxl.Workbook()
    ws = wb.active
    ws.title = '費用報告 (%d月)' % m
    ws['AD1'] = '単金'
    for i, (k, v) in enumerate((('ディレクター', 40000), ('クローザー', 38000), ('キャッチャー', 30000))):
        ws.cell(2 + i, 30, k)
        ws.cell(2 + i, 31, v)
    ws['B5'] = '%d月' % m
    ws['L5'] = '※１日あたりの人数'
    for c in ('Q', 'R', 'T', 'X', 'Y', 'AA'):
        ws[c + '5'] = '自動計算'
    ws['W5'] = '※配送費等'
    for i, h in enumerate(HEAD):
        c = ws.cell(6, 2 + i, h)
        c.alignment = Alignment(wrap_text=True)
    ws.cell(7, 2, '例')
    ws.cell(7, 3, 'ドコモCS')
    for i, row in enumerate(ROWS):
        r = 8 + i
        co, wk, s, e, yago, store, ca, cl, di, travel = row
        vals = [i + 1, co, wk, m, s, m, e, '=H{0}-F{0}+1', yago, store, ca or None, cl, di, None, None,
                '=SUM(L{0}:P{0})', '=Q{0}*I{0}', travel,
                '=(L{0}*$AE$4+M{0}*$AE$3+N{0}*$AE$2)*I{0}', None, None, None, '=T{0}*0.1',
                '=SUM(S{0}:X{0})', None, '=IF(R{0}=0,0,Z{0}/R{0})', None]
        for j, v in enumerate(vals):
            c = ws.cell(r, 2 + j, v.format(r) if isinstance(v, str) and v.startswith('=') else v)
            col = c.column_letter
            if col in ('E', 'G'):
                c.number_format = '0"月"'
            elif col in ('F', 'H', 'I'):
                c.number_format = '0"日"'
            elif col in ('L', 'M', 'N', 'O', 'P', 'Q', 'R', 'Z'):
                c.number_format = '0"人"'
            elif col in ('S', 'T', 'U', 'V', 'W', 'X', 'Y'):
                c.number_format = '"¥"#,##0'
            elif col == 'AA':
                c.number_format = '0.0%'
        ws.cell(r, 26).number_format = '0"人"'
        ws.cell(r, 19).number_format = '"¥"#,##0'
        ws.cell(r, 23).number_format = '"¥"#,##0'
    calc = wb.create_sheet('税抜金額計算用')
    calc['B2'] = '交通費計算用'
    calc['C3'] = '内容(メモ)'
    calc['D3'] = 'ここに金額入力↓'
    calc['E3'] = '税抜'
    calc['D4'] = 7500
    calc['E4'] = '=ROUND(D4/1.1,0)'
    wb.save(path)


if __name__ == '__main__':
    make(sys.argv[1], sys.argv[2])
