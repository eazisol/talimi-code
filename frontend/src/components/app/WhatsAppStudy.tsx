import { useCallback, useEffect, useRef, useState } from "react";
import { Link } from "@tanstack/react-router";
import { toast } from "sonner";
import { Download, FileText, Loader2, MessagesSquare, RefreshCw, Users } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { PhoneVerificationCard } from "@/components/app/PhoneVerificationCard";
import { Input } from "@/components/ui/input";
import { fill, useAppT } from "@/lib/i18n-app";
import { dateLocale } from "@/lib/i18n-lang";
import {
  whatsappStudentApi,
  type WaAttachment,
  type WaGroup,
  type WaRun,
} from "@/lib/whatsapp-api";

const DEFAULT_MAX_DAYS = 30;

function isoDay(d: Date) {
  const pad = (n: number) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

function daysBetween(from: string, to: string) {
  return (
    Math.round(
      (new Date(`${to}T00:00:00`).getTime() - new Date(`${from}T00:00:00`).getTime()) / 86_400_000,
    ) + 1
  );
}

/** Real WhatsApp study-group summaries for the signed-in student. No sample data is rendered here. */
export function WhatsAppStudy() {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const [state, setState] = useState<"loading" | "error" | "ready">("loading");
  const [enabled, setEnabled] = useState(true);
  const [maxDays, setMaxDays] = useState(DEFAULT_MAX_DAYS);
  const [groups, setGroups] = useState<WaGroup[]>([]);
  const [runs, setRuns] = useState<WaRun[]>([]);
  const [groupId, setGroupId] = useState<number | null>(null);
  const [from, setFrom] = useState(() => isoDay(new Date(Date.now() - 6 * 86_400_000)));
  const [to, setTo] = useState(() => isoDay(new Date()));
  const [busy, setBusy] = useState(false);
  const [files, setFiles] = useState<WaAttachment[]>([]);
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);

  const load = useCallback(async () => {
    try {
      const [g, h] = await Promise.all([whatsappStudentApi.groups(), whatsappStudentApi.history()]);
      setEnabled(g.enabled !== false);
      setMaxDays(g.max_days ?? DEFAULT_MAX_DAYS);
      setGroups(g.data ?? []);
      setRuns(h.data ?? []);
      setGroupId((cur) => cur ?? g.data?.[0]?.id ?? null);
      setState("ready");
    } catch {
      setState("error");
    }
  }, []);

  useEffect(() => {
    void load();
    return () => {
      if (timer.current) clearTimeout(timer.current);
    };
  }, [load]);

  // Poll the history while a run is still in flight.
  const inFlight = runs.some((r) => r.status === "queued" || r.status === "processing");
  useEffect(() => {
    if (!inFlight) return;
    timer.current = setTimeout(async () => {
      try {
        setRuns((await whatsappStudentApi.history()).data ?? []);
      } catch {
        /* keep the last known state */
      }
    }, 4000);
    return () => {
      if (timer.current) clearTimeout(timer.current);
    };
  }, [inFlight, runs]);

  useEffect(() => {
    if (!groupId) {
      setFiles([]);
      return;
    }
    let cancelled = false;
    whatsappStudentApi
      .attachments(groupId)
      .then((r) => !cancelled && setFiles(r.data ?? []))
      .catch(() => !cancelled && setFiles([]));
    return () => {
      cancelled = true;
    };
  }, [groupId]);

  const tooLong = from && to && daysBetween(from, to) > maxDays;
  const invalid = !groupId || !from || !to || from > to || !!tooLong;

  async function generate() {
    if (invalid || !groupId) return;
    setBusy(true);
    try {
      const r = await whatsappStudentApi.request({ group_id: groupId, from, to });
      setRuns((cur) => [r.data, ...cur.filter((x) => x.id !== r.data.id)]);
      toast.success(r.data.status === "no_messages" ? w.noMessages : w.started);
    } catch (e) {
      const status = (e as { status?: number }).status;
      toast.error(status === 403 ? w.forbidden : (e as Error).message || w.loadFailed);
    } finally {
      setBusy(false);
    }
  }

  async function retry(id: number) {
    try {
      const r = await whatsappStudentApi.retry(id);
      setRuns((cur) => cur.map((x) => (x.id === id ? r.data : x)));
    } catch (e) {
      toast.error((e as Error).message || w.loadFailed);
    }
  }

  async function download(id: number) {
    try {
      const r = await whatsappStudentApi.attachmentLink(id);
      window.open(r.download_url, "_blank", "noopener");
    } catch {
      toast.error(w.downloadFailed);
    }
  }

  const fmt = (iso: string | null) => (iso ? new Date(iso).toLocaleString(dateLocale()) : "—");

  if (state === "loading") {
    return (
      <div
        className="flex items-center gap-2 py-10 text-muted-foreground"
        data-testid="whatsapp-loading"
      >
        <Loader2 className="h-4 w-4 animate-spin" /> {w.loading}
      </div>
    );
  }
  if (state === "error") {
    return (
      <Card className="p-6" data-testid="whatsapp-error">
        <p className="mb-3 text-sm">{w.loadFailed}</p>
        <Button
          variant="outline"
          onClick={() => {
            setState("loading");
            void load();
          }}
        >
          {w.retry}
        </Button>
      </Card>
    );
  }
  if (!enabled) {
    return (
      <Card className="p-8 text-center" data-testid="whatsapp-disabled">
        <MessagesSquare className="mx-auto mb-3 h-8 w-8 text-muted-foreground" />
        <h2 className="font-display text-lg font-semibold">{w.disabledTitle}</h2>
        <p className="mx-auto mt-2 max-w-md text-sm text-muted-foreground">{w.disabledBody}</p>
      </Card>
    );
  }
  if (groups.length === 0) {
    return (
      <div className="space-y-6">
        <PhoneVerificationCard onJoined={() => void load()} />
        <Card className="p-8 text-center" data-testid="whatsapp-no-groups">
          <MessagesSquare className="mx-auto mb-3 h-8 w-8 text-muted-foreground" />
          <h2 className="font-display text-lg font-semibold">{w.noGroupsTitle}</h2>
          <p className="mx-auto mt-2 max-w-md text-sm text-muted-foreground">{w.noGroupsBody}</p>
        </Card>
      </div>
    );
  }

  return (
    <div className="space-y-8" data-testid="whatsapp-study">
      <div>
        <h2 className="font-display text-xl font-semibold">{w.studentTitle}</h2>
        <p className="mt-1 text-sm text-muted-foreground">{w.studentIntro}</p>
      </div>

      <PhoneVerificationCard onJoined={() => void load()} />

      <section aria-label={w.yourGroups}>
        <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-muted-foreground">
          {w.yourGroups}
        </h3>
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {groups.map((g) => (
            <button
              key={g.id}
              type="button"
              onClick={() => setGroupId(g.id)}
              aria-pressed={groupId === g.id}
              data-testid={`whatsapp-group-${g.id}`}
              className={`rounded-xl border p-4 text-start transition ${groupId === g.id ? "border-primary bg-primary/5" : "border-border/70 hover:border-primary/40"}`}
            >
              <p className="truncate font-semibold">{g.name}</p>
              <p className="mt-1 flex flex-wrap items-center gap-x-3 text-xs text-muted-foreground">
                <span className="inline-flex items-center gap-1">
                  <Users className="h-3 w-3" /> {fill(w.members, { count: g.member_count })}
                </span>
                <span>{fill(w.messagesCount, { count: g.messages_count })}</span>
                <span>{fill(w.attachmentsCount, { count: g.attachments_count })}</span>
              </p>
              <p className="mt-1 text-xs text-muted-foreground">
                {w.lastMessage}: {fmt(g.last_message_at)}
              </p>
            </button>
          ))}
        </div>
      </section>

      <Card className="p-5">
        <div className="flex flex-wrap items-end gap-4">
          <label className="text-sm">
            <span className="mb-1 block text-muted-foreground">{w.from}</span>
            <Input
              type="date"
              value={from}
              max={to || undefined}
              onChange={(e) => setFrom(e.target.value)}
              data-testid="whatsapp-from"
            />
          </label>
          <label className="text-sm">
            <span className="mb-1 block text-muted-foreground">{w.to}</span>
            <Input
              type="date"
              value={to}
              min={from || undefined}
              onChange={(e) => setTo(e.target.value)}
              data-testid="whatsapp-to"
            />
          </label>
          <Button onClick={generate} disabled={invalid || busy} data-testid="whatsapp-generate">
            {busy ? w.generating : w.generate}
          </Button>
        </div>
        <p className={`mt-2 text-xs ${tooLong ? "text-destructive" : "text-muted-foreground"}`}>
          {tooLong ? fill(w.rangeTooLong, { count: maxDays }) : fill(w.maxDays, { count: maxDays })}
        </p>
      </Card>

      <section aria-label={w.history}>
        <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-muted-foreground">
          {w.history}
        </h3>
        {runs.length === 0 ? (
          <p className="text-sm text-muted-foreground" data-testid="whatsapp-history-empty">
            {w.historyEmpty}
          </p>
        ) : (
          <ul className="space-y-3">
            {runs.map((r) => (
              <li key={r.id} data-testid={`whatsapp-run-${r.id}`}>
                <Card className="flex flex-wrap items-center gap-3 p-4">
                  <div className="min-w-0 flex-1">
                    <p className="truncate font-medium">{r.group_name ?? "—"}</p>
                    <p className="text-xs text-muted-foreground">
                      {r.from} → {r.to} · {fill(w.messagesCount, { count: r.message_count })}
                    </p>
                    {r.status === "failed" && (
                      <p className="mt-1 text-xs text-destructive">
                        {w.errors[r.error_code ?? ""] ??
                          r.error_message ??
                          w.errors.generation_failed}
                      </p>
                    )}
                  </div>
                  <Badge
                    variant={r.status === "failed" ? "destructive" : "secondary"}
                    data-testid={`whatsapp-run-status-${r.id}`}
                  >
                    {(r.status === "queued" || r.status === "processing") && (
                      <Loader2 className="me-1 h-3 w-3 animate-spin" />
                    )}
                    {w.status[r.status] ?? r.status}
                  </Badge>
                  {r.status === "ready" && r.summary_id && (
                    <Button asChild size="sm" variant="outline">
                      <Link to="/summaries/$id" params={{ id: String(r.summary_id) }}>
                        <FileText className="me-1 h-4 w-4" /> {w.openSummary}
                      </Link>
                    </Button>
                  )}
                  {r.status === "failed" && r.error_code !== "access_revoked" && (
                    <Button size="sm" variant="outline" onClick={() => retry(r.id)}>
                      <RefreshCw className="me-1 h-4 w-4" /> {w.retry}
                    </Button>
                  )}
                </Card>
              </li>
            ))}
          </ul>
        )}
      </section>

      {groupId && (
        <section aria-label={w.attachments}>
          <h3 className="mb-3 text-sm font-semibold uppercase tracking-wide text-muted-foreground">
            {w.attachments}
          </h3>
          {files.length === 0 ? (
            <p className="text-sm text-muted-foreground">{w.attachmentsEmpty}</p>
          ) : (
            <ul className="space-y-2">
              {files.map((f) => (
                <li
                  key={f.id}
                  className="flex items-center gap-3 rounded-lg border border-border/70 p-3"
                  data-testid={`whatsapp-file-${f.id}`}
                >
                  <FileText className="h-4 w-4 text-muted-foreground" />
                  <span className="min-w-0 flex-1 truncate text-sm">
                    {f.filename ?? f.mime_type ?? "file"}
                  </span>
                  <span className="text-xs text-muted-foreground">{fmt(f.sent_at)}</span>
                  <Button size="sm" variant="outline" onClick={() => download(f.id)}>
                    <Download className="me-1 h-4 w-4" /> {w.download}
                  </Button>
                </li>
              ))}
            </ul>
          )}
        </section>
      )}
    </div>
  );
}
