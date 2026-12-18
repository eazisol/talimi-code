/** Client feedback X-1: a confirmed session whose end time has passed is "awaiting completion" everywhere, and cannot be joined. */
export function sessionHasEnded(session: { scheduled_at: string; duration_minutes?: number | null }, now = Date.now()): boolean {
  const start = new Date(session.scheduled_at).getTime();
  if (Number.isNaN(start)) return false;
  return start + (session.duration_minutes ?? 30) * 60_000 < now;
}
