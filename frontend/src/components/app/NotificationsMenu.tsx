import { dateLocale } from "@/lib/i18n-lang";
import { useMemo } from "react";
import { Link, useNavigate } from "@tanstack/react-router";
import { Bell, CheckCheck, Loader2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { useAuth } from "@/lib/auth";
import { iconFor } from "@/lib/notification-display";
import { useNotifications } from "@/lib/notifications-store";
import type { AppNotificationDto } from "@/lib/notifications-api";
import { cn } from "@/lib/utils";
import { fill, useAppT, type AppDict } from "@/lib/i18n-app";
import { localizeNotificationBody, localizeNotificationTitle } from "@/lib/notification-text";

function relativeTime(t: AppDict, iso?: string) {
  if (!iso) return "";
  const diff = Date.now() - new Date(iso).getTime();
  const minute = 60_000;
  if (diff < minute) return t.notifications.now;
  if (diff < 60 * minute)
    return fill(t.notifications.minutesAgo, { count: Math.floor(diff / minute) });
  if (diff < 24 * 60 * minute)
    return fill(t.notifications.hoursAgo, { count: Math.floor(diff / (60 * minute)) });
  return new Date(iso).toLocaleDateString(dateLocale(), { month: "short", day: "numeric" });
}

export function NotificationsMenu() {
  const auth = useAuth();
  const navigate = useNavigate();
  const { t } = useAppT();
  const { notifications, unreadCount, loading, markRead, markAllRead } = useNotifications();

  const visible = useMemo(() => notifications.slice(0, 6), [notifications]);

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

  if (!auth.isAuthenticated) {
    return (
      <Button variant="ghost" size="icon" disabled>
        <Bell className="h-5 w-5" />
      </Button>
    );
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button
          variant="ghost"
          size="icon"
          aria-label={
            unreadCount > 0
              ? fill(t.notifications.menuAria, { count: unreadCount })
              : t.notifications.title
          }
          className="relative"
        >
          <Bell className="h-5 w-5" />
          {unreadCount > 0 && (
            <>
              <Badge className="absolute -end-1 -top-1 h-5 min-w-5 rounded-full px-1 text-[10px]">
                {unreadCount > 99 ? "99+" : unreadCount}
              </Badge>
              <span
                className="absolute -end-1 -top-1 h-5 w-5 animate-ping rounded-full bg-primary/40"
                aria-hidden
              />
            </>
          )}
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-[min(360px,calc(100vw-24px))] p-0">
        <div className="flex items-center justify-between gap-3 p-3">
          <DropdownMenuLabel className="p-0">{t.notifications.title}</DropdownMenuLabel>
          {unreadCount > 0 && (
            <Button
              variant="ghost"
              size="sm"
              className="h-8 gap-1.5 px-2 text-xs"
              onClick={() => void markAllRead()}
            >
              <CheckCheck className="h-3.5 w-3.5" />
              {t.notifications.readAll}
            </Button>
          )}
        </div>
        <DropdownMenuSeparator />
        <div className="max-h-[420px] overflow-y-auto">
          {loading && visible.length === 0 && (
            <div className="grid place-items-center py-8 text-muted-foreground">
              <Loader2 className="h-5 w-5 animate-spin" />
            </div>
          )}
          {!loading && visible.length === 0 && (
            <div className="px-4 py-8 text-center text-sm text-muted-foreground">
              {t.notifications.none}
            </div>
          )}
          {visible.map((notification) => {
            const Icon = iconFor(notification.type);
            const unread = !notification.read_at;
            return (
              <DropdownMenuItem
                key={notification.id}
                onSelect={(event) => {
                  event.preventDefault();
                  void openNotification(notification);
                }}
                className="flex cursor-pointer items-start gap-3 rounded-none p-3"
              >
                <span
                  className={cn(
                    "mt-0.5 grid h-9 w-9 shrink-0 place-items-center rounded-xl",
                    unread
                      ? "bg-primary text-primary-foreground"
                      : "bg-secondary text-muted-foreground",
                  )}
                >
                  <Icon className="h-4 w-4" />
                </span>
                <span className="min-w-0 flex-1">
                  <span className="flex items-start justify-between gap-2">
                    <span
                      className={cn("truncate text-sm", unread ? "font-semibold" : "font-medium")}
                    >
                      {localizeNotificationTitle(notification.title)}
                    </span>
                    <span className="shrink-0 text-[11px] text-muted-foreground">
                      {relativeTime(t, notification.created_at)}
                    </span>
                  </span>
                  {notification.body && (
                    <span className="mt-0.5 line-clamp-2 text-xs text-muted-foreground">
                      {localizeNotificationBody(notification.body)}
                    </span>
                  )}
                </span>
              </DropdownMenuItem>
            );
          })}
        </div>
        <DropdownMenuSeparator />
        <DropdownMenuItem
          asChild
          className="cursor-pointer justify-center rounded-none p-3 text-sm font-semibold text-primary"
        >
          <Link to="/notifications">{t.notifications.viewAll}</Link>
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
