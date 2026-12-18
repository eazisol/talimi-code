import { useUploadAllowance } from "@/lib/upload-allowance";
import { createFileRoute, Link } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { ProfileTabsNav } from "@/components/app/ProfileTabsNav";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Badge } from "@/components/ui/badge";
import { Progress } from "@/components/ui/progress";
import { Separator } from "@/components/ui/separator";
import { CreditCard, CheckCircle2, ExternalLink } from "lucide-react";
import { useAuth } from "@/lib/auth";
import { fill, tx, useAppT } from "@/lib/i18n-app";

export const Route = createFileRoute("/profile/subscription")({
  head: () => ({ meta: [{ title: "Subscription — Talimi" }] }),
  component: SubscriptionPage,
});

function SubscriptionPage() {
  const auth = useAuth();
  const { t } = useAppT();
  const sb = t.profileSubscriptionB6;
  const allowance = useUploadAllowance(auth.me?.usage);

  if (auth.loading)
    return (
      <AppShell title={sb.subscriptionPageTitle} activeLabel="Subscription">
        <div className="grid min-h-64 place-items-center text-sm text-muted-foreground">
          {t.profile.loading}
        </div>
      </AppShell>
    );

  if (!auth.user)
    return (
      <AppShell title={sb.subscriptionPageTitle} activeLabel="Subscription">
        <Card className="mx-auto max-w-lg p-6 text-center">
          <p className="text-muted-foreground">{t.profile.signIn}</p>
          <Button asChild className="mt-4">
            <Link to="/login">{t.profile.logIn}</Link>
          </Button>
        </Card>
      </AppShell>
    );

  const planName = auth.me?.plan?.name ? tx(auth.me.plan.name) : sb.freePlan;
  const subscriptionStatus = auth.me?.subscription?.status ?? "active"; // no paid subscription = the free plan, which is active
  const usage = auth.me?.usage;

  const statusLabel =
    subscriptionStatus === "active"
      ? sb.statusActive
      : subscriptionStatus === "trialing"
        ? sb.statusTrialing
        : subscriptionStatus === "canceled"
          ? sb.statusCanceled
          : sb.statusInactive;

  const statusVariant: "default" | "secondary" =
    subscriptionStatus === "active" || subscriptionStatus === "trialing" ? "default" : "secondary";

  const usagePercent = usage?.uploads_limit
    ? Math.min(100, Math.round((usage.uploads_used / usage.uploads_limit) * 100))
    : 0;

  const usageText = allowance.available ? allowance.text : sb.noUsageData;

  return (
    <AppShell title={sb.subscriptionPageTitle} activeLabel="Subscription">
      <div className="mx-auto max-w-2xl space-y-6">
        <ProfileTabsNav />

        {/* Current plan */}
        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex items-center gap-3">
            <div className="grid h-11 w-11 place-items-center rounded-xl bg-gradient-brand text-primary-foreground">
              <CreditCard className="h-5 w-5" />
            </div>
            <h2 className="font-display text-xl font-bold">{sb.currentPlan}</h2>
          </div>
          <Separator className="my-4" />
          <div className="space-y-3">
            <div className="flex items-center justify-between gap-4 rounded-lg border border-border/70 p-3">
              <span className="text-sm font-medium text-muted-foreground">{sb.currentPlan}</span>
              <span className="font-semibold">{planName}</span>
            </div>
            <div className="flex items-center justify-between gap-4 rounded-lg border border-border/70 p-3">
              <span className="text-sm font-medium text-muted-foreground">{sb.statusLabel}</span>
              <Badge variant={statusVariant} className="gap-1">
                {(subscriptionStatus === "active" || subscriptionStatus === "trialing") && (
                  <CheckCircle2 className="h-3 w-3 text-success" />
                )}
                {statusLabel}
              </Badge>
            </div>
          </div>
        </Card>

        {/* Usage */}
        <Card className="border-border/70 p-6 shadow-soft">
          <h2 className="font-semibold">
            {allowance.available ? allowance.heading : sb.usageHeading}
          </h2>
          <Separator className="my-4" />
          <p className="text-sm text-muted-foreground" data-testid="subscription-usage-text">
            {usageText}
          </p>
          {usage?.uploads_limit ? (
            <Progress value={usagePercent} className="mt-3" aria-label={usageText} />
          ) : null}
          {allowance.available && allowance.remainingText && (
            <p className="mt-3 text-sm font-medium" data-testid="subscription-allowance-remaining">
              {allowance.remainingText}
              {allowance.renewsText ? ` · ${allowance.renewsText}` : ""}
            </p>
          )}
          {allowance.available && allowance.maxLengthText && (
            <p
              className="mt-1 text-sm text-muted-foreground"
              data-testid="subscription-allowance-maxlength"
            >
              {allowance.maxLengthText}
            </p>
          )}
        </Card>

        {/* Manage */}
        <Card className="border-border/70 p-6 shadow-soft">
          <div className="flex flex-wrap items-center justify-between gap-4">
            <div>
              <h2 className="font-semibold">{sb.managePlan}</h2>
              <p className="mt-1 text-sm text-muted-foreground">{sb.managePlanHint}</p>
            </div>
            <Button asChild variant="outline" data-testid="manage-subscription-btn">
              <Link to="/pricing">
                {sb.managePlan} <ExternalLink className="ms-1.5 h-4 w-4" />
              </Link>
            </Button>
          </div>
        </Card>
      </div>
    </AppShell>
  );
}
