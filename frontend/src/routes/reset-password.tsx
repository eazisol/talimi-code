import { PasswordInput } from "@/components/ui/password-input";
import { credentialErrorMessage } from "@/lib/account-b5-api";
import { useState } from "react";
import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { z } from "zod";
import { AuthShell } from "@/components/auth/AuthShell";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { apiRequest } from "@/lib/api";
import { useI18n } from "@/lib/i18n";

const resetSearch = z.object({ token: z.string().optional(), email: z.string().optional() });

export const Route = createFileRoute("/reset-password")({
  validateSearch: (search) => resetSearch.parse(search),
  head: () => ({ meta: [{ title: "Set new password — Talimi" }] }),
  component: ResetPassword,
});

function ResetPassword() {
  const { t } = useI18n();
  const search = Route.useSearch();
  const navigate = useNavigate();
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(false);

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    if (!search.token || !search.email) {
      setError(t.resetPasswordPage.invalidLink);
      return;
    }
    if (password.length < 8) {
      setError(t.resetPasswordPage.tooShort);
      return;
    }
    if (password !== confirmation) {
      setError(t.resetPasswordPage.mismatch);
      return;
    }
    setLoading(true);
    setError("");
    try {
      await apiRequest("/auth/reset-password", {
        method: "POST",
        auth: false,
        body: {
          token: search.token,
          email: search.email,
          password,
          password_confirmation: confirmation,
        },
      });
      navigate({ to: "/login", replace: true });
    } catch (cause) {
      setError(credentialErrorMessage(cause, t.resetPasswordPage.failed));
    } finally {
      setLoading(false);
    }
  }

  return (
    <AuthShell
      title={t.resetPasswordPage.title}
      subtitle={
        <>
          {t.resetPasswordPage.returnPrefix}
          <Link to="/login" className="font-semibold text-primary">
            {t.resetPasswordPage.returnLink}
          </Link>
        </>
      }
    >
      <form className="space-y-4" onSubmit={submit}>
        <div className="space-y-2">
          <Label htmlFor="password">{t.resetPasswordPage.newPassword}</Label>
          <PasswordInput
            id="password"
            required
            value={password}
            onChange={(e) => setPassword(e.target.value)}
          />
        </div>
        <div className="space-y-2">
          <Label htmlFor="confirmation">{t.resetPasswordPage.confirmPassword}</Label>
          <PasswordInput
            id="confirmation"
            required
            value={confirmation}
            onChange={(e) => setConfirmation(e.target.value)}
          />
        </div>
        {error && (
          <p role="alert" className="text-sm text-destructive">
            {error}
          </p>
        )}
        <Button className="w-full" variant="hero" size="lg" disabled={loading}>
          {loading ? t.resetPasswordPage.updating : t.resetPasswordPage.submit}
        </Button>
      </form>
    </AuthShell>
  );
}
