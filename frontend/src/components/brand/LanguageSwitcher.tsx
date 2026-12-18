import { Globe, Check } from "lucide-react";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { useI18n, LANGUAGES, type Lang } from "@/lib/i18n";
import { useAuth } from "@/lib/auth";
import { apiRequest } from "@/lib/api";
import { useAppT } from "@/lib/i18n-app";

export function LanguageSwitcher({
  className,
  label,
}: {
  className?: string;
  /** Accessible name for the trigger; defaults to the translated "Change language". */
  label?: string;
}) {
  const { lang, setLang } = useI18n();
  const { t } = useAppT();
  const auth = useAuth();
  const current = LANGUAGES.find((l) => l.code === lang);

  /**
   * Switch straight away, then save it on the account so the same language is
   * used on the student's other devices and on the emails Talimi sends. A
   * failed save only costs the persistence, never the switch itself.
   */
  function choose(next: Lang) {
    setLang(next);

    if (!auth.isAuthenticated || next === auth.user?.locale) return;

    void apiRequest("/profile", { method: "PUT", body: { locale: next } })
      .then(() => auth.refresh())
      .catch(() => undefined);
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button
          variant="ghost"
          size="sm"
          className={className}
          aria-label={label ?? t.a11y.changeLanguage}
          data-testid="language-switcher"
        >
          <Globe className="h-4 w-4" />
          <span className="ms-1">{current?.native}</span>
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="min-w-40">
        {LANGUAGES.map((l) => (
          <DropdownMenuItem
            key={l.code}
            onClick={() => choose(l.code)}
            className="flex items-center justify-between gap-3"
          >
            <span>{l.native}</span>
            {l.code === lang && <Check className="h-4 w-4 text-primary" />}
          </DropdownMenuItem>
        ))}
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
