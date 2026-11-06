import { tx } from "@/lib/i18n-app";
import { createFileRoute, Link } from "@tanstack/react-router";
import { useState } from "react";
import { AuthShell } from "@/components/auth/AuthShell";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { CheckCircle2, MailCheck } from "lucide-react";
import { apiRequest, ApiError } from "@/lib/api";
import { useI18n } from "@/lib/i18n";

export const Route = createFileRoute("/forgot-password")({
  head: () => ({ meta: [{ title: "Forgot password — Talimi" }] }),
  component: ForgotPassword,
});

function ForgotPassword() {
  const { t } = useI18n();
  const [email, setEmail] = useState("");
  const [sent, setSent] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");

  async function sendReset(event: React.FormEvent) {
    event.preventDefault();
    setLoading(true);
    setError("");
    try {
      await apiRequest("/auth/forgot-password", {
        method: "POST",
        auth: false,
        body: { email: email.trim() },
      });
      setSent(true);
    } catch (cause) {
      setError(cause instanceof ApiError ? tx(cause.message) : t.forgotPasswordPage.failed);
    } finally {
      setLoading(false);
    }
  }

  if (sent) {
    return (
      <AuthShell
        title={t.forgotPasswordPage.sentTitle}
        subtitle={
          <>
            {t.forgotPasswordPage.sentBefore}
            <span className="font-semibold text-foreground">{email}</span>
            {t.forgotPasswordPage.sentAfter}
          </>
        }
      >
        <div className="space-y-6">
          <div className="flex items-start gap-3 rounded-lg border border-border bg-secondary/40 p-4">
            <MailCheck className="mt-0.5 h-5 w-5 shrink-0 text-primary" />
            <div className="text-sm text-muted-foreground">{t.forgotPasswordPage.expiry}</div>
          </div>
          <div className="grid gap-3 sm:grid-cols-2">
            <Button variant="outline" size="lg" onClick={() => setSent(false)}>
              {t.forgotPasswordPage.resend}
            </Button>
            <Button asChild variant="hero" size="lg">
              <Link to="/login">{t.forgotPasswordPage.backToLogin}</Link>
            </Button>
          </div>
          <p className="flex items-center justify-center gap-2 text-xs text-muted-foreground">
            <CheckCircle2 className="h-3.5 w-3.5 text-success" /> {t.forgotPasswordPage.safe}
          </p>
        </div>
      </AuthShell>
    );
  }

  return (
    <AuthShell
      title={t.forgotPasswordPage.title}
      subtitle={
        <>
          {t.forgotPasswordPage.remembered}{" "}
          <Link to="/login" className="font-semibold text-primary hover:underline">
            {t.nav.login}
          </Link>
        </>
      }
    >
      <form className="space-y-5" onSubmit={sendReset}>
        <div className="space-y-2">
          <Label htmlFor="email">{t.forgotPasswordPage.emailLabel}</Label>
          <Input
            id="email"
            type="email"
            required
            className="h-11"
            placeholder={t.forgotPasswordPage.emailPlaceholder}
            value={email}
            onChange={(e) => setEmail(e.target.value)}
          />
          <p className="text-xs text-muted-foreground">{t.forgotPasswordPage.hint}</p>
        </div>
        {error && (
          <p role="alert" className="text-sm text-destructive">
            {error}
          </p>
        )}
        <Button type="submit" variant="hero" size="lg" className="w-full" disabled={loading}>
          {loading ? t.forgotPasswordPage.sending : t.forgotPasswordPage.submit}
        </Button>
      </form>
    </AuthShell>
  );
}
