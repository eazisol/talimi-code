import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { LiveMessages } from "@/components/app/LiveMessages";
import { PeerMessages } from "@/components/app/PeerMessages";
import { Button } from "@/components/ui/button";
import { useAuth } from "@/lib/auth";
import { useState } from "react";
import { useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/messages")({
  head: () => ({
    meta: [
      { title: "Messages — Talimi" },
      {
        name: "description",
        content: "Chat directly with your providers and get quick answers to your questions.",
      },
      { property: "og:title", content: "Messages — Talimi" },
      {
        property: "og:description",
        content: "Chat directly with your providers between sessions.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  validateSearch: (search: Record<string, unknown>): { c?: number } =>
    search.c ? { c: Number(search.c) } : {},
  component: Messages,
});

function Messages() {
  const { c } = Route.useSearch();
  const { t, lang } = useAppT();
  const auth = useAuth();
  const [tab, setTab] = useState<"providers" | "students">("providers");
  const isStudent = auth.user?.role === "student";
  const label = {
    providers: { en: "Providers", he: "ספקי שירות", ar: "مقدّمو الخدمة" }[lang as "en" | "he" | "ar"] ?? "Providers",
    students: { en: "Students", he: "סטודנטים", ar: "الطلاب" }[lang as "en" | "he" | "ar"] ?? "Students",
  };
  return (
    <AppShell title={t.messages.pageTitle} activeLabel="Messages">
      {isStudent && (
        <div className="mb-4 flex gap-2" role="tablist" data-testid="messages-tabs">
          {(["providers", "students"] as const).map((k) => (
            <Button key={k} size="sm" role="tab" aria-selected={tab === k} variant={tab === k ? "brand" : "outline"} onClick={() => setTab(k)}>
              {label[k]}
            </Button>
          ))}
        </div>
      )}
      {isStudent && tab === "students" ? (
        <PeerMessages />
      ) : (
        <LiveMessages initialConversationId={c} emptyHint={t.messages.emptyHint} />
      )}
    </AppShell>
  );
}
