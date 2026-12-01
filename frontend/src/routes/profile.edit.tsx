import { useEffect, useState } from "react";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { Separator } from "@/components/ui/separator";
import { Avatar, AvatarFallback, AvatarImage } from "@/components/ui/avatar";
import {
  AVATAR_MAX_BYTES,
  AVATAR_TYPES,
  credentialErrorMessage,
  useAccountB5,
  useAvatarObjectUrl,
} from "@/lib/account-b5-api";
import { toast } from "sonner";
import { ArrowLeft, Save, Globe, Check } from "lucide-react";
import { LANGUAGES, useI18n, type Lang } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { apiRequest, ApiError } from "@/lib/api";
import { useEducation, YEAR_OPTIONS } from "@/lib/education";
import { tx, useAppT } from "@/lib/i18n-app";
import { eduName } from "@/lib/education-names";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";

export const Route = createFileRoute("/profile/edit")({
  head: () => ({ meta: [{ title: "Edit Profile — Talimi" }] }),
  component: ProfileEditPage,
});

function ProfileEditPage() {
  const navigate = useNavigate();
  const { lang, setLang } = useI18n();
  const { t } = useAppT();
  const auth = useAuth();
  const { colleges, majors } = useEducation();

  const [form, setForm] = useState({
    name: auth.user?.name ?? "",
    email: auth.user?.email ?? "",
    phone: auth.user?.phone ?? "",
    country: auth.user?.country ?? "",
    collegeId: String(auth.user?.college?.id ?? ""),
    majorId: String(auth.user?.major?.id ?? ""),
    studyYear: String(auth.user?.study_year ?? ""),
    bio: auth.user?.bio ?? "",
  });
  const [prefLang, setPrefLang] = useState<Lang>(lang);
  const [avatar, setAvatar] = useState<File | null>(null);
  const b5 = useAccountB5();
  const avatarSrc = useAvatarObjectUrl(auth.user?.avatar_url, avatar);
  function chooseAvatar(file: File | null) {
    if (file && !AVATAR_TYPES.includes(file.type)) return void toast.error(b5.avatar.badType);
    if (file && file.size > AVATAR_MAX_BYTES) return void toast.error(b5.avatar.tooLarge);
    setAvatar(file);
  }
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    const user = auth.user;
    if (!user) return;
    setForm({
      name: user.name ?? "",
      email: user.email ?? "",
      phone: user.phone ?? "",
      country: user.country ?? "",
      collegeId: String(user.college?.id ?? ""),
      majorId: String(user.major?.id ?? ""),
      studyYear: String(user.study_year ?? ""),
      bio: user.bio ?? "",
    });
    setPrefLang(user.locale ?? lang);
  }, [auth.user, lang]);

  const initials =
    form.name
      .split(/\s+/)
      .filter(Boolean)
      .slice(0, 2)
      .map((part) => part[0]?.toUpperCase())
      .join("") || "ST";
  const languageName: Record<Lang, string> = {
    en: t.record.langEnglish,
    ar: t.record.langArabic,
    he: t.record.langHebrew,
  };

  function set<K extends keyof typeof form>(key: K, value: string) {
    setForm((f) => ({ ...f, [key]: value }));
  }

  async function save() {
    setSaving(true);
    try {
      const body = new FormData();
      body.set("_method", "PUT");
      body.set("name", form.name.trim());
      body.set("phone", form.phone.trim());
      body.set("country", form.country.trim());
      // Omit blank optional ids so multipart never sends "" (exists/integer 422).
      if (form.collegeId) body.set("college_id", form.collegeId);
      if (form.majorId) body.set("major_id", form.majorId);
      if (form.studyYear) body.set("study_year", form.studyYear);
      body.set("locale", prefLang);
      body.set("bio", form.bio.trim());
      if (avatar) body.set("avatar", avatar);
      await apiRequest("/profile", { method: "POST", body });
      await auth.refresh();
      setLang(prefLang);
      toast.success(t.profileEdit.updated);
      await navigate({ to: "/profile" });
    } catch (cause) {
      toast.error(credentialErrorMessage(cause, t.profileEdit.saveFailed));
    } finally {
      setSaving(false);
    }
  }

  return (
    <AppShell title={t.profileEdit.pageTitle} activeLabel="Profile">
      <div className="mx-auto max-w-2xl space-y-6">
        <Link
          to="/profile"
          className="inline-flex items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground"
        >
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" /> {t.profileEdit.backToProfile}
        </Link>

        {/* Basic info */}
        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-4">
            <Avatar className="h-16 w-16">
              {avatarSrc && <AvatarImage src={avatarSrc} alt={b5.avatar.photoAlt} />}
              <AvatarFallback className="bg-gradient-brand text-xl font-bold text-primary-foreground">
                {initials}
              </AvatarFallback>
            </Avatar>
            <div>
              <h3 className="font-bold">{t.profileEdit.photo}</h3>
              <p className="text-sm text-muted-foreground">{b5.avatar.hint}</p>
              <label className="mt-2 inline-flex cursor-pointer items-center rounded-md border border-input px-3 py-1.5 text-sm font-medium">
                {avatar ? avatar.name : t.profileEdit.uploadNew}
                <input
                  type="file"
                  accept="image/png,image/jpeg,image/webp"
                  className="hidden"
                  data-testid="avatar-input"
                  onChange={(e) => chooseAvatar(e.target.files?.[0] ?? null)}
                />
              </label>
            </div>
          </div>

          <Separator className="my-6" />

          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-1.5">
              <Label htmlFor="name">{t.profileEdit.fullName}</Label>
              <Input id="name" value={form.name} onChange={(e) => set("name", e.target.value)} />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="email">{t.profileEdit.email}</Label>
              <Input id="email" type="email" value={form.email} readOnly aria-readonly="true" />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="phone">{t.profileEdit.phone}</Label>
              <Input id="phone" value={form.phone} onChange={(e) => set("phone", e.target.value)} />
            </div>
            <div className="space-y-1.5">
              <Label htmlFor="country">{t.profileEdit.country}</Label>
              <Input
                id="country"
                value={form.country}
                onChange={(e) => set("country", e.target.value)}
              />
            </div>
            <div className="space-y-1.5 sm:col-span-2">
              <Label>{t.profileEdit.college}</Label>
              <Select value={form.collegeId} onValueChange={(value) => set("collegeId", value)}>
                <SelectTrigger>
                  <SelectValue placeholder={t.profileEdit.selectCollege} />
                </SelectTrigger>
                <SelectContent>
                  {colleges.map((college) => (
                    <SelectItem key={college.id} value={String(college.id)}>
                      {eduName(college.name, lang)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-1.5">
              <Label>{t.profileEdit.major}</Label>
              <Select value={form.majorId} onValueChange={(value) => set("majorId", value)}>
                <SelectTrigger>
                  <SelectValue placeholder={t.profileEdit.selectMajor} />
                </SelectTrigger>
                <SelectContent>
                  {majors.map((major) => (
                    <SelectItem key={major.id} value={String(major.id)}>
                      {eduName(major.name, lang)}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-1.5">
              <Label>{t.profileEdit.year}</Label>
              <Select value={form.studyYear} onValueChange={(value) => set("studyYear", value)}>
                <SelectTrigger>
                  <SelectValue placeholder={t.profileEdit.selectYear} />
                </SelectTrigger>
                <SelectContent>
                  {YEAR_OPTIONS.map((year, index) => (
                    <SelectItem key={year} value={String(index + 1)}>
                      {year}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
            <div className="space-y-1.5 sm:col-span-2">
              <Label htmlFor="bio">{t.profileEdit.bio}</Label>
              <Textarea
                id="bio"
                rows={3}
                value={form.bio}
                onChange={(e) => set("bio", e.target.value)}
              />
            </div>
          </div>
        </Card>

        {/* Email language */}
        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-2">
            <Globe className="h-5 w-5 text-primary" />
            <h3 className="font-bold">{t.profileEdit.language}</h3>
          </div>
          <p className="mt-1 text-sm text-muted-foreground">{t.profileEdit.languageBody}</p>
          <div className="mt-4 grid gap-3 sm:grid-cols-3">
            {LANGUAGES.map((l) => {
              const active = prefLang === l.code;
              return (
                <button
                  key={l.code}
                  type="button"
                  onClick={() => setPrefLang(l.code)}
                  className={`flex items-center justify-between rounded-xl border p-4 text-start transition-colors ${active ? "border-primary bg-secondary/50 shadow-soft" : "border-border/70 hover:border-primary/50"}`}
                >
                  <div>
                    <p className="font-semibold">{languageName[l.code]}</p>
                    <p className="text-sm text-muted-foreground" dir={l.dir}>
                      {l.native}
                    </p>
                  </div>
                  {active && <Check className="h-4 w-4 text-primary" />}
                </button>
              );
            })}
          </div>
        </Card>

        <div className="flex justify-end gap-3">
          <Button asChild variant="outline">
            <Link to="/profile">{t.profileEdit.cancel}</Link>
          </Button>
          <Button variant="brand" onClick={() => void save()} disabled={saving}>
            <Save className="h-4 w-4" /> {saving ? t.profileEdit.saving : t.profileEdit.saveChanges}
          </Button>
        </div>
      </div>
    </AppShell>
  );
}
