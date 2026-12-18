import { useEffect, useState } from "react";
import { SubscriptionCard } from "@/components/billing/SubscriptionCard";
import { BillingPanel } from "@/components/billing/BillingPanel";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Separator } from "@/components/ui/separator";
import { Switch } from "@/components/ui/switch";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { toast } from "sonner";
import {
  ArrowLeft,
  KeyRound,
  Bell,
  Trash2,
  ShieldAlert,
  Save,
  CalendarCheck,
  CalendarX,
  Loader2,
  Link2,
  Target,
  Download,
} from "lucide-react";
import { apiDownload, apiRequest, ApiError } from "@/lib/api";
import { credentialErrorMessage } from "@/lib/account-b5-api";
import { StudentVerificationCard } from "@/components/auth/StudentVerificationCard";
import { calendarApi, connectGoogleCalendar } from "@/lib/google-api";
import { studentApi } from "@/lib/student-api";
import { fill, errorMessage, tx } from "@/lib/i18n-app";
import { Badge } from "@/components/ui/badge";
import { useAuth } from "@/lib/auth";
import { ShowEmailSetting } from "@/components/app/ShowEmailSetting";
import { UsernameSetting } from "@/components/app/UsernameSetting";
import { useAppT } from "@/lib/i18n-app";
import { dateLocale } from "@/lib/i18n-lang";

export const Route = createFileRoute("/profile/settings")({
  head: () => ({
    meta: [
      { title: "Settings — Talimi" },
      { name: "description", content: "Manage your password, notifications and account." },
    ],
  }),
  component: ProfileSettings,
});

