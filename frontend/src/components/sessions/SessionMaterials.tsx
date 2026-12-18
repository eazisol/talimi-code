import { useEffect, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { apiRequest, errorMessage } from "@/lib/api";
import { useN7 } from "@/lib/i18n/n7";

type Item = {
  kind: "summary" | "recording";
  shared: boolean;
  summary_text?: string | null;
  recording_url?: string | null;
  consent_confirmed?: boolean;
};

/** Provider side: write/save, then share or revoke each item independently. Student side: read only what was shared. */
export function SessionMaterials({
  sessionId,
  role,
}: {
  sessionId: number;
  role: "provider" | "student";
}) {
  const m = useN7().materials;
  const qc = useQueryClient();
  const key = ["session-materials", sessionId];
  const list = useQuery({
    queryKey: key,
    queryFn: () => apiRequest<Item[]>(`/sessions/${sessionId}/materials`),
  });
  const by = (k: Item["kind"]) => list.data?.find((i) => i.kind === k);

  const [text, setText] = useState("");
  const [url, setUrl] = useState("");
  const [consent, setConsent] = useState(false);
  useEffect(() => {
    setText(by("summary")?.summary_text ?? "");
    setUrl(by("recording")?.recording_url ?? "");
    setConsent(Boolean(by("recording")?.consent_confirmed));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [list.data]);

  const save = useMutation({
    mutationFn: (kind: Item["kind"]) =>
      apiRequest(`/sessions/${sessionId}/materials/${kind}`, {
        method: "PUT",
        body:
          kind === "summary"
            ? { summary_text: text }
            : { recording_url: url, consent_confirmed: consent },
      }),
    onSuccess: () => {
      toast.success(m.saved);
      void qc.invalidateQueries({ queryKey: key });
    },
    onError: (e) => toast.error(errorMessage(e, m.failed)),
  });
  const toggle = useMutation({
    mutationFn: (v: { kind: Item["kind"]; on: boolean }) =>
      apiRequest(`/sessions/${sessionId}/materials/${v.kind}/${v.on ? "share" : "revoke"}`, {
        method: "POST",
      }),
    onSuccess: () => void qc.invalidateQueries({ queryKey: key }),
    onError: (e) => toast.error(errorMessage(e, m.shareFailed)),
  });

  if (role === "student") {
    const items = list.data ?? [];
    return (
      <Card className="space-y-2 p-4" data-testid="student-materials">
        <h4 className="font-semibold">{m.studentTitle}</h4>
        {items.length === 0 && <p className="text-sm text-muted-foreground">{m.nothing}</p>}
        {items.map((i) =>
          i.kind === "summary" ? (
            <div key="s">
              <p className="text-xs text-muted-foreground">{m.summary}</p>
              <p className="whitespace-pre-wrap text-sm">{i.summary_text}</p>
            </div>
          ) : (
            <div key="r">
              <p className="text-xs text-muted-foreground">{m.recording}</p>
              <a
                className="text-sm text-primary underline"
                href={i.recording_url ?? "#"}
                target="_blank"
                rel="noopener noreferrer"
              >
                {m.open}
              </a>
              <p className="text-xs text-muted-foreground">{m.manualNote}</p>
            </div>
          ),
        )}
      </Card>
    );
  }

  return (
    <Card className="space-y-4 p-4" data-testid="provider-materials">
      <h4 className="font-semibold">{m.title}</h4>
      <p className="text-sm text-muted-foreground">{m.providerHelp}</p>

      <div className="space-y-2">
        <div className="flex items-center justify-between">
          <span className="text-sm font-medium">{m.summary}</span>
          <span className="text-xs text-muted-foreground">
            {by("summary")?.shared ? m.shared : m.private}
          </span>
        </div>
        <Textarea
          aria-label={m.summaryText}
          rows={4}
          value={text}
          onChange={(e) => setText(e.target.value)}
        />
        <div className="flex gap-2">
          <Button
            size="sm"
            disabled={text.trim().length < 3 || save.isPending}
            onClick={() => save.mutate("summary")}
          >
            {m.save}
          </Button>
          {by("summary") && (
            <Button
              size="sm"
              variant="outline"
              disabled={toggle.isPending}
              onClick={() => toggle.mutate({ kind: "summary", on: !by("summary")!.shared })}
            >
              {by("summary")!.shared ? m.revoke : m.share}
            </Button>
          )}
        </div>
      </div>

      <div className="space-y-2">
        <div className="flex items-center justify-between">
          <span className="text-sm font-medium">{m.recording}</span>
          <span className="text-xs text-muted-foreground">
            {by("recording")?.shared ? m.shared : m.private}
          </span>
        </div>
        <Input
          aria-label={m.recordingUrl}
          placeholder={m.recordingUrl}
          value={url}
          onChange={(e) => setUrl(e.target.value)}
        />
        <label className="flex items-center gap-2 text-sm">
          <input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} />{" "}
          {m.consent}
        </label>
        <div className="flex gap-2">
          <Button
            size="sm"
            disabled={!url.trim() || !consent || save.isPending}
            onClick={() => save.mutate("recording")}
          >
            {m.save}
          </Button>
          {by("recording") && (
            <Button
              size="sm"
              variant="outline"
              disabled={toggle.isPending}
              onClick={() => toggle.mutate({ kind: "recording", on: !by("recording")!.shared })}
            >
              {by("recording")!.shared ? m.revoke : m.share}
            </Button>
          )}
        </div>
      </div>
    </Card>
  );
}

/** Row-level toggle used in the session lists: reveals the materials panel under the row's actions. */
export function SessionMaterialsToggle({
  sessionId,
  role,
}: {
  sessionId: number;
  role: "provider" | "student";
}) {
  const m = useN7().materials;
  const [open, setOpen] = useState(false);
  return (
    <>
      <Button
        size="sm"
        variant="outline"
        aria-expanded={open}
        data-testid={`materials-toggle-${role}`}
        onClick={() => setOpen((o) => !o)}
      >
        {m.title}
      </Button>
      {open && (
        <div className="basis-full">
          <SessionMaterials sessionId={sessionId} role={role} />
        </div>
      )}
    </>
  );
}
