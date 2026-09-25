import { useEffect, useState } from "react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Plus, Trash2, Save, Loader2, CalendarOff } from "lucide-react";
import { toast } from "sonner";
import { mentorApi, type AvailabilityException } from "@/lib/mentor-api";

const WEEKDAYS = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];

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

const DEFAULT_RULES: Rule[] = [
  { weekday: 1, start_time: "09:00", end_time: "12:00", slot_minutes: 30 },
  { weekday: 3, start_time: "14:00", end_time: "17:00", slot_minutes: 30 },
];

function today() {
  return new Date().toISOString().slice(0, 10);
}

export function AvailabilityEditor() {
  const [rules, setRules] = useState<Rule[]>(DEFAULT_RULES);
  const [exceptions, setExceptions] = useState<AvailabilityException[]>([]);
  const [timezone, setTimezone] = useState<string>("");
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [savingTz, setSavingTz] = useState(false);
  const [newException, setNewException] = useState({ date: today(), note: "" });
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
          if (list.length) {
            setRules(
              list.map((r) => ({
                weekday: r.weekday,
                start_time: String(r.start_time).slice(0, 5),
                end_time: String(r.end_time).slice(0, 5),
                slot_minutes: r.slot_minutes ?? 30,
              })),
            );
          }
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
      toast.success("Availability saved");
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Could not save availability");
    } finally {
      setSaving(false);
    }
  }

  async function saveTimezone(tz: string) {
    setTimezone(tz);
    setSavingTz(true);
    try {
      await mentorApi.updateMyProfile({ timezone: tz });
      toast.success("Timezone updated");
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Could not update timezone");
    } finally {
      setSavingTz(false);
    }
  }

  async function addException() {
    if (!newException.date) {
      toast.error("Pick a date to block");
      return;
    }
    setAddingException(true);
    try {
      const res = await mentorApi.addAvailabilityException({
        date: newException.date,
        is_blocked: true,
        note: newException.note || null,
      });
      const created = (res as { data?: AvailabilityException })?.data;
      setExceptions((prev) => {
        const next = created ? [...prev.filter((e) => e.id !== created.id), created] : prev;
        return next.sort((a, b) => a.date.localeCompare(b.date));
      });
      setNewException({ date: today(), note: "" });
      toast.success("Date blocked");
    } catch (error) {
      toast.error(error instanceof Error ? error.message : "Could not block that date");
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
      toast.error(error instanceof Error ? error.message : "Could not remove that date");
    }
  }

  return (
    <div className="space-y-6">
      <Card className="border-border/70 p-6 shadow-soft">
        <div className="mb-1 flex items-center justify-between gap-3">
          <h3 className="text-lg font-bold">Weekly availability</h3>
          <Button
            size="sm"
            variant="hero"
            className="gap-1.5"
            onClick={save}
            disabled={saving || loading}
          >
            {saving ? <Loader2 className="h-4 w-4 animate-spin" /> : <Save className="h-4 w-4" />}{" "}
            Save
          </Button>
        </div>
        <p className="mb-4 text-sm text-muted-foreground">
          Students can only book inside these windows. Slots are generated in your timezone.
        </p>

        <div className="mb-5 grid max-w-sm gap-1.5">
          <Label className="text-xs">Timezone</Label>
          <select
            className="h-10 rounded-md border border-input bg-background px-3 text-sm"
            value={timezone}
            disabled={loading || savingTz}
            onChange={(e) => saveTimezone(e.target.value)}
          >
            {(TIMEZONES.includes(timezone) || !timezone ? TIMEZONES : [timezone, ...TIMEZONES]).map(
              (tz) => (
                <option key={tz} value={tz}>
                  {tz.replace(/_/g, " ")}
                </option>
              ),
            )}
          </select>
        </div>

        <div className="space-y-3">
          {rules.map((rule, i) => (
            <div
              key={i}
              className="grid items-end gap-3 rounded-xl border border-border/70 p-3 sm:grid-cols-[1fr_1fr_1fr_1fr_auto]"
            >
              <div className="grid gap-1.5">
                <Label className="text-xs">Day</Label>
                <select
                  className="h-10 rounded-md border border-input bg-background px-3 text-sm"
                  value={rule.weekday}
                  onChange={(e) => update(i, { weekday: Number(e.target.value) })}
                >
                  {WEEKDAYS.map((d, idx) => (
                    <option key={d} value={idx}>
                      {d}
                    </option>
                  ))}
                </select>
              </div>
              <div className="grid gap-1.5">
                <Label className="text-xs">From</Label>
                <Input
                  type="time"
                  value={rule.start_time}
                  onChange={(e) => update(i, { start_time: e.target.value })}
                />
              </div>
              <div className="grid gap-1.5">
                <Label className="text-xs">To</Label>
                <Input
                  type="time"
                  value={rule.end_time}
                  onChange={(e) => update(i, { end_time: e.target.value })}
                />
              </div>
              <div className="grid gap-1.5">
                <Label className="text-xs">Slot (min)</Label>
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
                aria-label="Remove window"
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
          onClick={() =>
            setRules((prev) => [
              ...prev,
              { weekday: 2, start_time: "10:00", end_time: "13:00", slot_minutes: 30 },
            ])
          }
        >
          <Plus className="h-4 w-4" /> Add window
        </Button>
      </Card>

      <Card className="border-border/70 p-6 shadow-soft">
        <h3 className="mb-1 text-lg font-bold">Days off</h3>
        <p className="mb-4 text-sm text-muted-foreground">
          Block one-off dates (vacation, exams). Students won't see any slot on these days.
        </p>

        <div className="grid items-end gap-3 sm:grid-cols-[180px_1fr_auto]">
          <div className="grid gap-1.5">
            <Label className="text-xs">Date</Label>
            <Input
              type="date"
              min={today()}
              value={newException.date}
              onChange={(e) => setNewException((p) => ({ ...p, date: e.target.value }))}
            />
          </div>
          <div className="grid gap-1.5">
            <Label className="text-xs">Note (optional)</Label>
            <Input
              placeholder="Vacation"
              value={newException.note}
              onChange={(e) => setNewException((p) => ({ ...p, note: e.target.value }))}
            />
          </div>
          <Button
            variant="outline"
            className="gap-1.5"
            onClick={addException}
            disabled={addingException}
          >
            {addingException ? (
              <Loader2 className="h-4 w-4 animate-spin" />
            ) : (
              <CalendarOff className="h-4 w-4" />
            )}{" "}
            Block
          </Button>
        </div>

        <div className="mt-4 space-y-2">
          {exceptions.length === 0 ? (
            <p className="text-sm text-muted-foreground">No blocked dates yet.</p>
          ) : (
            exceptions.map((ex) => (
              <div
                key={ex.id}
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
                  aria-label="Remove blocked date"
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
