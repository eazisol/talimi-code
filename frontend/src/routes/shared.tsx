import { useEffect, useState } from "react";
import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { SafeMarkdown } from "@/components/ui/safe-markdown";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { apiRequest } from "@/lib/api";
import { useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/shared")({
  head: () => ({ meta: [{ title: "Shared with me — Talimi" }] }),
  component: SharedWithMe,
});

const TEXT = {
  en: { title: "Shared with me", empty: "Nothing has been shared with you yet.", by: "Shared by", readOnly: "View only — you cannot edit this summary.", back: "Back", open: "Open", failed: "Could not load this item" },
  he: { title: "שותף איתי", empty: "עדיין לא שותף איתך דבר.", by: "שותף על ידי", readOnly: "לצפייה בלבד — אי אפשר לערוך את הסיכום.", back: "חזרה", open: "פתיחה", failed: "לא ניתן לטעון את הפריט" },
  ar: { title: "تمت مشاركته معي", empty: "لم تتم مشاركة أي شيء معك بعد.", by: "شاركه", readOnly: "للعرض فقط — لا يمكنك تعديل هذا الملخص.", back: "رجوع", open: "فتح", failed: "تعذّر تحميل هذا العنصر" },
} as const;

type Row = { id: number; title: string; owner: { name: string | null; username: string | null } };
type View = { id: number; title: string; content_markdown: string | null };

function SharedWithMe() {
  const { lang } = useAppT();
  const x = TEXT[(lang as keyof typeof TEXT) in TEXT ? (lang as keyof typeof TEXT) : "en"];
  const [rows, setRows] = useState<Row[] | null>(null);
  const [view, setView] = useState<View | null>(null);
  const [err, setErr] = useState(false);

  useEffect(() => {
    apiRequest<Row[]>("/shares/received")
      .then((r) => setRows(r))
      .catch(() => setRows([]));
  }, []);

  async function open(id: number) {
    setErr(false);
    try {
      const r = await apiRequest<View>(`/shares/received/${id}`);
      setView(r);
    } catch {
      setErr(true);
    }
  }

  return (
    <AppShell title={x.title} activeLabel="Study">
      {view ? (
        <Card className="p-6" data-testid="shared-view">
          <Button variant="ghost" size="sm" onClick={() => setView(null)}>{x.back}</Button>
          <h2 dir="auto" className="mt-2 text-xl font-bold">{view.title}</h2>
          <p className="text-sm text-muted-foreground">{x.readOnly}</p>
          <SafeMarkdown className="mt-4" text={view.content_markdown ?? ""} />
        </Card>
      ) : (
        <div className="space-y-2" data-testid="shared-list">
          {err && <p className="text-sm text-destructive">{x.failed}</p>}
          {rows && rows.length === 0 && <p className="text-sm text-muted-foreground">{x.empty}</p>}
          {rows?.map((r) => (
            <Card key={r.id} className="flex items-center justify-between gap-3 p-4">
              <div className="min-w-0">
                <p dir="auto" className="truncate font-semibold">{r.title}</p>
                <p dir="auto" className="truncate text-sm text-muted-foreground">
                  {x.by} {r.owner.name} {r.owner.username ? <span dir="ltr">@{r.owner.username}</span> : null}
                </p>
              </div>
              <Button size="sm" variant="outline" onClick={() => void open(r.id)}>{x.open}</Button>
            </Card>
          ))}
        </div>
      )}
    </AppShell>
  );
}
