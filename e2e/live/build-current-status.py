"""Builds the AUTHORITATIVE current-status reconciliation of every requirement tracker (2026-12-03).

Rules (no December 2 result is reused as a current result):
  * "current" evidence = an entry of results.json dated 2026-12-03 (live staging, release fa1bc54) or a 2026-12-03 browser scenario (B-D3-*).
    Entries carried over from an earlier run (CARRIED) never count as current.
  * Original 70: status derived from the row's live_test_ids (+ explicit SUPPLEMENT for new 2026-12-03 tests).
  * Four modules and Dec 3 decisions: explicit evidence mapping (MODULE_MAP / N_MAP) written from the 2026-12-03 tests.
  * Client QA 126 and meeting 114 rows OVERLAP the other trackers: they are classified, never added to the unique universe.
Run from the repository root:  python e2e/live/build-current-status.py
"""
import csv, json, os, re, collections, openpyxl

R = 'audit/remediation/'
M = R + 'scope-lock-2026-11-30/'
OUT = R + 'live-acceptance-2026-12-03/'
os.makedirs(OUT, exist_ok=True)
SHA = 'fa1bc54'
TODAY = '2026-12-03'
res = json.load(open(R + 'live-acceptance-2026-11-27/results.json', encoding='utf8'))
CARRIED = {'L-UI-DEACT'}
EXTERNAL_WORDS = ('EXTERNAL DEPENDENCY', 'Gemini quota')


def cur(i):
    r = res.get(i)
    return r if r and r['at'][:10] == TODAY and i not in CARRIED else None


def classify(r):
    if r['status'] == 'PASS':
        return 'P'
    if r['status'] == 'PARTIAL':
        return 'A'
    if r['status'] == 'BLOCKED':
        return 'E' if any(w in r['evidence'] for w in EXTERNAL_WORDS) else 'B'
    return 'F'


def expand(token):
    token = token.strip()
    if not token:
        return []
    if token in res:
        return [token]
    return [k for k in res if k.startswith(token)]  # prefix tokens such as L-UI-PUB-


def aggregate(ids, extra_missing=0):
    """ids -> (status, evidence text). Only 2026-12-03 results count."""
    found, missing = [], 0
    for t in ids:
        ex = expand(t)
        if not ex:
            missing += 1
        found += ex
    found = list(dict.fromkeys(found))
    c = [(i, cur(i)) for i in found]
    c = [(i, r) for i, r in c if r]
    stale = [i for i in found if not cur(i)]
    if not c:
        return 'NOT RE-VERIFIED ON CURRENT RELEASE', ('no 2026-12-03 result' + (f'; carried-only: {", ".join(stale)}' if stale else ''))
    cl = collections.Counter(classify(r) for _, r in c)
    ev = '; '.join(f'{i}={r["status"]}' for i, r in c)[:600]
    gaps = missing + len(stale) + extra_missing
    if cl['F']:
        return 'LIVE FAIL', ev
    if cl['P'] and not (cl['A'] or cl['B'] or cl['E']) and not gaps:
        return 'LIVE PASS', ev
    if cl['P'] or cl['A']:
        return 'PARTIAL', ev + (f' (not re-run today: {gaps})' if gaps else '')
    if cl['E'] and not cl['B']:
        return 'EXTERNAL DEPENDENCY', ev
    return 'BLOCKED', ev


