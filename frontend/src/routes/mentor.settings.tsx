import { LanguageSelect } from "@/components/ui/language-select";
import { SubjectPicker } from "@/components/subjects/SubjectPicker";
import { useEffect, useRef, useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { Switch } from "@/components/ui/switch";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Separator } from "@/components/ui/separator";
import { Save, MessageSquare, Video, Loader2, Upload, FileCheck2 } from "lucide-react";
import { toast } from "sonner";
import { AvailabilityEditor } from "@/components/mentor/AvailabilityEditor";
import { SensitivePreferenceCard } from "@/components/mentor/SensitivePreferenceCard";
import { mentorApi, type MentorDto } from "@/lib/mentor-api";
import { errorMessage } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { ShowEmailSetting } from "@/components/app/ShowEmailSetting";
import { UsernameSetting } from "@/components/app/UsernameSetting";
import { useAppT } from "@/lib/i18n-app";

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

const MAX_CERT_BYTES = 10 * 1024 * 1024;
const CERT_EXT = /\.(pdf|jpe?g|png)$/i;

type FormState = {
  profession: string;
  field: string;
  university: string;
  degree: string;
  languages: string;
  tags: string;
  experience: string;
  bio: string;
  chatPrice: string;
  zoomPrice: string;
  listed: boolean;
};

function toForm(p: MentorDto): FormState {
  return {
    profession: p.profession ?? "",
    field: p.field ?? "",
    university: p.university ?? "",
    degree: p.degree ?? "",
    languages: (p.languages ?? []).join(", "),
    tags: (p.tags ?? []).join(", "),
    experience: p.experience ?? "",
    bio: p.bio ?? "",
    chatPrice: String(p.chat_price ?? 0),
    zoomPrice: String(p.zoom_price ?? 0),
    listed: !!p.is_listed,
  };
}

function splitList(value: string) {
  return value
    .split(/[,،;]/)
    .map((x) => x.trim())
    .filter(Boolean);
}

