import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { LiveMessages } from "@/components/app/LiveMessages";
import { useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/mentor/messages")({
  head: () => ({
    meta: [
      { title: "Messages — Provider — Talimi" },
      {
        name: "description",
        content: "Answer student questions and coordinate upcoming sessions.",
      },
      { property: "og:title", content: "Messages — Provider — Talimi" },
      {
        property: "og:description",
        content: "Answer student questions and coordinate upcoming sessions.",
      },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  validateSearch: (search: Record<string, unknown>): { c?: number } =>
    search.c ? { c: Number(search.c) } : {},
  component: MentorMessages,
});

function MentorMessages() {
  const { c } = Route.useSearch();
  const { t } = useAppT();
  return (
    <AppShell title={t.mentorMessages.pageTitle} role="mentor" activeLabel="Messages">
      <LiveMessages initialConversationId={c} emptyHint={t.mentorMessages.emptyHint} />
    </AppShell>
  );
}
