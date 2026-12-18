import { useEffect, useState } from "react";
import { toast } from "sonner";
import { Loader2 } from "lucide-react";
import { Card } from "@/components/ui/card";
import { Button } from "@/components/ui/button";
import { apiRequest, errorMessage } from "@/lib/api";
import { useSensitivePrefsText } from "@/lib/i18n/sensitive-prefs";

type Privacy = {
  gender: string | null;
  gender_recommendation_consent: boolean;
  sensitive_filters_enabled: boolean;
};

/** Provider's voluntary, revocable consent to be matched on gender when a student asks (M4-12). Never shown publicly. */
export function SensitivePreferenceCard() {
  const t = useSensitivePrefsText();
  const [p, setP] = useState<Privacy | null>(null);
  const [gender, setGender] = useState("");
  const [consent, setConsent] = useState(false);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    apiRequest<Privacy>("/mentor/profile/privacy")
      .then((d) => {
        setP(d);
        setGender(d.gender ?? "");
        setConsent(d.gender_recommendation_consent);
      })
      .catch(() => undefined);
  }, []);

  const save = async (nextConsent: boolean) => {
    setBusy(true);
    try {
      await apiRequest("/mentor/profile", {
        method: "PUT",
        body: {
          gender: gender || null,
          gender_recommendation_consent: gender ? nextConsent : false,
        },
      });
      const d = await apiRequest<Privacy>("/mentor/profile/privacy");
      setP(d);
      setConsent(d.gender_recommendation_consent);
      toast.success(t.saved);
    } catch (e) {
      toast.error(errorMessage(e, t.failed));
    } finally {
      setBusy(false);
    }
  };

  if (!p) return null;
  return (
    <Card className="border-border/70 p-6 shadow-soft" data-testid="sensitive-preference-card">
      <h2 className="text-base font-semibold">{t.providerTitle}</h2>
      <p className="mt-1 text-sm text-muted-foreground">{t.providerHelp}</p>
      {!p.sensitive_filters_enabled && (
        <p className="mt-2 text-xs text-amber-800">{t.platformOff}</p>
      )}
      <label className="mt-4 block text-sm">
        <span className="mb-1 block">{t.gender}</span>
        <select
          className="w-full max-w-xs rounded-md border bg-background p-2 text-sm"
          value={gender}
          data-testid="provider-gender"
          onChange={(e) => {
            setGender(e.target.value);
            if (!e.target.value) setConsent(false);
          }}
        >
          <option value="">{t.none}</option>
          <option value="female">{t.female}</option>
          <option value="male">{t.male}</option>
        </select>
      </label>
      <label className="mt-3 flex items-start gap-2 text-sm">
        <input
          type="checkbox"
          disabled={!gender}
          checked={consent}
          data-testid="provider-gender-consent"
          onChange={(e) => setConsent(e.target.checked)}
        />
        {t.consent}
      </label>
      <p className="mt-2 text-xs text-muted-foreground">
        {p.gender_recommendation_consent ? t.active : t.inactive}
      </p>
      <div className="mt-3 flex flex-wrap gap-2">
        <Button size="sm" disabled={busy} onClick={() => void save(consent)}>
          {busy && <Loader2 className="me-1 h-3 w-3 animate-spin" />}
          {t.save}
        </Button>
        {p.gender_recommendation_consent && (
          <Button size="sm" variant="outline" disabled={busy} onClick={() => void save(false)}>
            {t.withdraw}
          </Button>
        )}
      </div>
    </Card>
  );
}