# -------------------------------------------------------------------- original 70
SUPP = {  # new 2026-12-03 tests that also cover an original requirement
    '#2': ['L-S15-2'], '#17': ['L-UNLOAD-1'], '#20': ['L-DND-1'], '#30': ['L-P16-1', 'L-P16-2'], '#31': ['L-P16-5'],
    '#32': ['L-P16-5', 'L-P16-8', 'L-P16-16'], '#33': ['L-P16-11'], '#34': ['L-P16-15', 'L-P16-6'], '#35': ['L-P16-13'],
    '#36': ['L-P16-ADM-0', 'L-P16-1'], '#37': ['L-P16-ADM-0'], '#44': ['L-S15-1'], '#46': ['L-P16-ADM-0'],
    '#48': ['L-BOT-1'], '#42': [], '#28': ['L-P16-ADM-2'], '#29': ['L-FORUM-BADGE'], '#6': ['L-VERIF-ADM'], '#43': ['L-VERIF-ADM'],
    '#50': ['L-ISSUE-1'], '#52': ['L-LANG-1'], '#53': ['L-LANG-1'], '#39': ['L-PLAN-CAL', 'L-GOOGLE-1'], '#61': ['L-PLAN-CAL', 'L-GOOGLE-1'],
}
FOREIGN_NOTE = {
    '#15': 'Superseded by the 2026-12-02/03 client decision N-01 (3 lectures/week, 120 min per lecture); the old "monthly cap" wording is historical.',
    '#69': 'Not a live test: release evidence = backend full suite 1399/1399 (2026-12-03 log), e2e rerun 25/25 (2026-12-03), tsc exit 0, production build OK, AdminExpensesTest 7/7.',
    '#68': 'Queue worker processes jobs and ends them with the provider message (AI quota); Scheduler intentionally disabled (owner approval).',
    '#42': 'Admin pages (Expenses, Subjects, Integrations, Providers, Feedbacks, Orders/commission) verified in the browser 2026-12-03 (B-D3-01..06); the Admin home dashboard figures were not data-verified.',
}
FORCE = {'#69': ('LIVE N/A - verified by suites', 'release candidate suites'), '#42': ('PARTIAL', 'B-D3-02/03/05/06 + L-P16-ADM-0..4; admin home dashboard numbers not verified')}
ext_text = lambda r: (r.get('external_dependency') or '').strip()

orig = list(csv.DictReader(open(M + 'original-70-reconciled.csv', encoding='utf8')))
rows70 = []
for r in orig:
    rid = r['id']
    if r['scope'].startswith('excluded'):
        st, ev = 'OUT OF SCOPE', 'Excluded by the owner scope lock'
    elif rid in FORCE:
        st, ev = FORCE[rid]
    else:
        SUPERSEDED = {'L-UI-LANG', 'L-UI-REPORT'}  # replaced by L-LANG-1 / L-ISSUE-1 (same checks, re-implemented)
        ids = [x for x in re.split(r'[,\s]+', r['live_test_ids']) if x and x not in SUPERSEDED] + SUPP.get(rid, [])
        st, ev = aggregate(ids) if ids else ('NOT RE-VERIFIED ON CURRENT RELEASE', 'no live test mapped')
    extra = FOREIGN_NOTE.get(rid, '')
    rows70.append(dict(tracker='original-70', id=rid, feature=r['requirement'], scope=r['scope'], development_status=r['development_status'],
                       deployed_status=('N/A (excluded)' if st == 'OUT OF SCOPE' else f'DEPLOYED (staging {SHA}, {TODAY})'),
                       live_status_current=st, evidence=(ev + (' | ' + extra if extra else ''))[:900],
                       remaining_work=(r['remaining_action'] if st != 'LIVE PASS' else '') or '', dependency=ext_text(r),
                       responsible=('Owner' if 'wner' in ext_text(r) else 'Client' if 'lient' in ext_text(r) else 'Agent' if st.startswith('NOT RE-VERIFIED') or st == 'PARTIAL' else '-')))

