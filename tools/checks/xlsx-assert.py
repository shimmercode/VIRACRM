#!/usr/bin/env python3
"""
Judge the XLSX fixtures with openpyxl — an implementation that has never seen
this code base, so agreeing with it means something.

Prints one `PASS|FAIL <id> <detail>` line per assertion for the Node caller.
Exits non-zero if any check fails.
"""
import sys
import os
import openpyxl

out = sys.argv[1]
ok = fail = 0


def chk(name, cond, detail=""):
    global ok, fail
    if cond:
        ok += 1
        print(f"PASS  {name}  {detail}")
    else:
        fail += 1
        print(f"FAIL  {name}  {detail}")


def load(name):
    return openpyxl.load_workbook(os.path.join(out, name)).active


# ── basic: leading zero survives, money is a number ──────────────────────
ws = load('basic.xlsx')
chk('basic-opens', True, 'openpyxl parsed the workbook')
chk('basic-sheetname', ws.title == 'آزمون', repr(ws.title))
chk('basic-header', ws.cell(1, 1).value == 'شناسه', repr(ws.cell(1, 1).value))

a2 = ws.cell(2, 1)
chk('basic-leading-zero', a2.value == '0012345', f"{a2.value!r}")
chk('basic-id-text', a2.data_type == 's', f"data_type={a2.data_type}")

b2 = ws.cell(2, 2)
chk('basic-money-number', b2.data_type == 'n' and b2.value == 4200000,
    f"{b2.value!r} data_type={b2.data_type}")
chk('basic-money-sums',
    sum(ws.cell(r, 2).value or 0 for r in (2, 3)) == 4200000,
    'SUM over the money column returns the expected total')
chk('basic-rtl', ws.sheet_view.rightToLeft is True,
    f"rightToLeft={ws.sheet_view.rightToLeft}")

# ── empty: a report with nothing to report is still a valid file ─────────
ws = load('empty.xlsx')
chk('empty-opens', True, 'headers-only workbook is valid')
chk('empty-header-only', ws.max_row == 1, f"max_row={ws.max_row}")

# ── large: volume, and the Z→AA reference transition ─────────────────────
ws = load('large.xlsx')
chk('large-dimensions', ws.max_row == 501 and ws.max_column == 30,
    f"{ws.max_row} rows x {ws.max_column} columns")
chk('large-col-27-AA', ws.cell(2, 27).value is not None,
    f"AA2={ws.cell(2, 27).value!r}")
chk('large-col-30-AD', ws.cell(2, 30).value is not None,
    f"AD2={ws.cell(2, 30).value!r}")

# Row N holds fixture i = N-1, because row 1 is the header.
for row, expected in ((2, '00001'), (250, '00249'), (500, '00499'), (501, '00500')):
    chk(f'large-zero-row-{row}', ws.cell(row, 1).value == expected,
        f"{ws.cell(row, 1).value!r}")

chk('large-ids-all-text',
    all(ws.cell(r, 1).data_type == 's' for r in range(2, 502)),
    'every one of 500 identifiers is text')
chk('large-money-all-numeric',
    all(ws.cell(r, c).data_type == 'n'
        for r in range(2, 502) for c in (3, 6, 9, 12, 15, 18, 21, 24, 27, 30)),
    'every money cell across 500 rows is numeric')

# ── escaping: a customer name with & is ordinary ─────────────────────────
ws = load('escape.xlsx')
chk('escape-ampersand', ws.cell(2, 1).value == 'شرکت A&B',
    repr(ws.cell(2, 1).value))
chk('escape-markup-is-text',
    ws.cell(2, 2).value == '<script>alert(1)</script> & "quoted"',
    'markup arrived as text, not as a broken document')

# ── bad number: visibly wrong beats a 500 ────────────────────────────────
ws = load('badnum.xlsx')
cell = ws.cell(2, 2)
chk('badnum-becomes-zero', cell.value == 0, f"value={cell.value!r}")
chk('badnum-still-numeric', cell.data_type == 'n', f"data_type={cell.data_type}")

print(f"\n{ok} passed, {fail} failed")
sys.exit(0 if fail == 0 else 1)
