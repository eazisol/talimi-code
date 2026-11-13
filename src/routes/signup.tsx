import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { useEffect, useMemo, useState, type ReactNode } from "react";
import { AuthShell } from "@/components/auth/AuthShell";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Checkbox } from "@/components/ui/checkbox";
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from "@/components/ui/select";
import { Combobox } from "@/components/ui/combobox";
import { useEducation, YEAR_OPTIONS } from "@/lib/education";
import { cn } from "@/lib/utils";
import {
  GraduationCap,
  Briefcase,
  Upload,
  CheckCircle2,
  ArrowLeft,
  ArrowRight,
  Phone,
  ShieldCheck,
  FileText,
  Wallet,
  Clock,
  BadgeCheck,
} from "lucide-react";
import { apiRequest, ApiError, setAuthToken } from "@/lib/api";
import { useAuth } from "@/lib/auth";
import {
  completeGoogleSignup,
  fetchGoogleSignupPrefill,
  signInWithGoogle,
  type GoogleSignupPrefill,
} from "@/lib/google-api";
import { postLoginRoute } from "@/lib/auth-routes";
import { useI18n } from "@/lib/i18n";
import { useAppT, tx } from "@/lib/i18n-app";

export const Route = createFileRoute("/signup")({
  head: () => ({ meta: [{ title: "Sign up — Talimi" }] }),
  component: Signup,
});

function GoogleButton({ onSignup }: { onSignup: (prefill: GoogleSignupPrefill) => void }) {
  const { t } = useI18n();
  const navigate = useNavigate();
  const auth = useAuth();
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function start() {
    setError("");
    setBusy(true);
    try {
      const result = await signInWithGoogle();
      if (result.kind === "signup") {
        onSignup(result);
        return;
      }
      setAuthToken(result.token);
      const me = await auth.refresh();
      if (!me) throw new Error(t.signupPage.googleSessionError);
      navigate({ to: postLoginRoute(me.user, result.needs_onboarding), replace: true });
    } catch (cause) {
      setError(cause instanceof Error ? tx(cause.message) : t.signupPage.googleFailed);
    } finally {
      setBusy(false);
    }
  }

  return (
    <>
      <Button
        type="button"
        variant="outline"
        size="lg"
        className="w-full gap-3"
        onClick={start}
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
        {busy ? t.signupPage.googleConnecting : t.signupPage.googleLabel}
      </Button>
      {error && (
        <p role="alert" className="mt-2 text-sm text-destructive">
          {error}
        </p>
      )}
    </>
  );
}

type Role = "student" | "provider";

const STUDENT_STEPS = 4; // account, role, details, verify
const PROVIDER_STEPS = 6; // account, role, details, expertise, docs, review

function StepBar({ step, total }: { step: number; total: number }) {
  return (
    <div className="mb-6 flex items-center gap-2">
      {Array.from({ length: total }).map((_, i) => (
        <span
          key={i}
          className={cn(
            "h-1.5 flex-1 rounded-full transition-colors",
            i + 1 <= step ? "bg-primary" : "bg-border",
          )}
        />
      ))}
    </div>
  );
}

function StepFooter({
  onBack,
  submitLabel,
  disabled = false,
  primaryAsLink,
}: {
  onBack?: () => void;
  submitLabel?: ReactNode;
  disabled?: boolean;
  primaryAsLink?: string;
}) {
  const { t } = useI18n();
  const label = submitLabel ?? t.signupPage.continue;
  return (
    <div className="flex gap-3 pt-2">
      {onBack && (
        <Button type="button" variant="outline" size="lg" className="gap-2" onClick={onBack}>
          <ArrowLeft className="h-4 w-4 rtl:rotate-180" />
          {t.signupPage.back}
        </Button>
      )}
      {primaryAsLink ? (
        <Button asChild variant="hero" size="lg" className="flex-1">
          <Link to={primaryAsLink}>{label}</Link>
        </Button>
      ) : (
        <Button type="submit" variant="hero" size="lg" className="flex-1" disabled={disabled}>
          {label}
        </Button>
      )}
    </div>
  );
}

