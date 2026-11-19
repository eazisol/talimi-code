import { createFileRoute } from "@tanstack/react-router";
import { useEffect, useState } from "react";
import { Loader2 } from "lucide-react";

export const Route = createFileRoute("/auth/callback")({
  head: () => ({ meta: [{ title: "Finishing sign-in — Talimi" }] }),
  component: GoogleCallback,
});

function GoogleCallback() {
  const [message, setMessage] = useState("Finishing sign-in…");

  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const error = params.get("error");
    const code = params.get("code");
    const connected = params.get("connected");
    const signup = params.get("signup");
    // Drive/Calendar grants arrive as a one-time link code (mobile deep-link path).
    const link = params.get("link");

    if (link && !error) {
      window.location.replace(`/auth/google/complete?code=${encodeURIComponent(link)}`);
      return;
    }

    const payload = error
      ? { type: "talimi:google-oauth", error }
      : { type: "talimi:google-oauth", code, connected, signup };

    if (window.opener) {
      window.opener.postMessage(payload, window.location.origin);
      window.close();
      setMessage(error ?? "You can close this window.");
      return;
    }

    // Fallback for the mobile app or when the popup was blocked.
    setMessage(error ?? "Sign-in complete. Returning to Talimi…");
    if (error) {
      window.setTimeout(() => {
        window.location.replace(`/login?google_error=${encodeURIComponent(error)}`);
      }, 900);
      return;
    }
    // A Google account with no Talimi account yet finishes registration first.
    if (signup) {
      window.location.replace(`/signup?google_signup=${encodeURIComponent(signup)}`);
      return;
    }
    window.location.replace(code ? `/login?google_code=${code}` : "/drive");
  }, []);

  return (
    <main className="grid min-h-screen place-items-center px-6 text-center">
      <div className="space-y-3">
        <Loader2 className="mx-auto h-6 w-6 animate-spin text-primary" />
        <p className="text-sm text-muted-foreground">{message}</p>
      </div>
    </main>
  );
}
