import { useEffect, useState } from "react";
import { Loader2, Trash2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from "@/components/ui/dialog";
import { useAppT } from "@/lib/i18n-app";
import type { CalendarEventInput, CalendarItem } from "@/lib/google-api";
import { formatZoned, zonedDateString, zonedTimeString, zonedToInstant } from "@/lib/timezone";

/**
 * `YYYY-MM-DD` and `HH:mm` for an instant, on the Jerusalem clock. The calendar
 * is drawn in Israel time, so the form has to agree with it — otherwise an
 * event typed as 14:00 would land somewhere else on the grid.
 */
function localParts(date: Date) {
  return { date: zonedDateString(date), time: zonedTimeString(date) };
}

/** Jerusalem date + time back to the instant the API stores. */
function toIso(date: string, time: string) {
  return zonedToInstant(date, time)?.toISOString() ?? null;
}

/**
 * An all-day event is a Jerusalem calendar day: stored as that day's midnight
 * and 23:59:59 on the Jerusalem clock, converted to UTC instants. The server
 * reads Google's all-day dates the same way, so the two never disagree.
 */
function allDayRange(date: string) {
  return {
    start: zonedToInstant(date, "00:00")?.toISOString() ?? null,
    end: zonedToInstant(date, "23:59:59")?.toISOString() ?? null,
  };
}

export type CalendarEventDraft = { id?: number } & Partial<CalendarEventInput>;

/**
 * Create or edit one of the student's own calendar entries. Times are entered
 * and shown in their local timezone; the API stores the resulting instant.
 */
export function CalendarEventDialog({
  open,
  onOpenChange,
  editing,
  initialStart,
  saving,
  onSave,
}: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** The item being edited, or null to create a new one. */
  editing?: CalendarItem | null;
  /** ISO instant to start a new event at, e.g. the calendar cell that was clicked. */
  initialStart?: string | null;
  saving: boolean;
  onSave: (input: CalendarEventInput, id?: number) => void;
}) {
  const { t } = useAppT();
  const [title, setTitle] = useState("");
  const [allDay, setAllDay] = useState(false);
  const [date, setDate] = useState("");
  const [start, setStart] = useState("09:00");
  const [end, setEnd] = useState("10:00");
  const [location, setLocation] = useState("");
  const [notes, setNotes] = useState("");
  const [error, setError] = useState("");

  // Reset the form each time the dialog opens, from the edited item or from now.
  useEffect(() => {
    if (!open) return;
    setError("");

    if (editing) {
      const from = new Date(editing.starts_at);
      const to = new Date(editing.ends_at);
      setTitle(editing.title);
      setAllDay(editing.is_all_day);
      setDate(zonedDateString(from));
      setStart(localParts(from).time);
      setEnd(localParts(to).time);
      setLocation(editing.location ?? "");
      setNotes(editing.description ?? "");
      return;
    }

    // Either the slot the student clicked, or the next full hour.
    let next: Date;
    if (initialStart) {
      next = new Date(initialStart);
    } else {
      next = new Date();
      next.setHours(next.getHours() + 1, 0, 0, 0);
    }

    setTitle("");
    setAllDay(false);
    setDate(localParts(next).date);
    setStart(localParts(next).time);
    setEnd(localParts(new Date(next.getTime() + 60 * 60_000)).time);
    setLocation("");
    setNotes("");
  }, [open, editing, initialStart]);

  function submit() {
    const range = allDayRange(date);
    const startIso = allDay ? range.start : toIso(date, start);
    const endIso = allDay ? range.end : toIso(date, end);

    if (!title.trim() || !startIso || !endIso) return;
    if (new Date(endIso) < new Date(startIso)) {
      setError(t.calendar.endBeforeStart);
      return;
    }

    onSave(
      {
        title: title.trim(),
        starts_at: startIso,
        ends_at: endIso,
        is_all_day: allDay,
        location: location.trim() || null,
        description: notes.trim() || null,
      },
      editing?.event_id,
    );
  }

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => {
        if (!saving) onOpenChange(next);
      }}
    >
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-md">
        <DialogHeader>
          <DialogTitle>
            {editing ? t.calendar.editEventTitle : t.calendar.newEventTitle}
          </DialogTitle>
          <DialogDescription>{t.calendar.newEventBody}</DialogDescription>
        </DialogHeader>

        <form
          className="space-y-4"
          onSubmit={(event) => {
            event.preventDefault();
            submit();
          }}
        >
          <div className="space-y-1.5">
            <Label htmlFor="event-title">{t.calendar.eventTitleLabel}</Label>
            <Input
              id="event-title"
              required
              autoFocus
              maxLength={255}
              value={title}
              onChange={(event) => setTitle(event.target.value)}
              placeholder={t.calendar.eventTitlePlaceholder}
            />
          </div>

          <div className="flex items-center justify-between rounded-xl border border-border/70 p-3">
            <Label htmlFor="event-all-day" className="cursor-pointer">
              {t.calendar.allDay}
            </Label>
            <Switch id="event-all-day" checked={allDay} onCheckedChange={setAllDay} />
          </div>

          <div className="grid gap-3 sm:grid-cols-3">
            <div className="space-y-1.5 sm:col-span-3">
              <Label htmlFor="event-date">{t.calendar.eventDate}</Label>
              <Input
                id="event-date"
                type="date"
                required
                value={date}
                onChange={(event) => setDate(event.target.value)}
              />
            </div>
            {!allDay && (
              <>
                <div className="space-y-1.5">
                  <Label htmlFor="event-start">{t.calendar.eventStart}</Label>
                  <Input
                    id="event-start"
                    type="time"
                    required
                    value={start}
                    onChange={(event) => setStart(event.target.value)}
                  />
                </div>
                <div className="space-y-1.5">
                  <Label htmlFor="event-end">{t.calendar.eventEnd}</Label>
                  <Input
                    id="event-end"
                    type="time"
                    required
                    value={end}
                    onChange={(event) => setEnd(event.target.value)}
                  />
                </div>
              </>
            )}
          </div>

          <div className="space-y-1.5">
            <Label htmlFor="event-location">{t.calendar.eventLocation}</Label>
            <Input
              id="event-location"
              maxLength={255}
              value={location}
              onChange={(event) => setLocation(event.target.value)}
              placeholder={t.calendar.optional}
            />
          </div>

          <div className="space-y-1.5">
            <Label htmlFor="event-notes">{t.calendar.eventNotes}</Label>
            <Textarea
              id="event-notes"
              rows={3}
              maxLength={2000}
              value={notes}
              onChange={(event) => setNotes(event.target.value)}
              placeholder={t.calendar.optional}
            />
          </div>

          {error && (
            <p role="alert" className="text-sm text-destructive">
              {error}
            </p>
          )}

          <DialogFooter>
            <Button
              type="button"
              variant="outline"
              disabled={saving}
              onClick={() => onOpenChange(false)}
            >
              {t.calendar.cancel}
            </Button>
            <Button type="submit" variant="brand" disabled={saving || !title.trim() || !date}>
              {saving ? <Loader2 className="h-4 w-4 animate-spin" /> : null}
              {saving ? t.calendar.savingEvent : t.calendar.saveEvent}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

