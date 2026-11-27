import type { User } from "@/lib/auth";

export type AccountRole = NonNullable<User["role"]>;

/**
 * Who may open which part of the app. Every signed-in surface belongs to exactly one role;
 * a role never sees or opens another role's pages (admins reach a student's view only by
 * impersonating, which swaps the session to that student).
 *
 *  - `/admin/**`  -> admin
 *  - `/mentor/**` -> mentor
 *  - learning pages (dashboard, recordings, summaries, books, ... , providers marketplace) -> student
 *  - `/community` -> student and mentor (admins moderate from /admin/community)
 *  - `/notifications` -> every signed-in role (it is the user's own inbox)
 *  - anything else (marketing, auth, share links, help) -> public
 */
const STUDENT_ONLY = [
  "/dashboard",
  "/record",
  "/summaries",
  "/whatsapp-summaries",
  "/books",
  "/courses",
  "/study",
  "/planner",
  "/mentors",
  "/sessions",
  "/calendar",
  "/drive",
  "/messages",
  "/profile",
  "/folders",
  "/review",
  "/checkout",
  "/booking",
];

const STUDENT_AND_MENTOR = ["/community"];
const EVERY_ROLE = ["/notifications"];

function under(pathname: string, prefix: string) {
  return pathname === prefix || pathname.startsWith(`${prefix}/`);
}

/** The roles allowed on this path, or `null` when the path is public. */
export function rolesAllowedFor(pathname: string): AccountRole[] | null {
  const path = (pathname.replace(/\/+$/, "") || "/").toLowerCase();

  if (under(path, "/admin")) return ["admin"];
  if (under(path, "/mentor")) return ["mentor"];
  if (STUDENT_ONLY.some((prefix) => under(path, prefix))) return ["student"];
  if (STUDENT_AND_MENTOR.some((prefix) => under(path, prefix))) return ["student", "mentor"];
  if (EVERY_ROLE.some((prefix) => under(path, prefix))) return ["student", "mentor", "admin"];

  return null;
}

/** True when a signed-in account of `role` may open `pathname`. */
export function canOpen(role: AccountRole | null | undefined, pathname: string) {
  const allowed = rolesAllowedFor(pathname);
  if (allowed === null) return true;
  return !!role && allowed.includes(role);
}