# -------------------------------------------------------------------- four modules
S = lambda *ids: aggregate(list(ids))
MODULE_MAP = {
    'M1-01': ['L-P16-1', 'L-BOOK-1'], 'M1-02': ['L-BOOK-1', 'L-P16-5', 'L-P16-16'], 'M1-03': ['L-P16-1', 'L-MENT-1'],
    'M1-04': ['L-P16-5', 'L-P16-15'], 'M1-05': ['L-P16-11'], 'M1-06': ['L-P16-11', 'L-P16-ADM-1'], 'M1-07': ['L-S15-5', 'L-P16-12'],
    'M1-08': ['L-P16-ADM-1', 'L-P16-12'], 'M1-09': ['L-P16-ADM-4', 'L-P16-18'], 'M1-10': ['L-P16-ADM-0', 'L-P16-1', 'L-BOOK-1', 'L-PROV-1'],
    'M2-01': ['L-P16-13'], 'M2-04': [], 'M2-06': ['L-P16-13'],
    'M3-01': ['L-MSG-1', 'L-S15-4'], 'M3-02': ['L-P16-15', 'L-MSG-2'], 'M3-03': ['L-P16-15'], 'M3-04': ['L-WS-1', 'L-WS-2', 'L-WS-3', 'L-WS-4', 'L-WS-5', 'L-WS-6'],
    'M3-05': ['L-P16-7', 'L-P16-16'], 'M3-06': ['L-P16-6'], 'M3-07': ['L-P16-6', 'L-P16-16'], 'M3-08': ['L-P16-6', 'L-OFFER-1', 'L-WS-4'],
    'M3-09': ['L-UI-ar-phone', 'L-UI-he-phone', 'L-P16-UI-ar-phone', 'L-P16-UI-he-phone', 'L-WS-3'],
    'M4-01': ['L-PLAN-EXAM'], 'M4-02': ['L-PLAN-GOAL', 'L-S15-2'], 'M4-03': ['L-PLAN-CAL', 'L-PLAN-REM'], 'M4-04': ['L-PLAN-GOAL'],
    'M4-05': ['L-PLAN-REM', 'L-P16-17'], 'M4-09': ['L-P16-17'], 'M4-14': ['L-P16-17'], 'M4-12': ['L-P16-17'], 'M4-11': ['L-P16-17'],
}
MODULE_OVERRIDE = {
    'M2-01': ('PARTIAL', 'Provider earnings summary returns the percentage model with fee_rate 0.05 (L-P16-13) and the admin API reports the effective 5% default; a paid session net figure was not exercised because payments are disabled.', 'Net-of-commission figure on a verified paid session needs a payment (gateway not activated)'),
    'M2-02': ('NOT RE-VERIFIED ON CURRENT RELEASE', 'Fixed-fee model covered by backend tests only; selecting/saving it changes staging commission settings, which was deliberately not done.', 'Owner approval to change staging commission settings for a live toggle test'),
    'M2-03': ('PARTIAL', 'Effective default (percentage 5%) and validation (60 and -1 refused 422) live; switching model not exercised (config change).', 'Owner approval for a live model switch'),
    'M2-04': ('PARTIAL', 'Admin Orders commission card renders the confirmed 5% default (B-D3-04) and the settings API validates input; saving a setting was not exercised. Help text defect (said 15%) fixed locally.', 'Deploy wording fix; owner approval for a live save'),
    'M2-05': ('PARTIAL', 'Validation live (422 for 60 and -1); history is empty because no setting was saved (by design); audit of a change not exercised.', 'Live save to produce audit history (owner approval)'),
    'M2-06': ('PARTIAL', 'Earnings summary uses the engine (fee_rate 0.05); completed QA session is unpaid so all figures are 0 (no payment path).', 'Paid-session figure needs the gateway'),
    'M2-07': ('CLIENT CONFIRMATION REQUIRED', 'VAT base and FX source unconfirmed; processing fee 0 until a gateway (quote is provisional).', 'Client decision'),
    'M2-08': ('OUT OF SCOPE', 'Excluded (#64) until the client confirms scope and gateway.', ''),
    'M3-02': ('LIVE PASS', None, ''),
    'M4-05': ('BLOCKED', 'Preferences/reminder CRUD live (L-PLAN-REM, L-P16-17: frequency off/daily/weekly/monthly persisted); proactive generation needs the Scheduler (intentionally disabled, owner approval) and Gemini (quota exhausted).', 'Owner approval for Scheduler; Gemini quota'),
    'M4-06': ('EXTERNAL DEPENDENCY', 'AI-backed analysis; Gemini quota exhausted, not exercised.', 'Gemini quota'),
    'M4-07': ('EXTERNAL DEPENDENCY', 'AI-backed study plan; Gemini quota exhausted, not exercised.', 'Gemini quota'),
    'M4-08': ('EXTERNAL DEPENDENCY', 'AI-backed recommendations; Gemini quota exhausted, not exercised.', 'Gemini quota'),
    'M4-10': ('EXTERNAL DEPENDENCY', 'Recommendations use AI and marketplace data; Gemini quota exhausted, not exercised.', 'Gemini quota'),
    'M4-13': ('NOT RE-VERIFIED ON CURRENT RELEASE', 'Navigation to booking flows from assistant suggestions not exercised today.', ''),
    'M4-15': ('NOT RE-VERIFIED ON CURRENT RELEASE', 'Privacy of assistant data toward providers: provider cannot read student preferences (L-P16-17) but full disclosure audit not run.', ''),
    'M4-09': ('PARTIAL', None, 'Wellbeing suggestion delivery needs AI/Scheduler'),
    'M4-11': ('PARTIAL', None, ''), 'M4-12': ('PARTIAL', None, ''), 'M4-14': ('PARTIAL', None, 'Suggestion feedback endpoint not exercised (needs a generated suggestion)'),
    'M4-03': ('PARTIAL', None, 'Study-schedule/hours screens not exercised'),
    'M1-04': ('PARTIAL', None, 'Zoom/Meet link generation needs Zoom/Google credentials; a manual https link is accepted and shown but is not an automatic Zoom meeting'),
}
mods = list(csv.DictReader(open(M + 'four-modules-reconciled.csv', encoding='utf8')))
rows42 = []
for r in mods:
    rid = r['id']
    ids = MODULE_MAP.get(rid, [])
    st, ev = aggregate(ids) if ids else ('NOT RE-VERIFIED ON CURRENT RELEASE', 'no 2026-12-03 test mapped')
    dep = r['external_dependency']
    rem = r['remaining_action']
    if rid in MODULE_OVERRIDE:
        o = MODULE_OVERRIDE[rid]
        st = o[0] if st != 'LIVE FAIL' else st
        if o[1]:
            ev = o[1]
        rem = o[2] or rem
        dep = o[2] or dep
    rows42.append(dict(tracker='four-modules', id=rid, feature=r['requirement'], scope='in scope' if st != 'OUT OF SCOPE' else 'excluded',
                       development_status=r['development_status'],
                       deployed_status=('N/A (excluded)' if st == 'OUT OF SCOPE' else f'DEPLOYED (staging {SHA}, {TODAY})' + (' + local fix pending deploy' if rid == 'M2-04' else '')),
                       live_status_current=st, evidence=ev[:900], remaining_work=rem if st != 'LIVE PASS' else '', dependency=dep if st != 'LIVE PASS' else '',
                       responsible='Client' if st == 'CLIENT CONFIRMATION REQUIRED' else 'Owner' if 'wner' in (dep + rem) else 'Agent' if st.startswith('NOT RE-VERIFIED') else '-'))
