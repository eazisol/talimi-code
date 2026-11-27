import { Link, useRouterState } from "@tanstack/react-router";
import { cn } from "@/lib/utils";
import { useAppT } from "@/lib/i18n-app";

/**
 * Tab switcher shown at the top of both /profile and /profile/subscription.
 * Renders as a pill-style tab bar with accessible roles.
 */
export function ProfileTabsNav() {
  const { t } = useAppT();
  const tabs = t.profileSubscriptionB6;
  const pathname = useRouterState({ select: (s) => s.location.pathname });
  const isSubscription =
    pathname === "/profile/subscription" || pathname.startsWith("/profile/subscription/");

  return (
    <div
      role="tablist"
      aria-label={tabs.tabProfile + " / " + tabs.tabSubscription}
      className="mb-6 flex gap-1 rounded-xl border border-border/70 bg-secondary/40 p-1"
    >
      <Link
        to="/profile"
        role="tab"
        aria-selected={!isSubscription}
        data-testid="profile-tab-profile"
        className={cn(
          "flex-1 rounded-lg px-4 py-2 text-center text-sm font-semibold transition-colors",
          !isSubscription
            ? "bg-background shadow-soft text-foreground"
            : "text-muted-foreground hover:bg-background/50 hover:text-foreground",
        )}
      >
        {tabs.tabProfile}
      </Link>
      <Link
        to="/profile/subscription"
        role="tab"
        aria-selected={isSubscription}
        data-testid="profile-tab-subscription"
        className={cn(
          "flex-1 rounded-lg px-4 py-2 text-center text-sm font-semibold transition-colors",
          isSubscription
            ? "bg-background shadow-soft text-foreground"
            : "text-muted-foreground hover:bg-background/50 hover:text-foreground",
        )}
      >
        {tabs.tabSubscription}
      </Link>
    </div>
  );
}