function Signup() {
  // The language picked before signing up becomes the new account's language.
  const { t, lang } = useI18n();
  const { t: appT } = useAppT();
  const navigate = useNavigate();
  const auth = useAuth();
  // Global
  const [step, setStep] = useState(1);
  const [role, setRole] = useState<Role | null>(null);

  // Step 1
  const [firstName, setFirstName] = useState("");
  const [lastName, setLastName] = useState("");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  // Set when the person arrived through Google without an account: the email is
  // Google's (verified) and no password is collected.
  const [googleSignup, setGoogleSignup] = useState<GoogleSignupPrefill | null>(null);
  const [googleError, setGoogleError] = useState("");

  function adoptGooglePrefill(prefill: GoogleSignupPrefill) {
    const [first, ...rest] = prefill.name.trim().split(/\s+/);
    setGoogleSignup(prefill);
    setFirstName(first ?? "");
    setLastName(rest.join(" "));
    setEmail(prefill.email);
    setPassword("");
    setStep(1);
  }

  // Deep link from the OAuth callback (mobile app, or a blocked popup).
  useEffect(() => {
    if (typeof window === "undefined") return;
    const code = new URLSearchParams(window.location.search).get("google_signup");
    if (!code) return;
    window.history.replaceState(null, "", "/signup");
    fetchGoogleSignupPrefill(code)
      .then(adoptGooglePrefill)
      .catch((cause) =>
        setGoogleError(cause instanceof Error ? tx(cause.message) : t.signupPage.googleExpired),
      );
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Step 3 (both)
  const { colleges, majors } = useEducation();
  const [country, setCountry] = useState("");
  const [collegeId, setCollegeId] = useState("");
  const [majorId, setMajorId] = useState("");
  const [year, setYear] = useState("");

  const selectedCollege = useMemo(
    () => colleges.find((c) => c.id === collegeId),
    [colleges, collegeId],
  );
  const collegeMajors = useMemo(() => {
    if (!selectedCollege) return [] as typeof majors;
    const scoped = majors.filter((m) => selectedCollege.majorIds.includes(m.id));
    // Some colleges have no major mapping yet — fall back to the full list.
    return scoped.length > 0 ? scoped : majors;
  }, [selectedCollege, majors]);

  // reset major if it no longer belongs to the selected list
  if (
    majorId &&
    selectedCollege &&
    collegeMajors.length > 0 &&
    !collegeMajors.some((m) => m.id === majorId)
  ) {
    setMajorId("");
  }

  const uniqueCountries = useMemo(
    () => Array.from(new Set(colleges.map((c) => c.country).filter(Boolean))),
    [colleges],
  );

  // Provider only
  const [phone, setPhone] = useState("");
  const [otpSent, setOtpSent] = useState(false);
  const [otp, setOtp] = useState("");
  const [pricing, setPricing] = useState({ chat: "", zoom: "" });
  const [expertise, setExpertise] = useState("");
  const [docs, setDocs] = useState<Record<string, File | null>>({
    certificate: null,
    transcript: null,
    cv: null,
    license: null,
  });

  // Student verify
  const [verify, setVerify] = useState(false);
  const [studentIdFile, setStudentIdFile] = useState<File | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [submitError, setSubmitError] = useState("");

  const total = role === "provider" ? PROVIDER_STEPS : role === "student" ? STUDENT_STEPS : 2;

  const back = () => setStep((s) => Math.max(1, s - 1));
  const next = () => setStep((s) => s + 1);

  /** Creates the account either from the form's password or from the pending Google identity. */
  async function registerAccount(role: "student" | "mentor", phone?: string) {
    const name = `${firstName} ${lastName}`.trim();
    if (googleSignup) {
      return completeGoogleSignup({ code: googleSignup.code, name, role, phone, locale: lang });
    }
    return apiRequest<{ token: string }>("/auth/register", {
      method: "POST",
      auth: false,
      body: {
        name,
        email: email.trim(),
        password,
        password_confirmation: password,
        role,
        phone,
        locale: lang,
      },
    });
  }

  async function finishStudentSignup(event: React.FormEvent) {
    event.preventDefault();
    setSubmitting(true);
    setSubmitError("");
    try {
      const registered = await registerAccount("student");
      setAuthToken(registered.token);
      await apiRequest("/auth/onboarding", {
        method: "POST",
        body: {
          country,
          // Only real (numeric) ids from the API; the built-in fallback lists use ids like
          // "col-tau", which would fail onboarding with a 422 after the account already exists.
          college_id: /^\d+$/.test(collegeId) ? Number(collegeId) : null,
          major_id: /^\d+$/.test(majorId) ? Number(majorId) : null,
          study_year: YEAR_OPTIONS.indexOf(year) + 1 || null,
          locale: lang,
        },
      });
      if (verify && studentIdFile) {
        const form = new FormData();
        form.append("proof", studentIdFile);
        await apiRequest("/student/verification", { method: "POST", body: form });
      }
      const me = await auth.refresh();
      if (!me) throw new ApiError(t.signupPage.accountSessionFailed, 401, "INVALID_SESSION");
      navigate({ to: "/dashboard", replace: true });
    } catch (cause) {
      setSubmitError(cause instanceof ApiError ? tx(cause.message) : t.signupPage.accountFailed);
    } finally {
      setSubmitting(false);
    }
  }

  async function finishProviderSignup(event: React.FormEvent) {
    event.preventDefault();
    setSubmitting(true);
    setSubmitError("");
    try {
      const registered = await registerAccount("mentor", phone.trim() || undefined);
      setAuthToken(registered.token);
      await apiRequest("/auth/onboarding", {
        method: "POST",
        body: {
          country,
          // The built-in fallback lists use ids like "col-tau"; only real (numeric) ids from the API
          // may be sent, otherwise onboarding fails with a 422 after the account already exists.
          college_id: /^\d+$/.test(collegeId) ? Number(collegeId) : null,
          major_id: /^\d+$/.test(majorId) ? Number(majorId) : null,
          locale: lang,
        },
      });
      await apiRequest("/mentor/profile", {
        method: "PUT",
        body: {
          profession: expertise.split(",")[0]?.trim() || "Mentor",
          field: expertise.trim() || null,
          university: selectedCollege?.name ?? null,
          college_id: collegeId ? Number(collegeId) : null,
          major_id: majorId ? Number(majorId) : null,
          degree: year || null,
          tags: expertise
            .split(",")
            .map((t) => t.trim())
            .filter(Boolean)
            .slice(0, 10),
          chat_price: Number(pricing.chat) || 0,
          zoom_price: Number(pricing.zoom) || 0,
        },
      });
      if (docs.certificate) {
        const form = new FormData();
        form.append("certificate", docs.certificate);
        await apiRequest("/mentor/profile/certificate", { method: "POST", body: form });
      }
      const me = await auth.refresh();
      if (!me) throw new ApiError(t.signupPage.applicationSessionFailed, 401, "INVALID_SESSION");
      next();
    } catch (cause) {
      setSubmitError(
        cause instanceof ApiError ? tx(cause.message) : t.signupPage.applicationFailed,
      );
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <AuthShell
      title={
        step === 1
          ? t.signupPage.titleAccount
          : role === "provider"
            ? t.signupPage.titleProvider
            : t.signupPage.titleSetup
      }
      subtitle={
        step === 1 ? (
          <>
            {t.signupPage.haveAccount}{" "}
            <Link to="/login" className="font-semibold text-primary hover:underline">
              {t.nav.login}
            </Link>
          </>
        ) : (
          <>
            {t.signupPage.stepCounter
              .replace("{step}", String(step))
              .replace("{total}", String(total))}
          </>
        )
      }
      footer={
        <>
          {t.signupPage.termsPrefix}
          <Link to="/terms" className="text-primary hover:underline">
            {t.signupPage.terms}
          </Link>
          {t.signupPage.termsAnd}
          <Link to="/privacy" className="text-primary hover:underline">
            {t.signupPage.privacy}
          </Link>
          {t.signupPage.termsSuffix}
        </>
      }
    >
      <StepBar step={step} total={total} />

      {/* ---------- STEP 1: Account ---------- */}
      {step === 1 && (
        <div className="space-y-5">
          {googleSignup ? (
            <div className="flex items-start gap-3 rounded-lg border border-primary/30 bg-primary/5 p-4 text-sm">
              <CheckCircle2 className="mt-0.5 h-5 w-5 shrink-0 text-primary" />
              <div className="min-w-0">
                <p className="font-semibold">{t.signupPage.googleBannerTitle}</p>
                <p className="mt-1 text-muted-foreground">
                  {t.signupPage.googleBannerBefore}
                  <span className="font-medium text-foreground">{googleSignup.email}</span>
                  {t.signupPage.googleBannerAfter}
                </p>
              </div>
            </div>
          ) : (
            <>
              <GoogleButton onSignup={adoptGooglePrefill} />
              {googleError && (
                <p role="alert" className="text-sm text-destructive">
                  {googleError}
                </p>
              )}
              <div className="flex items-center gap-3 text-xs font-medium uppercase text-muted-foreground">
                <span className="h-px flex-1 bg-border" /> {t.loginPage.or}{" "}
                <span className="h-px flex-1 bg-border" />
              </div>
            </>
          )}
          <form
            className="space-y-4"
            onSubmit={(e) => {
              e.preventDefault();
              next();
            }}
          >
            <div className="grid gap-3 sm:grid-cols-2">
              <div className="space-y-2">
                <Label htmlFor="first">{t.signupPage.firstName}</Label>
                <Input
                  id="first"
                  required
                  className="h-11"
                  value={firstName}
                  onChange={(e) => setFirstName(e.target.value)}
                  placeholder="Sara / שרה / سارة"
                />
              </div>
              <div className="space-y-2">
                <Label htmlFor="last">{t.signupPage.lastName}</Label>
                <Input
                  id="last"
                  required
                  className="h-11"
                  value={lastName}
                  onChange={(e) => setLastName(e.target.value)}
                  placeholder="Cohen / כהן / خان"
                />
              </div>
            </div>
            <div className="space-y-2">
              <Label htmlFor="email">{t.signupPage.emailLabel}</Label>
              <Input
                id="email"
                type="email"
                required
                className="h-11"
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder={t.signupPage.emailPlaceholder}
                readOnly={!!googleSignup}
                aria-readonly={!!googleSignup}
              />
              {googleSignup && (
                <p className="text-xs text-muted-foreground">{t.signupPage.emailVerified}</p>
              )}
            </div>
            {!googleSignup && (
              <div className="space-y-2">
                <Label htmlFor="password">{t.signupPage.passwordLabel}</Label>
                <Input
                  id="password"
                  type="password"
                  required
                  className="h-11"
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  placeholder={t.signupPage.passwordPlaceholder}
                />
              </div>
            )}
            <Button type="submit" variant="hero" size="lg" className="w-full gap-2">
              {t.signupPage.continueToRole} <ArrowRight className="h-4 w-4 rtl:rotate-180" />
            </Button>
          </form>
        </div>
      )}

      {/* ---------- STEP 2: Role ---------- */}
      {step === 2 && (
        <form
          className="space-y-5"
          onSubmit={(e) => {
            e.preventDefault();
            if (role) next();
          }}
        >
          <div className="space-y-2">
            <Label>{t.signupPage.joiningAs}</Label>
            <div className="grid grid-cols-2 gap-3">
              {(
                [
                  {
                    value: "student",
                    label: t.signupPage.roleStudent,
                    desc: t.signupPage.roleStudentDesc,
                    icon: GraduationCap,
                  },
                  {
                    value: "provider",
                    label: t.signupPage.roleProvider,
                    desc: t.signupPage.roleProviderDesc,
                    icon: Briefcase,
                  },
                ] as const
              ).map(({ value, label, desc, icon: Icon }) => (
                <button
                  key={value}
                  type="button"
                  onClick={() => setRole(value)}
                  className={cn(
                    "flex flex-col items-start gap-2 rounded-lg border p-4 text-start transition-colors",
                    role === value
                      ? "border-primary bg-primary/5"
                      : "border-border hover:border-primary/50",
                  )}
                >
                  <Icon
                    className={cn(
                      "h-6 w-6",
                      role === value ? "text-primary" : "text-muted-foreground",
                    )}
                  />
                  <p
                    className={cn(
                      "text-sm font-semibold",
                      role === value ? "text-primary" : "text-foreground",
                    )}
                  >
                    {label}
                  </p>
                  <p className="text-xs text-muted-foreground">{desc}</p>
                </button>
              ))}
            </div>
          </div>
          <StepFooter onBack={back} disabled={!role} />
        </form>
      )}

      {/* ---------- STEP 3: Details (both roles) ---------- */}
      {step === 3 && (
        <form
          className="space-y-4"
          onSubmit={(e) => {
            e.preventDefault();
            next();
          }}
        >
          <div className="space-y-2">
            <Label htmlFor="country">{t.signupPage.country}</Label>
            <Input
              id="country"
              required
              className="h-11"
              value={country}
              onChange={(e) => setCountry(e.target.value)}
              placeholder={t.signupPage.countryPlaceholder}
              list="signup-countries"
            />
            <datalist id="signup-countries">
              {uniqueCountries.map((c) => (
                <option key={c} value={c} />
              ))}
            </datalist>
          </div>
          <div className="grid gap-3 sm:grid-cols-2">
            <div className="space-y-2">
              <Label htmlFor="college">{t.signupPage.college}</Label>
              <Combobox
                id="college"
                value={collegeId}
                onChange={setCollegeId}
                options={colleges.map((c) => ({
                  value: c.id,
                  label: c.name,
                  hint: c.country || undefined,
                }))}
                placeholder={t.signupPage.collegePlaceholder}
                searchPlaceholder={t.signupPage.collegeSearch}
                emptyText={t.signupPage.collegeEmpty}
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor="major">{t.signupPage.major}</Label>
              <Combobox
                id="major"
                value={majorId}
                onChange={setMajorId}
                disabled={!selectedCollege}
                options={collegeMajors.map((m) => ({ value: m.id, label: m.name }))}
                placeholder={
                  selectedCollege ? t.signupPage.majorPlaceholder : t.signupPage.majorNeedsCollege
                }
                searchPlaceholder={t.signupPage.majorSearch}
                emptyText={t.signupPage.majorEmpty}
              />
            </div>
          </div>
          <div className="space-y-2">
            <Label htmlFor="year">
              {role === "provider" ? t.signupPage.degree : t.signupPage.studyYear}
            </Label>
            {role === "provider" ? (
              <Input
                id="year"
                className="h-11"
                value={year}
                onChange={(e) => setYear(e.target.value)}
                placeholder={t.signupPage.degreePlaceholder}
              />
            ) : (
              <Select value={year} onValueChange={setYear}>
                <SelectTrigger id="year" className="h-11">
                  <SelectValue placeholder={t.signupPage.studyYearPlaceholder} />
                </SelectTrigger>
                <SelectContent>
                  {YEAR_OPTIONS.map((y) => (
                    <SelectItem key={y} value={y}>
                      {y}
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            )}
          </div>

          {role === "provider" && (
            <div className="space-y-3 rounded-lg border border-border bg-secondary/40 p-4">
              <div className="flex items-center gap-2 text-sm font-semibold">
                <Phone className="h-4 w-4 text-primary" /> {t.signupPage.verifyPhone}
              </div>
              <div className="grid gap-2 sm:grid-cols-[1fr_auto]">
                <Input
                  type="tel"
                  className="h-11"
                  value={phone}
                  onChange={(e) => setPhone(e.target.value)}
                  placeholder="+972 5x xxx xxxx"
                />
                <Button
                  type="button"
                  variant="outline"
                  className="h-11"
                  disabled={!phone}
                  onClick={() => setOtpSent(true)}
                >
                  {otpSent ? t.signupPage.resendCode : t.signupPage.sendCode}
                </Button>
              </div>
              {otpSent && (
                <div className="space-y-2">
                  <Label htmlFor="otp" className="text-xs">
                    {t.signupPage.otpLabel}
                  </Label>
                  <Input
                    id="otp"
                    inputMode="numeric"
                    maxLength={6}
                    className="h-11 tracking-[0.4em]"
                    value={otp}
                    onChange={(e) => setOtp(e.target.value.replace(/\D/g, ""))}
                    placeholder="••••••"
                  />
                </div>
              )}
              <p className="text-xs text-muted-foreground">{t.signupPage.phoneNote}</p>
            </div>
          )}

          <StepFooter onBack={back} />
        </form>
      )}

      {/* ---------- STEP 4 (Student): Verify student ---------- */}
      {step === 4 && role === "student" && (
        <form className="space-y-5" onSubmit={finishStudentSignup}>
          <div className="rounded-lg border border-primary/30 bg-primary/5 p-4">
            <div className="flex items-start gap-3">
              <BadgeCheck className="mt-0.5 h-5 w-5 shrink-0 text-primary" />
              <div className="min-w-0">
                <p className="font-semibold">{t.signupPage.studentVerifyTitle}</p>
                <p className="mt-1 text-sm text-muted-foreground">
                  {t.signupPage.studentVerifyBefore}
                  <span className="font-semibold text-foreground">$5</span>
                  {t.signupPage.studentVerifyAfter}
                </p>
              </div>
            </div>
            <label className="mt-3 flex items-center gap-2 text-sm">
              <Checkbox checked={verify} onCheckedChange={(v) => setVerify(v === true)} />
              {t.signupPage.studentVerifyOptIn}
            </label>
          </div>

          {verify && (
            <div className="space-y-2">
              <Label htmlFor="student-id">{t.signupPage.proofLabel}</Label>
              <label
                htmlFor="student-id"
                className="flex cursor-pointer items-center gap-3 rounded-lg border border-dashed border-border p-4 text-sm text-muted-foreground transition-colors hover:border-primary/50"
              >
                {studentIdFile ? (
                  <>
                    <CheckCircle2 className="h-5 w-5 text-primary" />
                    <span className="truncate text-foreground">{studentIdFile.name}</span>
                  </>
                ) : (
                  <>
                    <Upload className="h-5 w-5" />
                    {t.signupPage.proofHint}
                  </>
                )}
              </label>
              <input
                id="student-id"
                type="file"
                accept="image/*,.pdf"
                className="hidden"
                onChange={(e) => setStudentIdFile(e.target.files?.[0] ?? null)}
              />
              <p className="text-xs text-muted-foreground">{t.signupPage.proofPaymentNote}</p>
            </div>
          )}

          {submitError && (
            <p role="alert" className="text-sm text-destructive">
              {submitError}
            </p>
          )}
          <StepFooter
            onBack={back}
            disabled={submitting || (verify && !studentIdFile)}
            submitLabel={
              submitting ? t.signupPage.creatingAccount : t.signupPage.createStudentAccount
            }
          />
        </form>
      )}

      {/* ---------- STEP 4 (Provider): Expertise & pricing ---------- */}
      {step === 4 && role === "provider" && (
        <form
          className="space-y-4"
          onSubmit={(e) => {
            e.preventDefault();
            next();
          }}
        >
          <div className="space-y-2">
            <Label htmlFor="expertise">{t.signupPage.expertise}</Label>
            <Input
              id="expertise"
              required
              className="h-11"
              value={expertise}
              onChange={(e) => setExpertise(e.target.value)}
              placeholder={t.signupPage.expertisePlaceholder}
            />
          </div>
          <div className="grid gap-3 sm:grid-cols-2">
            <div className="space-y-2">
              <Label htmlFor="chat-price">{t.signupPage.chatPrice}</Label>
              <Input
                id="chat-price"
                inputMode="numeric"
                className="h-11"
                value={pricing.chat}
                onChange={(e) => setPricing((p) => ({ ...p, chat: e.target.value }))}
                placeholder="8"
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor="zoom-price">{t.signupPage.zoomPrice}</Label>
              <Input
                id="zoom-price"
                inputMode="numeric"
                className="h-11"
                value={pricing.zoom}
                onChange={(e) => setPricing((p) => ({ ...p, zoom: e.target.value }))}
                placeholder="30"
              />
            </div>
          </div>
          <p className="text-xs text-muted-foreground">{t.signupPage.pricingNote}</p>
          <StepFooter onBack={back} />
        </form>
      )}

      {/* ---------- STEP 5 (Provider): Documents ---------- */}
      {step === 5 && role === "provider" && (
        <form
          className="space-y-4"
          onSubmit={(e) => {
            e.preventDefault();
            next();
          }}
        >
          <p className="text-sm text-muted-foreground">{t.signupPage.docsIntro}</p>
          {(
            [
              { key: "certificate", ...t.signupPage.docs.certificate, required: true },
              { key: "transcript", ...t.signupPage.docs.transcript, required: true },
              { key: "cv", ...t.signupPage.docs.cv, required: true },
              { key: "license", ...t.signupPage.docs.license, required: false },
            ] as const
          ).map(({ key, label, upload, required }) => (
            <div key={key} className="space-y-2">
              <Label htmlFor={key}>
                {label}{" "}
                {!required && (
                  <span className="text-xs text-muted-foreground">{t.signupPage.optional}</span>
                )}
              </Label>
              <label
                htmlFor={key}
                className="flex cursor-pointer items-center gap-3 rounded-lg border border-dashed border-border p-3 text-sm text-muted-foreground transition-colors hover:border-primary/50"
              >
                {docs[key] ? (
                  <>
                    <CheckCircle2 className="h-4 w-4 text-primary" />
                    <span className="truncate text-foreground">{docs[key]!.name}</span>
                  </>
                ) : (
                  <>
                    <Upload className="h-4 w-4" />
                    {upload}
                  </>
                )}
              </label>
              <input
                id={key}
                type="file"
                accept="image/*,.pdf,.doc,.docx"
                className="hidden"
                onChange={(e) => setDocs((d) => ({ ...d, [key]: e.target.files?.[0] ?? null }))}
              />
            </div>
          ))}
          <StepFooter onBack={back} />
        </form>
      )}

      {/* ---------- STEP 6 (Provider): Payout placeholder + submit ---------- */}
      {step === 6 && role === "provider" && (
        <form className="space-y-5" onSubmit={finishProviderSignup}>
          <div className="rounded-lg border border-border bg-secondary/40 p-4">
            <div className="flex items-start gap-3">
              <Wallet className="mt-0.5 h-5 w-5 shrink-0 text-primary" />
              <div>
                <p className="font-semibold">{t.signupPage.payoutTitle}</p>
                <p className="mt-1 text-sm text-muted-foreground">{t.signupPage.payoutBody}</p>
              </div>
            </div>
            <Button type="button" variant="outline" size="sm" className="mt-3" disabled>
              {t.signupPage.payoutButton}
            </Button>
          </div>
          {submitError && (
            <p role="alert" className="text-sm text-destructive">
              {submitError}
            </p>
          )}
          <StepFooter
            onBack={back}
            disabled={submitting}
            submitLabel={submitting ? t.signupPage.submitting : t.signupPage.submitApplication}
          />
        </form>
      )}

      {/* ---------- STEP 7 (Provider): Pending review ---------- */}
      {step === 7 && role === "provider" && (
        <div className="space-y-6 text-center">
          <div className="mx-auto grid h-16 w-16 place-items-center rounded-full bg-primary/10 text-primary">
            <Clock className="h-8 w-8" />
          </div>
          <div>
            <h2 className="font-display text-xl font-bold">{t.signupPage.reviewTitle}</h2>
            <p className="mt-2 text-sm text-muted-foreground">
              {t.signupPage.reviewBodyBefore}
              <span className="font-semibold text-foreground">
                {email || t.signupPage.reviewFallbackEmail}
              </span>
              {t.signupPage.reviewBodyAfter}
            </p>
          </div>
          <div className="grid gap-2 rounded-lg border border-border bg-secondary/40 p-4 text-start text-sm text-muted-foreground">
            <div className="flex items-center gap-2">
              <ShieldCheck className="h-4 w-4 text-primary" /> {t.signupPage.reviewDocs}
            </div>
            <div className="flex items-center gap-2">
              <FileText className="h-4 w-4 text-primary" /> {t.signupPage.reviewQueued}
            </div>
            <div className="flex items-center gap-2">
              <CheckCircle2 className="h-4 w-4 text-primary" /> {t.signupPage.reviewNotified}
            </div>
            <div className="flex items-center gap-2">
              <Wallet className="h-4 w-4 text-primary" /> {appT.providerStatus.signupPlanNote}
            </div>
          </div>
          <Button asChild variant="hero" size="lg" className="w-full">
            <Link to="/">{t.authShell.backHome}</Link>
          </Button>
        </div>
      )}
    </AuthShell>
  );
}
