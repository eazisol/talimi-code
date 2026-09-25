import { useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { Switch } from "@/components/ui/switch";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Separator } from "@/components/ui/separator";
import { Save, MessageSquare, Video } from "lucide-react";
import { AvailabilityEditor } from "@/components/mentor/AvailabilityEditor";
import { useAppT, weekdayLabel } from "@/lib/i18n-app";

export const Route = createFileRoute("/mentor/settings")({
  head: () => ({
    meta: [
      { title: "Settings — Provider — Talimi" },
      {
        name: "description",
        content: "Edit your mentor profile, services, pricing, availability and notifications.",
      },
    ],
  }),
  component: MentorSettings,
});

const weekdays = ["Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"];

function MentorSettings() {
  const { t } = useAppT();
  const [availDays, setAvailDays] = useState<number[]>([1, 2, 3, 4]);
  const [acceptChat, setAcceptChat] = useState(true);
  const [acceptZoom, setAcceptZoom] = useState(true);
  const [emailNotif, setEmailNotif] = useState(true);
  const [pushNotif, setPushNotif] = useState(false);

  function toggleDay(i: number) {
    setAvailDays((d) => (d.includes(i) ? d.filter((x) => x !== i) : [...d, i].sort()));
  }

  return (
    <AppShell
      title={t.mentorSettings.pageTitle}
      role="mentor"
      activeLabel="Settings"
      action={
        <Button variant="hero" size="sm" className="gap-1.5">
          <Save className="h-4 w-4" />{" "}
          <span className="hidden sm:inline">{t.mentorSettings.saveChanges}</span>
        </Button>
      }
    >
      <div className="mx-auto max-w-3xl space-y-6">
        {/* Profile */}
        <Card className="border-border/70 p-6 shadow-soft">
          <h3 className="mb-4 text-lg font-bold">{t.mentorSettings.profile}</h3>
          <div className="mb-5 flex items-center gap-4">
            <Avatar className="h-16 w-16">
              <AvatarFallback className="bg-chart-1 text-lg font-bold text-primary-foreground">
                SC
              </AvatarFallback>
            </Avatar>
            <Button variant="outline" size="sm">
              {t.mentorSettings.changePhoto}
            </Button>
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Field label={t.mentorSettings.fullName} defaultValue="Dr. Sarah Chen" />
            <Field label={t.mentorSettings.profession} defaultValue="Psychologist · Mentor" />
            <Field label={t.mentorSettings.fieldOfStudy} defaultValue="Computer Science" />
            <Field label={t.mentorSettings.university} defaultValue="MIT" />
            <Field label={t.mentorSettings.degree} defaultValue="PhD" />
            <Field label={t.mentorSettings.location} defaultValue="Cambridge, MA" />
            <Field label={t.mentorSettings.languages} defaultValue="English, Mandarin" />
            <Field label={t.mentorSettings.email} type="email" defaultValue="sarah.chen@mit.edu" />
          </div>
          <div className="mt-4 grid gap-1.5">
            <Label>{t.mentorSettings.bio}</Label>
            <Textarea
              className="min-h-28"
              defaultValue="Researcher and educator helping students master algorithms and machine learning from the ground up."
            />
          </div>
        </Card>

        {/* Services & pricing */}
        <Card className="border-border/70 p-6 shadow-soft">
          <h3 className="mb-4 text-lg font-bold">{t.mentorSettings.servicesPricing}</h3>
          <div className="space-y-4">
            <div className="flex items-center justify-between gap-4 rounded-xl border border-border/70 p-4">
              <div className="flex items-center gap-3">
                <MessageSquare className="h-5 w-5 text-primary" />
                <div>
                  <p className="font-medium">{t.mentorSettings.chatQuestion}</p>
                  <p className="text-xs text-muted-foreground">{t.mentorSettings.chatHint}</p>
                </div>
              </div>
              <div className="flex items-center gap-3">
                <div className="relative w-28">
                  <span className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground">
                    $
                  </span>
                  <Input className="pl-7" type="number" defaultValue={8} disabled={!acceptChat} />
                </div>
                <Switch checked={acceptChat} onCheckedChange={setAcceptChat} />
              </div>
            </div>
            <div className="flex items-center justify-between gap-4 rounded-xl border border-border/70 p-4">
              <div className="flex items-center gap-3">
                <Video className="h-5 w-5 text-primary" />
                <div>
                  <p className="font-medium">{t.mentorSettings.zoomCall}</p>
                  <p className="text-xs text-muted-foreground">{t.mentorSettings.zoomHint}</p>
                </div>
              </div>
              <div className="flex items-center gap-3">
                <div className="relative w-28">
                  <span className="absolute left-3 top-1/2 -translate-y-1/2 text-muted-foreground">
                    $
                  </span>
                  <Input className="pl-7" type="number" defaultValue={25} disabled={!acceptZoom} />
                </div>
                <Switch checked={acceptZoom} onCheckedChange={setAcceptZoom} />
              </div>
            </div>
          </div>
        </Card>

        {/* Availability */}
        <Card className="border-border/70 p-6 shadow-soft">
          <h3 className="mb-1 text-lg font-bold">{t.mentorSettings.availableDays}</h3>
          <p className="mb-4 text-sm text-muted-foreground">{t.mentorSettings.availableDaysHint}</p>
          <div className="flex flex-wrap gap-2">
            {weekdays.map((d, i) => (
              <button
                key={d}
                onClick={() => toggleDay(i)}
                className={`rounded-xl border px-4 py-2 text-sm font-medium transition-colors ${
                  availDays.includes(i)
                    ? "border-primary bg-primary text-primary-foreground"
                    : "border-border/70 text-muted-foreground hover:bg-secondary"
                }`}
              >
                {weekdayLabel(t, d)}
              </button>
            ))}
          </div>
        </Card>

        <AvailabilityEditor />

        {/* Notifications */}
        <Card className="border-border/70 p-6 shadow-soft">
          <h3 className="mb-4 text-lg font-bold">{t.mentorSettings.notifications}</h3>
          <div className="space-y-4">
            <ToggleRow
              label={t.mentorSettings.emailNotifications}
              desc={t.mentorSettings.emailNotificationsDesc}
              checked={emailNotif}
              onChange={setEmailNotif}
            />
            <Separator />
            <ToggleRow
              label={t.mentorSettings.pushNotifications}
              desc={t.mentorSettings.pushNotificationsDesc}
              checked={pushNotif}
              onChange={setPushNotif}
            />
          </div>
        </Card>

        <div className="flex justify-end">
          <Button variant="hero" className="gap-1.5">
            <Save className="h-4 w-4" /> {t.mentorSettings.saveChanges}
          </Button>
        </div>
      </div>
    </AppShell>
  );
}

function Field({
  label,
  defaultValue,
  type = "text",
}: {
  label: string;
  defaultValue?: string;
  type?: string;
}) {
  return (
    <div className="grid gap-1.5">
      <Label>{label}</Label>
      <Input type={type} defaultValue={defaultValue} />
    </div>
  );
}

function ToggleRow({
  label,
  desc,
  checked,
  onChange,
}: {
  label: string;
  desc: string;
  checked: boolean;
  onChange: (v: boolean) => void;
}) {
  return (
    <div className="flex items-center justify-between gap-4">
      <div>
        <p className="font-medium">{label}</p>
        <p className="text-sm text-muted-foreground">{desc}</p>
      </div>
      <Switch checked={checked} onCheckedChange={onChange} />
    </div>
  );
}
