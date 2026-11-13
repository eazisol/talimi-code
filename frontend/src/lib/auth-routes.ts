import type { User } from "@/lib/auth";

export type AppRoute = "/dashboard" | "/mentor" | "/admin" | "/profile/edit";
type RoleLike = { role?: User["role"] | null };

export function dashboardRouteForUser(user?: RoleLike | null): AppRoute {
  if (user?.role === "mentor") return "/mentor";
  if (user?.role === "admin") return "/admin";
  return "/dashboard";
}

export function postLoginRoute(
  user: RoleLike | null | undefined,
  needsOnboarding = false,
): AppRoute {
  if (user?.role === "student" && needsOnboarding) return "/profile/edit";
  return dashboardRouteForUser(user);
}
