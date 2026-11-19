import { createFileRoute } from "@tanstack/react-router";
import { useEffect, useState } from "react";
import { Loader2 } from "lucide-react";
import { ApiError, getAuthToken } from "@/lib/api";
import { confirmGoogleLink } from "@/lib/google-api";
import { tx } from "@/lib/i18n-app";

export const Route = createFileRoute("/auth/google/complete")({
  head: () => ({ meta: [{ title: "Finishing Google link — Talimi" }] }),
  component: GoogleLinkComplete,
});

function GoogleLinkComplete() {
  const [message, setMessage] = useState("Finishing Google link…");
  const [busy, setBusy] = useState(true);

  useEffect(() => {
    const params = new URLSearchParams(window.location.search);
    const error = params.get("error");
    const code = params.get("code");

    const finishWithError = (text: string) => {
      setBusy(false);
      const payload = { type: "talimi:google-oauth", error: text };
      if (window.opener) {
        window.opener.postMessage(payload, window.location.origin);
        window.close();
        setMessage(text);
        return;
      }
      // Keep the error on this page so mobile / non-popup users can read it.
      setMessage(text);
    };

    if (error) {
      finishWithError(error);
      return;
    }

    if (!code) {
      finishWithError("Expired or invalid OAuth state. Please try again.");
      return;
    }

    if (!getAuthToken()) {
      finishWithError("Session expired. Please log in again.");
      return;
    }

    let cancelled = false;
    void confirmGoogleLink(code)
      .then((result) => {
        if (cancelled) return;
        const payload = { type: "talimi:google-oauth", connected: result.connected };
        if (window.opener) {
          window.opener.postMessage(payload, window.location.origin);
          window.close();
          setMessage("You can close this window.");
          return;
        }
        setMessage("Google account linked. Returning to Talimi…");
        const dest = result.connected === "calendar" ? "/calendar" : "/drive";
        window.location.replace(dest);
      })
      .catch((cause) => {
        if (cancelled) return;
        const text =
          cause instanceof ApiError
            ? tx(cause.message)
            : cause instanceof Error
              ? tx(cause.message)
              : "Google sign-in failed. Please try again.";
        finishWithError(text);
      });

    return () => {
      cancelled = true;
    };
  }, []);

  return (
    <main className="grid min-h-screen place-items-center px-6 text-center">
      <div className="space-y-3">
        {busy && <Loader2 className="mx-auto h-6 w-6 animate-spin text-primary" />}
        <p className="text-sm text-muted-foreground">{message}</p>
      </div>
    </main>
  );
}