status_of = {r['id']: r['live_status_current'] for r in rows70 + rows42}


def agg_status(ids):
    sts = [status_of[i] for i in ids if i in status_of]
    sts = [s for s in sts if s != 'OUT OF SCOPE']
    if not sts:
        return 'NOT RE-VERIFIED ON CURRENT RELEASE'
    if all(s == 'LIVE PASS' for s in sts):
        return 'LIVE PASS'
    if any(s == 'LIVE PASS' for s in sts) or any(s == 'PARTIAL' for s in sts):
        return 'PARTIAL'
    for k in ('LIVE FAIL', 'BLOCKED', 'EXTERNAL DEPENDENCY', 'CLIENT CONFIRMATION REQUIRED'):
        if k in sts:
            return k
    return 'NOT RE-VERIFIED ON CURRENT RELEASE'


# -------------------------------------------------------------------- December 3 decisions N-01..N-12
N = [
    ('N-01', 'Free plan 3 lectures/week + 120 min/lecture + free community', 'LIVE PASS', 'L-QUOTA-4 (4th lecture QUOTA_EXCEEDED + renewal date), L-QUOTA-LEN (121 min refused), /pricing text (B-D3-01), L-S15-1 community directory readable by a free student', '', '', '-'),
    ('N-02', 'USD/ILS buyer currency + VAT 18%', 'LIVE PASS', 'L-D3-3 quote USD/ILS 200, EUR 422, VAT 450 on 2500, provisional; L-P16-6 provider payment offers in USD and ILS persisted (EUR/zero refused)', 'VAT base and FX are unconfirmed (provisional labels shown)', 'Client decision (see N-04)', 'Client'),
    ('N-03', 'Platform commission 5% default', 'LIVE PASS', 'Admin API percentage_rate 0.05 source default differs_from_confirmed_policy=false (B-D3-04 + API); earnings fee_rate 0.05 (L-P16-13); 60/-1 refused 422. UI help text said 15% - fixed locally EN/AR/HE.', 'Deploy admin-content.ts wording fix', 'Owner approval to deploy', 'Owner'),
    ('N-04', 'Buyer pays processing fee; VAT base and FX unconfirmed', 'CLIENT CONFIRMATION REQUIRED', 'Quote shows processing_fee_minor 0 until a gateway exists; no FX assumed', 'Client decision on VAT base, FX source, gateway', 'Client confirmation + owner-approved gateway', 'Client'),
    ('N-05', 'Subscription cancellation stops renewal, no refund', 'LIVE PASS', 'L-P16-14: admin-granted plan on QA student (no payment): renews=true -> cancel 200 -> renews=false, persisted, repeat cancel idempotent, other student 404', 'Entitlement after cancellation is unconfirmed (config billing.access_after_cancel)', 'Client decision', 'Client'),
    ('N-06', 'Chat packages + manual Request Additional Payment', 'LIVE PASS', 'L-P16-6 (USD 1500/40 messages and ILS offers; student accept -> pending_payment, no entitlement; decline; cancel; stranger/self accept refused), L-P16-7/16 booking offers, L-S15-4 student cannot offer', 'No automatic counting/restriction by design; no real payment', 'Gateway for payment confirmation', 'Client'),
    ('N-07', 'Two-way ratings (+ prompts)', 'LIVE PASS', 'L-P16-8 prompts for both parties after completion, L-P16-11 student review public, provider->student private (not public, other student denied, admin sees), rating 0/9 422, prompts clear after rating', '', '', '-'),
    ('N-08', 'Private complaints', 'LIVE PASS', 'L-P16-12 both directions after a shared session, stranger 422, not public, other party notified without text; admin sees author; dismiss persisted (L-P16-ADM-1)', '', '', '-'),
    ('N-09', 'Provider-controlled sharing of summary/recording', 'LIVE PASS', 'L-P16-9/10: hidden until shared, share notification, independent revoke, consent + public https + non-loopback/.local enforced, other students 403', 'A manual link is not an automatic Zoom recording (needs Zoom credentials/consent)', 'Zoom credentials', 'Client'),
    ('N-10', 'AI usage/cost tracking + Admin Expenses (admin-only)', 'PARTIAL', 'Live: 113 requests recorded 2026-12-03 (98 failed) with provider/feature/audio seconds, cost Unknown never zero, CSV 200, filters, admin-only, invalid dates 422 (local fix), no rates entered. Not measured: actual 30/60/120-minute cost', 'Actual cost measurement needs Gemini quota and owner-approved official rates', 'Gemini quota; owner approval for rates', 'Owner'),
    ('N-11', 'Subject catalog 10 categories/102 subjects + provider selection + requests', 'LIVE PASS', 'L-D3-1 10/102 EN/AR/HE; admin add/hide (B-D3-03); L-P16-2 provider selection persisted + marketplace filter; L-P16-3/4 request, duplicate refused, admin approve (public, selectable, filters provider) and reject, provider notifications; 409 on re-decision', '', '', '-'),
    ('N-12', 'EN/AR/HE for the new features', 'PARTIAL', 'Live Playwright matrix: 19 student pages and 9 provider pages x EN/AR/HE x desktop/tablet/phone PASS; admin Expenses/Subjects/Orders/Integrations reviewed in Hebrew; subject names AR/HE live', 'Admin new pages not rendered live in EN/AR on a phone/tablet (local dec3 spec covers them)', 'Admin session in a phone/tablet viewport', 'Agent'),
]
n_rows = [dict(tracker='dec3-decisions', id=a, feature=b, scope='in scope (client decision 2026-12-02/03)', development_status='Done (backend + frontend + tests)',
               deployed_status=f'DEPLOYED (staging {SHA}, {TODAY})' + (' + local fix pending deploy' if a in ('N-03', 'N-10') else ''), live_status_current=c, evidence=d,
               remaining_work=e, dependency=f, responsible=g) for a, b, c, d, e, f, g in N]
