import { useState } from "react";
import { toast } from "sonner";
import { Card } from "@/components/ui/card";
import { Switch } from "@/components/ui/switch";
import { apiRequest } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { useAppT } from "@/lib/i18n-app";

const TEXT = {
  en: {
    title: "Show my email address",
    hint: "Off by default. When on, the people you have a session with can see your email. Talimi administrators always can.",
    saved: "Saved",
    failed: "Could not save this setting",
  },
  he: {
    title: "הצג את כתובת האימייל שלי",
    hint: "כבוי כברירת מחדל. כשהאפשרות פעילה, אנשים שיש לך איתם מפגש יוכלו לראות את האימייל שלך. צוות תלימי תמיד יכול.",
    saved: "נשמר",
    failed: "לא ניתן לשמור את ההגדרה",
  },
  ar: {
    title: "إظهار عنوان بريدي الإلكتروني",
    hint: "متوقف افتراضيًا. عند تشغيله يمكن للأشخاص الذين لديك معهم جلسة رؤية بريدك. مسؤولو تعليمي يرونه دائمًا.",
    saved: "تم الحفظ",
    failed: "تعذّر حفظ هذا الإعداد",
  },
} as const;

/** Client feedback ST-3: owner-controlled e-mail visibility, shared by the student and the provider settings. */
export function ShowEmailSetting() {
  const auth = useAuth();
  const { lang } = useAppT();
  const x = TEXT[(lang as keyof typeof TEXT) in TEXT ? (lang as keyof typeof TEXT) : "en"];
  const [busy, setBusy] = useState(false);
  const checked = Boolean((auth.user as { show_email?: boolean } | null)?.show_email);

  async function change(value: boolean) {
    setBusy(true);
    try {
      await apiRequest("/profile", { method: "PUT", body: { show_email: value } });
      await auth.refresh();
      toast.success(x.saved);
    } catch {
      toast.error(x.failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Card className="mt-6 border-border/70 p-6 shadow-soft" data-testid="show-email-setting">
      <div className="flex items-center justify-between gap-4">
        <div className="min-w-0">
          <p className="font-medium">{x.title}</p>
          <p className="text-sm text-muted-foreground">{x.hint}</p>
        </div>
        <Switch checked={checked} disabled={busy} aria-label={x.title} onCheckedChange={(v) => void change(v)} />
      </div>
    </Card>
  );
}
