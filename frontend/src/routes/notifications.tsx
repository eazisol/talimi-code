import { dateLocale } from "@/lib/i18n-lang";
import { useMemo, useState } from "react";
import { createFileRoute, useNavigate } from "@tanstack/react-router";
import { Bell, CheckCheck, Loader2, Wifi, WifiOff } from "lucide-react";
import { AppShell, type AppRole } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { useAuth } from "@/lib/auth";
import { categoryFor, iconFor } from "@/lib/notification-display";
import { localizeNotificationBody, localizeNotificationTitle } from "@/lib/notification-text";
import { useNotifications } from "@/lib/notifications-store";
import type { AppNotificationDto } from "@/lib/notifications-api";
import { cn } from "@/lib/utils";
import { fill, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/notifications")({
  head: () => ({
    meta: [
      { title: "Notifications — Talimi" },
      { name: "description", content: "Realtime alerts for messages, bookings and recordings." },
      { property: "og:title", content: "Notifications — Talimi" },
      {
        property: "og:description",
        content: "Realtime alerts for messages, bookings and recordings.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: NotificationsPage,
});

function timeLabel(iso?: string) {
  if (!iso) return "";
  return new Date(iso).toLocaleString(dateLocale(), {
    month: "short",
    day: "numeric",
    hour: "numeric",
    minute: "2-digit",
  });
}

function roleFor(userRole?: string): AppRole {
  return userRole === "mentor" || userRole === "admin" ? userRole : "student";
}

function NotificationsPage() {
  const auth = useAuth();
  const navigate = useNavigate();
  const { t } = useAppT();
  const role = roleFor(auth.user?.role);
  const [tab, setTab] = useState<"all" | "unread">("all");
  const { notifications, unreadCount, loading, error, live, markRead, markAllRead } =
    useNotifications();

  const rows = useMemo(
    () =>
      tab === "unread"
        ? notifications.filter((notification) => !notification.read_at)
        : notifications,
    [notifications, tab],
  );

  async function openNotification(notification: AppNotificationDto) {
    if (!notification.read_at) await markRead(notification.id);
    if (notification.action_url) {
      const parsed = new URL(notification.action_url, window.location.origin);
      await navigate({
        to: parsed.pathname as never,
        search: Object.fromEntries(parsed.searchParams) as never,
      });
    }
  }

  return (
    <AppShell title={t.notifications.pageTitle} role={role} activeLabel="Notifications">
      <div className="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
          <h2 className="font-display text-2xl font-bold">{t.notifications.title}</h2>
          <p className="mt-1 text-sm text-muted-foreground">{t.notifications.body}</p>
        </div>
        <div className="flex items-center gap-2">
          <Badge
            variant="outline"
            className="gap-1.5 font-normal text-muted-foreground"
            title={live ? t.notifications.liveTitle : t.notifications.offlineTitle}
          >
            {live ? (
              <Wifi className="h-3.5 w-3.5 text-primary" />
            ) : (
              <WifiOff className="h-3.5 w-3.5" />
            )}
            {live ? t.notifications.live : t.notifications.offline}
          </Badge>
          <Badge variant={unreadCount > 0 ? "default" : "secondary"}>
            {fill(t.notifications.unreadCount, { count: unreadCount })}
          </Badge>
          <Button
            variant="outline"
            size="sm"
            className="gap-1.5"
            disabled={unreadCount === 0}
            onClick={() => void markAllRead()}
          >
            <CheckCheck className="h-4 w-4" />
            {t.notifications.markAllRead}
          </Button>
        </div>
      </div>

      <Tabs
        value={tab}
        onValueChange={(value) => setTab(value as "all" | "unread")}
        className="mb-5"
      >
        <TabsList>
          <TabsTrigger value="all">{t.notifications.all}</TabsTrigger>
          <TabsTrigger value="unread">{t.notifications.unread}</TabsTrigger>
        </TabsList>
      </Tabs>

      {loading && notifications.length === 0 && (
        <div className="grid place-items-center py-20 text-muted-foreground">
          <Loader2 className="h-6 w-6 animate-spin" />
        </div>
      )}

      {!loading && error && (
        <Card className="border-destructive/40 p-6 text-sm text-destructive">{error}</Card>
      )}

      {!loading && !error && (
        <div className="space-y-3">
          {rows.map((notification) => {
            const Icon = iconFor(notification.type);
            const unread = !notification.read_at;
            const category = categoryFor(notification.type);
            return (
              <Card
                key={notification.id}
                className={cn(
                  "flex flex-col gap-4 border-border/70 p-4 shadow-soft sm:flex-row sm:items-start",
                  unread && "border-primary/30 bg-primary/5",
                )}
              >
                <div
                  className={cn(
                    "grid h-11 w-11 shrink-0 place-items-center rounded-xl",
                    unread
                      ? "bg-primary text-primary-foreground"
                      : "bg-secondary text-muted-foreground",
                  )}
                >
                  <Icon className="h-5 w-5" />
                </div>
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <h3 className="font-semibold">
                      {localizeNotificationTitle(notification.title)}
                    </h3>
                    <Badge variant="secondary">
                      {(t.notifications.categories as Record<string, string>)[category] ?? category}
                    </Badge>
                    {unread && <Badge>{t.notifications.new}</Badge>}
                  </div>
                  {notification.body && (
                    <p className="mt-1 text-sm text-muted-foreground">
                      {localizeNotificationBody(notification.body)}
                    </p>
                  )}
                  <div className="mt-2 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                    <span>{timeLabel(notification.created_at)}</span>
                    {notification.actor?.name && (
                      <span>{fill(t.notifications.from, { name: notification.actor.name })}</span>
                    )}
                  </div>
                </div>
                <div className="flex shrink-0 flex-wrap gap-2">
                  {unread && (
                    <Button
                      variant="outline"
                      size="sm"
                      onClick={() => void markRead(notification.id)}
                    >
                      {t.notifications.markRead}
                    </Button>
                  )}
                  {notification.action_url && (
                    <Button
                      variant="brand"
                      size="sm"
                      onClick={() => void openNotification(notification)}
                    >
                      {t.notifications.open}
                    </Button>
                  )}
                </div>
              </Card>
            );
          })}
          {rows.length === 0 && (
            <div className="grid place-items-center rounded-xl border border-dashed border-border py-20 text-center text-sm text-muted-foreground">
              <Bell className="mb-3 h-8 w-8" />
              {tab === "unread" ? t.notifications.noUnread : t.notifications.none}
            </div>
          )}
        </div>
      )}
    </AppShell>
  );
}