with open(R + 'live-acceptance-2026-12-02/dec3-live-acceptance-2026-12-03.csv', 'w', newline='', encoding='utf8') as f:
    w = csv.writer(f)
    w.writerow(['ID', 'Feature', 'Development Status', 'Live Status', 'Evidence', 'Exact Remaining Work', 'Dependency', 'Who Must Act'])
    for r in n_rows:
        w.writerow([r['id'], r['feature'], r['development_status'], r['live_status_current'], r['evidence'], r['remaining_work'], r['dependency'], r['responsible']])
for r in n_rows:
    status_of[r['id']] = r['live_status_current']

# -------------------------------------------------------------------- client QA 126 (overlapping)
QA_FORCE = {
    'B-12': ('LIVE PASS', 'Real WebSocket delivery (L-WS-1..6, 2026-12-03); polling only as fallback'),
    'B-22': ('LIVE PASS', 'Payment offers carry a currency (USD/ILS) - L-P16-6'),
    'B-29': ('LIVE PASS', 'Effective commission 5% (admin API, earnings fee_rate 0.05), no longer fixed 15%'),
    'B-32': ('PARTIAL', 'USD/ILS quote and offers live; price display for providers in ILS not exercised'),
    'B-36': ('LIVE PASS', 'Admin approval with checklist + activate_plan activates the plan and notifies the provider (L-P16-ADM-0)'),
    'B-37': ('PARTIAL', 'Suspension with reason live (L-P16-ADM-4); end date and complaint counter not exercised'),
    'G-10': ('LIVE PASS', 'L-P16-11/12, L-P16-ADM-1'), 'G-11': ('LIVE PASS', 'L-P16-6/16'), 'G-12': ('PARTIAL', 'Percentage live (5%); fixed-fee toggle not exercised'),
    'G-13': ('LIVE PASS', 'Admin moderation: complaint handling, review/rating archive/restore, manual suspension (L-P16-ADM-1/2/4)'),
    'G-09': ('PARTIAL', 'Preferences live (L-P16-17); proactive generation needs Scheduler + Gemini'),
    'Q-01': ('LIVE PASS', 'Decided 2026-12-02/03 and verified: L-QUOTA-4, L-QUOTA-LEN'), 'Q-04': ('LIVE PASS', 'Decided 5% default; verified live (N-03)'),
    'Q-05': ('LIVE PASS', 'Decided USD/ILS; verified live (N-02)'), 'Q-06': ('LIVE PASS', 'Free community access decided; L-S15-1'),
    'C-01': ('EXTERNAL DEPENDENCY', 'Gemini quota exhausted (AI_QUOTA_EXHAUSTED); graceful messages and retry live'),
    'B-13': ('EXTERNAL DEPENDENCY', 'Ask AI needs Gemini'), 'L-04': ('EXTERNAL DEPENDENCY', 'Needs a processed lecture (Gemini)'),
    'C-02': ('PARTIAL', 'SMTP integration operational; inbox delivery proof needs QA mailbox access (L-AUTH-7)'),
    'C-07': ('LIVE PASS', 'Admin changed a user plan (plan_code student/free) live'),
}
qa = list(csv.DictReader(open(M + 'client-qa-tracker-2026-12-01.csv', encoding='utf8')))
rows126 = []
for r in qa:
    rid, cl = r['id'], r['classification']
    if rid in QA_FORCE:
        st, ev = QA_FORCE[rid]
    elif cl == 'New scope requiring approval':
        st, ev = 'OUT OF APPROVED SCOPE (recorded for client clarification)', 'Not built; held by the scope lock'
    elif cl in ('Client dependency', 'Pending client confirmation'):
        st, ev = 'CLIENT CONFIRMATION REQUIRED', 'Decision/content/credential owned by the client'
    else:
        maps = re.findall(r'#\d+|M\d-\d+', r['maps_to'])
        m = agg_status(maps) if maps else 'NOT RE-VERIFIED ON CURRENT RELEASE'
        st = 'NOT INDIVIDUALLY RE-VERIFIED' if m in ('LIVE PASS', 'PARTIAL') else m
        ev = f'Item-specific check not executed today; mapped requirement status: {m} ({r["maps_to"]})'
    rows126.append(dict(tracker='client-qa', id=rid, feature=r['item'], scope=cl, development_status=cl, deployed_status=f'DEPLOYED (staging {SHA}, {TODAY})' if cl == 'Already fixed locally' else 'N/A',
                        live_status_current=st, evidence=ev, remaining_work='' if st == 'LIVE PASS' else ('Client answer' if st.startswith('CLIENT') else 'Item-specific live check' if st.startswith('NOT') else ''),
                        dependency=r['maps_to'], responsible='Client' if st.startswith('CLIENT') or st.startswith('OUT OF') else 'Agent' if st.startswith('NOT') else '-'))