function ProfileSettings() {
  const navigate = useNavigate();
  const auth = useAuth();
  const { t } = useAppT();
  const s = t.profileSettings;

  const [currentPassword, setCurrentPassword] = useState("");
  const [newPassword, setNewPassword] = useState("");
  const [confirmPassword, setConfirmPassword] = useState("");

  const [emailSessions, setEmailSessions] = useState(true);
  const [emailReviews, setEmailReviews] = useState(true);
  const [emailMarketing, setEmailMarketing] = useState(false);
  const [pushSessions, setPushSessions] = useState(true);
  const [pushMessages, setPushMessages] = useState(true);
  const [pushCommunity, setPushCommunity] = useState(false);

  const [deleteOpen, setDeleteOpen] = useState(false);
  const [deletePassword, setDeletePassword] = useState("");
  const [deactivateAck, setDeactivateAck] = useState(false);
  const [deactivating, setDeactivating] = useState(false);
  const [exporting, setExporting] = useState(false);

  useEffect(() => {
    const preferences = auth.user?.notification_preferences;
    if (!preferences) return;
    setEmailSessions(preferences.email_sessions ?? true);
    setEmailReviews(preferences.email_reviews ?? true);
    setEmailMarketing(preferences.email_marketing ?? false);
    setPushSessions(preferences.push_sessions ?? true);
    setPushMessages(preferences.push_messages ?? true);
    setPushCommunity(preferences.push_community ?? false);
  }, [auth.user]);

  async function changePassword() {
    if (!currentPassword || !newPassword) {
      toast(s.fillBoth);
      return;
    }
    if (newPassword.length < 8) {
      toast(s.minLength);
      return;
    }
    if (newPassword !== confirmPassword) {
      toast(s.mismatch);
      return;
    }
    try {
      await apiRequest("/profile/password", {
        method: "PUT",
        body: {
          current_password: currentPassword,
          password: newPassword,
          password_confirmation: confirmPassword,
        },
      });
      setCurrentPassword("");
      setNewPassword("");
      setConfirmPassword("");
      toast.success(s.passwordUpdated);
    } catch (cause) {
      toast.error(credentialErrorMessage(cause, s.passwordFailed));
    }
  }

  async function saveNotifications() {
    try {
      await apiRequest("/profile", {
        method: "PUT",
        body: {
          notification_preferences: {
            email_sessions: emailSessions,
            email_reviews: emailReviews,
            email_marketing: emailMarketing,
            product_updates: emailMarketing,
            push_sessions: pushSessions,
            push_messages: pushMessages,
            push_community: pushCommunity,
          },
        },
      });
      await auth.refresh();
      toast.success(s.prefsSaved);
    } catch (cause) {
      toast.error(cause instanceof ApiError ? tx(cause.message) : s.prefsFailed);
    }
  }

  async function deactivateAccount() {
    if (!deactivateAck || deactivating) return;
    setDeactivating(true);
    try {
      await apiRequest("/profile/deactivate", {
        method: "POST",
        body: { confirm: true, password: deletePassword || undefined },
      });
      await auth.logout();
      setDeleteOpen(false);
      navigate({ to: "/", replace: true });
    } catch (cause) {
      const code = cause instanceof ApiError ? cause.code : undefined;
      toast.error(
        code === "INVALID_PASSWORD"
          ? s.deactivateWrongPassword
          : code === "RECENT_LOGIN_REQUIRED"
            ? s.deactivateRecentLogin
            : cause instanceof ApiError
              ? tx(cause.message)
              : s.deleteFailed,
      );
    } finally {
      setDeactivating(false);
    }
  }

  async function exportMyData() {
    setExporting(true);
    try {
      const stamp = new Date().toISOString().slice(0, 10);
      await apiDownload("/profile/export", `talimi-data-export-${stamp}.json`, "application/json");
      toast.success(s.exportSuccess);
    } catch (cause) {
      if (cause instanceof ApiError && cause.status === 429) {
        toast.error(fill(s.exportRateLimited, { seconds: cause.retryAfter ?? 60 }));
      } else {
        toast.error(s.exportFailed);
      }
    } finally {
      setExporting(false);
    }
  }

  const queryClient = useQueryClient();
  const [connectingCalendar, setConnectingCalendar] = useState(false);
  const { data: calendarStatus } = useQuery({
    queryKey: ["calendar", "status"],
    queryFn: calendarApi.status,
  });
  const calendarConnected = calendarStatus?.connected ?? false;
  const invalidateCalendar = () =>
    void queryClient.invalidateQueries({ queryKey: ["calendar", "status"] });
  const disconnectCalendar = useMutation({
    mutationFn: calendarApi.disconnect,
    onSuccess: () => {
      toast.success(t.googleCalendar.disconnected, {
        description: t.googleCalendar.disconnectedBody,
      });
      invalidateCalendar();
    },
    onError: (cause) => toast.error(errorMessage(cause, t.googleCalendar.disconnectFailed)),
  });
  async function connectCalendar() {
    setConnectingCalendar(true);
    try {
      await connectGoogleCalendar();
      toast.success(t.googleCalendar.connected, { description: t.googleCalendar.connectedBody });
      invalidateCalendar();
    } catch (cause) {
      toast.error(errorMessage(cause, t.googleCalendar.connectFailed));
    } finally {
      setConnectingCalendar(false);
    }
  }

  return (
    <AppShell title={s.pageTitle} activeLabel="Profile">
      <div className="mx-auto max-w-3xl">
        <Link
          to="/profile"
          className="mb-4 inline-flex items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground"
        >
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {s.backToProfile}
        </Link>

        <div className="mb-6">
          <h1 className="font-display text-3xl font-extrabold">{s.title}</h1>
          <p className="mt-1 text-muted-foreground">{s.subtitle}</p>
        </div>

        {/* Change password */}
        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-2">
            <KeyRound className="h-5 w-5 text-primary" />
            <h2 className="font-display text-xl font-bold">{s.changePassword}</h2>
          </div>
          <Separator className="my-4" />
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <Label htmlFor="current">{s.currentPassword}</Label>
              <Input
                id="current"
                type="password"
                value={currentPassword}
                onChange={(e) => setCurrentPassword(e.target.value)}
                className="mt-1.5"
              />
            </div>
            <div>
              <Label htmlFor="new">{s.newPassword}</Label>
              <Input
                id="new"
                type="password"
                value={newPassword}
                onChange={(e) => setNewPassword(e.target.value)}
                className="mt-1.5"
              />
            </div>
            <div>
              <Label htmlFor="confirm">{s.confirmPassword}</Label>
              <Input
                id="confirm"
                type="password"
                value={confirmPassword}
                onChange={(e) => setConfirmPassword(e.target.value)}
                className="mt-1.5"
              />
            </div>
          </div>
          <div className="mt-4 flex justify-end">
            <Button variant="brand" onClick={() => void changePassword()}>
              <Save className="h-4 w-4" /> {s.updatePassword}
            </Button>
          </div>
        </Card>

        <UsernameSetting />
        <ShowEmailSetting />

        {/* Notifications */}
        {auth.user?.role === "student" && (
          <div className="mt-6">
            <StudentVerificationCard />
          </div>
        )}

        <Card className="mt-6 border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-2">
            <Bell className="h-5 w-5 text-primary" />
            <h2 className="font-display text-xl font-bold">{s.notifications}</h2>
          </div>
          <Separator className="my-4" />

          <div>
            <p className="text-sm font-semibold text-muted-foreground">{s.email}</p>
            <div className="mt-3 space-y-3">
              <ToggleRow
                label={s.sessionReminders}
                description={s.sessionRemindersHint}
                checked={emailSessions}
                onChange={setEmailSessions}
              />
              <ToggleRow
                label={s.newReviews}
                description={s.newReviewsHint}
                checked={emailReviews}
                onChange={setEmailReviews}
              />
              <ToggleRow
                label={s.productUpdates}
                description={s.productUpdatesHint}
                checked={emailMarketing}
                onChange={setEmailMarketing}
              />
            </div>
          </div>

          <Separator className="my-6" />

          <div>
            <p className="text-sm font-semibold text-muted-foreground">{s.push}</p>
            <div className="mt-3 space-y-3">
              <ToggleRow
                label={s.upcomingSessions}
                description={s.upcomingSessionsHint}
                checked={pushSessions}
                onChange={setPushSessions}
              />
              <ToggleRow
                label={s.newMessages}
                description={s.newMessagesHint}
                checked={pushMessages}
                onChange={setPushMessages}
              />
              <ToggleRow
                label={s.communityActivity}
                description={s.communityActivityHint}
                checked={pushCommunity}
                onChange={setPushCommunity}
              />
            </div>
          </div>

          <div className="mt-6 flex justify-end">
            <Button variant="brand" onClick={() => void saveNotifications()}>
              <Save className="h-4 w-4" /> {s.savePreferences}
            </Button>
          </div>
        </Card>

        {/* Weekly study goal */}
        <WeeklyGoalCard />

        {/* Connected accounts */}
        <Card className="mt-6 border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-2">
            <Link2 className="h-5 w-5 text-primary" />
            <h2 className="font-display text-xl font-bold">{s.connectedAccounts}</h2>
          </div>
          <Separator className="my-4" />
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-3">
              <div
                className={`grid h-10 w-10 shrink-0 place-items-center rounded-xl ${
                  calendarConnected
                    ? "bg-primary text-primary-foreground"
                    : "bg-secondary text-muted-foreground"
                }`}
              >
                {calendarConnected ? (
                  <CalendarCheck className="h-5 w-5" />
                ) : (
                  <CalendarX className="h-5 w-5" />
                )}
              </div>
              <div>
                <div className="flex items-center gap-2">
                  <p className="font-semibold">{t.googleCalendar.title}</p>
                  <Badge variant={calendarConnected ? "default" : "secondary"}>
                    {calendarConnected
                      ? t.googleCalendar.statusConnected
                      : t.googleCalendar.statusNotConnected}
                  </Badge>
                </div>
                <p className="text-sm text-muted-foreground">{s.googleCalendarHint}</p>
                {calendarConnected && calendarStatus?.email && (
                  <p className="text-xs text-muted-foreground" data-testid="google-account-email">
                    {fill(t.calendarB4.connectedAs, { email: calendarStatus.email })}
                  </p>
                )}
              </div>
            </div>
            {calendarConnected ? (
              <Button
                variant="outline"
                size="sm"
                disabled={disconnectCalendar.isPending}
                data-testid="gcal-disconnect"
                onClick={() => disconnectCalendar.mutate()}
              >
                {disconnectCalendar.isPending && <Loader2 className="h-4 w-4 animate-spin" />}
                {t.googleCalendar.disconnect}
              </Button>
            ) : (
              <Button
                variant="brand"
                size="sm"
                disabled={connectingCalendar}
                data-testid="gcal-connect-settings"
                onClick={() => void connectCalendar()}
              >
                {connectingCalendar && <Loader2 className="h-4 w-4 animate-spin" />}
                {t.googleCalendar.connect}
              </Button>
            )}
          </div>
        </Card>

        {/* Privacy export */}
        <Card className="mt-6 border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-2">
            <Download className="h-5 w-5 text-primary" />
            <h2 className="font-display text-xl font-bold">{s.exportMyData}</h2>
          </div>
          <Separator className="my-4" />
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <p className="font-semibold">{s.exportMyData}</p>
              <p className="text-sm text-muted-foreground">{s.exportBody}</p>
            </div>
            <Button
              variant="outline"
              disabled={exporting}
              data-testid="export-my-data"
              onClick={() => void exportMyData()}
            >
              {exporting ? (
                <Loader2 className="h-4 w-4 animate-spin" />
              ) : (
                <Download className="h-4 w-4" />
              )}{" "}
              {s.exportData}
            </Button>
          </div>
        </Card>

        <div className="mt-6">
          <SubscriptionCard />
          <BillingPanel />
        </div>

        <SecurityLogCard />

        {/* Danger zone */}
        <Card className="mt-6 border-destructive/40 p-6 shadow-soft">
          <div className="flex items-center gap-2">
            <ShieldAlert className="h-5 w-5 text-destructive" />
            <h2 className="font-display text-xl font-bold text-destructive">{s.dangerZone}</h2>
          </div>
          <Separator className="my-4" />
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <p className="font-semibold">{s.deleteMyAccount}</p>
              <p className="text-sm text-muted-foreground">{s.deleteBody}</p>
            </div>
            <Button variant="destructive" onClick={() => setDeleteOpen(true)}>
              <Trash2 className="h-4 w-4" /> {s.deleteAccount}
            </Button>
          </div>
        </Card>
      </div>

      <Dialog
        open={deleteOpen}
        onOpenChange={(v) => {
          setDeleteOpen(v);
          if (!v) {
            setDeletePassword("");
            setDeactivateAck(false);
          }
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2 text-destructive">
              <ShieldAlert className="h-5 w-5" /> {s.deleteAccount}
            </DialogTitle>
            <DialogDescription>{s.deleteDialogBody}</DialogDescription>
          </DialogHeader>
          <Input
            type="password"
            autoComplete="current-password"
            value={deletePassword}
            onChange={(e) => setDeletePassword(e.target.value)}
            placeholder={s.deletePlaceholder}
            aria-label={s.deletePlaceholder}
            data-testid="deactivate-password"
          />
          <label className="flex items-start gap-2 text-sm">
            <input
              type="checkbox"
              className="mt-1"
              checked={deactivateAck}
              onChange={(e) => setDeactivateAck(e.target.checked)}
              data-testid="deactivate-confirm"
            />
            <span>{s.deactivateConfirmLabel}</span>
          </label>
          <DialogFooter>
            <Button variant="outline" onClick={() => setDeleteOpen(false)}>
              {s.cancel}
            </Button>
            <Button
              variant="destructive"
              disabled={!deactivateAck || deactivating}
              onClick={() => void deactivateAccount()}
              data-testid="deactivate-submit"
            >
              <Trash2 className="h-4 w-4" /> {s.deletePermanently}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}

function ToggleRow({
  label,
  description,
  checked,
  onChange,
}: {
  label: string;
  description: string;
  checked: boolean;
  onChange: (v: boolean) => void;
}) {
  return (
    <div className="flex items-center justify-between gap-4 rounded-lg border border-border/70 p-3">
      <div className="min-w-0">
        <p className="font-medium">{label}</p>
        <p className="text-sm text-muted-foreground">{description}</p>
      </div>
      <Switch checked={checked} onCheckedChange={onChange} />
    </div>
  );
}

/** The same weekly target the dashboard badge edits, kept here for settings. */
type SecurityLogRow = { id: number; reason: string | null; started_at: string | null };

/** QA B-38: when Talimi support signed in as this person (never which administrator). */
function SecurityLogCard() {
  const { t } = useAppT();
  const s = t.profileSettings;
  const { data } = useQuery({
    queryKey: ["profile", "security-log"],
    queryFn: () => apiRequest<SecurityLogRow[]>("/profile/security-log"),
  });
  const rows = data ?? [];
  return (
    <Card className="mt-6 border-border/70 p-6 shadow-soft" data-testid="security-log">
      <h2 className="font-display text-xl font-bold">{s.securityLogTitle}</h2>
      <p className="mt-1 text-sm text-muted-foreground">{s.securityLogHint}</p>
      {rows.length === 0 ? (
        <p className="mt-4 text-sm text-muted-foreground">{s.securityLogEmpty}</p>
      ) : (
        <ul className="mt-4 space-y-2 text-sm">
          {rows.map((row) => (
            <li key={row.id} className="rounded-lg border border-border/70 p-3">
              <p className="font-medium">
                {fill(s.securityLogEntry, {
                  when: row.started_at ? new Date(row.started_at).toLocaleString(dateLocale()) : "",
                })}
              </p>
              {row.reason && (
                <p className="text-muted-foreground">
                  {fill(s.securityLogReason, { reason: row.reason })}
                </p>
              )}
            </li>
          ))}
        </ul>
      )}
    </Card>
  );
}

function WeeklyGoalCard() {
  const { t } = useAppT();
  const s = t.profileSettings;
  const queryClient = useQueryClient();
  const { data, isLoading } = useQuery({ queryKey: ["dashboard"], queryFn: studentApi.dashboard });
  const [minutes, setMinutes] = useState("");

  useEffect(() => {
    if (data?.weekly_goal) setMinutes(String(data.weekly_goal.target_minutes));
  }, [data?.weekly_goal]);

  const value = Number(minutes);
  const valid = Number.isInteger(value) && value >= 10 && value <= 2400;

  const save = useMutation({
    mutationFn: () => studentApi.setWeeklyGoal(value),
    onSuccess: (result) => {
      queryClient.setQueryData<typeof data>(["dashboard"], (prev) =>
        prev ? { ...prev, weekly_goal: result.weekly_goal } : prev,
      );
      toast.success(s.goalSaved);
    },
    onError: (cause) => toast.error(errorMessage(cause, s.goalSaveFailed)),
  });

  return (
    <Card className="mt-6 border-border/70 p-6 shadow-soft">
      <div className="flex items-center gap-2">
        <Target className="h-5 w-5 text-primary" />
        <h2 className="font-display text-xl font-bold">{s.weeklyGoal}</h2>
      </div>
      <p className="mt-1 text-sm text-muted-foreground">{s.weeklyGoalHint}</p>
      <Separator className="my-4" />
      <p className="text-sm text-muted-foreground">
        {isLoading ? (
          <Loader2 className="inline h-4 w-4 animate-spin" />
        ) : data?.weekly_goal ? (
          fill(s.weeklyGoalProgress, {
            done: data.weekly_goal.completed_minutes,
            target: data.weekly_goal.target_minutes,
          })
        ) : (
          s.weeklyGoalUnset
        )}
      </p>
      <div className="mt-3 grid gap-3 sm:grid-cols-[220px_auto] sm:items-end">
        <div>
          <Label htmlFor="weekly-goal">{s.weeklyGoalMinutes}</Label>
          <Input
            id="weekly-goal"
            type="number"
            min={10}
            max={2400}
            step={5}
            value={minutes}
            onChange={(e) => setMinutes(e.target.value)}
            className="mt-1.5"
          />
          {minutes !== "" && !valid && (
            <p className="mt-1 text-xs text-destructive">{s.goalRange}</p>
          )}
        </div>
        <Button variant="brand" disabled={!valid || save.isPending} onClick={() => save.mutate()}>
          {save.isPending ? (
            <Loader2 className="h-4 w-4 animate-spin" />
          ) : (
            <Save className="h-4 w-4" />
          )}{" "}
          {s.saveGoal}
        </Button>
      </div>
    </Card>
  );
}
