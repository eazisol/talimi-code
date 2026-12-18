import { Fragment, useEffect, useState } from "react";
import { createFileRoute, Link, notFound } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Separator } from "@/components/ui/separator";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from "@/components/ui/dialog";
import { toast } from "sonner";
import {
  ArrowLeft,
  GraduationCap,
  BookOpen,
  Building2,
  Award,
  Star,
  MessageSquare,
  Video,
  Globe,
  Clock,
  CheckCircle2,
  CalendarX2,
  CalendarDays,
} from "lucide-react";
import { cn } from "@/lib/utils";
import { type Mentor } from "@/lib/mentors";
import { loadMentor, mentorApi, type MentorSlotDay } from "@/lib/mentor-api";
import { reviewsApi, sessionsApi, messagesApi, type ReviewDto } from "@/lib/sessions-api";
import { ApiError, errorMessage } from "@/lib/api";
import { fill, useAppT, weekdayLabel } from "@/lib/i18n-app";
import { dateLocale } from "@/lib/i18n-lang";
import { useI18n } from "@/lib/i18n";
import { languageName, timezoneLabel } from "@/lib/language-names";

export const Route = createFileRoute("/mentors/$id")({
  head: () => ({ meta: [{ title: "Provider Profile — Talimi" }] }),
  loader: async ({ params }) => {
    const mentor = await loadMentor(params.id);
    if (!mentor) throw notFound();
    const [slotDays, reviews] = await Promise.all([
      mentorApi.slots(params.id, 14).catch(() => [] as MentorSlotDay[]),
      reviewsApi.list({ mentor: params.id }).catch(() => [] as ReviewDto[]),
    ]);
    return { mentor, slotDays, reviews, slug: params.id };
  },
  notFoundComponent: NotFoundView,
  component: MentorProfile,
});

const weekdayNames = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];

function NotFoundView() {
  const { t } = useAppT();
  return (
    <AppShell title={t.providerProfile.notFoundTitle} activeLabel="Providers" role="auto">
      <div className="grid place-items-center py-20 text-center">
        <p className="text-muted-foreground">{t.providerProfile.notFoundBody}</p>
        <Button asChild variant="brand" className="mt-4">
          <Link to="/mentors">{t.providerProfile.backToProviders}</Link>
        </Button>
      </div>
    </AppShell>
  );
}

type DayOption = { key: string; weekday: number; label: string; sub: string };

function buildDayOptions(availableWeekdays: number[]): DayOption[] {
  const out: DayOption[] = [];
  const today = new Date();
  for (let i = 0; i < 21 && out.length < 7; i++) {
    const d = new Date(today);
    d.setDate(today.getDate() + i);
    if (!availableWeekdays.includes(d.getDay())) continue;
    out.push({
      key: d.toISOString().slice(0, 10),
      weekday: d.getDay(),
      label: weekdayNames[d.getDay()],
      sub: d.toLocaleDateString(dateLocale(), { month: "short", day: "numeric" }),
    });
  }
  return out;
}