function MentorSettings() {
  const { t } = useAppT();
  const tm = t.mentorB4;
  const auth = useAuth();
  const queryClient = useQueryClient();
  const [acceptChat, setAcceptChat] = useState(true);
  const [acceptZoom, setAcceptZoom] = useState(true);
  const [emailNotif, setEmailNotif] = useState(true);
  const [pushNotif, setPushNotif] = useState(false);
  const [form, setForm] = useState<FormState | null>(null);
  const [saving, setSaving] = useState(false);
  const [uploading, setUploading] = useState(false);
  const fileRef = useRef<HTMLInputElement>(null);

  const {
    data: profile,
    isLoading,
    isError,
  } = useQuery({
    queryKey: ["mentor", "my-profile"],
    queryFn: () => mentorApi.myProfile(),
  });

  useEffect(() => {
    if (profile && form === null) setForm(toForm(profile));
  }, [profile, form]);

  function set<K extends keyof FormState>(key: K, value: FormState[K]) {
    setForm((f) => (f ? { ...f, [key]: value } : f));
  }

  /** Everything that shows a mentor (directory, public profile, shell status) refetches. */
  async function afterChange(next: MentorDto) {
    queryClient.setQueryData(["mentor", "my-profile"], next);
    await queryClient.invalidateQueries({ queryKey: ["mentors"] });
    await auth.refresh();
  }

  async function save() {
    if (!form || !profile) return;
    setSaving(true);
    try {
      const wasRejected = profile.verification_status === "rejected";
      const body: Record<string, unknown> = {
        profession: form.profession.trim() || null,
        field: form.field.trim() || null,
        university: form.university.trim() || null,
        degree: form.degree.trim() || null,
        experience: form.experience.trim() || null,
        bio: form.bio.trim() || null,
        languages: splitList(form.languages),
        tags: splitList(form.tags),
        chat_price: Number(form.chatPrice) || 0,
        zoom_price: Number(form.zoomPrice) || 0,
      };
      if (profile.verification_status === "approved") body.is_listed = form.listed;
      const next = await mentorApi.updateMyProfile(body);
      setForm(toForm(next));
      await afterChange(next);
      toast.success(wasRejected ? tm.savedResubmitted : tm.saved);
    } catch (cause) {
      toast.error(errorMessage(cause, tm.saveFailed));
    } finally {
      setSaving(false);
    }
  }

  async function onCertificate(file: File | undefined) {
    if (!file) return;
    if (fileRef.current) fileRef.current.value = "";
    if (!CERT_EXT.test(file.name)) {
      toast.error(tm.certBadType);
      return;
    }
    if (file.size > MAX_CERT_BYTES) {
      toast.error(tm.certTooBig);
      return;
    }
    setUploading(true);
    try {
      const body = new FormData();
      body.append("certificate", file);
      await mentorApi.uploadCertificate(body);
      const next = await mentorApi.myProfile();
      await afterChange(next);
      toast.success(tm.certUploaded);
    } catch (cause) {
      toast.error(errorMessage(cause, tm.certFailed));
    } finally {
      setUploading(false);
    }
  }

  const approved = profile?.verification_status === "approved";
  const statusLabel =
    profile?.verification_status === "approved"
      ? tm.statusApproved
      : profile?.verification_status === "rejected"
        ? tm.statusRejected
        : tm.statusPending;

  return (
    <AppShell
      title={t.mentorSettings.pageTitle}
      role="mentor"
      activeLabel="Settings"
      action={
        <Button
          variant="hero"
          size="sm"
          className="gap-1.5"
          onClick={save}
          disabled={saving || !form}
        >
          <Save className="h-4 w-4" />{" "}
          <span className="hidden sm:inline">{t.mentorSettings.saveChanges}</span>
        </Button>
      }
    >
      <div className="mx-auto max-w-3xl space-y-6">
        {isLoading && (
          <p className="flex items-center gap-2 text-muted-foreground">
            <Loader2 className="h-4 w-4 animate-spin" /> {tm.loadingProfile}
          </p>
        )}
        {isError && (
          <Card className="border-border/70 p-6 text-muted-foreground shadow-soft">
            {tm.loadProfileFailed}
          </Card>
        )}

        {profile && form && (
          <>
            {/* Profile */}
            <Card className="border-border/70 p-6 shadow-soft" data-testid="mentor-profile-form">
              <div className="mb-4 flex flex-wrap items-center gap-2">
                <h3 className="text-lg font-bold">{t.mentorSettings.profile}</h3>
                <Badge
                  variant={approved ? "secondary" : "outline"}
                  data-testid="mentor-status-badge"
                  data-status={profile.verification_status}
                >
                  {statusLabel}
                </Badge>
              </div>
              {profile.verification_status === "rejected" && (
                <div
                  role="alert"
                  className="mb-4 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-sm"
                >
                  <p className="font-semibold text-destructive">{t.providerStatus.rejectedTitle}</p>
                  <p className="mt-1">
                    <span className="font-medium">{t.providerStatus.rejectedReason}:</span>{" "}
                    <span data-testid="mentor-rejection-reason">
                      {profile.rejection_reason || t.providerStatus.rejectedNoReason}
                    </span>
                  </p>
                  <p className="mt-1 text-muted-foreground">{tm.resubmitNote}</p>
                </div>
              )}
              <div className="mb-5 flex items-center gap-4">
                <Avatar className="h-16 w-16">
                  <AvatarFallback className="bg-chart-1 text-lg font-bold text-primary-foreground">
                    {profile.initials}
                  </AvatarFallback>
                </Avatar>
                <div>
                  <p className="font-semibold">{profile.name}</p>
                  <p className="text-xs text-muted-foreground">{tm.nameFixed}</p>
                </div>
              </div>
              <div className="grid gap-4 sm:grid-cols-2">
                <Field
                  id="profession"
                  label={t.mentorSettings.profession}
                  value={form.profession}
                  onChange={(v) => set("profession", v)}
                />
                <Field
                  id="field"
                  label={t.mentorSettings.fieldOfStudy}
                  value={form.field}
                  onChange={(v) => set("field", v)}
                />
                <Field
                  id="university"
                  label={t.mentorSettings.university}
                  value={form.university}
                  onChange={(v) => set("university", v)}
                />
                <Field
                  id="degree"
                  label={t.mentorSettings.degree}
                  value={form.degree}
                  onChange={(v) => set("degree", v)}
                />
                <div className="grid gap-1.5 sm:col-span-2">
                  <Label htmlFor="languages">{t.mentorSettings.languages}</Label>
                  <LanguageSelect
                    id="languages"
                    value={form.languages}
                    onChange={(v) => set("languages", v)}
                  />
                  <p className="text-xs text-muted-foreground">{tm.languagesHint}</p>
                </div>
                <Field
                  id="tags"
                  label={tm.tags}
                  value={form.tags}
                  onChange={(v) => set("tags", v)}
                />
                <div className="sm:col-span-2">
                  <Field
                    id="experience"
                    label={tm.experience}
                    value={form.experience}
                    onChange={(v) => set("experience", v)}
                  />
                </div>
              </div>
              <div className="mt-4 grid gap-1.5">
                <Label htmlFor="bio">{t.mentorSettings.bio}</Label>
                <Textarea
                  id="bio"
                  className="min-h-28"
                  maxLength={2000}
                  value={form.bio}
                  onChange={(e) => set("bio", e.target.value)}
                />
              </div>
            </Card>

            {/* Certificate */}
            <Card className="border-border/70 p-6 shadow-soft" data-testid="mentor-certificate">
              <h3 className="mb-1 text-lg font-bold">{tm.certTitle}</h3>
              <p className="mb-4 text-sm text-muted-foreground">{tm.certHint}</p>
              <div className="flex flex-wrap items-center gap-3">
                <span className="flex items-center gap-2 text-sm">
                  <FileCheck2 className="h-4 w-4 text-primary" />
                  {profile.has_certificate ? tm.certOnFile : tm.certNone}
                </span>
                <input
                  ref={fileRef}
                  type="file"
                  accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
                  className="sr-only"
                  data-testid="mentor-certificate-input"
                  onChange={(e) => void onCertificate(e.target.files?.[0])}
                />
                <Button
                  variant="outline"
                  size="sm"
                  className="gap-1.5"
                  disabled={uploading}
                  onClick={() => fileRef.current?.click()}
                >
                  {uploading ? (
                    <Loader2 className="h-4 w-4 animate-spin" />
                  ) : (
                    <Upload className="h-4 w-4" />
                  )}
                  {profile.has_certificate ? tm.certReplace : tm.certUpload}
                </Button>
              </div>
            </Card>

            {/* Services & pricing */}
            <Card className="border-border/70 p-6 shadow-soft">
              <h3 className="mb-4 text-lg font-bold">{t.mentorSettings.servicesPricing}</h3>
              <div className="space-y-4">
                <PriceRow
                  icon={<MessageSquare className="h-5 w-5 text-primary" />}
                  title={t.mentorSettings.chatQuestion}
                  hint={t.mentorSettings.chatHint}
                  label={tm.chatPrice}
                  id="chat-price"
                  value={form.chatPrice}
                  disabled={!acceptChat}
                  onChange={(v) => set("chatPrice", v)}
                  enabled={acceptChat}
                  onEnabled={setAcceptChat}
                />
                <PriceRow
                  icon={<Video className="h-5 w-5 text-primary" />}
                  title={t.mentorSettings.zoomCall}
                  hint={t.mentorSettings.zoomHint}
                  label={tm.zoomPrice}
                  id="zoom-price"
                  value={form.zoomPrice}
                  disabled={!acceptZoom}
                  onChange={(v) => set("zoomPrice", v)}
                  enabled={acceptZoom}
                  onEnabled={setAcceptZoom}
                />
              </div>
              <Separator className="my-5" />
              <div className="flex items-center justify-between gap-4">
                <div>
                  <p className="font-medium">{tm.listed}</p>
                  <p className="text-sm text-muted-foreground">
                    {approved ? tm.listedHint : tm.listedLocked}
                  </p>
                </div>
                <Switch
                  checked={approved && form.listed}
                  disabled={!approved}
                  aria-label={tm.listed}
                  data-testid="mentor-listed-switch"
                  onCheckedChange={(v) => set("listed", v)}
                />
              </div>
            </Card>
          </>
        )}

        <AvailabilityEditor />

        <UsernameSetting />
        <ShowEmailSetting />

        {/* Notifications */}
        <SensitivePreferenceCard />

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

        <SubjectPicker />

        <div className="flex justify-end">
          <Button
            variant="hero"
            className="gap-1.5"
            data-testid="mentor-save-profile"
            onClick={save}
            disabled={saving || !form}
          >
            {saving ? <Loader2 className="h-4 w-4 animate-spin" /> : <Save className="h-4 w-4" />}{" "}
            {saving ? tm.saving : tm.saveProfile}
          </Button>
        </div>
      </div>
    </AppShell>
  );
}

