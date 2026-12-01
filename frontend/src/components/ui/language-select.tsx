import { cn } from "@/lib/utils";
import { languageName } from "@/lib/language-names";
import { useI18n } from "@/lib/i18n";

/** Languages a provider can offer. Stored as ISO codes; shown in the page language. */
export const PROVIDER_LANGUAGES = ["he", "ar", "en", "ru", "fr", "am", "es", "de", "tr", "uk"];

function parse(value: string): string[] {
  return value
    .split(/[,،;]/)
    .map((v) => v.trim())
    .filter(Boolean);
}

/** Matches a stored entry ("he", "Hebrew", "עברית") to a known code, or returns it unchanged (free text from older profiles). */
function toCode(entry: string): string {
  const lower = entry.toLowerCase();
  if (PROVIDER_LANGUAGES.includes(lower)) return lower;
  for (const code of PROVIDER_LANGUAGES) {
    for (const locale of ["en", "ar", "he"]) {
      try {
        if (new Intl.DisplayNames([locale], { type: "language" }).of(code)?.toLowerCase() === lower)
          return code;
      } catch {
        /* ignore */
      }
    }
  }
  return entry;
}

/** Multi-select chips (B-31). `value` / `onChange` keep the comma-separated string the forms already use. */
export function LanguageSelect({
  id,
  value,
  onChange,
}: {
  id?: string;
  value: string;
  onChange: (value: string) => void;
}) {
  const { lang } = useI18n();
  const selected = Array.from(new Set(parse(value).map(toCode)));
  const extra = selected.filter((s) => !PROVIDER_LANGUAGES.includes(s));
  const toggle = (code: string) => {
    const next = selected.includes(code) ? selected.filter((s) => s !== code) : [...selected, code];
    onChange(next.join(", "));
  };
  return (
    <div id={id} role="group" className="flex flex-wrap gap-2" data-testid="language-select">
      {[...PROVIDER_LANGUAGES, ...extra].map((code) => {
        const on = selected.includes(code);
        return (
          <button
            key={code}
            type="button"
            aria-pressed={on}
            data-testid={`language-${code}`}
            onClick={() => toggle(code)}
            className={cn(
              "rounded-full border px-3 py-1.5 text-sm font-medium transition-colors",
              on
                ? "border-primary bg-primary text-primary-foreground"
                : "border-border bg-background text-muted-foreground hover:bg-secondary",
            )}
          >
            {languageName(code, lang)}
          </button>
        );
      })}
    </div>
  );
}
