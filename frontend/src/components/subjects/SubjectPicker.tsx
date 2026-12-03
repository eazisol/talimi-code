import { useEffect, useMemo, useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { apiRequest, errorMessage } from "@/lib/api";
import { useI18n } from "@/lib/i18n";
import { f, useN7 } from "@/lib/i18n/n7";

type Cat = {
  id: number;
  slug: string;
  name: string;
  subjects: {
    id: number;
    name: string;
    names: { en: string; ar: string | null; he: string | null };
  }[];
};
type Mine = {
  subject_ids: number[];
  requests: {
    id: number;
    name: string;
    status: "pending" | "approved" | "rejected";
    decision_note: string | null;
  }[];
};

/** Provider: searchable, grouped subject selection + "can't find my subject" request to the admin. */
export function SubjectPicker() {
  const s = useN7().subjects;
  const { lang } = useI18n();
  const qc = useQueryClient();
  const [q, setQ] = useState("");
  const [picked, setPicked] = useState<number[]>([]);
  const [missing, setMissing] = useState({ name: "", note: "" });

  const catalog = useQuery({
    queryKey: ["subjects", lang, q],
    queryFn: () =>
      apiRequest<Cat[]>(
        `/subjects?lang=${lang}${q.trim() ? `&q=${encodeURIComponent(q.trim())}` : ""}`,
        { auth: false },
      ),
  });
  const mine = useQuery({
    queryKey: ["mentor-subjects"],
    queryFn: () => apiRequest<Mine>("/mentor/subjects"),
  });
  useEffect(() => {
    if (mine.data) setPicked(mine.data.subject_ids);
  }, [mine.data]);

  const save = useMutation({
    mutationFn: () =>
      apiRequest("/mentor/subjects", { method: "PUT", body: { subject_ids: picked } }),
    onSuccess: () => {
      toast.success(s.saved);
      void qc.invalidateQueries({ queryKey: ["mentor-subjects"] });
    },
    onError: (e) => toast.error(errorMessage(e, s.failed)),
  });
  const send = useMutation({
    mutationFn: () =>
      apiRequest("/mentor/subject-requests", {
        method: "POST",
        body: { name: missing.name.trim(), note: missing.note.trim() || undefined },
      }),
    onSuccess: () => {
      toast.success(s.missingSent);
      setMissing({ name: "", note: "" });
      void qc.invalidateQueries({ queryKey: ["mentor-subjects"] });
    },
    onError: (e) => toast.error(errorMessage(e, s.missingFailed)),
  });
  const toggle = (id: number) =>
    setPicked((p) => (p.includes(id) ? p.filter((x) => x !== id) : [...p, id]));
  const empty = useMemo(() => (catalog.data ?? []).length === 0, [catalog.data]);

  return (
    <Card className="space-y-3 p-5 shadow-soft" data-testid="subject-picker">
      <h3 className="font-semibold">{s.pickerTitle}</h3>
      <p className="text-sm text-muted-foreground">{s.pickerHelp}</p>
      <Input
        placeholder={s.search}
        value={q}
        onChange={(e) => setQ(e.target.value)}
        aria-label={s.search}
      />
      <div className="max-h-80 space-y-3 overflow-y-auto rounded-md border border-border p-3">
        {empty && <p className="text-sm text-muted-foreground">{s.none}</p>}
        {(catalog.data ?? []).map((c) => (
          <div key={c.id}>
            <p className="mb-1 text-sm font-semibold">{c.name}</p>
            <div className="flex flex-wrap gap-2">
              {c.subjects.map((x) => (
                <button
                  key={x.id}
                  type="button"
                  aria-pressed={picked.includes(x.id)}
                  onClick={() => toggle(x.id)}
                  className={`rounded-full border px-3 py-1 text-xs ${picked.includes(x.id) ? "border-primary bg-primary text-primary-foreground" : "border-border"}`}
                >
                  {x.name}
                </button>
              ))}
            </div>
          </div>
        ))}
      </div>
      <div className="flex items-center gap-3">
        <Button onClick={() => save.mutate()} disabled={save.isPending}>
          {s.save}
        </Button>
        <span className="text-sm text-muted-foreground">{f(s.selected, { n: picked.length })}</span>
      </div>

      <div className="space-y-2 border-t border-border pt-3" data-testid="subject-missing">
        <h4 className="font-medium">{s.missingTitle}</h4>
        <p className="text-sm text-muted-foreground">{s.missingHelp}</p>
        <Input
          placeholder={s.missingName}
          value={missing.name}
          onChange={(e) => setMissing({ ...missing, name: e.target.value })}
        />
        <Input
          placeholder={s.missingNote}
          value={missing.note}
          onChange={(e) => setMissing({ ...missing, note: e.target.value })}
        />
        <Button
          variant="outline"
          disabled={missing.name.trim().length < 2 || send.isPending}
          onClick={() => send.mutate()}
        >
          {s.missingSend}
        </Button>
        {(mine.data?.requests ?? []).length > 0 && (
          <ul className="space-y-1 text-sm">
            {mine.data!.requests.map((r) => (
              <li key={r.id}>
                {r.name} — {s.status[r.status]}
                {r.decision_note ? ` (${r.decision_note})` : ""}
              </li>
            ))}
          </ul>
        )}
      </div>
    </Card>
  );
}
