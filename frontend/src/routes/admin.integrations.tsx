import { createFileRoute } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { IntegrationsPage } from "@/components/admin/integrations/IntegrationsPage";
import { useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/admin/integrations")({
  validateSearch: (search: Record<string, unknown>): { tab?: string; diag?: string } => ({
    tab: typeof search.tab === "string" ? search.tab : undefined,
    diag: typeof search.diag === "string" ? search.diag : undefined,
  }),
  head: () => ({
    meta: [
      { title: "Integrations — Admin — Talimi" },
      {
        name: "description",
        content: "Manage third-party integration credentials, connection tests and health.",
      },
      { name: "robots", content: "noindex" },
    ],
  }),
  component: IntegrationsRoute,
});

function IntegrationsRoute() {
  const { t } = useAppT();
  const { tab } = Route.useSearch();

  return (
    <AppShell title={t.integrationsAdmin.pageTitle} role="admin" activeLabel="Integrations">
      <IntegrationsPage tab={tab} />
    </AppShell>
  );
}
