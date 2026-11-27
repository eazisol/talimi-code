import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { WhatsAppStudy } from "@/components/app/WhatsAppStudy";
import { useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/whatsapp-summaries")({
  head: () => ({
    meta: [
      { title: "WhatsApp Summaries — Talimi" },
      {
        name: "description",
        content: "Catch up on summaries from your approved WhatsApp study groups.",
      },
    ],
  }),
  component: WhatsAppSummaries,
});

function WhatsAppSummaries() {
  const { t } = useAppT();
  return (
    <AppShell title={t.whatsappModule.studentTitle} activeLabel="Study">
      <WhatsAppStudy />
    </AppShell>
  );
}
