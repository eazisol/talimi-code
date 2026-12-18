import { useEffect, type ReactNode } from "react";
import { Link, useNavigate, useRouterState } from "@tanstack/react-router";
import { Button } from "@/components/ui/button";
import { useAuth } from "@/lib/auth";
import { dashboardRouteForUser } from "@/lib/auth-routes";
import { canOpen, rolesAllowedFor } from "@/lib/role-access";
import { useAppT } from "@/lib/i18n-app";

/**
 * Keeps every role inside its own part of the app. A student never opens /mentor or /admin, a
 * mentor never opens the learning pages, an admin never opens either of the others. The wrong
 * page is not rendered at all (so it makes no API calls) and the user is sent to their own home.
 * Guests are left to each page, which already asks them to sign in.
 */
export function RoleGate({ children }: { children: ReactNode }) {
  const auth = useAuth();
  const { t } = useAppT();
  const navigate = useNavigate();
  const pathname = useRouterState({ select: (s) => s.location.pathname });

  const restricted = rolesAllowedFor(pathname) !== null;
  const role = auth.user?.role ?? null;
  const blocked = restricted && !auth.loading && auth.isAuthenticated && !canOpen(role, pathname);
  const home = dashboardRouteForUser(auth.user);

  useEffect(() => {
    if (blocked) void navigate({ to: home, replace: true });
  }, [blocked, home, navigate]);

  if (restricted && auth.loading) {
    return (
      <div className="grid min-h-screen place-items-center bg-background text-sm text-muted-foreground">
        {t.shell.loadingAccount}
      </div>
    );
  }

  if (blocked) {
    return (
      <div
        className="grid min-h-screen place-items-center bg-background px-4"
        data-testid="role-blocked"
      >
        <div className="max-w-sm text-center">
          <h1 className="font-display text-2xl font-bold">{t.shell.noAccessTitle}</h1>
          <p className="mt-2 text-sm text-muted-foreground">{t.shell.noAccessRole}</p>
          <Button asChild variant="hero" className="mt-5">
            <Link to={home}>{t.shell.backToDashboard}</Link>
          </Button>
        </div>
      </div>
    );
  }

  return <>{children}</>;
}
