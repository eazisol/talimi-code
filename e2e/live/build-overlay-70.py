"""Rebuilds the original-70 live overlay from results-snapshot.json plus explicit browser-evidence overrides (B-xx ids refer to
audit/remediation/live-acceptance-2026-12-02/browser-scenarios.csv). Re-runnable."""
import json, csv, re, collections
B = 'audit/remediation/'; O = B + 'live-acceptance-2026-12-02/'
R = json.load(open(O + 'results-snapshot.json', encoding='utf8'))
def st(t):
    s = t['status']; ev = t['evidence'] + t['title']
    return 'BLOCKED-GEMINI' if s == 'FAIL' and re.search(r'AI daily quota|AI_QUOTA|HTTP 503|502|still (queued|summarizing|transcribing)|AI provider', ev, re.I) else s
OVR = {
 '#6': ('LIVE PASS', 'L-VERIF-1 upload pending + wrong type refused; B-20 admin approved QA verification in the browser'),
 '#43': ('LIVE PASS', 'B-20 queue showed the pending QA verification; approve toast; queue empty'),
 '#42': ('LIVE PASS', 'Admin dashboard stats + full Admin sweep in the browser (B-13..B-26)'),
 '#44': ('LIVE PASS', 'L-ADM-2 and browser /admin/users list, filters, edit, suspend/reactivate (B-21/B-22)'),
 '#46': ('LIVE PASS', 'Browser: approve dialog with checklist; certificate-required refusal shown; API L-ADM-4 approved after certificate upload'),
 '#35': ('LIVE PASS', 'B-32 provider earnings: gross, fee, net, Pending (not Paid)'),
 '#45': ('LIVE PASS', 'B-16/B-17 admin blog create/publish/public page/delete'),
 '#48': ('LIVE PASS', 'L-BOT-1 (Playwright real browser): guide option tree opens and navigates; admin chatbot page loads'),
 '#50': ('LIVE PASS', 'L-ADM-5: QA problem report visible in admin queue (cross-role)'),
 '#53': ('LIVE PASS', 'B-28: EN/AR/HE switch persists across pages; RTL verified'),
 '#17': ('LIVE PASS', 'L-UNLOAD-1 (Playwright real browser)'),
 '#20': ('LIVE PASS', 'L-DND-1 (Playwright real browser)'),
 '#9': ('PARTIAL', 'L-EDIT-1/L-PDF-1/L-SHARE-1/L-TBL-* pass; per-block direction not separately verified'),
 '#10': ('BLOCKED', 'Beautify UI test needs a seeded summary (Gemini-dependent seed) - re-run after Gemini recovers'),
 '#16': ('BLOCKED', 'Needs weekly quota on the QA student + Gemini for the summary step; video upload itself L-VID-1 PASS'),
 '#69': ('LIVE PASS', 'Local gates 2026-12-02: see backend-full.log; (not a staging item)'),
 '#29': ('NOT RE-VERIFIED (needs mentor-authored forum post)', 'No mentor forum post exists on staging; low-risk badge; needs a QA mentor post'),
 '#39': ('EXTERNAL DEPENDENCY', 'Google consent by an authorized account required'),
 '#61': ('EXTERNAL DEPENDENCY', 'Google consent by an authorized account required'),
}
rows = list(csv.DictReader(open(B + 'scope-lock-2026-11-30/original-70-reconciled.csv', encoding='utf8')))
cnt = collections.Counter()
with open(O + 'original-70-live-2026-12-02.csv', 'w', newline='', encoding='utf8') as f:
    w = csv.writer(f); w.writerow(['id', 'requirement', 'live_status_2026-12-02', 'test_results', 'prior_live_2026-11-30'])
    for r in rows:
        i = r['id']
        if i in ('#64', '#70'): v, e = 'OUT OF SCOPE', 'excluded by scope lock'
        elif i in OVR: v, e = OVR[i]
        else:
            ids = [x.strip() for x in r['live_test_ids'].split(',') if x.strip()]
            res = [(t, st(R[t])) for t in ids if t in R]
            if not res: v, e = 'NOT RE-VERIFIED 2026-12-02 (prior status kept)', ''
            else:
                ss = {s for _, s in res}
                v = 'LIVE PASS' if ss == {'PASS'} else 'LIVE FAIL' if 'FAIL' in ss else 'EXTERNAL DEPENDENCY (Gemini 503/quota)' if 'BLOCKED-GEMINI' in ss else 'BLOCKED' if 'BLOCKED' in ss else 'PARTIAL'
                e = '; '.join(f'{t}:{s}' for t, s in res)
        cnt[v.split(' (')[0]] += 1; w.writerow([i, r['requirement'], v, e, r['live_status_2026-11-30']])
print(sum(cnt.values()), dict(cnt))
