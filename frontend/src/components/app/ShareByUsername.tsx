import { useState } from "react";
import { toast } from "sonner";
import { Link } from "@tanstack/react-router";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { ApiError, apiRequest } from "@/lib/api";
import { useAppT } from "@/lib/i18n-app";

const TEXT = {
  en: { title: "Share with a student", hint: "Enter an exact @username. They get a view-only copy link; you can stop sharing any time.", placeholder: "@username", share: "Share", ok: "Shared. If they have not accepted a chat yet, it arrives after they accept your request.", notFound: "No student with that exact username", failed: "Could not share", mine: "Shared with me" },
  he: { title: "שיתוף עם סטודנט", hint: "הזינו שם משתמש (@) מדויק. הם יקבלו גישת צפייה בלבד, ואפשר להפסיק לשתף בכל עת.", placeholder: "@שם משתמש", share: "שיתוף", ok: "שותף. אם עדיין לא אישרו שיחה, הפריט יגיע אחרי שיאשרו את הבקשה.", notFound: "לא נמצא סטודנט עם שם המשתמש המדויק הזה", failed: "לא ניתן לשתף", mine: "שותף איתי" },
  ar: { title: "مشاركة مع طالب", hint: "أدخل اسم مستخدم (@) بالضبط. سيحصل على إمكانية العرض فقط ويمكنك إيقاف المشاركة في أي وقت.", placeholder: "@اسم المستخدم", share: "مشاركة", ok: "تمت المشاركة. إن لم يقبل محادثة بعد فسيصله بعد قبول طلبك.", notFound: "لا يوجد طالب بهذا الاسم تمامًا", failed: "تعذّرت المشاركة", mine: "تمت مشاركته معي" },
} as const;

/** STUDENT-M-5: view-only share of one summary by exact @username (decision Q4 pending). */
export function ShareByUsername({ summaryId }: { summaryId: number }) {
  const { lang } = useAppT();
  const x = TEXT[(lang as keyof typeof TEXT) in TEXT ? (lang as keyof typeof TEXT) : "en"];
  const [u, setU] = useState("");
  const [busy, setBusy] = useState(false);

  async function share() {
    setBusy(true);
    try {
      await apiRequest("/shares", { method: "POST", body: { username: u.trim().replace(/^@/, ""), item_type: "summary", item_id: summaryId } });
      toast.success(x.ok);
      setU("");
    } catch (e) {
      toast.error(e instanceof ApiError && e.status === 404 ? x.notFound : x.failed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <Card className="border-border/70 p-5 shadow-soft" data-testid="share-by-username">
      <h3 className="font-bold">{x.title}</h3>
      <p className="mt-1 text-sm text-muted-foreground">{x.hint}</p>
      <div className="mt-3 flex gap-2">
        <Input dir="ltr" value={u} placeholder={x.placeholder} aria-label={x.title} onChange={(e) => setU(e.target.value)} />
        <Button size="sm" disabled={busy || !u.trim()} onClick={() => void share()}>{x.share}</Button>
      </div>
      <Link to="/shared" className="mt-3 inline-block text-sm text-primary underline">{x.mine}</Link>
    </Card>
  );
}