function MentorProfile() {
  const { mentor, slotDays, reviews, slug } = Route.useLoaderData() as {
    mentor: Mentor;
    slotDays: MentorSlotDay[];
    reviews: ReviewDto[];
    slug: string;
  };
  const navigate = Route.useNavigate();
  const { t } = useAppT();
  const { lang } = useI18n();
  const [service, setService] = useState<"chat" | "zoom">("zoom");
  const [open, setOpen] = useState(false);
  const [slot, setSlot] = useState<string>("");
  const [topic, setTopic] = useState("");
  const [booking, setBooking] = useState(false);
  const [availability, setAvailability] = useState<MentorSlotDay[]>(slotDays);

  const liveDays: DayOption[] = availability.map((d) => {
    const date = new Date(`${d.date}T00:00:00`);
    return {
      key: d.date,
      weekday: d.weekday,
      label: weekdayNames[d.weekday],
      sub: date.toLocaleDateString(dateLocale(), { month: "short", day: "numeric" }),
    };
  });
  const dayOptions = liveDays.length ? liveDays : buildDayOptions(mentor.availableWeekdays);
  const [day, setDay] = useState<string>(dayOptions[0]?.key ?? "");

  useEffect(() => {
    if (!day && dayOptions[0]) setDay(dayOptions[0].key);
  }, [day, dayOptions]);

  function timesFor(dayKey: string) {
    const found = availability.find((d) => d.date === dayKey);
    if (found) return found.slots;
    return liveDays.length ? [] : mentor.slots;
  }
  const dayTimes = timesFor(day);

  function openBooking(s: "chat" | "zoom") {
    setService(s);
    if (!slot) setSlot(dayTimes[0] ?? "");
    if (!day) setDay(dayOptions[0]?.key ?? "");
    setOpen(true);
  }

  const price = service === "chat" ? mentor.chatPrice : mentor.zoomPrice;
  const dayLabel = dayOptions.find((d) => d.key === day);

  const gridDays = dayOptions.slice(0, 3);
  const gridTimes = Array.from(new Set(gridDays.flatMap((d) => timesFor(d.key)))).sort();
  function slotState(dayKey: string, time: string): "open" | "none" {
    return timesFor(dayKey).includes(time) ? "open" : "none";
  }

  async function startChat() {
    try {
      const conversation = await messagesApi.start({
        mentor: slug,
        subject: `Question for ${mentor.name}`,
      });
      navigate({ to: "/messages", search: { c: conversation?.id } as never });
    } catch (cause) {
      toast.error(errorMessage(cause, t.providerProfile.chatError));
    }
  }

  async function confirmBooking() {
    setBooking(true);
    try {
      await sessionsApi.book({
        mentor: slug,
        date: day,
        time: slot,
        type: service,
        topic: topic.trim() || undefined,
      });
      toast.success(fill(t.providerProfile.bookingRequested, { name: mentor.name }), {
        description: fill(t.providerProfile.bookingSummary, {
          type: service === "zoom" ? t.providerProfile.videoCall : t.providerProfile.chat,
          day: weekdayLabel(t, dayLabel?.label ?? ""),
          date: dayLabel?.sub ?? "",
          time: mentor.timezone ? `${slot} (${timezoneLabel(mentor.timezone, lang)})` : slot,
          price,
        }),
      });
      setOpen(false);
      setAvailability((prev) =>
        prev.map((d) => (d.date === day ? { ...d, slots: d.slots.filter((t) => t !== slot) } : d)),
      );
      navigate({ to: "/sessions" });
    } catch (cause) {
      // Someone else took the slot first: stop offering it.
      if (cause instanceof ApiError && cause.status === 422) {
        setAvailability((prev) =>
          prev.map((d) =>
            d.date === day ? { ...d, slots: d.slots.filter((x) => x !== slot) } : d,
          ),
        );
        setSlot("");
      }
      toast.error(errorMessage(cause, t.providerProfile.bookError));
    } finally {
      setBooking(false);
    }
  }

  return (
    <AppShell title={t.providerProfile.title} activeLabel="Providers" role="auto">
      <div className="mx-auto max-w-4xl">
        <Link
          to="/mentors"
          className="mb-4 inline-flex items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground"
        >
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {t.providerProfile.backToSearch}
        </Link>

        {/* Header */}
        <Card className="overflow-hidden border-border/70 shadow-soft">
          <div className="h-24 bg-gradient-hero" />
          <div className="px-6 pb-6">
            <div className="-mt-10 flex flex-wrap items-end gap-4">
              <Avatar className="h-20 w-20 border-4 border-background">
                <AvatarFallback
                  className={`${mentor.color} text-2xl font-bold text-primary-foreground`}
                >
                  {mentor.initials}
                </AvatarFallback>
              </Avatar>
              <div className="flex-1">
                <div className="flex flex-wrap items-center gap-2">
                  <h2 className="font-display text-2xl font-bold">{mentor.name}</h2>
                  <Badge variant="secondary">{mentor.profession}</Badge>
                </div>
                <div className="mt-1 flex items-center gap-2 text-sm">
                  <Star className="h-4 w-4 fill-accent text-accent" />
                  <span className="font-semibold">{mentor.rating}</span>
                  <span className="text-muted-foreground">
                    {fill(t.providerProfile.reviewsMeta, {
                      count: mentor.reviews,
                      experience: mentor.experience,
                    })}
                  </span>
                </div>
              </div>
            </div>
            <Separator className="my-5" />
            <div className="grid gap-3 text-sm sm:grid-cols-2">
              {mentor.field && (
                <p className="flex items-center gap-2 text-muted-foreground">
                  <BookOpen className="h-4 w-4" /> {mentor.field}
                </p>
              )}
              {mentor.university && (
                <p className="flex items-center gap-2 text-muted-foreground">
                  <Building2 className="h-4 w-4" /> {mentor.university}
                </p>
              )}
              {mentor.degree && (
                <p className="flex items-center gap-2 text-muted-foreground">
                  <Award className="h-4 w-4" /> {mentor.degree}
                </p>
              )}
              {mentor.languages.length > 0 && (
                <p className="flex items-center gap-2 text-muted-foreground">
                  <Globe className="h-4 w-4" />{" "}
                  {mentor.languages.map((code) => languageName(code, lang)).join(", ")}
                </p>
              )}
            </div>
          </div>
        </Card>

        <div className="mt-6 grid gap-6 lg:grid-cols-3">
          <div className="space-y-6 lg:col-span-2">
            {/* About */}
            <Card className="border-border/70 p-6 shadow-soft">
              <h3 className="font-bold">{t.providerProfile.about}</h3>
              <p className="mt-2 text-sm leading-relaxed text-muted-foreground">{mentor.bio}</p>
              <div className="mt-4 flex flex-wrap gap-1.5">
                {mentor.tags.map((t) => (
                  <Badge key={t} variant="outline">
                    {t}
                  </Badge>
                ))}
              </div>
            </Card>

            {/* Availability overview */}
            <Card className="border-border/70 p-6 shadow-soft">
              <h3 className="font-bold">{t.providerProfile.weeklyAvailability}</h3>
              <div className="mt-4 flex flex-wrap gap-2">
                {weekdayNames.map((d, i) => {
                  const avail = mentor.availableWeekdays.includes(i);
                  return (
                    <div
                      key={d}
                      className={cn(
                        "flex h-16 w-14 flex-col items-center justify-center rounded-xl border text-xs font-medium",
                        avail
                          ? "border-primary bg-secondary text-foreground"
                          : "border-border text-muted-foreground",
                      )}
                    >
                      {weekdayLabel(t, d)}
                      {avail ? (
                        <CheckCircle2 className="mt-1 h-4 w-4 text-success" />
                      ) : (
                        <CalendarX2 className="mt-1 h-4 w-4" />
                      )}
                    </div>
                  );
                })}
              </div>
              <p className="mt-4 flex items-center gap-1.5 text-sm text-muted-foreground">
                <Clock className="h-4 w-4" />{" "}
                {fill(t.providerProfile.typicalTimes, { times: mentor.slots.join(", ") })}
              </p>
            </Card>

            {/* Reviews */}
            <Card className="border-border/70 p-6 shadow-soft">
              <h3 className="font-bold">{t.providerProfile.reviews}</h3>
              <div className="mt-4 space-y-4">
                {reviews.map((r) => (
                  <div
                    key={r.id}
                    className="border-b border-border/70 pb-4 last:border-0 last:pb-0"
                  >
                    <div className="flex items-center gap-1 text-accent">
                      {Array.from({ length: r.rating }).map((_, i) => (
                        <Star key={i} className="h-4 w-4 fill-current" />
                      ))}
                    </div>
                    {r.comment && <p className="mt-2 text-sm">{r.comment}</p>}
                    <p className="mt-1 text-xs font-medium text-muted-foreground">
                      — {r.student?.name ?? t.providerProfile.studentFallback}
                    </p>
                  </div>
                ))}
                {reviews.length === 0 && (
                  <p className="text-sm text-muted-foreground">{t.providerProfile.noReviews}</p>
                )}
              </div>
            </Card>
          </div>

          {/* Booking rail */}
          <div className="space-y-4">
            <Card className="border-border/70 p-5 shadow-soft">
              <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h3 className="font-display text-xl font-bold">{t.providerProfile.bookSession}</h3>
                <p className="font-display text-2xl font-bold">
                  ${mentor.zoomPrice}
                  <span className="text-sm font-normal text-muted-foreground">
                    {t.providerProfile.per30}
                  </span>
                </p>
              </div>
              {mentor.timezone && (
                <p className="mt-1 text-sm text-muted-foreground" data-testid="booking-timezone">
                  {fill(t.mentorB5.booking.timezone, { tz: timezoneLabel(mentor.timezone, lang) })}
                </p>
              )}

              <div className="mt-4 max-h-80 overflow-auto">
                <div
                  className="grid min-w-[260px] gap-2"
                  style={{ gridTemplateColumns: `auto repeat(${gridDays.length}, minmax(0, 1fr))` }}
                >
                  <div />
                  {gridDays.map((d) => (
                    <div
                      key={d.key}
                      className="text-center text-sm font-medium text-muted-foreground"
                    >
                      {weekdayLabel(t, d.label)}
                      <span className="block text-xs font-normal">{d.sub}</span>
                    </div>
                  ))}
                  {gridTimes.map((time) => (
                    <Fragment key={time}>
                      <div className="flex items-center pe-2 text-sm text-muted-foreground">
                        {time}
                      </div>
                      {gridDays.map((d) => {
                        const state = slotState(d.key, time);
                        const selected = day === d.key && slot === time && state === "open";
                        return (
                          <button
                            key={d.key + time}
                            type="button"
                            disabled={state !== "open"}
                            onClick={() => {
                              setDay(d.key);
                              setSlot(time);
                              setService("zoom");
                            }}
                            className={cn(
                              "rounded-xl border px-2 py-3 text-sm font-semibold transition-colors",
                              state === "open" &&
                                !selected &&
                                "border-primary/40 bg-primary/5 text-primary hover:bg-primary/10",
                              selected && "border-primary bg-primary text-primary-foreground",
                              state === "none" &&
                                "border-border/60 bg-background text-muted-foreground/50",
                            )}
                          >
                            {state === "open" ? t.providerProfile.open : "—"}
                          </button>
                        );
                      })}
                    </Fragment>
                  ))}
                </div>
              </div>

              <Button
                variant="hero"
                size="lg"
                className="mt-4 w-full"
                onClick={() => openBooking("zoom")}
              >
                {t.providerProfile.pickSlot}
              </Button>
              <Button
                variant="ghost"
                size="sm"
                className="mt-1 w-full text-primary"
                onClick={startChat}
              >
                <MessageSquare className="h-4 w-4" />{" "}
                {fill(t.providerProfile.askFirst, {
                  name: mentor.name.split(" ")[0] || mentor.name,
                })}
              </Button>
              <p className="mt-2 text-center text-xs text-muted-foreground">
                {fill(t.providerProfile.chatQuestion, { price: mentor.chatPrice })}
              </p>
            </Card>
          </div>
        </div>
      </div>

      {/* Booking dialog */}
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent className="max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle className="flex items-center gap-2">
              <CalendarDays className="h-5 w-5 text-primary" />{" "}
              {fill(t.providerProfile.bookWith, { name: mentor.name })}
            </DialogTitle>
            <DialogDescription>
              {mentor.profession} · {mentor.field}
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4">
            <div>
              <p className="mb-2 text-sm font-medium">{t.providerProfile.sessionType}</p>
              <div className="grid grid-cols-2 gap-2">
                <button
                  onClick={() => setService("chat")}
                  className={cn(
                    "flex items-center gap-2 rounded-lg border p-3 text-sm transition-colors",
                    service === "chat"
                      ? "border-primary bg-primary/10 text-primary"
                      : "border-border hover:border-primary/50",
                  )}
                >
                  <MessageSquare className="h-4 w-4" />{" "}
                  {fill(t.providerProfile.chatPrice, { price: mentor.chatPrice })}
                </button>
                <button
                  onClick={() => setService("zoom")}
                  className={cn(
                    "flex items-center gap-2 rounded-lg border p-3 text-sm transition-colors",
                    service === "zoom"
                      ? "border-primary bg-primary/10 text-primary"
                      : "border-border hover:border-primary/50",
                  )}
                >
                  <Video className="h-4 w-4" />{" "}
                  {fill(t.providerProfile.zoomPrice, { price: mentor.zoomPrice })}
                </button>
              </div>
            </div>

            <div>
              <p className="mb-2 text-sm font-medium">{t.providerProfile.chooseDay}</p>
              <div className="flex flex-wrap gap-2">
                {dayOptions.map((d) => (
                  <button
                    key={d.key}
                    onClick={() => {
                      setDay(d.key);
                      // Keep the chosen time only if this day offers it; otherwise the
                      // confirm button would submit a slot that is not open (422).
                      const times = timesFor(d.key);
                      if (!times.includes(slot)) setSlot(times[0] ?? "");
                    }}
                    className={cn(
                      "flex min-w-[64px] flex-col items-center rounded-lg border px-3 py-2 text-xs font-medium transition-colors",
                      day === d.key
                        ? "border-primary bg-primary text-primary-foreground"
                        : "border-border text-muted-foreground hover:border-primary/50",
                    )}
                  >
                    <span className="text-[11px] uppercase tracking-wide">
                      {weekdayLabel(t, d.label)}
                    </span>
                    <span className="mt-0.5 text-sm font-semibold">{d.sub}</span>
                  </button>
                ))}
              </div>
            </div>

            <div>
              <p className="mb-2 text-sm font-medium">{t.providerProfile.chooseTime}</p>
              {mentor.timezone && (
                <p
                  className="mb-2 text-xs text-muted-foreground"
                  data-testid="booking-dialog-timezone"
                >
                  {fill(t.mentorB5.booking.timezone, { tz: timezoneLabel(mentor.timezone, lang) })}
                </p>
              )}
              <div className="flex flex-wrap gap-2">
                {dayTimes.map((s) => (
                  <button
                    key={s}
                    onClick={() => setSlot(s)}
                    className={cn(
                      "flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-medium transition-colors",
                      slot === s
                        ? "border-primary bg-primary text-primary-foreground"
                        : "border-border text-muted-foreground hover:border-primary/50",
                    )}
                  >
                    <Clock className="h-3 w-3" /> {s}
                  </button>
                ))}
                {dayTimes.length === 0 && (
                  <p className="text-sm text-muted-foreground">{t.providerProfile.noOpenTimes}</p>
                )}
              </div>
            </div>

            <div>
              <p className="mb-2 text-sm font-medium">{t.providerProfile.topicLabel}</p>
              <input
                value={topic}
                onChange={(e) => setTopic(e.target.value)}
                placeholder={t.providerProfile.topicPlaceholder}
                className="w-full rounded-lg border border-border bg-background px-3 py-2 text-sm outline-none focus:border-primary"
              />
            </div>

            <div className="flex items-center justify-between rounded-lg bg-secondary/50 p-3 text-sm">
              <span className="text-muted-foreground">{t.providerProfile.total}</span>
              <span className="font-display text-lg font-bold">${price}</span>
            </div>
          </div>

          <DialogFooter>
            <Button variant="outline" onClick={() => setOpen(false)}>
              {t.providerProfile.cancel}
            </Button>
            <Button
              variant="hero"
              onClick={confirmBooking}
              disabled={!slot || !day || booking || !dayTimes.includes(slot)}
            >
              <CheckCircle2 className="h-4 w-4" /> {t.providerProfile.confirmBooking}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </AppShell>
  );
}
