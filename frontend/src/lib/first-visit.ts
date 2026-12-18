/** True while an account is less than a day old: the greeting then says "Welcome" instead of "Welcome back". */
export function isFirstVisit(createdAt?: string | null): boolean {
  if (!createdAt) return false;
  const created = new Date(createdAt).getTime();
  return Number.isFinite(created) && Date.now() - created < 24 * 60 * 60 * 1000;
}
