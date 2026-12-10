import { createFileRoute } from "@tanstack/react-router";
import { useState } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Checkbox } from "@/components/ui/checkbox";
import { Badge } from "@/components/ui/badge";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogFooter,
  DialogTrigger,
  DialogDescription,
} from "@/components/ui/dialog";
import { Card } from "@/components/ui/card";
import { Plus, Building2 } from "lucide-react";
import { AdminActionsMenu } from "@/components/admin/AdminActionsMenu";
import { errorMessage } from "@/lib/api";
import { fill, useAppT } from "@/lib/i18n-app";
import { useCollegeFormText } from "@/lib/i18n/college-form";
import {
  createCollege,
  deleteCollege,
  fetchAdminColleges,
  fetchAdminMajors,
  updateCollege,
  type ApiCollege,
} from "@/lib/education-api";

export const Route = createFileRoute("/admin/colleges")({
  head: () => ({
    meta: [
      { title: "Colleges — Admin — Talimi" },
      {
        name: "description",
        content:
          "Manage colleges and universities available on Talimi, and attach majors to each college.",
      },
    ],
  }),
  component: CollegesAdmin,
});

function CollegesAdmin() {
  const { t } = useAppT();
  const cf = useCollegeFormText();
  const qc = useQueryClient();
  const collegesQuery = useQuery({ queryKey: ["admin", "colleges"], queryFn: fetchAdminColleges });
  const majorsQuery = useQuery({ queryKey: ["admin", "majors"], queryFn: fetchAdminMajors });
  const colleges = collegesQuery.data ?? [];
  const majors = majorsQuery.data ?? [];

  const [open, setOpen] = useState(false);
  const [editing, setEditing] = useState<ApiCollege | null>(null);
  const [name, setName] = useState("");
  const [country, setCountry] = useState("");
  const [nameAr, setNameAr] = useState("");
  const [nameHe, setNameHe] = useState("");
  const [type, setType] = useState("university");
  const [isActive, setIsActive] = useState(true);
  const [sortOrder, setSortOrder] = useState(100);
  const [majorIds, setMajorIds] = useState<string[]>([]);

  const invalidate = () => qc.invalidateQueries({ queryKey: ["admin", "colleges"] });

  const save = useMutation({
    mutationFn: (values: {
      id?: string;
      name: string;
      country: string;
      majorIds: string[];
      nameAr?: string;
      nameHe?: string;
      type?: string;
      isActive?: boolean;
      sortOrder?: number;
    }) => (values.id ? updateCollege(values.id, values) : createCollege(values)),
    onSuccess: () => {
      toast.success(t.adminColleges.saved);
      setOpen(false);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, t.adminColleges.saveError)),
  });

  const remove = useMutation({
    mutationFn: (id: string) => deleteCollege(id),
    onSuccess: () => {
      toast.success(t.adminColleges.deleted);
      invalidate();
    },
    onError: (e) => toast.error(errorMessage(e, t.adminColleges.deleteError)),
  });

  const startAdd = () => {
    setEditing(null);
    setName("");
    setCountry("");
    setNameAr("");
    setNameHe("");
    setType("university");
    setIsActive(true);
    setSortOrder(100);
    setMajorIds([]);
    setOpen(true);
  };
  const startEdit = (c: ApiCollege) => {
    setEditing(c);
    setName(c.name);
    setCountry(c.country);
    setNameAr(c.nameAr);
    setNameHe(c.nameHe);
    setType(c.type);
    setIsActive(c.isActive);
    setSortOrder(c.sortOrder);
    setMajorIds(c.majorIds);
    setOpen(true);
  };
  const toggle = (id: string) =>
    setMajorIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));

  const submit = () => {
    const n = name.trim();
    if (!n) return;
    save.mutate({
      id: editing?.id,
      name: n,
      country: country.trim(),
      majorIds,
      nameAr: nameAr.trim(),
      nameHe: nameHe.trim(),
      type,
      isActive,
      sortOrder,
    });
  };

  const majorName = (id: string) => majors.find((m) => m.id === id)?.name ?? "—";

  return (
    <AppShell title={t.adminColleges.pageTitle} role="admin" activeLabel="Colleges">
      <div className="mb-6 flex items-center justify-between gap-3">
        <p className="text-sm text-muted-foreground">
          {collegesQuery.isLoading
            ? t.adminColleges.loading
            : fill(t.adminColleges.summary, { count: colleges.length })}
        </p>
        <Dialog open={open} onOpenChange={setOpen}>
          <DialogTrigger asChild>
            <Button variant="hero" onClick={startAdd} className="gap-2">
              <Plus className="h-4 w-4" /> {t.adminColleges.addCollege}
            </Button>
          </DialogTrigger>
          <DialogContent className="max-w-lg">
            <DialogHeader>
              <DialogTitle>
                {editing ? t.adminColleges.editCollege : t.adminColleges.addCollege}
              </DialogTitle>
              <DialogDescription>{t.adminColleges.dialogBody}</DialogDescription>
            </DialogHeader>
            <div className="space-y-4">
              <div className="grid gap-3 sm:grid-cols-2">
                <div className="space-y-2">
                  <Label htmlFor="college-name">{t.adminColleges.name}</Label>
                  <Input
                    id="college-name"
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    placeholder={t.adminColleges.namePlaceholder}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="college-country">{t.adminColleges.country}</Label>
                  <Input
                    id="college-country"
                    value={country}
                    onChange={(e) => setCountry(e.target.value)}
                    placeholder={t.adminColleges.countryPlaceholder}
                  />
                </div>
              </div>
              <div className="grid gap-3 sm:grid-cols-2" data-testid="institution-extra">
                <div className="space-y-2">
                  <Label htmlFor="college-name-ar">{cf.nameAr}</Label>
                  <Input
                    id="college-name-ar"
                    dir="auto"
                    value={nameAr}
                    onChange={(e) => setNameAr(e.target.value)}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="college-name-he">{cf.nameHe}</Label>
                  <Input
                    id="college-name-he"
                    dir="auto"
                    value={nameHe}
                    onChange={(e) => setNameHe(e.target.value)}
                  />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="college-type">{cf.type}</Label>
                  <select
                    id="college-type"
                    className="w-full rounded-md border bg-background p-2 text-sm"
                    value={type}
                    onChange={(e) => setType(e.target.value)}
                  >
                    <option value="university">{cf.university}</option>
                    <option value="college">{cf.college}</option>
                    <option value="other">{cf.other}</option>
                  </select>
                </div>
                <div className="space-y-2">
                  <Label htmlFor="college-order">{cf.order}</Label>
                  <Input
                    id="college-order"
                    type="number"
                    min={0}
                    value={sortOrder}
                    onChange={(e) => setSortOrder(Number(e.target.value))}
                  />
                </div>
                <label className="flex items-center gap-2 text-sm sm:col-span-2">
                  <input
                    type="checkbox"
                    checked={isActive}
                    onChange={(e) => setIsActive(e.target.checked)}
                  />
                  Show in the registration list
                </label>
              </div>
              <div className="space-y-2">
                <Label>{t.adminColleges.majorsOffered}</Label>
                <div className="max-h-64 overflow-auto rounded-lg border border-border p-2">
                  {majors.length === 0 ? (
                    <p className="p-3 text-sm text-muted-foreground">
                      {t.adminColleges.noMajorsYet}
                    </p>
                  ) : (
                    <div className="grid gap-1 sm:grid-cols-2">
                      {majors.map((m) => (
                        <label
                          key={m.id}
                          className="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-secondary/60"
                        >
                          <Checkbox
                            checked={majorIds.includes(m.id)}
                            onCheckedChange={() => toggle(m.id)}
                          />
                          {m.name}
                        </label>
                      ))}
                    </div>
                  )}
                </div>
              </div>
            </div>
            <DialogFooter>
              <Button variant="outline" onClick={() => setOpen(false)}>
                {t.adminColleges.cancel}
              </Button>
              <Button variant="hero" onClick={submit} disabled={save.isPending}>
                {save.isPending
                  ? t.adminColleges.saving
                  : editing
                    ? t.adminColleges.saveChanges
                    : t.adminColleges.addCollege}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      </div>

      {collegesQuery.error ? (
        <Card className="p-6 text-sm text-muted-foreground">
          {errorMessage(collegesQuery.error, t.adminColleges.loadError)}
        </Card>
      ) : (
        <div className="grid gap-3 md:grid-cols-2">
          {colleges.map((c) => (
            <Card key={c.id} className="p-4">
              <div className="flex items-start justify-between gap-3">
                <div className="flex items-start gap-3">
                  <div className="grid h-10 w-10 place-items-center rounded-lg bg-primary/10 text-primary">
                    <Building2 className="h-5 w-5" />
                  </div>
                  <div className="min-w-0">
                    <p className="font-semibold">{c.name}</p>
                    <p className="text-xs text-muted-foreground">
                      {c.country || "—"} ·{" "}
                      {cf[c.type as "university" | "college" | "other"] ?? c.type}
                      {c.isActive ? "" : " · hidden"}
                    </p>
                  </div>
                </div>
                <div className="flex gap-1">
                  <AdminActionsMenu
                    onView={() => startEdit(c)}
                    onEdit={() => startEdit(c)}
                    onDelete={() => remove.mutate(c.id)}
                  />
                </div>
              </div>
              <div className="mt-3 flex flex-wrap gap-1.5">
                {c.majorIds.length === 0 ? (
                  <span className="text-xs text-muted-foreground">
                    {t.adminColleges.noMajorsAttached}
                  </span>
                ) : (
                  c.majorIds.map((id) => (
                    <Badge key={id} variant="secondary" className="font-normal">
                      {majorName(id)}
                    </Badge>
                  ))
                )}
              </div>
            </Card>
          ))}
        </div>
      )}
    </AppShell>
  );
}
