import { PasswordInput } from "@/components/ui/password-input";
import { credentialErrorMessage } from "@/lib/account-b5-api";
import { tx } from "@/lib/i18n-app";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { useEffect, useMemo, useRef, useState } from "react";
import { AuthShell } from "@/components/auth/AuthShell";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { useAuth } from "@/lib/auth";
import { ApiError, setAuthToken } from "@/lib/api";
import { exchangeGoogleCode, signInWithGoogle } from "@/lib/google-api";
import { postLoginRoute } from "@/lib/auth-routes";
import { isTalimiMobileApp, rememberTalimiMobileApp } from "@/lib/mobile-app";
import { useI18n } from "@/lib/i18n";

export const Route = createFileRoute("/login")({
  head: () => ({ meta: [{ title: "Log in — Talimi" }] }),
  component: Login,
});

function GoogleButton({
  label,
  onClick,
  busy,
}: {
  label: string;
  onClick: () => void;
  busy?: boolean;
}) {
  const { t } = useI18n();
  return (
    <Button
      type="button"
      variant="outline"
      size="lg"
      className="w-full gap-3"
      onClick={onClick}
      disabled={busy}
    >
      <svg className="h-5 w-5" viewBox="0 0 24 24">
        <path
          fill="#4285F4"
          d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92a5.06 5.06 0 0 1-2.2 3.32v2.77h3.57c2.08-1.92 3.27-4.74 3.27-8.1z"
        />
        <path
          fill="#34A853"
          d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84A11 11 0 0 0 12 23z"
        />
        <path
          fill="#FBBC05"
          d="M5.84 14.1a6.6 6.6 0 0 1 0-4.2V7.06H2.18a11 11 0 0 0 0 9.88l3.66-2.84z"
        />
        <path
          fill="#EA4335"
          d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1A11 11 0 0 0 2.18 7.06l3.66 2.84C6.71 7.31 9.14 5.38 12 5.38z"
        />
      </svg>
      {busy ? t.loginPage.googleConnecting : label}
    </Button>
  );
}

function Login() {
  const { t } = useI18n();
  const auth = useAuth();
  const navigate = useNavigate();
  const params = useMemo(
    () =>
      typeof window === "undefined"
        ? new URLSearchParams()
        : new URLSearchParams(window.location.search),
    [],
  );
  const isMobileAppEntry = params.get("talimi_app") === "1";
  const googleCode = params.get("google_code");
  const googleError = params.get("google_error");
  const handledGoogleCodeRef = useRef<string | null>(null);
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [error, setError] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [googleBusy, setGoogleBusy] = useState(false);

  useEffect(() => {
    if (isMobileAppEntry) rememberTalimiMobileApp();
  }, [isMobileAppEntry]);

  // CM-B6-04: Redirect already-authenticated users to their dashboard.
  // Skip if a Google OAuth callback code/error is being processed — those effects
  // navigate on their own once the exchange completes.
  useEffect(() => {
    if (googleCode || googleError) return;
    if (!auth.loading && auth.isAuthenticated) {
      navigate({ to: postLoginRoute(auth.user), replace: true });
    }
  }, [auth.isAuthenticated, auth.loading, auth.user, googleCode, googleError, navigate]);

  useEffect(() => {
    if (googleError) setError(tx(googleError));
  }, [googleError]);

  useEffect(() => {
    if (!googleCode || handledGoogleCodeRef.current === googleCode) return;
    handledGoogleCodeRef.current = googleCode;
    setError("");
    setGoogleBusy(true);

    const marker = isTalimiMobileApp() ? "?talimi_app=1" : "";
    window.history.replaceState(null, "", `/login${marker}`);

    exchangeGoogleCode(googleCode)
      .then(async (result) => {
        setAuthToken(result.token);
        const me = await auth.refresh();
        if (!me) throw new Error(t.loginPage.googleSessionError);
        navigate({ to: postLoginRoute(me.user, result.needs_onboarding), replace: true });
      })
      .catch((cause) => {
        setError(cause instanceof Error ? tx(cause.message) : t.loginPage.googleFailed);
      })
      .finally(() => setGoogleBusy(false));
  }, [auth, googleCode, navigate, t]);

  async function loginWithGoogle() {
    setError("");
    setGoogleBusy(true);
    try {
      const result = await signInWithGoogle();
      if (result.kind === "signup") {
        // New to Talimi: finish registering with the Google name and email filled in.
        navigate({ to: "/signup", search: { google_signup: result.code } as never, replace: true });
        return;
      }
      setAuthToken(result.token);
      const me = await auth.refresh();
      if (!me) throw new Error(t.loginPage.googleSessionError);
      navigate({ to: postLoginRoute(me.user, result.needs_onboarding), replace: true });
    } catch (cause) {
      setError(cause instanceof Error ? tx(cause.message) : t.loginPage.googleFailed);
    } finally {
      setGoogleBusy(false);
    }
  }

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    setError("");
    setSubmitting(true);
    try {
      const me = await auth.login(email.trim(), password);
      navigate({ to: postLoginRoute(me.user), replace: true });
    } catch (cause) {
      setError(credentialErrorMessage(cause, t.loginPage.failed));
    } finally {
      setSubmitting(false);
    }
  }

  if (isMobileAppEntry && (auth.loading || auth.isAuthenticated)) {
    return (
      <AuthShell title={t.loginPage.appTitle} subtitle={t.loginPage.appSubtitle}>
        <div className="text-sm text-muted-foreground">{t.loginPage.appChecking}</div>
      </AuthShell>
    );
  }

  return (
    <AuthShell
      title={t.loginPage.title}
      subtitle={
        <>
          {t.loginPage.noAccount}{" "}
          <Link to="/signup" className="font-semibold text-primary hover:underline">
            {t.footer.signup}
          </Link>
        </>
      }
    >
      <div className="space-y-5">
        <GoogleButton label={t.loginPage.googleLabel} onClick={loginWithGoogle} busy={googleBusy} />
        <div className="flex items-center gap-3 text-xs font-medium uppercase text-muted-foreground">
          <span className="h-px flex-1 bg-border" /> {t.loginPage.or}{" "}
          <span className="h-px flex-1 bg-border" />
        </div>
        <form className="space-y-4" onSubmit={submit}>
          <div className="space-y-2">
            <Label htmlFor="email">{t.loginPage.emailLabel}</Label>
            <Input
              id="email"
              name="email"
              type="email"
              autoComplete="username"
              required
              value={email}
              onChange={(event) => setEmail(event.target.value)}
              placeholder={t.loginPage.emailPlaceholder}
              className="h-11"
            />
          </div>
          <div className="space-y-2">
            <div className="flex items-center justify-between">
              <Label htmlFor="password">{t.loginPage.passwordLabel}</Label>
              <Link
                to="/forgot-password"
                className="text-xs text-muted-foreground hover:text-primary"
              >
                {t.loginPage.forgot}
              </Link>
            </div>
            <PasswordInput
              id="password"
              name="password"
              autoComplete="current-password"
              required
              value={password}
              onChange={(event) => setPassword(event.target.value)}
              placeholder="••••••••"
              className="h-11"
            />
          </div>
          {error && (
            <p role="alert" className="text-sm text-destructive">
              {error}
            </p>
          )}
          <Button variant="hero" size="lg" className="w-full" disabled={submitting}>
            {submitting ? t.loginPage.submitting : t.nav.login}
          </Button>
        </form>
      </div>
    </AuthShell>
  );
}
