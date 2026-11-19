import { useCallback, useEffect, useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { ClipboardList, Plus, Pencil, Trash2 } from "lucide-react";
import { toast } from "sonner";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import {
  Dialog,
  DialogContent,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { Switch } from "@/components/ui/switch";
import { Badge } from "@/components/ui/badge";
import { ApiError, toList } from "@/lib/api";
import { fill, useAppT, tx } from "@/lib/i18n-app";
import { dateLocale } from "@/lib/i18n-lang";
import {
  studentApi,
  type AssistantPreferencesDto,
  type CourseDto,
  type StudentAssignmentDto,
  type StudentGoalDto,
  type StudentReminderDto,
} from "@/lib/student-api";

export const Route = createFileRoute("/planner")({
  head: () => ({
    meta: [
      { title: "Planner — Talimi" },
      {
        name: "description",
        content: "Assignments, goals and reminders for the Talimi Assistant.",
      },
    ],
  }),
  component: PlannerPage,
});

function formatWhen(iso: string | null | undefined) {
  if (!iso) return "—";
  return new Date(iso).toLocaleString(dateLocale(), {
    dateStyle: "medium",
    timeStyle: "short",
  });
}

function toLocalInput(iso: string | null | undefined) {
  if (!iso) return "";
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return "";
  const pad = (n: number) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function fromLocalInput(value: string): string | null {
  if (!value) return null;
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? null : d.toISOString();
}

function PlannerPage() {
  const { t } = useAppT();
  const p = t.planner;
  const [tab, setTab] = useState("assignments");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [assignments, setAssignments] = useState<StudentAssignmentDto[]>([]);
  const [goals, setGoals] = useState<StudentGoalDto[]>([]);
  const [reminders, setReminders] = useState<StudentReminderDto[]>([]);
  const [prefs, setPrefs] = useState<AssistantPreferencesDto | null>(null);
  const [courses, setCourses] = useState<CourseDto[]>([]);

  const [assignmentDialog, setAssignmentDialog] = useState(false);
  const [editingAssignment, setEditingAssignment] = useState<StudentAssignmentDto | null>(null);
  const [aTitle, setATitle] = useState("");
  const [aDue, setADue] = useState("");
  const [aStatus, setAStatus] = useState("pending");
  const [aNotes, setANotes] = useState("");
  const [aCourse, setACourse] = useState<string>("none");

  const [goalDialog, setGoalDialog] = useState(false);
  const [editingGoal, setEditingGoal] = useState<StudentGoalDto | null>(null);
  const [gTitle, setGTitle] = useState("");
  const [gTarget, setGTarget] = useState("1");
  const [gProgress, setGProgress] = useState("0");
  const [gPeriod, setGPeriod] = useState("weekly");

  const [reminderDialog, setReminderDialog] = useState(false);
  const [editingReminder, setEditingReminder] = useState<StudentReminderDto | null>(null);
  const [rTitle, setRTitle] = useState("");
  const [rAt, setRAt] = useState("");

  const load = useCallback(async () => {
    setError("");
    try {
      const [a, g, r, pref, courseResult] = await Promise.all([
        studentApi.assignments(),
        studentApi.goals(),
        studentApi.reminders(),
        studentApi.assistantPreferences(),
        studentApi.courses(),
      ]);
      setAssignments(a);
      setGoals(g);
      setReminders(r);
      setPrefs(pref);
      setCourses(toList(courseResult));
    } catch (cause) {
      setError(cause instanceof ApiError ? tx(cause.message) : p.loadFailed);
    } finally {
      setLoading(false);
    }
  }, [p.loadFailed]);

  useEffect(() => {
    void load();
  }, [load]);

  function openAssignment(row?: StudentAssignmentDto) {
    setEditingAssignment(row ?? null);
    setATitle(row?.title ?? "");
    setADue(toLocalInput(row?.due_at));
    setAStatus(row?.status ?? "pending");
    setANotes(row?.notes ?? "");
    setACourse(row?.course_id ? String(row.course_id) : "none");
    setAssignmentDialog(true);
  }

  async function saveAssignment() {
    if (!aTitle.trim()) return;
    const body = {
      title: aTitle.trim(),
      due_at: fromLocalInput(aDue),
      status: aStatus,
      notes: aNotes.trim() || null,
      course_id: aCourse === "none" ? null : Number(aCourse),
    };
    try {
      if (editingAssignment) {
        const updated = await studentApi.updateAssignment(editingAssignment.id, body);
        setAssignments((list) => list.map((x) => (x.id === updated.id ? updated : x)));
      } else {
        const created = await studentApi.createAssignment(body);
        setAssignments((list) => [...list, created]);
      }
      toast.success(p.saved);
      setAssignmentDialog(false);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : p.saveFailed);
    }
  }

  async function removeAssignment(row: StudentAssignmentDto) {
    if (!window.confirm(p.deleteConfirm)) return;
    try {
      await studentApi.deleteAssignment(row.id);
      setAssignments((list) => list.filter((x) => x.id !== row.id));
      toast.success(p.deleted);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : p.deleteFailed);
    }
  }

  function openGoal(row?: StudentGoalDto) {
    setEditingGoal(row ?? null);
    setGTitle(row?.title ?? "");
    setGTarget(String(row?.target ?? 1));
    setGProgress(String(row?.progress ?? 0));
    setGPeriod(row?.period ?? "weekly");
    setGoalDialog(true);
  }

  async function saveGoal() {
    if (!gTitle.trim()) return;
    const body = {
      title: gTitle.trim(),
      target: Math.max(1, Number(gTarget) || 1),
      progress: Math.max(0, Number(gProgress) || 0),
      period: gPeriod,
    };
    try {
      if (editingGoal) {
        const updated = await studentApi.updateGoal(editingGoal.id, body);
        setGoals((list) => list.map((x) => (x.id === updated.id ? updated : x)));
      } else {
        const created = await studentApi.createGoal(body);
        setGoals((list) => [created, ...list]);
      }
      toast.success(p.saved);
      setGoalDialog(false);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : p.saveFailed);
    }
  }

  async function removeGoal(row: StudentGoalDto) {
    if (!window.confirm(p.deleteConfirm)) return;
    try {
      await studentApi.deleteGoal(row.id);
      setGoals((list) => list.filter((x) => x.id !== row.id));
      toast.success(p.deleted);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : p.deleteFailed);
    }
  }

  function openReminder(row?: StudentReminderDto) {
    setEditingReminder(row ?? null);
    setRTitle(row?.title ?? "");
    setRAt(toLocalInput(row?.remind_at));
    setReminderDialog(true);
  }

  async function saveReminder() {
    if (!rTitle.trim() || !rAt) return;
    const remindAt = fromLocalInput(rAt);
    if (!remindAt) return;
    try {
      if (editingReminder) {
        const updated = await studentApi.updateReminder(editingReminder.id, {
          title: rTitle.trim(),
          remind_at: remindAt,
        });
        setReminders((list) => list.map((x) => (x.id === updated.id ? updated : x)));
      } else {
        const created = await studentApi.createReminder({
          title: rTitle.trim(),
          remind_at: remindAt,
        });
        setReminders((list) => [...list, created].sort((a, b) => (a.remind_at ?? "").localeCompare(b.remind_at ?? "")));
      }
      toast.success(p.saved);
      setReminderDialog(false);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : p.saveFailed);
    }
  }

  async function removeReminder(row: StudentReminderDto) {
    if (!window.confirm(p.deleteConfirm)) return;
    try {
      await studentApi.deleteReminder(row.id);
      setReminders((list) => list.filter((x) => x.id !== row.id));
      toast.success(p.deleted);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : p.deleteFailed);
    }
  }

  async function togglePersonalContext(enabled: boolean) {
    try {
      const updated = await studentApi.updateAssistantPreferences({
        personal_context_enabled: enabled,
      });
      setPrefs(updated);
      toast.success(p.saved);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : p.saveFailed);
    }
  }

  async function setWellbeingConsent(consented: boolean) {
    try {
      const updated = await studentApi.wellbeingConsent(consented);
      setPrefs(updated);
      toast.success(p.saved);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : p.saveFailed);
    }
  }

  const periodLabel = (period: string) =>
    ({
      daily: p.periodDaily,
      weekly: p.periodWeekly,
      monthly: p.periodMonthly,
      semester: p.periodSemester,
      custom: p.periodCustom,
    })[period] ?? period;

  const statusLabel = (status: string) =>
    ({
      pending: p.statusPending,
      in_progress: p.statusInProgress,
      done: p.statusDone,
      cancelled: p.statusCancelled,
    })[status] ?? status;

  return (
    <AppShell
      title={p.pageTitle}
      activeLabel="Planner"
      action={
        tab === "assignments" ? (
          <Button variant="hero" size="sm" onClick={() => openAssignment()}>
            <Plus className="h-4 w-4" />
            <span className="hidden sm:inline">{p.addAssignment}</span>
          </Button>
        ) : tab === "goals" ? (
          <Button variant="hero" size="sm" onClick={() => openGoal()}>
            <Plus className="h-4 w-4" />
            <span className="hidden sm:inline">{p.addGoal}</span>
          </Button>
        ) : tab === "reminders" ? (
          <Button variant="hero" size="sm" onClick={() => openReminder()}>
            <Plus className="h-4 w-4" />
            <span className="hidden sm:inline">{p.addReminder}</span>
          </Button>
        ) : undefined
      }
    >
      <div className="mb-6">
        <h2 className="font-display text-2xl font-bold">{p.title}</h2>
        <p className="mt-1 text-sm text-muted-foreground">{p.body}</p>
      </div>

      {loading ? (
        <p className="text-sm text-muted-foreground">{t.shell.loadingAccount}</p>
      ) : error ? (
        <p className="text-sm text-destructive">{error}</p>
      ) : (
        <Tabs value={tab} onValueChange={setTab}>
          <TabsList className="mb-5 flex h-auto flex-wrap gap-1">
            <TabsTrigger value="assignments">{p.tabAssignments}</TabsTrigger>
            <TabsTrigger value="goals">{p.tabGoals}</TabsTrigger>
            <TabsTrigger value="reminders">{p.tabReminders}</TabsTrigger>
            <TabsTrigger value="preferences">{p.tabPreferences}</TabsTrigger>
          </TabsList>

          <TabsContent value="assignments" className="space-y-3">
            {assignments.length === 0 ? (
              <EmptyState text={p.emptyAssignments} />
            ) : (
              assignments.map((row) => (
                <Card key={row.id} className="border-border/70 p-4 shadow-soft">
                  <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                      <div className="flex flex-wrap items-center gap-2">
                        <p className="font-semibold">{row.title}</p>
                        <Badge variant="secondary">{statusLabel(row.status)}</Badge>
                      </div>
                      <p className="mt-1 text-xs text-muted-foreground">
                        {p.dueAtLabel}: {formatWhen(row.due_at)}
                        {row.course_name ? ` · ${row.course_name}` : ""}
                      </p>
                      {row.notes ? (
                        <p className="mt-2 text-sm text-muted-foreground">{row.notes}</p>
                      ) : null}
                    </div>
                    <div className="flex shrink-0 gap-1">
                      <Button variant="ghost" size="icon" onClick={() => openAssignment(row)}>
                        <Pencil className="h-4 w-4" />
                      </Button>
                      <Button variant="ghost" size="icon" onClick={() => void removeAssignment(row)}>
                        <Trash2 className="h-4 w-4" />
                      </Button>
                    </div>
                  </div>
                </Card>
              ))
            )}
          </TabsContent>

          <TabsContent value="goals" className="space-y-3">
            {goals.length === 0 ? (
              <EmptyState text={p.emptyGoals} />
            ) : (
              goals.map((row) => (
                <Card key={row.id} className="border-border/70 p-4 shadow-soft">
                  <div className="flex items-start justify-between gap-3">
                    <div>
                      <p className="font-semibold">{row.title}</p>
                      <p className="mt-1 text-xs text-muted-foreground">
                        {row.progress}/{row.target} · {periodLabel(row.period)}
                      </p>
                    </div>
                    <div className="flex shrink-0 gap-1">
                      <Button variant="ghost" size="icon" onClick={() => openGoal(row)}>
                        <Pencil className="h-4 w-4" />
                      </Button>
                      <Button variant="ghost" size="icon" onClick={() => void removeGoal(row)}>
                        <Trash2 className="h-4 w-4" />
                      </Button>
                    </div>
                  </div>
                </Card>
              ))
            )}
          </TabsContent>

          <TabsContent value="reminders" className="space-y-3">
            {reminders.length === 0 ? (
              <EmptyState text={p.emptyReminders} />
            ) : (
              reminders.map((row) => (
                <Card key={row.id} className="border-border/70 p-4 shadow-soft">
                  <div className="flex items-start justify-between gap-3">
                    <div>
                      <div className="flex flex-wrap items-center gap-2">
                        <p className="font-semibold">{row.title}</p>
                        <Badge variant={row.sent_at ? "secondary" : "default"}>
                          {row.sent_at ? p.sent : p.pending}
                        </Badge>
                      </div>
                      <p className="mt-1 text-xs text-muted-foreground">
                        {p.remindAtLabel}: {formatWhen(row.remind_at)}
                      </p>
                    </div>
                    <div className="flex shrink-0 gap-1">
                      {!row.sent_at ? (
                        <Button variant="ghost" size="icon" onClick={() => openReminder(row)}>
                          <Pencil className="h-4 w-4" />
                        </Button>
                      ) : null}
                      <Button variant="ghost" size="icon" onClick={() => void removeReminder(row)}>
                        <Trash2 className="h-4 w-4" />
                      </Button>
                    </div>
                  </div>
                </Card>
              ))
            )}
          </TabsContent>

          <TabsContent value="preferences" className="space-y-4">
            {prefs ? (
              <>
                <Card className="border-border/70 p-4 shadow-soft">
                  <div className="flex items-start justify-between gap-4">
                    <div>
                      <p className="font-semibold">{p.personalContext}</p>
                      <p className="mt-1 text-sm text-muted-foreground">{p.personalContextHelp}</p>
                    </div>
                    <Switch
                      checked={prefs.personal_context_enabled}
                      onCheckedChange={(v) => void togglePersonalContext(v)}
                      disabled={!prefs.personal_context_platform_enabled}
                    />
                  </div>
                </Card>
                <Card className="border-border/70 p-4 shadow-soft">
                  <div className="space-y-3">
                    <div>
                      <p className="font-semibold">{p.wellbeing}</p>
                      <p className="mt-1 text-sm text-muted-foreground">{p.wellbeingHelp}</p>
                      {!prefs.wellbeing_platform_enabled ? (
                        <p className="mt-2 text-xs text-amber-700 dark:text-amber-400">
                          {p.wellbeingPlatformOff}
                        </p>
                      ) : null}
                      <p className="mt-2 text-xs text-muted-foreground">
                        {prefs.wellbeing_consented_at
                          ? fill(p.consentedAt, { at: formatWhen(prefs.wellbeing_consented_at) })
                          : p.notConsented}
                      </p>
                    </div>
                    {prefs.wellbeing_consented_at ? (
                      <Button variant="outline" size="sm" onClick={() => void setWellbeingConsent(false)}>
                        {p.consentRevoke}
                      </Button>
                    ) : (
                      <Button
                        variant="hero"
                        size="sm"
                        disabled={!prefs.wellbeing_platform_enabled}
                        onClick={() => void setWellbeingConsent(true)}
                      >
                        {p.consentEnable}
                      </Button>
                    )}
                  </div>
                </Card>
              </>
            ) : null}
          </TabsContent>
        </Tabs>
      )}

      <Dialog open={assignmentDialog} onOpenChange={setAssignmentDialog}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editingAssignment ? p.edit : p.addAssignment}</DialogTitle>
          </DialogHeader>
          <div className="space-y-3">
            <div>
              <Label>{p.titleLabel}</Label>
              <Input value={aTitle} onChange={(e) => setATitle(e.target.value)} />
            </div>
            <div>
              <Label>{p.dueAtLabel}</Label>
              <Input type="datetime-local" value={aDue} onChange={(e) => setADue(e.target.value)} />
            </div>
            <div>
              <Label>{p.statusLabel}</Label>
              <Select value={aStatus} onValueChange={setAStatus}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="pending">{p.statusPending}</SelectItem>
                  <SelectItem value="in_progress">{p.statusInProgress}</SelectItem>
                  <SelectItem value="done">{p.statusDone}</SelectItem>
                  <SelectItem value="cancelled">{p.statusCancelled}</SelectItem>
                </SelectContent>
              </Select>
            </div>
            <div>
              <Label>{p.courseLabel}</Label>
              <Select value={aCourse} onValueChange={setACourse}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="none">{p.noCourse}</SelectItem>
                  {courses.map((c) => (
                    <SelectItem key={String(c.id)} value={String(c.id)}>
                      {c.name}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div>
              <Label>{p.notesLabel}</Label>
              <Textarea value={aNotes} onChange={(e) => setANotes(e.target.value)} rows={3} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setAssignmentDialog(false)}>
              {p.cancel}
            </Button>
            <Button onClick={() => void saveAssignment()}>{p.save}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={goalDialog} onOpenChange={setGoalDialog}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editingGoal ? p.edit : p.addGoal}</DialogTitle>
          </DialogHeader>
          <div className="space-y-3">
            <div>
              <Label>{p.titleLabel}</Label>
              <Input value={gTitle} onChange={(e) => setGTitle(e.target.value)} />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <div>
                <Label>{p.targetLabel}</Label>
                <Input type="number" min={1} value={gTarget} onChange={(e) => setGTarget(e.target.value)} />
              </div>
              <div>
                <Label>{p.progressLabel}</Label>
                <Input
                  type="number"
                  min={0}
                  value={gProgress}
                  onChange={(e) => setGProgress(e.target.value)}
                />
              </div>
            </div>
            <div>
              <Label>{p.periodLabel}</Label>
              <Select value={gPeriod} onValueChange={setGPeriod}>
                <SelectTrigger>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectItem value="daily">{p.periodDaily}</SelectItem>
                  <SelectItem value="weekly">{p.periodWeekly}</SelectItem>
                  <SelectItem value="monthly">{p.periodMonthly}</SelectItem>
                  <SelectItem value="semester">{p.periodSemester}</SelectItem>
                  <SelectItem value="custom">{p.periodCustom}</SelectItem>
                </SelectContent>
              </Select>
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setGoalDialog(false)}>
              {p.cancel}
            </Button>
            <Button onClick={() => void saveGoal()}>{p.save}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={reminderDialog} onOpenChange={setReminderDialog}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{editingReminder ? p.edit : p.addReminder}</DialogTitle>
          </DialogHeader>
          <div className="space-y-3">
            <div>
              <Label>{p.titleLabel}</Label>
              <Input value={rTitle} onChange={(e) => setRTitle(e.target.value)} />
            </div>
            <div>
              <Label>{p.remindAtLabel}</Label>
              <Input type="datetime-local" value={rAt} onChange={(e) => setRAt(e.target.value)} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setReminderDialog(false)}>
              {p.cancel}
            </Button>
            <Button onClick={() => void saveReminder()}>{p.save}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}

function EmptyState({ text }: { text: string }) {
  return (
    <div className="flex flex-col items-center gap-2 rounded-2xl border border-dashed border-border py-12 text-center">
      <ClipboardList className="h-8 w-8 text-muted-foreground" />
      <p className="text-sm text-muted-foreground">{text}</p>
    </div>
  );
}
