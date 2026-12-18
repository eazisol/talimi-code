import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { WhatsAppAdmin } from "@/components/admin/WhatsAppAdmin";
import { useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/whatsapp")({
  head: () => ({
    meta: [{ title: "WhatsApp — Admin — Talimi" }, { name: "robots", content: "noindex" }],
  }),
  component: AdminWhatsApp,
});

function AdminWhatsApp() {
  const { t } = useAppT();
  return (
    <AppShell title={t.whatsappModule.adminTitle} role="admin" activeLabel="WhatsApp">
      <WhatsAppAdmin />
    </AppShell>
  );
}
