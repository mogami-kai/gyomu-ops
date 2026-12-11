"""2つの xlsx の、全シートのセルの値（式は式の字）を比べる。違いを最大20件出す。同じなら SAME"""
import sys
import warnings

import openpyxl

warnings.filterwarnings('ignore')


def cells(path):
    wb = openpyxl.load_workbook(path, data_only=False)
    out = {}
    for ws in wb.worksheets:
        for row in ws.iter_rows():
            for c in row:
                if c.value not in (None, ''):
                    out[(ws.title, c.coordinate)] = c.value
    return wb.sheetnames, out


def main(a, b):
    na, ca = cells(a)
    nb, cb = cells(b)
    diffs = []
    if na != nb:
        diffs.append('シート %s ／ %s' % (na, nb))
    for k in sorted(set(ca) | set(cb)):
        if ca.get(k) != cb.get(k):
            diffs.append('%s!%s：%r ／ %r' % (k[0], k[1], ca.get(k), cb.get(k)))
    if diffs:
        print('\n'.join(diffs[:20]))
        print('DIFF', len(diffs))
    else:
        print('SAME', len(ca))


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