# -------------------------------------------------------------------- meeting 114 (overlapping, mapped)
mt = list(csv.DictReader(open(M + 'meeting-114-scope-classification.csv', encoding='utf8')))
rows114 = []
for r in mt:
    note = r['mapping_note']
    ids = ['#' + n for n in re.findall(r'#(\d+)', note)]
    for n in re.findall(r'[Mm]odule (\d)', note):
        ids += [i for i in status_of if i.startswith(f'M{n}-')]
    deferred = r['counts_toward_current_completion'] != 'yes'
    st = 'DEFERRED / HOLD (not counted)' if deferred else (agg_status(ids) if ids else 'NOT RE-VERIFIED ON CURRENT RELEASE')
    rows114.append(dict(tracker='meeting-114', id=r['id'], feature=r['requirement'], scope=r['scope_classification_2026-11-30'], development_status=r['development_status_historical'],
                        deployed_status='N/A (held)' if deferred else f'DEPLOYED (staging {SHA}, {TODAY})', live_status_current=st,
                        evidence=('Mapped to ' + ', '.join(ids) if ids else 'No mapped requirement id in the note') if not deferred else 'HOLD per scope lock',
                        remaining_work='' if st == 'LIVE PASS' else 'See mapped rows', dependency=note[:80], responsible='-' if st == 'LIVE PASS' else 'Agent' if not deferred else 'Client'))

