"""テスト用：Google の回答のスプレッドシートを Excel で落とした物に似せた表を作る（人は架空）。
使い方: fake_sheet.py <出す先> <中身の JSON>
中身: {"シート名": [[見出し...], [値...], ...], ...}
値が {"t": "2026-12-07 10:00:00"} なら日時のセル、{"d": "2026-12-03"} なら日付のセル（Google の書き出しと同じく数＋表示形式）
"""
import json
import sys
from datetime import datetime

import openpyxl


def main() -> None:
    out, spec = sys.argv[1], json.loads(open(sys.argv[2], encoding="utf-8").read())
    wb = openpyxl.Workbook()
    wb.remove(wb.active)
    for name, rows in spec.items():
        ws = wb.create_sheet(name)
        for r, row in enumerate(rows, 1):
            for c, v in enumerate(row, 1):
                cell = ws.cell(row=r, column=c)
                if isinstance(v, dict) and "t" in v:
                    cell.value = datetime.strptime(v["t"], "%Y-%m-%d %H:%M:%S")
                    cell.number_format = 'yyyy"/"mm"/"dd" "h":"mm":"ss'
                elif isinstance(v, dict) and "d" in v:
                    cell.value = datetime.strptime(v["d"], "%Y-%m-%d")
                    cell.number_format = "yyyy/m/d"
                else:
                    cell.value = v
    wb.save(out)


if __name__ == "__main__":
    main()
