import { useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { AppShell } from "@/components/app/AppShell";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { apiRequest, errorMessage } from "@/lib/api";
import { f, useN7 } from "@/lib/i18n/n7";

export const Route = createFileRoute("/admin/subjects")({
  head: () => ({ meta: [{ title: "Subjects — Admin — Talimi" }] }),
  component: AdminSubjects,
});

type Subj = {
  id: number;
  name_en: string;
  name_ar: string | null;
  name_he: string | null;
  is_active: boolean;
};
type Cat = { id: number; slug: string; name_en: string; subjects: Subj[] };
type Req = {
  id: number;
  name: string;
  note: string | null;
  status: string;
  subject_category_id: number | null;
  user: { name: string } | null;
  created_at: string;
};

function AdminSubjects() {
  const n = useN7();
  const s = n.subjects;
  const qc = useQueryClient();
  const cats = useQuery({
    queryKey: ["admin-subjects"],
    queryFn: () => apiRequest<Cat[]>("/admin/subjects"),
  });
  const reqs = useQuery({
    queryKey: ["admin-subject-requests"],
    queryFn: () => apiRequest<Req[]>("/admin/subject-requests?status=pending"),
  });
  const [filter, setFilter] = useState("");
  const [add, setAdd] = useState({ category: "", en: "", ar: "", he: "" });
  const [choice, setChoice] = useState<Record<number, string>>({});
  const [reason, setReason] = useState<Record<number, string>>({});

  const refresh = () => {
    void qc.invalidateQueries({ queryKey: ["admin-subjects"] });
    void qc.invalidateQueries({ queryKey: ["admin-subject-requests"] });
  };
  const toggle = useMutation({
    mutationFn: (sub: Subj) =>
      apiRequest(`/admin/subjects/${sub.id}`, {
        method: "PUT",
        body: { is_active: !sub.is_active },
      }),
    onSuccess: refresh,
    onError: (e) => toast.error(errorMessage(e, s.failed)),
  });
  const create = useMutation({
    mutationFn: () =>
      apiRequest("/admin/subjects", {
        method: "POST",
        body: {
          subject_category_id: Number(add.category),
          name_en: add.en.trim(),
          name_ar: add.ar.trim() || undefined,
          name_he: add.he.trim() || undefined,
        },
      }),
    onSuccess: () => {
      toast.success(s.saved);
      setAdd({ ...add, en: "", ar: "", he: "" });
      refresh();
    },
    onError: (e) => toast.error(errorMessage(e, s.failed)),
  });
  const decide = useMutation({
    mutationFn: (v: { id: number; decision: "approve" | "reject" }) =>
      apiRequest(`/admin/subject-requests/${v.id}/decide`, {
        method: "POST",
        body: {
          decision: v.decision,
          subject_category_id: choice[v.id] ? Number(choice[v.id]) : undefined,
          decision_note: reason[v.id]?.trim() || undefined,
        },
      }),
    onSuccess: () => {
      toast.success(s.decided);
      refresh();
    },
    onError: (e) => toast.error(errorMessage(e, s.decideFailed)),
  });

  const q = filter.trim().toLowerCase();
  return (
    <AppShell title={s.title} role="admin" activeLabel="Subjects">
      <p className="mb-4 text-sm text-muted-foreground">{s.adminHelp}</p>

      <Card className="mb-6 p-4" data-testid="subject-requests">
        <h3 className="mb-3 font-semibold">{s.requests}</h3>
        {reqs.isLoading && <Loader2 className="h-4 w-4 animate-spin" />}
        {reqs.data?.length === 0 && <p className="text-sm text-muted-foreground">{s.noRequests}</p>}
        <ul className="space-y-3">
          {(reqs.data ?? []).map((r) => (
            <li key={r.id} className="rounded-md border border-border p-3">
              <p className="font-medium">{r.name}</p>
              <p className="text-xs text-muted-foreground">
                {f(s.requestedBy, { name: r.user?.name ?? "—" })}
              </p>
              {r.note && <p className="mt-1 text-sm">{r.note}</p>}
              <div className="mt-2 grid gap-2 sm:grid-cols-3">
                <select
                  aria-label={s.category}
                  className="h-9 rounded-md border border-input bg-background px-2 text-sm"
                  value={choice[r.id] ?? String(r.subject_category_id ?? "")}
                  onChange={(ev) => setChoice({ ...choice, [r.id]: ev.target.value })}
                >
                  <option value="">{s.chooseCategory}</option>
                  {(cats.data ?? []).map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name_en}
                    </option>
                  ))}
                </select>
                <Input
                  placeholder={s.note}
                  value={reason[r.id] ?? ""}
                  onChange={(ev) => setReason({ ...reason, [r.id]: ev.target.value })}
                />
                <div className="flex gap-2">
                  <Button
                    size="sm"
                    disabled={decide.isPending || !(choice[r.id] ?? r.subject_category_id)}
                    onClick={() => decide.mutate({ id: r.id, decision: "approve" })}
                  >
                    {s.approve}
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={decide.isPending}
                    onClick={() => decide.mutate({ id: r.id, decision: "reject" })}
                  >
                    {s.reject}
                  </Button>
                </div>
              </div>
            </li>
          ))}
        </ul>
      </Card>

      <Card className="mb-6 space-y-2 p-4" data-testid="subject-add">
        <h3 className="font-semibold">{s.addSubject}</h3>
        <div className="grid gap-2 sm:grid-cols-4">
          <select
            aria-label={s.category}
            className="h-9 rounded-md border border-input bg-background px-2 text-sm"
            value={add.category}
            onChange={(ev) => setAdd({ ...add, category: ev.target.value })}
          >
            <option value="">{s.chooseCategory}</option>
            {(cats.data ?? []).map((c) => (
              <option key={c.id} value={c.id}>
                {c.name_en}
              </option>
            ))}
          </select>
          <div>
            <Label className="text-xs">{s.nameEn}</Label>
            <Input value={add.en} onChange={(ev) => setAdd({ ...add, en: ev.target.value })} />
          </div>
          <div>
            <Label className="text-xs">{s.nameAr}</Label>
            <Input
              dir="rtl"
              value={add.ar}
              onChange={(ev) => setAdd({ ...add, ar: ev.target.value })}
            />
          </div>
          <div>
            <Label className="text-xs">{s.nameHe}</Label>
            <Input
              dir="rtl"
              value={add.he}
              onChange={(ev) => setAdd({ ...add, he: ev.target.value })}
            />
          </div>
        </div>
        <Button
          disabled={!add.category || !add.en.trim() || create.isPending}
          onClick={() => create.mutate()}
        >
          {s.addSubject}
        </Button>
      </Card>

      <Input
        className="mb-3 max-w-sm"
        placeholder={s.search}
        value={filter}
        onChange={(ev) => setFilter(ev.target.value)}
      />
      <div className="space-y-4">
        {(cats.data ?? []).map((c) => {
          const rows = c.subjects.filter(
            (x) =>
              !q || [x.name_en, x.name_ar, x.name_he].some((v) => v?.toLowerCase().includes(q)),
          );
          if (rows.length === 0) return null;
          return (
            <Card key={c.id} className="p-4">
              <h3 className="mb-2 font-semibold">{c.name_en}</h3>
              <div className="flex flex-wrap gap-2">
                {rows.map((x) => (
                  <button
                    key={x.id}
                    type="button"
                    onClick={() => toggle.mutate(x)}
                    title={`${x.name_ar ?? ""} / ${x.name_he ?? ""}`}
                    className={`rounded-full border px-3 py-1 text-xs ${x.is_active ? "border-primary/40 bg-primary/10" : "border-border text-muted-foreground line-through"}`}
                  >
                    {x.name_en} · {x.is_active ? s.active : s.inactive}
                  </button>
                ))}
              </div>
            </Card>
          );
        })}
      </div>
    </AppShell>
  );
}