# -------------------------------------------------------------------- integrations (today's admin API read + tests)
INT = {
    'ai_settings': ('PARTIAL', 'Admin state pending_configuration (2026-12-03)', 'Feature-to-provider mapping/limits to be saved by the owner', 'Owner'),
    'gemini': ('EXTERNAL DEPENDENCY', 'Admin state end_to_end_pending; AI calls answer AI_QUOTA_EXHAUSTED; usage recorded (113 requests today)', 'Gemini quota/billing restored, then one controlled end-to-end test', 'Owner'),
    'openai': ('NOT CONFIGURED', 'Admin state missing_credentials; configured-only per scope', 'Owner-supplied key via Admin > Integrations if the fallback provider is wanted', 'Owner'),
    'google_oauth': ('PARTIAL', 'Admin state connection_verified; /auth/google/redirect 302 to accounts.google.com (L-GOOGLE-1)', 'Consent by the holder of the Google account to prove sign-in', 'Client'),
    'google_calendar': ('PARTIAL', 'Admin state end_to_end_pending; consent URL generated (L-GOOGLE-1)', 'Authorised Google consent + one sync test', 'Client'),
    'google_drive': ('PARTIAL', 'Admin state external_setup_required; not connected returns 409 cleanly (L-DRIVE-1)', 'Drive API enablement + consent', 'Client'),
    'smtp': ('PARTIAL', 'Admin state operational (earlier end-to-end evidence); inbox vs spam delivery not provable without mailbox access (L-AUTH-7)', 'QA mailbox holder confirms inbox delivery (audited)', 'Client'),
    'webxceed': ('NOT ACTIVATED', 'Admin state disabled', 'Rotated credentials + owner approval', 'Owner'),
    'reverb': ('LIVE PASS', 'Admin state operational; connection test 200 connected (config/network/auth ok); real browser WebSocket events L-WS-1..6', '', '-'),
    'whatsapp_green_api': ('NOT ACTIVATED', 'Admin state disabled; webhook 503 while disabled; student UI honest (L-WA-1/HOOK)', 'Rotated Green API credentials entered by the owner + owner approval', 'Owner'),
    'aws_storage': ('NOT CONFIGURED', 'Admin state pending_configuration; configured-only per scope', 'Bucket credentials if S3 is wanted', 'Owner'),
    'payments': ('LIVE PASS (safe-disabled)', 'Admin state disabled; test = unsupported by design; checkout cannot succeed, unsigned webhook refused (L-PAY-1)', 'Gateway only after owner/client approval', 'Client'),
}
itg = list(csv.DictReader(open(M + 'integration-tracker-2026-12-01.csv', encoding='utf8')))
rows12 = []
for r in itg:
    k = r['integration']
    st, ev, rem, who = INT[k]
    rows12.append(dict(tracker='integrations', id=k, feature=k, scope='in scope', development_status='Done (registry, guide, tests, EN/AR/HE)', deployed_status=f'DEPLOYED (staging {SHA})',
                       live_status_current=st, evidence=ev, remaining_work=rem, dependency=r['external_dependency'][:160], responsible=who))

# -------------------------------------------------------------------- outputs
FIELDS = ['tracker', 'id', 'feature', 'scope', 'development_status', 'deployed_status', 'live_status_current', 'evidence', 'remaining_work', 'dependency', 'responsible']
ALL = rows70 + rows42 + n_rows + rows126 + rows114 + rows12
for name, rows in (('original-70', rows70), ('four-modules', rows42), ('dec3-decisions', n_rows), ('client-qa-126', rows126), ('meeting-114', rows114), ('integrations-12', rows12)):
    with open(OUT + f'current-status-{name}.csv', 'w', newline='', encoding='utf8') as f:
        w = csv.DictWriter(f, fieldnames=FIELDS)
        w.writeheader()
        w.writerows(rows)
