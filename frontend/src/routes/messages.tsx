import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { LiveMessages } from "@/components/app/LiveMessages";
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
  const { t } = useAppT();
  return (
    <AppShell title={t.messages.pageTitle} activeLabel="Messages">
      <LiveMessages initialConversationId={c} emptyHint={t.messages.emptyHint} />
    </AppShell>
  );
}
