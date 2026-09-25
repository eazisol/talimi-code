import { createFileRoute } from "@tanstack/react-router";
import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogFooter,
  DialogTrigger,
} from "@/components/ui/dialog";
import { Card } from "@/components/ui/card";
import { Plus, GraduationCap } from "lucide-react";
import { AdminActionsMenu } from "@/components/admin/AdminActionsMenu";
import { errorMessage } from "@/lib/api";
import { fill, useAppT } from "@/lib/i18n-app";
import {
  createMajor,
  deleteMajor,
  fetchAdminMajors,
  updateMajor,
  type ApiMajor,
} from "@/lib/education-api";

export const Route = createFileRoute("/admin/majors")({
  head: () => ({
    meta: [
      { title: "Majors — Admin — Talimi" },
      {
        name: "description",
        content: "Manage majors and fields of study available across the Talimi platform.",
      },
    ],
  }),
  component: MajorsAdmin,
});

function MajorsAdmin() {
  const { t } = useAppT();
  const qc = useQueryClient();
  const key = ["admin", "majors"];
  const { data, isLoading, error } = useQuery({ queryKey: key, queryFn: fetchAdminMajors });
  const majors = data ?? [];

  const [open, setOpen] = useState(false);
  const [editing, setEditing] = useState<ApiMajor | null>(null);
  const [name, setName] = useState("");

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: key });
    qc.invalidateQueries({ queryKey: ["admin", "colleges"] });
  };

  const save = useMutation({
    mutationFn: (values: { id?: string; name: string }) =>
      values.id ? updateMajor(values.id, values.name) : createMajor(values.name),
    onSuccess: () => {
      toast.success(t.adminMajors.saved);
      setOpen(false);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, t.adminMajors.saveError)),
  });

  const remove = useMutation({
    mutationFn: (id: string) => deleteMajor(id),
    onSuccess: () => {
      toast.success(t.adminMajors.deleted);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, t.adminMajors.deleteError)),
  });

  const startAdd = () => {
    setEditing(null);
    setName("");
    setOpen(true);
  };
  const startEdit = (m: ApiMajor) => {
    setEditing(m);
    setName(m.name);
    setOpen(true);
  };

  const submit = () => {
    const trimmed = name.trim();
    if (!trimmed) return;
    save.mutate({ id: editing?.id, name: trimmed });
  };

  return (
    <AppShell title={t.adminMajors.pageTitle} role="admin" activeLabel="Majors">
      <div className="mb-6 flex items-center justify-between gap-3">
        <p className="text-sm text-muted-foreground">
          {isLoading
            ? t.adminMajors.loading
            : fill(t.adminMajors.summary, { count: majors.length })}
        </p>
        <Dialog open={open} onOpenChange={setOpen}>
          <DialogTrigger asChild>
            <Button variant="hero" onClick={startAdd} className="gap-2">
              <Plus className="h-4 w-4" /> {t.adminMajors.addMajor}
            </Button>
          </DialogTrigger>
          <DialogContent>
            <DialogHeader>
              <DialogTitle>
                {editing ? t.adminMajors.editMajor : t.adminMajors.addMajor}
              </DialogTitle>
            </DialogHeader>
            <div className="space-y-2">
              <Label htmlFor="major-name">{t.adminMajors.name}</Label>
              <Input
                id="major-name"
                value={name}
                onChange={(e) => setName(e.target.value)}
                placeholder={t.adminMajors.namePlaceholder}
                onKeyDown={(e) => {
                  if (e.key === "Enter") submit();
                }}
              />
            </div>
            <DialogFooter>
              <Button variant="outline" onClick={() => setOpen(false)}>
                {t.adminMajors.cancel}
              </Button>
              <Button variant="hero" onClick={submit} disabled={save.isPending}>
                {save.isPending
                  ? t.adminMajors.saving
                  : editing
                    ? t.adminMajors.saveChanges
                    : t.adminMajors.addMajor}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      </div>

      {error ? (
        <Card className="p-6 text-sm text-muted-foreground">
          {errorMessage(error, t.adminMajors.loadError)}
        </Card>
      ) : (
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          {majors.map((m) => (
            <Card key={m.id} className="flex items-center justify-between gap-3 p-4">
              <div className="flex min-w-0 items-center gap-3">
                <div className="grid h-10 w-10 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary">
                  <GraduationCap className="h-5 w-5" />
                </div>
                <p className="truncate font-medium">{m.name}</p>
              </div>
              <AdminActionsMenu
                onView={() => startEdit(m)}
                onEdit={() => startEdit(m)}
                onDelete={() => remove.mutate(m.id)}
              />
            </Card>
          ))}
        </div>
      )}
    </AppShell>
  );
}