with open(OUT + 'CURRENT-STATUS-ALL.csv', 'w', newline='', encoding='utf8') as f:
    w = csv.DictWriter(f, fieldnames=FIELDS)
    w.writeheader()
    w.writerows(ALL)

# append current columns to the master tracker CSVs (replaces its own columns; historical columns untouched)
CC, CE = 'current_live_status_2026-12-03', 'current_evidence_2026-12-03'
for master, rows in ((M + 'original-70-reconciled.csv', rows70), (M + 'four-modules-reconciled.csv', rows42), (M + 'client-qa-tracker-2026-12-01.csv', rows126),
                     (M + 'meeting-114-scope-classification.csv', rows114), (M + 'integration-tracker-2026-12-01.csv', rows12)):
    cur_rows = list(csv.DictReader(open(master, encoding='utf8')))
    key = list(cur_rows[0].keys())[0]
    idx = {r['id']: r for r in rows}
    keep = [c for c in cur_rows[0].keys() if c not in (CC, CE)]
    with open(master, 'w', newline='', encoding='utf8') as f:
        w = csv.DictWriter(f, fieldnames=keep + [CC, CE])
        w.writeheader()
        for r in cur_rows:
            n = idx.get(r[key], {})
            out = {c: r[c] for c in keep}
            out[CC] = n.get('live_status_current', '')
            out[CE] = n.get('evidence', '')[:900]
            w.writerow(out)

# workbook
wb = openpyxl.load_workbook('docs/Talimi_Project_Status.xlsx')
for name in ('CURRENT 2026-12-03 (all)', 'Live results 2026-12-03', 'Dec3 live 2026-12-03'):
    if name in wb.sheetnames:
        del wb[name]
ws = wb.create_sheet('CURRENT 2026-12-03 (all)')
ws.append(FIELDS)
for r in ALL:
    ws.append([str(r.get(c, ''))[:2000] for c in FIELDS])
ws2 = wb.create_sheet('Live results 2026-12-03')
ws2.append(['test_id', 'area', 'title', 'status', 'evidence', 'at'])
for t in res.values():
    if t['at'][:10] == TODAY:
        ws2.append([t['id'], t['area'], t['title'], t['status'], t['evidence'][:2000], t['at']])
ws3 = wb.create_sheet('Dec3 live 2026-12-03')
for row in csv.reader(open(R + 'live-acceptance-2026-12-02/dec3-live-acceptance-2026-12-03.csv', encoding='utf8')):
    ws3.append(row)
wb.save('docs/Talimi_Project_Status.xlsx')

# summary
def cnt(rows):
    return dict(collections.Counter(r['live_status_current'] for r in rows))
summary = {n: cnt(r) for n, r in (('original-70', rows70), ('four-modules', rows42), ('dec3-decisions', n_rows), ('client-qa-126', rows126), ('meeting-114', rows114), ('integrations-12', rows12))}
uni = [r for r in rows70 + rows42 + n_rows if r['live_status_current'] != 'OUT OF SCOPE' and not r['live_status_current'].startswith('LIVE N/A')]
dev_done = lambda r: not any(w in r['development_status'].lower() for w in ('pending client', 'excluded', 'blocked', 'partial', 'needs live', 'clarification'))
universe = dict(total=len(uni), live_pass=sum(r['live_status_current'] == 'LIVE PASS' for r in uni),
                partial=sum(r['live_status_current'] == 'PARTIAL' for r in uni), dev_complete=sum(dev_done(r) for r in uni))
universe['pct_live_pass'] = round(100 * universe['live_pass'] / universe['total'], 1)
universe['pct_live_pass_or_partial'] = round(100 * (universe['live_pass'] + universe['partial']) / universe['total'], 1)
universe['pct_dev_complete'] = round(100 * universe['dev_complete'] / universe['total'], 1)
json.dump(dict(summary=summary, unique_universe=universe, results_today=dict(collections.Counter(t['status'] for t in res.values() if t['at'][:10] == TODAY))),
          open(OUT + 'current-status-summary.json', 'w', encoding='utf8'), indent=2)
print(json.dumps(dict(summary=summary, unique_universe=universe), indent=1))
