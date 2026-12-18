import { useCallback, useEffect, useState } from "react";
import { Link } from "@tanstack/react-router";
import { toast } from "sonner";
import { CheckCircle2, Loader2, Smartphone } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { ApiError } from "@/lib/api";
import { fill, useAppT } from "@/lib/i18n-app";
import { whatsappStudentApi, type WaPhoneStatus } from "@/lib/whatsapp-api";

/**
 * Lets a student prove they control the phone number on their profile with a one-time code sent to it on WhatsApp.
 * A verified number is what allows the automatic matching to add them to their approved WhatsApp study groups.
 */
export function PhoneVerificationCard({ onJoined }: { onJoined?: () => void }) {
  const { t } = useAppT();
  const w = t.whatsappModule;
  const [status, setStatus] = useState<WaPhoneStatus | null>(null);
  const [sentTo, setSentTo] = useState<{ phone: string; minutes: number } | null>(null);
  const [code, setCode] = useState("");
  const [busy, setBusy] = useState<"send" | "confirm" | null>(null);

  const load = useCallback(() => {
    whatsappStudentApi
      .phone()
      .then((r) => setStatus(r.data))
      .catch(() => setStatus(null));
  }, []);
  useEffect(load, [load]);

  function errorText(cause: unknown) {
    const codeName = cause instanceof ApiError ? cause.code : undefined;
    return (
      (codeName && w.codeErrors[codeName]) || (cause instanceof Error ? cause.message : w.failed)
    );
  }

  async function send() {
    setBusy("send");
    try {
      const r = await whatsappStudentApi.startPhone();
      setSentTo({ phone: r.data.sent_to, minutes: r.data.expires_in_minutes });
      setCode("");
    } catch (cause) {
      toast.error(errorText(cause));
    } finally {
      setBusy(null);
    }
  }

  async function confirm() {
    setBusy("confirm");
    try {
      const r = await whatsappStudentApi.confirmPhone(code.trim());
      toast.success(
        r.data.groups_joined > 0
          ? fill(w.verifiedJoined, { count: r.data.groups_joined })
          : w.verifiedNone,
      );
      setSentTo(null);
      load();
      if (r.data.groups_joined > 0) onJoined?.();
    } catch (cause) {
      toast.error(errorText(cause));
    } finally {
      setBusy(null);
    }
  }

  if (!status) return null;

  return (
    <Card className="p-5" data-testid="phone-verification">
      <div className="flex items-start gap-3">
        <Smartphone className="mt-0.5 h-5 w-5 text-primary" aria-hidden />
        <div className="min-w-0 flex-1">
          <h3 className="font-semibold">{w.phoneTitle}</h3>
          {status.verified ? (
            <p
              className="mt-1 flex items-center gap-1.5 text-sm text-muted-foreground"
              data-testid="phone-verified"
            >
              <CheckCircle2 className="h-4 w-4 text-success" aria-hidden />
              {fill(w.phoneVerified, { phone: status.phone_masked ?? "" })}
            </p>
          ) : !status.phone_set ? (
            <p className="mt-1 text-sm text-muted-foreground">
              {w.phoneMissing}{" "}
              <Link to="/profile/edit" className="text-primary underline-offset-2 hover:underline">
                {t.nav.Profile}
              </Link>
            </p>
          ) : !status.whatsapp_available ? (
            <p className="mt-1 text-sm text-muted-foreground">{w.phoneUnavailable}</p>
          ) : (
            <>
              <p className="mt-1 text-sm text-muted-foreground">{w.phoneBody}</p>
              {sentTo ? (
                <div className="mt-3 space-y-2">
                  <p className="text-xs text-muted-foreground">
                    {fill(w.codeSent, { phone: sentTo.phone, minutes: sentTo.minutes })}
                  </p>
                  <div className="flex flex-wrap items-center gap-2">
                    <Input
                      value={code}
                      onChange={(e) => setCode(e.target.value.replace(/\D/g, "").slice(0, 6))}
                      inputMode="numeric"
                      autoComplete="one-time-code"
                      aria-label={w.codeLabel}
                      placeholder={w.codeLabel}
                      className="w-40"
                      dir="ltr"
                      data-testid="phone-code"
                    />
                    <Button
                      variant="hero"
                      disabled={busy !== null || code.length !== 6}
                      onClick={() => void confirm()}
                      data-testid="phone-confirm"
                    >
                      {busy === "confirm" && <Loader2 className="me-1 h-4 w-4 animate-spin" />}
                      {w.verifyCode}
                    </Button>
                    <Button variant="outline" disabled={busy !== null} onClick={() => void send()}>
                      {w.sendCode}
                    </Button>
                  </div>
                </div>
              ) : (
                <Button
                  className="mt-3"
                  variant="outline"
                  disabled={busy !== null}
                  onClick={() => void send()}
                  data-testid="phone-send"
                >
                  {busy === "send" && <Loader2 className="me-1 h-4 w-4 animate-spin" />}
                  {w.sendCode} · {status.phone_masked}
                </Button>
              )}
            </>
          )}
        </div>
      </div>
    </Card>
  );
}