/** Read-only view of an event the student added, with edit and delete. */
export function CalendarEventDetails({
  item,
  onOpenChange,
  onEdit,
  onDelete,
  deleting,
}: {
  item: CalendarItem | null;
  onOpenChange: (open: boolean) => void;
  onEdit: () => void;
  onDelete: () => void;
  deleting: boolean;
}) {
  const { t } = useAppT();
  const when = item
    ? item.is_all_day
      ? formatZoned(new Date(item.starts_at), { dateStyle: "full" })
      : `${formatZoned(new Date(item.starts_at), { dateStyle: "medium", timeStyle: "short" })} – ${formatZoned(new Date(item.ends_at), { timeStyle: "short" })}`
    : "";

  return (
    <Dialog
      open={item !== null}
      onOpenChange={(open) => {
        if (!deleting) onOpenChange(open);
      }}
    >
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{item?.title}</DialogTitle>
          <DialogDescription>{when}</DialogDescription>
        </DialogHeader>

        {item?.location && <p className="text-sm">{item.location}</p>}
        {item?.description && (
          <p className="whitespace-pre-wrap text-sm text-muted-foreground">{item.description}</p>
        )}
        <p className="text-xs text-muted-foreground">
          {item?.synced_to_google ? t.calendar.onGoogle : t.calendar.notOnGoogle}
        </p>

        <DialogFooter className="gap-2">
          <Button variant="outline" disabled={deleting} onClick={() => onOpenChange(false)}>
            {t.calendar.close}
          </Button>
          <Button variant="outline" disabled={deleting} onClick={onEdit} data-testid="event-edit">
            {t.calendar.editEventTitle}
          </Button>
          <Button
            variant="destructive"
            disabled={deleting}
            onClick={onDelete}
            className="gap-1.5"
            data-testid="event-delete"
          >
            {deleting ? (
              <Loader2 className="h-4 w-4 animate-spin" />
            ) : (
              <Trash2 className="h-4 w-4" />
            )}
            {t.calendar.deleteEvent}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
