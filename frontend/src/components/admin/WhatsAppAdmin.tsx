import { useCallback, useEffect, useState } from "react";
import { Link } from "@tanstack/react-router";
import { toast } from "sonner";
import { Loader2, RefreshCw } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { fill, useAppT } from "@/lib/i18n-app";
import { dateLocale } from "@/lib/i18n-lang";
import {
  whatsappAdminApi as api,
  type AdminWaGroup,
  type AdminWaRun,
  type AdminWaStatus,
} from "@/lib/whatsapp-api";

type Tab = "overview" | "groups" | "reviews" | "runs" | "audit";

export function WhatsAppAdmin() {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const [tab, setTab] = useState<Tab>("overview");
  const tabs: [Tab, string][] = [
    ["overview", w.tabOverview],
    ["groups", w.tabGroups],
    ["runs", w.tabSummaries],
    ["reviews", w.tabReviews],
    ["audit", w.tabAudit],
  ];
  return (
    <div className="space-y-6" data-testid="whatsapp-admin">
      <p className="text-sm text-muted-foreground">{w.adminIntro}</p>
      <div role="tablist" className="flex gap-2 border-b border-border">
        {tabs.map(([id, label]) => (
          <button
            key={id}
            role="tab"
            aria-selected={tab === id}
            data-testid={`wa-tab-${id}`}
            onClick={() => setTab(id)}
            className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === id ? "border-primary font-semibold" : "border-transparent text-muted-foreground"}`}
          >
            {label}
          </button>
        ))}
      </div>
      {tab === "overview" && <Overview />}
      {tab === "groups" && <Groups />}
      {tab === "runs" && <Runs />}
      {tab === "reviews" && <Reviews />}
      {tab === "audit" && <Audit />}
    </div>
  );
}

function useFmt() {
  return (iso: string | null) => (iso ? new Date(iso).toLocaleString(dateLocale()) : "—");
}

function Overview() {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const fmt = useFmt();
  const [s, setS] = useState<AdminWaStatus | null>(null);
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    api
      .status()
      .then((r) => setS(r.data))
      .catch(() => setFailed(true));
  }, []);
  if (failed) return <p className="text-sm text-destructive">{w.loadFailed}</p>;
  if (!s) return <Loader2 className="h-4 w-4 animate-spin" />;
  const row = (label: string, value: React.ReactNode, id?: string) => (
    <div
      className="flex items-center justify-between gap-4 border-b border-border/60 py-2 text-sm"
      data-testid={id}
    >
      <span className="text-muted-foreground">{label}</span>
      <span className="text-end font-medium">{value}</span>
    </div>
  );
  return (
    <Card className="p-5" data-testid="wa-overview">
      {row(
        w.enabled,
        <Badge variant={s.enabled ? "secondary" : "outline"}>{s.enabled ? w.on : w.off}</Badge>,
        "wa-enabled",
      )}
      {row(w.credentials, s.credentials_configured ? w.configured : w.notConfigured)}
      {row(w.webhookToken, s.webhook_token_configured ? w.configured : w.notConfigured)}
      {row(w.webhookUrl, <code className="break-all text-xs">{s.webhook_url}</code>)}
      {row(w.webhookAuth, s.webhook_auth)}
      {row(w.totals, `${s.groups} / ${s.approved_groups} / ${s.messages}`)}
      {row(w.lastMessage, fmt(s.last_message_at))}
      {row(w.pendingFiles, s.attachments_pending)}
      {row(w.failedFiles, s.attachments_failed)}
      {row(w.failedRuns, s.runs_failed)}
      <p className="mt-3 text-xs text-muted-foreground">{s.history_note || w.historyNote}</p>
      <Button asChild variant="outline" size="sm" className="mt-4">
        <Link to="/admin/integrations" search={{ tab: s.integration_tab }}>
          {w.integrationLink}
        </Link>
      </Button>
    </Card>
  );
}

function Groups() {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const fmt = useFmt();
  const [groups, setGroups] = useState<AdminWaGroup[] | null>(null);
  const [open, setOpen] = useState<number | null>(null);
  const [syncing, setSyncing] = useState(false);

  const load = useCallback(() => {
    api
      .groups()
      .then((r) => setGroups(r.data))
      .catch(() => toast.error(w.loadFailed));
  }, [w.loadFailed]);
  useEffect(load, [load]);

  async function act(fn: () => Promise<unknown>, okMsg?: string) {
    try {
      await fn();
      if (okMsg) toast.success(okMsg);
      load();
    } catch (e) {
      toast.error((e as Error).message || w.failed);
    }
  }

  return (
    <div className="space-y-4">
      <Button
        variant="outline"
        disabled={syncing}
        data-testid="wa-sync-groups"
        onClick={async () => {
          setSyncing(true);
          await act(async () => {
            const r = await api.syncGroups();
            toast.success(fill(w.syncedN, { count: r.synced }));
          });
          setSyncing(false);
        }}
      >
        <RefreshCw className="me-2 h-4 w-4" /> {syncing ? w.syncing : w.syncGroups}
      </Button>
      {!groups ? (
        <Loader2 className="h-4 w-4 animate-spin" />
      ) : (
        groups.map((g) => (
          <Card key={g.id} className="p-4" data-testid={`wa-group-${g.id}`}>
            <div className="flex flex-wrap items-center gap-3">
              <div className="min-w-0 flex-1">
                <p className="truncate font-semibold">{g.name}</p>
                <p className="text-xs text-muted-foreground">
                  {fill(w.members, { count: g.member_count })} ·{" "}
                  {fill(w.messagesCount, { count: g.messages_count })} · {w.lastSync}:{" "}
                  {g.last_sync_at ? fmt(g.last_sync_at) : w.never}
                </p>
                {g.last_sync_error && (
                  <p className="text-xs text-destructive">
                    {w.syncError}: {g.last_sync_error}
                  </p>
                )}
              </div>
              <Badge
                variant={g.admin_approved ? "secondary" : "outline"}
                data-testid={`wa-group-status-${g.id}`}
              >
                {g.admin_approved ? w.approved : w.pending}
              </Badge>
              {g.admin_approved ? (
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => act(() => api.reject(g.id))}
                  data-testid={`wa-reject-${g.id}`}
                >
                  {w.reject}
                </Button>
              ) : (
                <Button
                  size="sm"
                  onClick={() => act(() => api.approve(g.id))}
                  data-testid={`wa-approve-${g.id}`}
                >
                  {w.approve}
                </Button>
              )}
              <Button
                size="sm"
                variant="outline"
                onClick={() => act(() => api.syncMessages(g.id), w.done)}
                disabled={!g.admin_approved}
              >
                {w.syncMessages}
              </Button>
              <Button
                size="sm"
                variant="ghost"
                onClick={() => setOpen(open === g.id ? null : g.id)}
                data-testid={`wa-manage-${g.id}`}
              >
                {open === g.id ? w.close : w.manage}
              </Button>
            </div>
            {open === g.id && <GroupDetail group={g} onChange={load} />}
          </Card>
        ))
      )}
    </div>
  );
}

function Participants({ group }: { group: AdminWaGroup }) {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const [counts, setCounts] = useState<Record<string, number>>({});
  const [busy, setBusy] = useState(false);

  const load = useCallback(() => {
    api
      .participants(group.id)
      .then((r) => setCounts(r.counts ?? {}))
      .catch(() => undefined);
  }, [group.id]);
  useEffect(load, [load]);

  async function sync() {
    setBusy(true);
    try {
      const r = await api.syncParticipants(group.id);
      toast.success(
        fill(w.participantsSynced, {
          participants: r.participants,
          matched: r.matched,
          revoked: r.revoked,
          reviews: r.reviews,
        }),
      );
      load();
    } catch (e) {
      toast.error((e as Error).message || w.failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <div
      className="border-t border-border/60 pt-4 lg:col-span-2"
      data-testid={`wa-participants-${group.id}`}
    >
      <div className="flex flex-wrap items-center gap-3">
        <h4 className="text-sm font-semibold">{w.participants}</h4>
        <Button
          size="sm"
          variant="outline"
          disabled={busy || !group.admin_approved}
          onClick={() => void sync()}
          data-testid={`wa-sync-participants-${group.id}`}
        >
          {busy ? w.syncing : w.syncParticipants}
        </Button>
        {!group.admin_approved && (
          <span className="text-xs text-muted-foreground">{w.notApprovedYet}</span>
        )}
      </div>
      <ul className="mt-2 flex flex-wrap gap-2 text-xs">
        {Object.entries(counts).map(([state, count]) => (
          <li key={state} className="rounded-full border border-border px-2.5 py-1">
            {fill(w.inGroupStates, { state: w.participantStates[state] ?? state, count })}
          </li>
        ))}
      </ul>
    </div>
  );
}

function Reviews() {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const [rows, setRows] = useState<Awaited<ReturnType<typeof api.reviews>>["data"] | null>(null);
  const load = useCallback(() => {
    api
      .reviews()
      .then((r) => setRows(r.data))
      .catch(() => toast.error(w.loadFailed));
  }, [w.loadFailed]);
  useEffect(load, [load]);

  async function act(fn: () => Promise<unknown>) {
    try {
      await fn();
      load();
    } catch (e) {
      toast.error((e as Error).message || w.failed);
    }
  }

  if (!rows) return <Loader2 className="h-4 w-4 animate-spin" />;
  if (rows.length === 0) return <p className="text-sm text-muted-foreground">{w.reviewsEmpty}</p>;
  return (
    <ul className="space-y-3" data-testid="wa-reviews">
      {rows.map((r) => (
        <li key={r.id}>
          <Card className="p-4 text-sm" data-testid={`wa-review-${r.id}`}>
            <p className="font-medium">
              {r.group} · <span dir="ltr">{r.phone}</span>
            </p>
            <p className="text-xs text-muted-foreground">{w.reviewReason}</p>
            <div className="mt-2 flex flex-wrap gap-2">
              {r.candidates.map((c) => (
                <Button
                  key={c.id}
                  size="sm"
                  variant="outline"
                  onClick={() => void act(() => api.assignReview(r.id, c.id))}
                >
                  {w.assign}: {c.name} · {c.email}
                </Button>
              ))}
              <Button
                size="sm"
                variant="ghost"
                onClick={() => void act(() => api.dismissReview(r.id))}
              >
                {w.dismiss}
              </Button>
            </div>
          </Card>
        </li>
      ))}
    </ul>
  );
}

function GroupDetail({ group, onChange }: { group: AdminWaGroup; onChange: () => void }) {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const [members, setMembers] = useState<
    { id: number; status: string; name: string | null; email: string | null }[]
  >([]);
  const [email, setEmail] = useState("");
  const [courses, setCourses] = useState<{ id: number; name: string }[]>([]);
  const [files, setFiles] = useState<
    { id: number; filename: string | null; status: string; error: string | null }[]
  >([]);
  const [studentQ, setStudentQ] = useState("");
  const [studentHits, setStudentHits] = useState<{ id: number; name: string; email: string }[]>([]);

  const loadAll = useCallback(() => {
    api
      .members(group.id)
      .then((r) => setMembers(r.data))
      .catch(() => undefined);
    api
      .attachments(group.id)
      .then((r) => setFiles(r.data))
      .catch(() => undefined);
  }, [group.id]);
  useEffect(loadAll, [loadAll]);

  async function run(fn: () => Promise<unknown>) {
    try {
      await fn();
      loadAll();
      onChange();
    } catch (e) {
      toast.error((e as Error).message || w.failed);
    }
  }

  async function search(q: string) {
    setStudentQ(q);
    if (q.trim().length < 2) return setStudentHits([]);
    try {
      setStudentHits((await api.students(q)).data);
    } catch {
      setStudentHits([]);
    }
  }

  return (
    <div className="mt-4 grid gap-6 border-t border-border/60 pt-4 lg:grid-cols-2">
      <div>
        <h4 className="mb-2 text-sm font-semibold">{w.members_}</h4>
        {members.length === 0 && <p className="text-sm text-muted-foreground">{w.noMembers}</p>}
        <ul className="mb-3 space-y-1">
          {members.map((m) => (
            <li
              key={m.id}
              className="flex items-center gap-2 text-sm"
              data-testid={`wa-member-${m.id}`}
            >
              <span className="flex-1 truncate">
                {m.name} · {m.email}
              </span>
              <Button size="sm" variant="ghost" onClick={() => run(() => api.removeMember(m.id))}>
                {w.revoke}
              </Button>
            </li>
          ))}
        </ul>
        <div className="flex gap-2">
          <Input
            value={studentQ}
            onChange={(e) => search(e.target.value)}
            placeholder={w.searchStudent}
            aria-label={w.searchStudent}
            data-testid="wa-student-search"
          />
        </div>
        {studentHits.length > 0 && (
          <ul className="mt-1 rounded-md border border-border/70">
            {studentHits.map((s) => (
              <li key={s.id}>
                <button
                  type="button"
                  className="w-full px-3 py-1.5 text-start text-sm hover:bg-muted"
                  onClick={() => {
                    setEmail(s.email);
                    setStudentHits([]);
                    setStudentQ(s.name);
                    api
                      .studentCourses(s.id)
                      .then((r) => setCourses(r.data))
                      .catch(() => setCourses([]));
                  }}
                >
                  {s.name} · {s.email}
                </button>
              </li>
            ))}
          </ul>
        )}
        <div className="mt-2 flex gap-2">
          <Input
            value={email}
            onChange={(e) => setEmail(e.target.value)}
            placeholder={w.addStudent}
            aria-label={w.addStudent}
            data-testid="wa-member-email"
          />
          <Button
            disabled={!email}
            data-testid="wa-member-add"
            onClick={() =>
              run(async () => {
                await api.addMember(group.id, email);
                setEmail("");
                setStudentQ("");
              })
            }
          >
            {w.addStudentCta}
          </Button>
        </div>
      </div>

      <div>
        <h4 className="mb-2 text-sm font-semibold">{w.courses}</h4>
        {group.courses.length === 0 && (
          <p className="text-sm text-muted-foreground">{w.noCourses}</p>
        )}
        <ul className="mb-3 space-y-1">
          {group.courses.map((c) => (
            <li key={c.approval_id} className="flex items-center gap-2 text-sm">
              <span className="flex-1 truncate">{c.course}</span>
              <Button
                size="sm"
                variant="ghost"
                onClick={() => run(() => api.unmapCourse(c.approval_id))}
              >
                {w.unmap}
              </Button>
            </li>
          ))}
        </ul>
        {courses.length > 0 && (
          <select
            className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
            defaultValue=""
            aria-label={w.chooseCourse}
            data-testid="wa-course-select"
            onChange={(e) =>
              e.target.value && run(() => api.mapCourse(group.id, Number(e.target.value)))
            }
          >
            <option value="">{w.chooseCourse}</option>
            {courses.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
        )}

        <h4 className="mb-2 mt-5 text-sm font-semibold">{w.files}</h4>
        <ul className="space-y-1">
          {files.map((f) => (
            <li
              key={f.id}
              className="flex items-center gap-2 text-sm"
              data-testid={`wa-file-${f.id}`}
            >
              <span className="flex-1 truncate">{f.filename ?? "file"}</span>
              <Badge variant={f.status === "failed" ? "destructive" : "secondary"}>
                {w.fileStatus[f.status] ?? f.status}
              </Badge>
              {f.status === "failed" && (
                <Button
                  size="sm"
                  variant="outline"
                  onClick={() => run(() => api.retryAttachment(f.id))}
                >
                  {w.retryFile}
                </Button>
              )}
            </li>
          ))}
        </ul>
      </div>
      <Participants group={group} />
    </div>
  );
}

function Runs() {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const [status, setStatus] = useState("");
  const [runs, setRuns] = useState<AdminWaRun[] | null>(null);
  const load = useCallback(() => {
    api
      .runs(status)
      .then((r) => setRuns(r.data))
      .catch(() => toast.error(w.loadFailed));
  }, [status, w.loadFailed]);
  useEffect(load, [load]);
  return (
    <div className="space-y-3">
      <label className="flex items-center gap-2 text-sm">
        {w.runsFilter}
        <select
          className="rounded-md border border-input bg-background px-2 py-1"
          value={status}
          onChange={(e) => setStatus(e.target.value)}
          data-testid="wa-runs-filter"
        >
          <option value="">{w.allStatuses}</option>
          {Object.entries(w.status).map(([k, v]) => (
            <option key={k} value={k}>
              {v}
            </option>
          ))}
        </select>
      </label>
      {!runs ? (
        <Loader2 className="h-4 w-4 animate-spin" />
      ) : (
        runs.map((r) => (
          <Card
            key={r.id}
            className="flex flex-wrap items-center gap-3 p-3 text-sm"
            data-testid={`wa-run-${r.id}`}
          >
            <span className="flex-1">
              {r.group} · {w.student}: {r.student} · {r.from} → {r.to} · {w.attempts}: {r.attempts}
              {r.error_message && (
                <span className="block text-xs text-destructive">{r.error_message}</span>
              )}
            </span>
            <Badge variant={r.status === "failed" ? "destructive" : "secondary"}>
              {w.status[r.status] ?? r.status}
            </Badge>
            {r.status === "failed" && (
              <Button
                size="sm"
                variant="outline"
                onClick={async () => {
                  try {
                    await api.retryRun(r.id);
                    load();
                  } catch (e) {
                    toast.error((e as Error).message || w.failed);
                  }
                }}
              >
                {w.retryRun}
              </Button>
            )}
          </Card>
        ))
      )}
    </div>
  );
}

function Audit() {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const fmt = useFmt();
  const [rows, setRows] = useState<Awaited<ReturnType<typeof api.audit>>["data"] | null>(null);
  useEffect(() => {
    api
      .audit()
      .then((r) => setRows(r.data))
      .catch(() => toast.error(w.loadFailed));
  }, [w.loadFailed]);
  if (!rows) return <Loader2 className="h-4 w-4 animate-spin" />;
  if (rows.length === 0) return <p className="text-sm text-muted-foreground">{w.auditEmpty}</p>;
  return (
    <ul className="space-y-1 text-sm" data-testid="wa-audit">
      {rows.map((r) => (
        <li key={r.id} className="border-b border-border/60 py-1.5">
          <span className="font-medium">{r.action}</span> · {r.group ?? "—"} · {r.actor ?? "—"} ·{" "}
          <span className="text-muted-foreground">{fmt(r.created_at)}</span>
        </li>
      ))}
    </ul>
  );
}
