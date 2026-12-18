import { useEffect, useMemo, useState, type ReactNode } from "react";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { apiRequest, toList } from "@/lib/api";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "@/components/ui/table";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from "@/components/ui/dialog";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { Search, Plus, Pencil, UserPlus, RotateCcw, UserCog } from "lucide-react";
import { AdminActionsMenu } from "@/components/admin/AdminActionsMenu";
import { updatePerson, type AdminPersonRow as AdminPerson } from "@/lib/admin-api";
import { errorMessage } from "@/lib/api";
import { fill, planLabel, useAppT, type AppDict } from "@/lib/i18n-app";

type Variant = "student" | "mentor" | "admin";

const subColor: Record<string, string> = {
  Premium: "bg-chart-4 text-primary-foreground",
  Pro: "bg-chart-1 text-primary-foreground",
  Free: "bg-secondary text-foreground",
};

export type PersonInput = {
  name: string;
  email: string;
  phone?: string;
  country?: string;
  status: "active" | "suspended";
  /** Only sent when the admin picked a different plan (QA C-07). */
  plan_code?: string;
  /** QA B-37: only used when the status is suspended. */
  suspension_reason?: string;
  suspended_until?: string;
};

export function PeopleAdmin({
  title,
  data,
  variant,
  addLabel,
  loading = false,
  onCreate,
  onUpdate,
  onDelete,
  onResetUsage,
  onImpersonate,
  above,
}: {
  title: string;
  data: AdminPerson[];
  variant: Variant;
  addLabel: string;
  loading?: boolean;
  onCreate?: (values: PersonInput) => void;
  onUpdate?: (id: string, values: PersonInput) => void;
  onDelete?: (person: AdminPerson) => void;
  onResetUsage?: (person: AdminPerson) => void;
  onImpersonate?: (person: AdminPerson, reason: string) => void;
  /** Rendered inside the admin shell, above the filters (for example a verification queue). */
  above?: ReactNode;
}) {
  const { t } = useAppT();
  const tp = t.adminPeople;
  const showSub = variant !== "admin";
  const isMentor = variant === "mentor";
  const hasQuota = variant !== "admin";
  const [search, setSearch] = useState("");
  const [active, setActive] = useState("all");
  const [sub, setSub] = useState("all");
  const [from, setFrom] = useState("");
  const [to, setTo] = useState("");
  const [view, setView] = useState<AdminPerson | null>(null);
  const [edit, setEdit] = useState<AdminPerson | null>(null);
  const [add, setAdd] = useState(false);
  const [resetting, setResetting] = useState<AdminPerson | null>(null);
  const [impersonating, setImpersonating] = useState<AdminPerson | null>(null);
  const [impersonateReason, setImpersonateReason] = useState("");
  const [approvals, setApprovals] = useState<Record<string, "Pending" | "Approved" | "Rejected">>(
    {},
  );
  const getApproval = (p: AdminPerson) =>
    approvals[p.id] ?? p.approvalStatus ?? (isMentor ? "Approved" : undefined);
  const setApproval = (id: string, status: "Approved" | "Rejected") =>
    setApprovals((s) => ({ ...s, [id]: status }));

  // Provider plan switch: saved on its own, straight away, so the row reflects
  // the server the moment the admin flips it.
  const qc = useQueryClient();
  const [planOverrides, setPlanOverrides] = useState<Record<string, boolean>>({});
  const getPlan = (p: AdminPerson) => planOverrides[p.id] ?? p.providerPlanActive ?? false;
  const plan = useMutation({
    mutationFn: ({ id, active }: { id: string; active: boolean }) =>
      updatePerson(id, { provider_plan_active: active }),
    onMutate: ({ id, active }) => setPlanOverrides((o) => ({ ...o, [id]: active })),
    onSuccess: () => {
      toast.success(tp.providerPlanSaved);
      void qc.invalidateQueries({ queryKey: ["admin", "people", variant] });
    },
    onError: (e, { id }) => {
      setPlanOverrides((o) => {
        const next = { ...o };
        delete next[id];
        return next;
      });
      toast.error(errorMessage(e, tp.providerPlanError));
    },
  });
  const togglePlan = (p: AdminPerson, active: boolean) => plan.mutate({ id: p.id, active });

  // Name, contact, joined, status and actions are always rendered; the rest vary.
  const columnCount =
    5 + (isMentor ? 2 : 0) + (variant === "admin" ? 1 : 0) + (showSub ? 1 : 0) + (hasQuota ? 1 : 0);

  /** "2 / 3" this month, or "2 / ∞" on an unlimited plan. */
  const usageLabel = (p: AdminPerson) =>
    `${p.uploadsUsed ?? 0} / ${(p.uploadsLimit ?? 0) < 0 ? "∞" : (p.uploadsLimit ?? "—")}`;

  const rows = useMemo(() => {
    const q = search.trim().toLowerCase();
    return data.filter((p) => {
      if (
        q &&
        !(
          p.name.toLowerCase().includes(q) ||
          p.email.toLowerCase().includes(q) ||
          p.phone.toLowerCase().includes(q)
        )
      )
        return false;
      if (active === "active" && !p.active) return false;
      if (active === "inactive" && p.active) return false;
      if (showSub && sub !== "all" && p.subscription !== sub) return false;
      if (from && p.joined < from) return false;
      if (to && p.joined > to) return false;
      return true;
    });
  }, [data, search, active, sub, from, to, showSub]);

  return (
    <AppShell
      title={title}
      role="admin"
      activeLabel={variant === "student" ? "Users" : variant === "mentor" ? "Mentors" : "Admins"}
      action={
        <Button variant="hero" size="sm" className="gap-1.5" onClick={() => setAdd(true)}>
          <UserPlus className="h-4 w-4" /> <span className="hidden sm:inline">{addLabel}</span>
        </Button>
      }
    >
      {above}
      {/* Filters */}
      <Card className="mb-6 border-border/70 p-4 shadow-soft">
        <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-4">
          <div className="relative lg:col-span-2">
            <Search className="absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              placeholder={tp.searchPlaceholder}
              className="ps-9"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
            />
          </div>
          <Select value={active} onValueChange={setActive}>
            <SelectTrigger>
              <SelectValue placeholder={tp.statusPlaceholder} />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{tp.allStatuses}</SelectItem>
              <SelectItem value="active">{tp.active}</SelectItem>
              <SelectItem value="inactive">{tp.inactive}</SelectItem>
            </SelectContent>
          </Select>
          {showSub && (
            <Select value={sub} onValueChange={setSub}>
              <SelectTrigger>
                <SelectValue placeholder={tp.subscriptionPlaceholder} />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="all">{tp.allPlans}</SelectItem>
                <SelectItem value="Free">{tp.free}</SelectItem>
                <SelectItem value="Pro">{tp.pro}</SelectItem>
                <SelectItem value="Premium">{tp.premium}</SelectItem>
              </SelectContent>
            </Select>
          )}
          <div className="flex items-center gap-2">
            <Label className="shrink-0 text-xs text-muted-foreground">{tp.from}</Label>
            <Input type="date" value={from} onChange={(e) => setFrom(e.target.value)} />
          </div>
          <div className="flex items-center gap-2">
            <Label className="shrink-0 text-xs text-muted-foreground">{tp.to}</Label>
            <Input type="date" value={to} onChange={(e) => setTo(e.target.value)} />
          </div>
        </div>
      </Card>

      <Card className="border-border/70 shadow-soft">
        <div className="flex items-center justify-between border-b border-border/70 px-5 py-3">
          <h3 className="font-bold">
            {fill(rows.length === 1 ? tp.resultOne : tp.resultMany, { count: rows.length })}
          </h3>
        </div>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{tp.colName}</TableHead>
              <TableHead className="hidden lg:table-cell">{tp.colContact}</TableHead>
              {variant === "mentor" && (
                <TableHead className="hidden xl:table-cell">{tp.colRating}</TableHead>
              )}
              {variant === "admin" && (
                <TableHead className="hidden xl:table-cell">{tp.colPermission}</TableHead>
              )}
              {showSub && <TableHead className="hidden md:table-cell">{tp.colPlan}</TableHead>}
              {hasQuota && (
                <TableHead className="hidden xl:table-cell">{tp.colSummaries}</TableHead>
              )}
              <TableHead className="hidden md:table-cell">{tp.colJoined}</TableHead>
              {isMentor && <TableHead>{tp.colApproval}</TableHead>}
              <TableHead>{tp.colStatus}</TableHead>
              <TableHead className="text-end">{tp.colActions}</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {rows.map((p) => {
              const approval = getApproval(p);
              return (
                <TableRow key={p.id}>
                  <TableCell>
                    <div className="flex items-center gap-3">
                      <Avatar className="h-9 w-9 shrink-0">
                        <AvatarFallback
                          className={`${p.color} text-xs font-bold text-primary-foreground`}
                        >
                          {p.initials}
                        </AvatarFallback>
                      </Avatar>
                      <div className="min-w-0">
                        <p className="truncate font-medium">{p.name}</p>
                        <p className="truncate text-xs text-muted-foreground md:hidden">
                          {p.email}
                        </p>
                      </div>
                    </div>
                  </TableCell>
                  <TableCell className="hidden lg:table-cell">
                    <p className="text-sm">{p.email}</p>
                    <p className="text-xs text-muted-foreground">{p.phone}</p>
                  </TableCell>
                  {variant === "mentor" && (
                    <TableCell className="hidden xl:table-cell">
                      ⭐ {p.rating} · {p.sessions}
                    </TableCell>
                  )}
                  {variant === "admin" && (
                    <TableCell className="hidden xl:table-cell">
                      <Badge variant="secondary">{permissionLabel(t, p.permission ?? "")}</Badge>
                    </TableCell>
                  )}
                  {showSub && (
                    <TableCell className="hidden md:table-cell">
                      <Badge className={subColor[p.subscription ?? "Free"]}>
                        {planLabel(t, p.subscription ?? "Free")}
                      </Badge>
                    </TableCell>
                  )}
                  {hasQuota && (
                    <TableCell className="hidden xl:table-cell">
                      <span
                        className={`text-sm ${p.uploadsRemaining === 0 ? "font-semibold text-destructive" : "text-muted-foreground"}`}
                      >
                        {usageLabel(p)}
                      </span>
                    </TableCell>
                  )}
                  <TableCell className="hidden text-sm text-muted-foreground sm:table-cell">
                    {p.joined}
                  </TableCell>
                  {isMentor && (
                    <TableCell>
                      <div className="flex flex-col items-start gap-1">
                        <ApprovalBadge status={approval as "Pending" | "Approved" | "Rejected"} />
                        <ProviderPlanBadge active={getPlan(p)} />
                      </div>
                    </TableCell>
                  )}
                  <TableCell>
                    <span
                      className={`inline-flex items-center gap-1.5 text-xs font-medium ${p.active ? "text-success" : "text-muted-foreground"}`}
                    >
                      <span
                        className={`h-2 w-2 rounded-full ${p.active ? "bg-success" : "bg-muted-foreground"}`}
                      />
                      {p.active ? tp.active : tp.inactive}
                    </span>
                  </TableCell>
                  <TableCell className="text-end">
                    <AdminActionsMenu
                      onView={() => setView(p)}
                      onEdit={() => setEdit(p)}
                      onAccept={
                        isMentor && approval !== "Approved"
                          ? () => setApproval(p.id, "Approved")
                          : undefined
                      }
                      onReject={
                        isMentor && approval !== "Rejected"
                          ? () => setApproval(p.id, "Rejected")
                          : undefined
                      }
                      onResetUsage={onResetUsage && hasQuota ? () => setResetting(p) : undefined}
                      onImpersonate={
                        onImpersonate && p.role !== "admin" && p.active
                          ? () => {
                              setImpersonateReason("");
                              setImpersonating(p);
                            }
                          : undefined
                      }
                      onDelete={onDelete ? () => onDelete(p) : undefined}
                    />
                  </TableCell>
                </TableRow>
              );
            })}

            {rows.length === 0 && (
              <TableRow>
                <TableCell
                  colSpan={columnCount}
                  className="py-10 text-center text-muted-foreground"
                >
                  {loading ? tp.loading : tp.noResults}
                </TableCell>
              </TableRow>
            )}
          </TableBody>
        </Table>
      </Card>

      {/* View dialog */}
      <Dialog open={!!view} onOpenChange={(o) => !o && setView(null)}>
        <DialogContent>
          {view && (
            <>
              <DialogHeader>
                <div className="flex items-center gap-4">
                  <Avatar className="h-14 w-14">
                    <AvatarFallback
                      className={`${view.color} text-lg font-bold text-primary-foreground`}
                    >
                      {view.initials}
                    </AvatarFallback>
                  </Avatar>
                  <div>
                    <DialogTitle>{view.name}</DialogTitle>
                    <DialogDescription>{view.email}</DialogDescription>
                  </div>
                </div>
              </DialogHeader>
              <dl className="grid grid-cols-2 gap-4 text-sm">
                <Detail label={tp.detailPhone} value={view.phone} />
                <Detail label={tp.detailJoined} value={view.joined} />
                <Detail label={tp.detailStatus} value={view.active ? tp.active : tp.inactive} />
                {showSub && (
                  <Detail
                    label={tp.detailSubscription}
                    value={view.subscription ? planLabel(t, view.subscription) : "—"}
                  />
                )}
                {hasQuota && <Detail label={tp.detailSummariesMonth} value={usageLabel(view)} />}
                {view.field && <Detail label={tp.detailField} value={view.field} />}
                {view.university && <Detail label={tp.detailUniversity} value={view.university} />}
                {view.location && <Detail label={tp.detailLocation} value={view.location} />}
                {variant === "mentor" && (
                  <Detail label={tp.detailSessions} value={String(view.sessions ?? 0)} />
                )}
                {variant === "mentor" && (
                  <Detail label={tp.detailRating} value={String(view.rating ?? "—")} />
                )}
                {variant === "mentor" && (
                  <Detail
                    label={tp.providerPlan}
                    value={getPlan(view) ? tp.providerPlanOn : tp.providerPlanOff}
                  />
                )}
                {variant === "admin" && (
                  <Detail
                    label={tp.detailPermission}
                    value={view.permission ? permissionLabel(t, view.permission) : "—"}
                  />
                )}
              </dl>
              <DialogFooter>
                <Button variant="outline" onClick={() => setView(null)}>
                  {tp.close}
                </Button>
                <Button
                  variant="hero"
                  onClick={() => {
                    setEdit(view);
                    setView(null);
                  }}
                >
                  <Pencil className="h-4 w-4" /> {tp.edit}
                </Button>
              </DialogFooter>
            </>
          )}
        </DialogContent>
      </Dialog>

      {/* Edit dialog */}
      <PersonForm
        open={!!edit}
        onClose={() => setEdit(null)}
        person={edit}
        variant={variant}
        showSub={showSub}
        planActive={edit ? getPlan(edit) : false}
        onTogglePlan={isMentor && edit ? (active) => togglePlan(edit, active) : undefined}
        onSubmit={(values) => {
          if (edit) onUpdate?.(edit.id, values);
          setEdit(null);
        }}
      />

      {/* Add dialog */}
      <PersonForm
        open={add}
        onClose={() => setAdd(false)}
        person={null}
        variant={variant}
        showSub={showSub}
        addLabel={addLabel}
        onSubmit={(values) => {
          onCreate?.(values);
          setAdd(false);
        }}
      />

      {/* Impersonation confirmation */}
      <AlertDialog open={!!impersonating} onOpenChange={(o) => !o && setImpersonating(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>
              {fill(tp.impersonateTitle, { name: impersonating?.name ?? "" })}
            </AlertDialogTitle>
            <AlertDialogDescription asChild>
              <div className="space-y-3">
                <p>{tp.impersonateBody}</p>
                <div className="space-y-1.5">
                  <Label htmlFor="impersonate-reason">{tp.reasonLabel}</Label>
                  <Input
                    id="impersonate-reason"
                    value={impersonateReason}
                    onChange={(e) => setImpersonateReason(e.target.value)}
                    placeholder={tp.reasonPlaceholder}
                    maxLength={200}
                  />
                </div>
              </div>
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{tp.cancel}</AlertDialogCancel>
            <AlertDialogAction
              onClick={() => {
                if (impersonating) onImpersonate?.(impersonating, impersonateReason);
                setImpersonating(null);
              }}
            >
              <UserCog className="h-4 w-4" /> {tp.loginAsUser}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>

      {/* Reset usage confirmation */}
      <AlertDialog open={!!resetting} onOpenChange={(o) => !o && setResetting(null)}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{tp.resetTitle}</AlertDialogTitle>
            <AlertDialogDescription>
              {resetting &&
                fill(tp.resetBody, {
                  name: resetting.name,
                  used: resetting.uploadsUsed ?? 0,
                  limit:
                    (resetting.uploadsLimit ?? 0) < 0
                      ? tp.unlimited
                      : (resetting.uploadsLimit ?? "—"),
                })}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{tp.cancel}</AlertDialogCancel>
            <AlertDialogAction
              onClick={() => {
                if (resetting) onResetUsage?.(resetting);
                setResetting(null);
              }}
            >
              <RotateCcw className="h-4 w-4" /> {tp.resetUsage}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </AppShell>
  );
}

export function ApprovalBadge({ status }: { status?: "Pending" | "Approved" | "Rejected" }) {
  const { t } = useAppT();
  if (!status) return null;
  const label =
    status === "Approved"
      ? t.adminPeople.approvalApproved
      : status === "Rejected"
        ? t.adminPeople.approvalRejected
        : t.adminPeople.approvalPending;
  const cls =
    status === "Approved"
      ? "bg-success/15 text-success border-success/30"
      : status === "Rejected"
        ? "bg-destructive/15 text-destructive border-destructive/30"
        : "bg-chart-4/15 text-chart-4 border-chart-4/40";
  return (
    <Badge variant="outline" className={cls}>
      {label}
    </Badge>
  );
}

export function ProviderPlanBadge({ active }: { active: boolean }) {
  const { t } = useAppT();
  return (
    <Badge
      variant="outline"
      className={
        active
          ? "bg-primary/10 text-primary border-primary/30"
          : "bg-muted text-muted-foreground border-border"
      }
    >
      {active ? t.adminPeople.providerPlanOn : t.adminPeople.providerPlanOff}
    </Badge>
  );
}

function permissionLabel(t: AppDict, permission: string) {
  const tp = t.adminPeople;
  return permission === "Super admin"
    ? tp.superAdmin
    : permission === "Moderator"
      ? tp.moderator
      : permission === "Support"
        ? tp.support
        : permission;
}

function Detail({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <dt className="text-xs text-muted-foreground">{label}</dt>
      <dd className="font-medium">{value}</dd>
    </div>
  );
}

function PersonForm({
  open,
  onClose,
  person,
  variant,
  showSub,
  addLabel,
  onSubmit,
  planActive = false,
  onTogglePlan,
}: {
  open: boolean;
  onClose: () => void;
  person: AdminPerson | null;
  variant: Variant;
  showSub: boolean;
  addLabel?: string;
  onSubmit?: (values: PersonInput) => void;
  /** Mentor rows only: the provider-plan entitlement, saved immediately on toggle. */
  planActive?: boolean;
  onTogglePlan?: (active: boolean) => void;
}) {
  const { t } = useAppT();
  const tp = t.adminPeople;
  const isEdit = !!person;
  const { data: plans } = useQuery({
    queryKey: ["plans-for-admin"],
    queryFn: async () =>
      toList<{ code: string; name: string }>(
        (await apiRequest<unknown>("/plans", { auth: false })) as never,
      ),
    enabled: showSub && open,
  });
  const currentPlanCode = person?.planCode ?? "free";
  const [planCode, setPlanCode] = useState(currentPlanCode);
  useEffect(() => setPlanCode(currentPlanCode), [currentPlanCode, open]);
  const [form, setForm] = useState<PersonInput>({
    name: person?.name ?? "",
    email: person?.email ?? "",
    phone: person?.phone ?? "",
    country: person?.location ?? "",
    status: person?.active === false ? "suspended" : "active",
  });
  useEffect(() => {
    setForm({
      name: person?.name ?? "",
      email: person?.email ?? "",
      phone: person?.phone === "—" ? "" : (person?.phone ?? ""),
      country: person?.location ?? "",
      status: person?.active === false ? "suspended" : "active",
    });
  }, [person, open]);
  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>
            {isEdit
              ? fill(tp.formEditTitle, { name: person?.name ?? "" })
              : (addLabel ?? tp.formAddTitle)}
          </DialogTitle>
          <DialogDescription>{isEdit ? tp.formEditDesc : tp.formAddDesc}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-4 sm:grid-cols-2">
          <Field
            label={tp.fullName}
            value={form.name}
            onChange={(v) => setForm((f) => ({ ...f, name: v }))}
          />
          <Field
            label={tp.email}
            type="email"
            value={form.email}
            onChange={(v) => setForm((f) => ({ ...f, email: v }))}
          />
          <Field
            label={tp.phone}
            value={form.phone ?? ""}
            onChange={(v) => setForm((f) => ({ ...f, phone: v }))}
          />
          <Field
            label={tp.location}
            value={form.country ?? ""}
            onChange={(v) => setForm((f) => ({ ...f, country: v }))}
          />
          {variant !== "admin" && <Field label={tp.fieldOfStudy} value={person?.field ?? ""} />}
          {variant !== "admin" && <Field label={tp.university} value={person?.university ?? ""} />}
          {showSub && (
            <div className="grid gap-1.5">
              <Label>{tp.subscription}</Label>
              <Select value={planCode} onValueChange={setPlanCode}>
                <SelectTrigger data-testid="person-plan">
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  {(plans ?? [{ code: "free", name: "Free" }]).map((p) => (
                    <SelectItem key={p.code} value={p.code}>
                      {planLabel(t, p.name)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}
          {variant === "admin" && (
            <div className="grid gap-1.5">
              <Label>{tp.permission}</Label>
              <Select defaultValue={person?.permission ?? "Support"}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="Super admin">{tp.superAdmin}</SelectItem>
                  <SelectItem value="Moderator">{tp.moderator}</SelectItem>
                  <SelectItem value="Support">{tp.support}</SelectItem>
                </SelectContent>
              </Select>
            </div>
          )}
          <div className="grid gap-1.5">
            <Label>{tp.status}</Label>
            <Select
              value={form.status}
              onValueChange={(v) => setForm((f) => ({ ...f, status: v as PersonInput["status"] }))}
            >
              <SelectTrigger>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="active">{tp.active}</SelectItem>
                <SelectItem value="suspended">{tp.inactive}</SelectItem>
              </SelectContent>
            </Select>
          </div>
          {isEdit && form.status === "suspended" && (
            <div className="grid gap-3 sm:col-span-2">
              <div className="grid gap-1.5">
                <Label htmlFor="suspension-reason">{tp.suspensionReason}</Label>
                <Textarea
                  id="suspension-reason"
                  maxLength={500}
                  value={form.suspension_reason ?? ""}
                  placeholder={tp.suspensionReasonPlaceholder}
                  onChange={(e) => setForm((f) => ({ ...f, suspension_reason: e.target.value }))}
                />
              </div>
              <div className="grid gap-1.5">
                <Label htmlFor="suspended-until">{tp.suspendedUntil}</Label>
                <Input
                  id="suspended-until"
                  type="date"
                  min={new Date(Date.now() + 86_400_000).toISOString().slice(0, 10)}
                  value={form.suspended_until ?? ""}
                  onChange={(e) => setForm((f) => ({ ...f, suspended_until: e.target.value }))}
                />
                <p className="text-xs text-muted-foreground">{tp.suspendedUntilHint}</p>
              </div>
            </div>
          )}
          {variant === "mentor" && isEdit && onTogglePlan && (
            <div className="flex items-center justify-between gap-4 rounded-xl border border-border/70 p-3 sm:col-span-2">
              <div className="min-w-0">
                <Label htmlFor="provider-plan-active">{tp.providerPlan}</Label>
                <p className="mt-0.5 text-xs text-muted-foreground">{tp.providerPlanHint}</p>
              </div>
              <Switch
                id="provider-plan-active"
                checked={planActive}
                onCheckedChange={onTogglePlan}
              />
            </div>
          )}
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {tp.cancel}
          </Button>
          <Button
            variant="hero"
            disabled={!form.name || !form.email}
            onClick={() =>
              onSubmit
                ? onSubmit(
                    showSub && isEdit && planCode !== currentPlanCode
                      ? { ...form, plan_code: planCode }
                      : form,
                  )
                : onClose()
            }
          >
            {isEdit ? tp.saveChanges : tp.create}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function Field({
  label,
  value,
  onChange,
  type = "text",
}: {
  label: string;
  value?: string;
  onChange?: (v: string) => void;
  type?: string;
}) {
  return (
    <div className="grid gap-1.5">
      <Label>{label}</Label>
      <Input type={type} value={value ?? ""} onChange={(e) => onChange?.(e.target.value)} />
    </div>
  );
}

export { Plus };
