import { useEffect, useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { ApiError, apiRequest } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import { useAppT } from "@/lib/i18n-app";

const TEXT = {
  en: { title: "Choose your username", body: "Pick a unique @username. We suggested one; you can change it. Your display name stays as it is.", save: "Save", later: "Later", taken: "That username is not available", saved: "Username saved", failed: "Could not save the username" },
  he: { title: "בחרו שם משתמש", body: "בחרו שם משתמש (@) ייחודי. הצענו אחד, אפשר לשנות. שם התצוגה נשאר כפי שהוא.", save: "שמירה", later: "מאוחר יותר", taken: "שם המשתמש הזה אינו זמין", saved: "שם המשתמש נשמר", failed: "לא ניתן לשמור את שם המשתמש" },
  ar: { title: "اختر اسم المستخدم", body: "اختر اسم مستخدم (@) فريدًا. اقترحنا لك اسمًا ويمكنك تغييره. يبقى الاسم المعروض كما هو.", save: "حفظ", later: "لاحقًا", taken: "اسم المستخدم هذا غير متاح", saved: "تم حفظ اسم المستخدم", failed: "تعذّر حفظ اسم المستخدم" },
} as const;

const DISMISS_KEY = "talimi-username-prompt-dismissed";

/** STUDENT-M-2: existing accounts without a username are asked to choose one (suggestion pre-filled). */
export function UsernamePrompt() {
  const auth = useAuth();
  const { lang } = useAppT();
  const x = TEXT[(lang as keyof typeof TEXT) in TEXT ? (lang as keyof typeof TEXT) : "en"];
  const user = auth.user as { username?: string | null; role?: string } | null;
  const needs = !!user && user.role !== "admin" && !user.username;
  const [open, setOpen] = useState(false);
  const [value, setValue] = useState("");
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    if (!needs || sessionStorage.getItem(DISMISS_KEY)) return;
    let live = true;
    apiRequest<{ username: string }>("/username/suggest")
      .then((r) => {
        if (live) {
          setValue(r.username);
          setOpen(true);
        }
      })
      .catch(() => undefined);
    return () => {
      live = false;
    };
  }, [needs]);

  async function save() {
    setBusy(true);
    try {
      await apiRequest("/username", { method: "PUT", body: { username: value.trim() } });
      await auth.refresh();
      setOpen(false);
      toast.success(x.saved);
    } catch (e) {
      toast.error(e instanceof ApiError && e.code === "USERNAME_TAKEN" ? x.taken : x.failed);
    } finally {
      setBusy(false);
    }
  }

  if (!needs) return null;
  return (
    <Dialog
      open={open}
      onOpenChange={(o) => {
        setOpen(o);
        if (!o) sessionStorage.setItem(DISMISS_KEY, "1");
      }}
    >
      <DialogContent data-testid="username-prompt">
        <DialogHeader>
          <DialogTitle>{x.title}</DialogTitle>
          <DialogDescription>{x.body}</DialogDescription>
        </DialogHeader>
        <div className="flex items-center gap-2">
          <span dir="ltr" className="text-muted-foreground">@</span>
          <Input dir="ltr" value={value} maxLength={30} autoCapitalize="none" spellCheck={false} aria-label={x.title} onChange={(e) => setValue(e.target.value)} />
        </div>
        <div className="flex justify-end gap-2">
          <Button variant="ghost" onClick={() => setOpen(false)}>{x.later}</Button>
          <Button disabled={busy || !value.trim()} onClick={() => void save()}>{x.save}</Button>
        </div>
      </DialogContent>
    </Dialog>
  );
}
