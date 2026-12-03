"""Merges the live-acceptance overlays (audit/remediation/live-acceptance-2026-12-02/*.csv) into the master tracker CSVs and the
Excel workbook as additional columns/sheets. Historical columns are never changed. Re-runnable (replaces its own columns)."""
import csv, openpyxl
B = 'audit/remediation/'; O = B + 'live-acceptance-2026-12-02/'; M = B + 'scope-lock-2026-11-30/'
COL, EV = 'live_status_2026-12-02', 'live_evidence_2026-12-02'

def load(p): return list(csv.DictReader(open(p, encoding='utf8')))

def overlay(path, key, status_col, ev_col):
    return {r[key]: (r[status_col], r.get(ev_col, '')) for r in load(path)}

JOBS = [  # master csv, key, overlay csv, overlay key, status col, evidence col, workbook sheet
    (M + 'original-70-reconciled.csv', 'id', O + 'original-70-live-2026-12-02.csv', 'id', COL, 'test_results', 'Scope - 70 reconciled'),
    (M + 'four-modules-reconciled.csv', 'id', O + 'four-modules-live-2026-12-02.csv', 'id', COL, 'evidence', 'Scope - modules reconciled'),
    (M + 'client-qa-tracker-2026-12-01.csv', 'id', O + 'client-qa-live-2026-12-02.csv', 'id', COL, 'evidence', 'Client QA 2026-12-01'),
    (M + 'integration-tracker-2026-12-01.csv', 'integration', O + 'integrations-live-2026-12-02.csv', 'integration', 'operational_status', 'remaining_blocker', 'Integrations 2026-12-01'),
]
wb = openpyxl.load_workbook('docs/Talimi_Project_Status.xlsx')
for master, key, ov, okey, scol, ecol, sheet in JOBS:
    rows = load(master); o = overlay(ov, okey, scol, ecol)
    keep = [c for c in rows[0].keys() if c not in (COL, EV)]
    for r in rows:
        s, e = o.get(r[key], ('NOT RE-VERIFIED 2026-12-02', ''))
        r[COL], r[EV] = s, e
    with open(master, 'w', newline='', encoding='utf8') as f:
        w = csv.DictWriter(f, fieldnames=keep + [COL, EV]); w.writeheader(); w.writerows(rows)
    ws = wb[sheet]
    hdr = [c.value for c in ws[1]]
    for name in (COL, EV):
        if name in hdr: ws.delete_cols(hdr.index(name) + 1); hdr = [c.value for c in ws[1]]
    base = len(hdr)
    ws.cell(1, base + 1, COL); ws.cell(1, base + 2, EV)
    idx = {str(ws.cell(i, 1).value) if key != 'integration' else str(ws.cell(i, 1).value): i for i in range(2, ws.max_row + 1)}
    for r in rows:
        i = idx.get(r[key])
        if i: ws.cell(i, base + 1, r[COL]); ws.cell(i, base + 2, r[EV][:2000])
if 'Live test results 2026-12-02' in wb.sheetnames: del wb['Live test results 2026-12-02']
ws = wb.create_sheet('Live test results 2026-12-02')
import json
R = json.load(open(O + 'results-snapshot.json', encoding='utf8'))
ws.append(['test_id', 'area', 'title', 'status', 'evidence', 'at'])
for t in R.values(): ws.append([t['id'], t['area'], t['title'], t['status'], t['evidence'], t['at']])
wb.save('docs/Talimi_Project_Status.xlsx')
print('merged')