function Field({
  id,
  label,
  value,
  onChange,
  hint,
}: {
  id: string;
  label: string;
  value: string;
  onChange: (value: string) => void;
  hint?: string;
}) {
  return (
    <div className="grid gap-1.5">
      <Label htmlFor={id}>{label}</Label>
      <Input id={id} value={value} onChange={(e) => onChange(e.target.value)} />
      {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
    </div>
  );
}

function PriceRow({
  icon,
  title,
  hint,
  label,
  id,
  value,
  disabled,
  onChange,
  enabled,
  onEnabled,
}: {
  icon: React.ReactNode;
  title: string;
  hint: string;
  label: string;
  id: string;
  value: string;
  disabled: boolean;
  onChange: (value: string) => void;
  enabled: boolean;
  onEnabled: (value: boolean) => void;
}) {
  return (
    <div className="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-border/70 p-4">
      <div className="flex items-center gap-3">
        {icon}
        <div>
          <p className="font-medium">{title}</p>
          <p className="text-xs text-muted-foreground">{hint}</p>
        </div>
      </div>
      <div className="flex items-center gap-3">
        <div className="relative w-28">
          <span className="absolute start-3 top-1/2 -translate-y-1/2 text-muted-foreground">$</span>
          <Input
            id={id}
            aria-label={label}
            className="ps-7"
            type="number"
            min={0}
            max={1000}
            value={value}
            disabled={disabled}
            onChange={(e) => onChange(e.target.value)}
          />
        </div>
        <Switch checked={enabled} onCheckedChange={onEnabled} aria-label={title} />
      </div>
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
