import { useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Plus, Trash2, Save, Loader2, CalendarOff } from "lucide-react";
import { toast } from "sonner";
import { mentorApi, type AvailabilityException } from "@/lib/mentor-api";
import { useAppT } from "@/lib/i18n-app";
import { zoneLabel } from "@/lib/timezone";

const TIMEZONES = [
  "Asia/Jerusalem",
  "Asia/Hebron",
  "Asia/Amman",
  "Asia/Beirut",
  "Asia/Dubai",
  "Asia/Riyadh",
  "Europe/London",
  "Europe/Paris",
  "Europe/Berlin",
  "Europe/Istanbul",
  "America/New_York",
  "America/Chicago",
  "America/Los_Angeles",
  "UTC",
];

type Rule = { weekday: number; start_time: string; end_time: string; slot_minutes: number };

/** Today as YYYY-MM-DD in the viewer's local calendar (not UTC, which can be a day off). */
function today() {
  const d = new Date();
  const pad = (n: number) => String(n).padStart(2, "0");
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

export function AvailabilityEditor() {
  const { t, lang } = useAppT();
  const ta = t.mentorB5.availability;
  // Starts empty: what is shown is exactly what is saved (no phantom sample windows).
  const [rules, setRules] = useState<Rule[]>([]);
  const [exceptions, setExceptions] = useState<AvailabilityException[]>([]);
  const [timezone, setTimezone] = useState<string>("");
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [savingTz, setSavingTz] = useState(false);
  const [newException, setNewException] = useState({ date: today(), endDate: "", note: "" });
  const [addingException, setAddingException] = useState(false);

  useEffect(() => {
    let active = true;
    Promise.allSettled([mentorApi.myAvailability(), mentorApi.myProfile()])
      .then(([availability, profile]) => {
        if (!active) return;
        if (availability.status === "fulfilled") {
          const payload = availability.value as unknown;
          const list: Rule[] = Array.isArray(payload)
            ? (payload as Rule[])
            : ((payload as { data?: Rule[] })?.data ?? []);
          setRules(
            list.map((r) => ({
              weekday: r.weekday,
              start_time: String(r.start_time).slice(0, 5),
              end_time: String(r.end_time).slice(0, 5),
              slot_minutes: r.slot_minutes ?? 30,
            })),
          );
          const exs = (payload as { exceptions?: AvailabilityException[] })?.exceptions ?? [];
          setExceptions(Array.isArray(exs) ? exs : []);
        }
        if (profile.status === "fulfilled") {
          const tz = (profile.value as { timezone?: string } | undefined)?.timezone;
          setTimezone(tz || Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC");
        } else {
          setTimezone(Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC");
        }
      })
      .finally(() => active && setLoading(false));
    return () => {
      active = false;
    };
  }, []);

  function update(index: number, patch: Partial<Rule>) {
    setRules((prev) => prev.map((r, i) => (i === index ? { ...r, ...patch } : r)));
  }

  async function save() {
    setSaving(true);
    try {
      await mentorApi.saveAvailability(rules);
      toast.success(ta.saved);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : ta.saveFailed);
    } finally {
      setSaving(false);
    }
  }

  async function saveTimezone(tz: string) {
    const previous = timezone;
    setTimezone(tz);
    setSavingTz(true);
    try {
      await mentorApi.updateMyProfile({ timezone: tz });
      toast.success(ta.timezoneUpdated);
    } catch (error) {
      setTimezone(previous);
      toast.error(error instanceof Error ? error.message : ta.timezoneFailed);
    } finally {
      setSavingTz(false);
    }
  }

  async function addException() {
    if (!newException.date) {
      toast.error(ta.pickDate);
      return;
    }
    setAddingException(true);
    try {
      const res = await mentorApi.addAvailabilityException({
        date: newException.date,
        end_date: newException.endDate && newException.endDate !== newException.date ? newException.endDate : null,
        is_blocked: true,
        note: newException.note || null,
      });
      // apiRequest() already unwraps the `data` envelope.
      const createdList = ([] as AvailabilityException[]).concat(
        (res as unknown as AvailabilityException | AvailabilityException[] | undefined) ?? [],
      );
      setExceptions((prev) => {
        const ids = new Set(createdList.map((e) => e.id));
        const next = createdList.length ? [...prev.filter((e) => !ids.has(e.id)), ...createdList] : prev;
        return next.sort((a, b) => a.date.localeCompare(b.date));
      });
      setNewException({ date: today(), endDate: "", note: "" });
      toast.success(ta.blocked);
    } catch (error) {
      toast.error(error instanceof Error ? error.message : ta.blockFailed);
    } finally {
      setAddingException(false);
    }
  }

  async function removeException(id: number) {
    const previous = exceptions;
    setExceptions((prev) => prev.filter((e) => e.id !== id));
    try {
      await mentorApi.removeAvailabilityException(id);
    } catch (error) {
      setExceptions(previous);
      toast.error(error instanceof Error ? error.message : ta.removeFailed);
    }
  }

  return (
    <div className="space-y-6">
      <Card className="border-border/70 p-6 shadow-soft">
        <div className="mb-1 flex items-center justify-between gap-3">
          <h3 className="text-lg font-bold">{ta.title}</h3>
          <Button
            size="sm"
            variant="hero"
            className="gap-1.5"
            onClick={save}
            data-testid="avail-save"
            disabled={saving || loading}
          >
            {saving ? <Loader2 className="h-4 w-4 animate-spin" /> : <Save className="h-4 w-4" />}{" "}
            {ta.save}
          </Button>
        </div>
        <p className="mb-4 text-sm text-muted-foreground">{ta.hint}</p>

        <div className="mb-5 grid max-w-sm gap-1.5">
          <Label className="text-xs">{ta.timezone}</Label>
          <select
            className="h-10 rounded-md border border-input bg-background px-3 text-sm"
            data-testid="avail-tz"
            value={timezone}
            disabled={loading || savingTz}
            onChange={(e) => saveTimezone(e.target.value)}
          >
            {(TIMEZONES.includes(timezone) || !timezone ? TIMEZONES : [timezone, ...TIMEZONES]).map(
              (tz) => (
                <option key={tz} value={tz}>
                  {zoneLabel(tz, lang)} · {tz}
                </option>
              ),
            )}
          </select>
        </div>

        <div className="space-y-3">
          {!loading && rules.length === 0 && (
            <p className="rounded-xl border border-dashed border-border/70 p-3 text-sm text-muted-foreground">
              {ta.emptyWindows}
            </p>
          )}
          {rules.map((rule, i) => (
            <div
              key={i}
              data-testid="avail-rule"
              className="grid items-end gap-3 rounded-xl border border-border/70 p-3 sm:grid-cols-[1fr_1fr_1fr_1fr_auto]"
            >
              <div className="grid gap-1.5">
                <Label className="text-xs">{ta.day}</Label>
                <select
                  className="h-10 rounded-md border border-input bg-background px-3 text-sm"
                  value={rule.weekday}
                  onChange={(e) => update(i, { weekday: Number(e.target.value) })}
                >
                  {ta.weekdays.map((d, idx) => (
                    <option key={d} value={idx}>
                      {d}
                    </option>
                  ))}
                </select>
              </div>
              <div className="grid gap-1.5">
                <Label className="text-xs">{ta.from}</Label>
                <Input
                  type="time"
                  value={rule.start_time}
                  onChange={(e) => update(i, { start_time: e.target.value })}
                />
              </div>
              <div className="grid gap-1.5">
                <Label className="text-xs">{ta.to}</Label>
                <Input
                  type="time"
                  value={rule.end_time}
                  onChange={(e) => update(i, { end_time: e.target.value })}
                />
              </div>
              <div className="grid gap-1.5">
                <Label className="text-xs">{ta.slotMinutes}</Label>
                <Input
                  type="number"
                  min={15}
                  step={15}
                  value={rule.slot_minutes}
                  onChange={(e) => update(i, { slot_minutes: Number(e.target.value) })}
                />
              </div>
              <Button
                variant="ghost"
                size="icon"
                onClick={() => setRules((prev) => prev.filter((_, x) => x !== i))}
                aria-label={ta.removeWindow}
              >
                <Trash2 className="h-4 w-4" />
              </Button>
            </div>
          ))}
        </div>

        <Button
          variant="outline"
          size="sm"
          className="mt-4 gap-1.5"
          data-testid="avail-add"
          onClick={() =>
            setRules((prev) => [
              ...prev,
              { weekday: 2, start_time: "10:00", end_time: "13:00", slot_minutes: 30 },
            ])
          }
        >
          <Plus className="h-4 w-4" /> {ta.addWindow}
        </Button>
      </Card>

      <Card className="border-border/70 p-6 shadow-soft">
        <h3 className="mb-1 text-lg font-bold">{ta.daysOffTitle}</h3>
        <p className="mb-4 text-sm text-muted-foreground">{ta.daysOffHint}</p>

        <div className="grid items-end gap-3 sm:grid-cols-[180px_180px_1fr_auto]">
          <div className="grid gap-1.5">
            <Label className="text-xs">{ta.date}</Label>
            <Input
              type="date"
              data-testid="avail-ex-date"
              min={today()}
              value={newException.date}
              onChange={(e) => setNewException((p) => ({ ...p, date: e.target.value }))}
            />
          </div>
          <div className="grid gap-1.5">
            <Label className="text-xs">{ta.dateTo}</Label>
            <Input
              type="date"
              data-testid="avail-ex-date-to"
              min={newException.date || today()}
              value={newException.endDate}
              onChange={(e) => setNewException((p) => ({ ...p, endDate: e.target.value }))}
            />
          </div>
          <div className="grid gap-1.5">
            <Label className="text-xs">{ta.noteOptional}</Label>
            <Input
              data-testid="avail-ex-note"
              placeholder={ta.notePlaceholder}
              value={newException.note}
              onChange={(e) => setNewException((p) => ({ ...p, note: e.target.value }))}
            />
          </div>
          <Button
            variant="outline"
            className="gap-1.5"
            data-testid="avail-ex-block"
            onClick={addException}
            disabled={addingException}
          >
            {addingException ? (
              <Loader2 className="h-4 w-4 animate-spin" />
            ) : (
              <CalendarOff className="h-4 w-4" />
            )}{" "}
            {ta.block}
          </Button>
        </div>

        <div className="mt-4 space-y-2">
          {exceptions.length === 0 ? (
            <p className="text-sm text-muted-foreground">{ta.noBlocked}</p>
          ) : (
            exceptions.map((ex) => (
              <div
                key={ex.id}
                data-testid="avail-ex-row"
                className="flex items-center justify-between gap-3 rounded-xl border border-border/70 px-3 py-2"
              >
                <div className="min-w-0">
                  <p className="text-sm font-semibold">{String(ex.date).slice(0, 10)}</p>
                  {ex.note ? (
                    <p className="truncate text-xs text-muted-foreground">{ex.note}</p>
                  ) : null}
                </div>
                <Button
                  variant="ghost"
                  size="icon"
                  onClick={() => removeException(ex.id)}
                  aria-label={ta.removeBlocked}
                >
                  <Trash2 className="h-4 w-4" />
                </Button>
              </div>
            ))
          )}
        </div>
      </Card>
    </div>
  );
}
