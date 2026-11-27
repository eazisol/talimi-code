import { useMemo, useState } from "react";
import { useNavigate } from "@tanstack/react-router";
import { useQuery } from "@tanstack/react-query";
import { Loader2, Search } from "lucide-react";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Tabs, TabsList, TabsTrigger, TabsContent } from "@/components/ui/tabs";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { ApiError } from "@/lib/api";
import { useAppT } from "@/lib/i18n-app";
import { integrationsApi } from "@/lib/integrations-api";
import { AuditTab, HealthTab } from "./HealthAndAudit";
import { IntegrationPanel, StatusBadge, providerIcon } from "./IntegrationPanel";
import { ReauthProvider } from "./ReauthProvider";

/**
 * Admin > Integrations. The tabs, cards and forms are generated from the integration registry the server
 * sends: there is no provider-specific component. Deep link: /admin/integrations?tab=<integration key>.
 */
export function IntegrationsPage({ tab }: { tab?: string }) {
  const { t } = useAppT();
  const a = t.integrationsAdmin;
  const navigate = useNavigate();
  const [search, setSearch] = useState("");
  const [category, setCategory] = useState("all");

  const listQuery = useQuery({
    queryKey: ["admin", "integrations", "list"],
    queryFn: integrationsApi.list,
    staleTime: 0,
    // a refusal (no permission) is final: do not retry it
    retry: (count, error) =>
      !(error instanceof ApiError && [401, 403].includes(error.status)) && count < 2,
  });
  const list = listQuery.data;

  const items = useMemo(() => {
    const q = search.trim().toLowerCase();
    return (list?.data ?? []).filter((i) => {
      const name = (a.providers[i.key]?.name ?? i.name).toLowerCase();
      const description = (a.providers[i.key]?.description ?? i.description).toLowerCase();
      return (
        (category === "all" || i.category === category) &&
        (!q || name.includes(q) || description.includes(q) || i.key.includes(q))
      );
    });
  }, [list, search, category, a.providers]);

  if (listQuery.isLoading) {
    return (
      <div
        className="flex items-center gap-2 py-16 text-sm text-muted-foreground"
        data-testid="integrations-loading"
      >
        <Loader2 className="h-4 w-4 animate-spin" /> {a.loading}
      </div>
    );
  }
  if (listQuery.isError || !list) {
    const forbidden = listQuery.error instanceof ApiError && listQuery.error.status === 403;
    return (
      <Alert variant="destructive" data-testid="integrations-error">
        <AlertDescription className="flex flex-wrap items-center gap-3">
          {forbidden ? a.noAccess : a.loadFailed}
          {!forbidden ? (
            <Button variant="outline" size="sm" onClick={() => void listQuery.refetch()}>
              {a.buttons.refresh}
            </Button>
          ) : null}
        </AlertDescription>
      </Alert>
    );
  }

  const keys = list.data.map((i) => i.key);
  const current =
    tab && (["overview", "health", "audit"].includes(tab) || keys.includes(tab)) ? tab : "overview";
  const select = (value: string) =>
    void navigate({ to: "/admin/integrations", search: { tab: value } as never });
  const canAudit = list.permissions.includes("integrations.audit");

  return (
    <ReauthProvider>
      <div className="mx-auto max-w-6xl space-y-5" data-testid="integrations-page">
        <div>
          <h2 className="font-display text-2xl font-bold">{a.pageTitle}</h2>
          <p className="mt-1 text-muted-foreground">{a.subtitle}</p>
          <p className="mt-1 text-xs text-muted-foreground">
            {a.environment}: <span className="font-mono">{list.environment}</span>
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-3">
          <div className="relative min-w-[14rem] flex-1">
            <Search className="pointer-events-none absolute start-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <Input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={a.search}
              aria-label={a.search}
              className="ps-9"
              data-testid="integration-search"
            />
          </div>
          <Select value={category} onValueChange={setCategory}>
            <SelectTrigger
              className="w-full sm:w-56"
              data-testid="integration-category"
              aria-label={a.allCategories}
            >
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">{a.allCategories}</SelectItem>
              {list.categories.map((c) => (
                <SelectItem key={c} value={c}>
                  {a.categories[c] ?? c}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </div>

        <Tabs value={current} onValueChange={select}>
          <div className="overflow-x-auto pb-1">
            <TabsList
              className="inline-flex h-auto w-max min-w-full flex-nowrap justify-start gap-1"
              data-testid="integration-tabs"
            >
              <TabsTrigger value="overview" data-testid="tab-overview">
                {a.tabOverview}
              </TabsTrigger>
              <TabsTrigger value="health" data-testid="tab-health">
                {a.tabHealth}
              </TabsTrigger>
              {items.map((i) => (
                <TabsTrigger key={i.key} value={i.key} data-testid={`tab-${i.key}`}>
                  {a.providers[i.key]?.name ?? i.name}
                </TabsTrigger>
              ))}
              {canAudit ? (
                <TabsTrigger value="audit" data-testid="tab-audit">
                  {a.tabAudit}
                </TabsTrigger>
              ) : null}
            </TabsList>
          </div>

          <TabsContent value="overview" className="mt-4">
            {items.length === 0 ? (
              <p
                className="py-10 text-center text-sm text-muted-foreground"
                data-testid="integrations-empty"
              >
                {a.noResults}
              </p>
            ) : (
              <div
                className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3"
                data-testid="integration-cards"
              >
                {items.map((i) => {
                  const Icon = providerIcon(i.icon);
                  return (
                    <Card
                      key={i.key}
                      className="flex flex-col border-border/70 p-4 shadow-soft"
                      data-testid={`card-${i.key}`}
                    >
                      <div className="flex items-start gap-3">
                        <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-secondary text-primary">
                          <Icon className="h-5 w-5" />
                        </span>
                        <div className="min-w-0">
                          <h3 className="truncate font-bold">
                            {a.providers[i.key]?.name ?? i.name}
                          </h3>
                          <p className="text-xs text-muted-foreground">
                            {a.categories[i.category] ?? i.category}
                          </p>
                        </div>
                      </div>
                      <p className="mt-3 line-clamp-3 flex-1 text-sm text-muted-foreground">
                        {a.providers[i.key]?.description ?? i.description}
                      </p>
                      <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
                        <StatusBadge status={i.health.status} stale={i.health.stale} />
                        <Button
                          size="sm"
                          variant="outline"
                          onClick={() => select(i.key)}
                          data-testid={`open-${i.key}`}
                        >
                          {a.labels.view}
                        </Button>
                      </div>
                    </Card>
                  );
                })}
              </div>
            )}
          </TabsContent>

          <TabsContent value="health" className="mt-4">
            {current === "health" ? <HealthTab onOpen={select} /> : null}
          </TabsContent>

          {items.map((i) => (
            <TabsContent key={i.key} value={i.key} className="mt-4">
              {current === i.key ? (
                <IntegrationPanel
                  integrationKey={i.key}
                  permissions={list.permissions}
                  encryptionAvailable={list.encryption_available}
                />
              ) : null}
            </TabsContent>
          ))}
          {/* a deep link to an integration hidden by the current filter still opens it */}
          {keys.includes(current) && !items.some((i) => i.key === current) ? (
            <TabsContent value={current} className="mt-4">
              <IntegrationPanel
                integrationKey={current}
                permissions={list.permissions}
                encryptionAvailable={list.encryption_available}
              />
            </TabsContent>
          ) : null}

          {canAudit ? (
            <TabsContent value="audit" className="mt-4">
              {current === "audit" ? (
                <AuditTab
                  integrations={list.data.map((i) => ({
                    key: i.key,
                    name: a.providers[i.key]?.name ?? i.name,
                  }))}
                />
              ) : null}
            </TabsContent>
          ) : null}
        </Tabs>
      </div>
    </ReauthProvider>
  );
}
