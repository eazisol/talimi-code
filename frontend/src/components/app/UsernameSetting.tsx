import { useEffect, useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { ApiError, apiRequest } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { useAppT } from "@/lib/i18n-app";

const TEXT = {
  en: {
    title: "Username",
    hint: "Your unique @username, 3–30 characters: letters, numbers, periods and underscores. Display names can be shared; usernames cannot. It is never shown on anonymous posts.",
    suggest: "Suggest one",
    save: "Save username",
    checking: "Checking…",
    available: "Available",
    taken: "Already taken",
    format: "Use 3–30 letters, numbers, periods or underscores (no leading, trailing or double periods)",
    reserved: "This name is reserved",
    saved: "Username saved",
    tooSoon: "You changed your username recently. Try again later.",
    failed: "Could not save the username",
    none: "You have not chosen a username yet.",
  },
  he: {
    title: "שם משתמש",
    hint: "שם המשתמש הייחודי שלך (@), 3–30 תווים: אותיות, ספרות, נקודות וקווים תחתונים. שמות תצוגה יכולים להיות זהים, שמות משתמש לא. הוא אינו מוצג בפוסטים אנונימיים.",
    suggest: "הצע שם",
    save: "שמור שם משתמש",
    checking: "בודק…",
    available: "פנוי",
    taken: "כבר תפוס",
    format: "יש להשתמש ב-3–30 אותיות, ספרות, נקודות או קווים תחתונים (ללא נקודה בתחילה, בסוף או כפולה)",
    reserved: "השם הזה שמור",
    saved: "שם המשתמש נשמר",
    tooSoon: "שינית את שם המשתמש לאחרונה. נסו שוב מאוחר יותר.",
    failed: "לא ניתן לשמור את שם המשתמש",
    none: "עדיין לא בחרת שם משתמש.",
  },
  ar: {
    title: "اسم المستخدم",
    hint: "اسم المستخدم الفريد الخاص بك (@) من 3 إلى 30 حرفًا: أحرف وأرقام ونقاط وشرطات سفلية. يمكن تكرار الأسماء المعروضة ولا يمكن تكرار أسماء المستخدمين. لا يظهر في المنشورات المجهولة.",
    suggest: "اقترح اسمًا",
    save: "حفظ اسم المستخدم",
    checking: "جارٍ التحقق…",
    available: "متاح",
    taken: "مستخدم بالفعل",
    format: "استخدم من 3 إلى 30 حرفًا أو رقمًا أو نقطة أو شرطة سفلية (دون نقطة في البداية أو النهاية أو نقطتين متتاليتين)",
    reserved: "هذا الاسم محجوز",
    saved: "تم حفظ اسم المستخدم",
    tooSoon: "غيّرت اسم المستخدم مؤخرًا. حاول لاحقًا.",
    failed: "تعذّر حفظ اسم المستخدم",
    none: "لم تختر اسم مستخدم بعد.",
  },
} as const;

type Check = { available: boolean; reason: string | null } | null;

/** STUDENT-M-2: unique @username with live availability check (shared by student and provider settings). */
export function UsernameSetting() {
  const auth = useAuth();
  const { lang } = useAppT();
  const x = TEXT[(lang as keyof typeof TEXT) in TEXT ? (lang as keyof typeof TEXT) : "en"];
  const current = (auth.user as { username?: string | null } | null)?.username ?? "";
  const [value, setValue] = useState(current);
  const [check, setCheck] = useState<Check>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => setValue(current), [current]);

  useEffect(() => {
    if (!value || value.toLowerCase() === current.toLowerCase()) {
      setCheck(null);
      return;
    }
    let live = true;
    const timer = setTimeout(async () => {
      try {
        const r = await apiRequest<{ available: boolean; reason: string | null }>(
          `/username/check?username=${encodeURIComponent(value)}`,
        );
        if (live) setCheck(r);
      } catch {
        if (live) setCheck(null);
      }
    }, 350);
    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [value, current]);

  async function suggest() {
    try {
      const r = await apiRequest<{ username: string }>("/username/suggest");
      setValue(r.username);
    } catch {
      toast.error(x.failed);
    }
  }

  async function save() {
    setBusy(true);
    try {
      await apiRequest("/username", { method: "PUT", body: { username: value.trim() } });
      await auth.refresh();
      toast.success(x.saved);
    } catch (e) {
      const code = e instanceof ApiError ? e.code : undefined;
      toast.error(code === "USERNAME_CHANGE_TOO_SOON" ? x.tooSoon : code === "USERNAME_TAKEN" ? x.taken : x.failed);
    } finally {
      setBusy(false);
    }
  }

  const msg =
    check === null
      ? null
      : check.available
        ? x.available
        : ((x as Record<string, string>)[check.reason ?? "taken"] ?? x.taken);

  return (
    <Card className="mt-6 border-border/70 p-6 shadow-soft" data-testid="username-setting">
      <p className="font-medium">{x.title}</p>
      <p className="text-sm text-muted-foreground">{x.hint}</p>
      {!current && <p className="mt-2 text-sm text-amber-600">{x.none}</p>}
      <div className="mt-3 flex flex-wrap items-center gap-2">
        <span className="text-muted-foreground" dir="ltr">
          @
        </span>
        <Input
          dir="ltr"
          className="max-w-xs"
          value={value}
          maxLength={30}
          autoCapitalize="none"
          spellCheck={false}
          aria-label={x.title}
          onChange={(e) => setValue(e.target.value)}
        />
        <Button type="button" variant="outline" size="sm" onClick={() => void suggest()}>
          {x.suggest}
        </Button>
        <Button
          type="button"
          size="sm"
          disabled={busy || !value || (check !== null && !check.available) || value === current}
          onClick={() => void save()}
        >
          {x.save}
        </Button>
      </div>
      {msg && (
        <p
          role="status"
          className={`mt-2 text-sm ${check?.available ? "text-emerald-600" : "text-destructive"}`}
        >
          {msg}
        </p>
      )}
    </Card>
  );
}
